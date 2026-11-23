<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailJobClaim;
use App\Domain\Email\EmailJobPayload;
use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\EmailTemplateQueue;
use App\Domain\Security\PersonalData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

final class EmailJobPayloadTest extends TestCase
{
    use RefreshDatabase;

    public function testOpensQueuedSnapshotOnlyForTheActiveClaim(): void
    {
        Mail::fake();
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $id = app(EmailTemplateQueue::class)->enqueue('account.two_factor_code', 'pessoa@example.test', [
            'nome' => 'Pessoa',
            'code' => '527498',
            'expiration_minutes' => 10,
        ]);
        self::assertIsInt($id);
        $payload = app(EmailJobPayload::class);
        self::assertNull($payload->forClaim($id, 'not-yet-claimed'));

        $claim = app(EmailJobClaim::class)->claimNext();
        self::assertNotNull($claim);
        self::assertSame($id, $claim['id']);
        self::assertNull($payload->forClaim($id, ''));
        self::assertNull($payload->forClaim($id, 'stale-token'));
        self::assertNull($payload->forClaim($id + 1, $claim['lock_token']));
        $message = $payload->forClaim($id, $claim['lock_token']);
        self::assertNotNull($message);
        self::assertSame('pessoa@example.test', $message['to']);
        self::assertSame('527498 é seu código da Grupizo', $message['subject']);
        self::assertStringContainsString('527498', $message['text']);
        self::assertStringContainsString('527498', (string) $message['html']);

        DB::table('email_logs')->where('id', $id)->update(['status' => 'sent']);
        self::assertNull($payload->forClaim($id, $claim['lock_token']));
        Mail::assertNothingOutgoing();
    }

    public function testRejectsInvalidOrMismatchedPayloadsWithoutDisclosingTheirContents(): void
    {
        $cipher = app(PersonalData::class);
        $valid = ['to' => 'pessoa@example.test', 'subject' => 'Assunto', 'text' => 'Texto'];
        $job = DB::table('email_logs')->insertGetId([
            'recipient' => 'pessoa@example.test',
            'subject' => 'Metadata',
            'status' => 'processing',
            'lock_token' => 'current',
            'payload_encrypted' => $cipher->encrypt(json_encode($valid, JSON_THROW_ON_ERROR)),
        ]);
        $payload = app(EmailJobPayload::class);
        self::assertSame($valid + ['html' => null], $payload->forClaim((int) $job, 'current'));

        foreach ([
            null,
            'not-ciphertext',
            $cipher->encrypt('not-json'),
            $cipher->encrypt(json_encode(['to' => 'other@example.test'] + $valid, JSON_THROW_ON_ERROR)),
            $cipher->encrypt(json_encode(['subject' => "Assunto\r\nBcc: other@example.test"] + $valid, JSON_THROW_ON_ERROR)),
            $cipher->encrypt(json_encode(['html' => []] + $valid, JSON_THROW_ON_ERROR)),
        ] as $invalid) {
            DB::table('email_logs')->where('id', $job)->update(['payload_encrypted' => $invalid]);
            try {
                $payload->forClaim((int) $job, 'current');
                self::fail('Invalid queue content must not be returned.');
            } catch (RuntimeException $exception) {
                self::assertSame('email_job_payload_invalid', $exception->getMessage());
                self::assertNull($exception->getPrevious());
            }
        }
        $this->assertDatabaseHas('email_logs', ['id' => $job, 'status' => 'processing', 'lock_token' => 'current']);
    }
}
