<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailDeliveryResult;
use App\Domain\Email\EmailDeliveryStep;
use App\Domain\Email\EmailDeliveryTransport;
use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\EmailTemplateQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use SensitiveParameter;
use Tests\TestCase;

final class EmailDeliveryStepTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{EmailDeliveryResult, string, bool}> */
    public static function outcomes(): iterable
    {
        yield 'accepted' => [EmailDeliveryResult::Accepted, 'sent', false];
        yield 'temporary' => [EmailDeliveryResult::TemporaryRejection, 'queued', true];
        yield 'permanent' => [EmailDeliveryResult::PermanentRejection, 'failed', false];
        yield 'uncertain' => [EmailDeliveryResult::Unknown, 'processing', true];
    }

    #[DataProvider('outcomes')]
    public function testProcessesOneJobUsingOnlyTheInjectedTransport(
        EmailDeliveryResult $result,
        string $expectedStatus,
        bool $hasPayload,
    ): void {
        $this->freezeSecond();
        $id = $this->queueMessage();
        $transport = $this->createMock(EmailDeliveryTransport::class);
        $transport->method('isReady')->willReturn(true);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            static function (#[SensitiveParameter] array $message) use ($result): EmailDeliveryResult {
                self::assertSame('pessoa@example.test', $message['to']);
                self::assertSame('527498 é seu código da Grupizo', $message['subject']);
                return $result;
            },
        );
        $delivery = app(EmailDeliveryStep::class, ['transport' => $transport]);
        self::assertTrue($delivery->processNext());
        self::assertFalse($delivery->processNext());

        $job = DB::table('email_logs')->where('id', $id)->first();
        self::assertNotNull($job);
        self::assertSame($expectedStatus, $job->status);
        self::assertSame(1, (int) $job->attempts);
        self::assertSame($hasPayload, $job->payload_encrypted !== null);
        self::assertSame($expectedStatus === 'processing', $job->lock_token !== null);
    }

    public function testDoesNotConsumeAnAttemptWhenTheTransportIsNotReady(): void
    {
        $job = $this->queueMessage();
        $transport = $this->createMock(EmailDeliveryTransport::class);
        $transport->expects($this->once())->method('isReady')->willReturn(false);
        $transport->expects($this->never())->method('send');
        self::assertFalse(app(EmailDeliveryStep::class, ['transport' => $transport])->processNext());
        $this->assertDatabaseHas('email_logs', ['id' => $job, 'status' => 'queued', 'attempts' => 0, 'lock_token' => null]);
    }

    private function queueMessage(): int
    {
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $id = app(EmailTemplateQueue::class)->enqueue('account.two_factor_code', 'pessoa@example.test', [
            'nome' => 'Pessoa',
            'code' => '527498',
            'expiration_minutes' => 10,
        ]);
        self::assertIsInt($id);
        return $id;
    }
}
