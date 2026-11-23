<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailDeliveryResult;
use App\Domain\Email\EmailSmtpEnvelope;
use App\Domain\Email\EmailSmtpTransport;
use App\Domain\Installation\InstallationEmailSettingsService;
use App\Domain\Workers\EgressGateway;
use App\Domain\Workers\EgressPayloadCipher;
use App\Domain\Workers\ExternalWorkerApi;
use App\Domain\Workers\ExternalWorkerRepository;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class EmailSmtpTransportTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = [
        'to' => 'pessoa@example.test',
        'subject' => 'Mensagem de teste',
        'text' => 'Corpo de teste',
        'html' => null,
    ];

    public function testDisabledSettingsDoNotConnect(): void
    {
        $transport = app(EmailSmtpTransport::class);
        self::assertFalse($transport->isReady());
        self::assertSame(EmailDeliveryResult::TemporaryRejection, $transport->send(self::MESSAGE));
    }

    /** @return iterable<string, array{string, string, EmailDeliveryResult, bool}> */
    public static function serverResponses(): iterable
    {
        yield 'accepted' => ['250 queued', 'none', EmailDeliveryResult::Accepted, true];
        yield 'temporary failure' => ['451 retry later', 'none', EmailDeliveryResult::TemporaryRejection, true];
        yield 'permanent failure' => ['550 rejected', 'none', EmailDeliveryResult::PermanentRejection, true];
        yield 'lost reply' => ['', 'none', EmailDeliveryResult::Unknown, true];
        yield 'mandatory TLS without support' => ['250 queued', 'tls', EmailDeliveryResult::Unknown, false];
    }

    #[DataProvider('serverResponses')]
    public function testUsesAnIsolatedSmtpSession(
        string $response,
        string $security,
        EmailDeliveryResult $expected,
        bool $expectData,
    ): void {
        $process = proc_open([PHP_BINARY, '-r', self::smtpFixture(), $response], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        try {
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 8);
            $port = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $port);
            $this->enableSmtp('127.0.0.1', $port, $security);
            $transport = app(EmailSmtpTransport::class);
            self::assertTrue($transport->isReady());
            self::assertSame($expected, $transport->send(self::MESSAGE));

            $received = json_decode((string) fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($received);
            self::assertSame($expectData, in_array('DATA', $received['commands'], true));
            if ($expectData) {
                self::assertContains('MAIL FROM:<sender@example.test>', $received['commands']);
                self::assertContains('RCPT TO:<pessoa@example.test>', $received['commands']);
                self::assertStringContainsString('Corpo de teste', $received['body']);
            } else {
                self::assertCount(1, $received['commands']);
                self::assertStringStartsWith('EHLO ', $received['commands'][0]);
            }
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testRoutesThroughPairedWorkerWithoutDirectFallbackOnFailure(): void
    {
        $this->enableSmtp('mail.example.test', 587, 'tls');
        $db = app(DatabaseManager::class);
        $workers = new ExternalWorkerRepository($db);
        $cipher = new EgressPayloadCipher(configuredKey: '', production: false);
        $slot = $workers->createPairing('Worker SMTP fictício', User::factory()->create()->id);
        $token = $workers->pair($slot['code'], ExternalWorkerApi::LATEST_WORKER_VERSION);
        self::assertIsString($token);
        $worker = $workers->authenticate('Bearer ' . $token, ExternalWorkerApi::LATEST_WORKER_VERSION);
        self::assertIsArray($worker);
        $workerId = (int) $worker['id'];
        $claimer = new EgressGateway($db, $workers, $cipher);
        $uses = 0;
        $gateway = new EgressGateway(
            db: $db,
            workers: $workers,
            cipher: $cipher,
            independentPdoResolver: static fn () => $db->connection()->getPdo(),
            pollSleeper: static function () use ($claimer, $workerId, &$uses): void {
                $job = $claimer->claim($workerId);
                self::assertNotNull($job);
                self::assertSame('smtp', $job['kind']);
                self::assertSame('tls', $job['payload']['encryption']);
                self::assertSame('pessoa@example.test', $job['payload']['to']);
                self::assertStringContainsString('Corpo de teste', (string) base64_decode((string) $job['payload']['message_b64'], true));
                $uses++;
                $ok = $uses === 1;
                $claimer->complete($workerId, $job['id'], $job['lease'], $ok, $ok ? ['accepted' => true] : null, 'network failure');
            },
        );
        $transport = new EmailSmtpTransport(app(InstallationEmailSettingsService::class), new EmailSmtpEnvelope(), $gateway);

        self::assertSame(EmailDeliveryResult::Accepted, $transport->send(self::MESSAGE));
        self::assertSame(EmailDeliveryResult::Unknown, $transport->send(self::MESSAGE));
        self::assertSame(2, $uses);
    }

    private function enableSmtp(string $host, int $port, string $security): void
    {
        DB::table('email_settings')->where('id', 1)->update([
            'enabled' => true, 'smtp_host' => $host, 'smtp_port' => $port, 'smtp_encryption' => $security,
            'from_email' => 'sender@example.test', 'timeout_seconds' => 3,
        ]);
    }

    private static function smtpFixture(): string
    {
        return <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            if ($server === false) {
                exit(2);
            }
            fwrite(STDOUT, substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n");
            $conn = stream_socket_accept($server, 6);
            if ($conn === false) {
                exit(3);
            }
            stream_set_timeout($conn, 6);
            fwrite($conn, "220 isolated.test ESMTP\r\n");
            $commands = [];
            $body = '';
            $data = false;
            while (($line = fgets($conn)) !== false) {
                $command = rtrim($line, "\r\n");
                if ($data) {
                    if ($command !== '.') {
                        $body .= $line;
                        continue;
                    }
                    $data = false;
                    if ($argv[1] === '') {
                        break;
                    }
                    fwrite($conn, $argv[1] . "\r\n");
                    continue;
                }
                $commands[] = $command;
                if ($command === 'DATA') {
                    $data = true;
                    fwrite($conn, "354 continue\r\n");
                } elseif ($command === 'QUIT') {
                    fwrite($conn, "221 goodbye\r\n");
                    break;
                } else {
                    fwrite($conn, "250 isolated.test\r\n");
                }
            }
            fclose($conn);
            fclose($server);
            fwrite(STDOUT, json_encode(compact('commands', 'body'), JSON_THROW_ON_ERROR) . "\n");
        PHP;
    }
}
