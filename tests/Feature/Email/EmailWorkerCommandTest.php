<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailDeliveryResult;
use App\Domain\Email\EmailDeliveryTransport;
use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\EmailTemplateQueue;
use App\Domain\Workers\WorkerRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class EmailWorkerCommandTest extends TestCase
{
    use RefreshDatabase;

    public function testOnceProcessesAtMostOneQueuedMessage(): void
    {
        $first = $this->enqueue('first@example.test');
        $second = $this->enqueue('second@example.test');
        $transport = $this->createMock(EmailDeliveryTransport::class);
        $transport->expects($this->once())->method('isReady')->willReturn(true);
        $transport->expects($this->once())->method('send')->willReturn(EmailDeliveryResult::Accepted);
        $this->app->instance(EmailDeliveryTransport::class, $transport);

        $this->artisan('grupizo:email-worker', ['--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('email_logs', ['id' => $first, 'status' => 'sent', 'attempts' => 1]);
        $this->assertDatabaseHas('email_logs', ['id' => $second, 'status' => 'queued', 'attempts' => 0]);
    }

    public function testUncertainExceptionIsNotLoggedOrRetried(): void
    {
        $id = $this->enqueue('first@example.test');
        $transport = $this->createMock(EmailDeliveryTransport::class);
        $transport->expects($this->once())->method('isReady')->willReturn(true);
        $transport->expects($this->once())->method('send')->willThrowException(new RuntimeException('private details'));
        $this->app->instance(EmailDeliveryTransport::class, $transport);

        $this->artisan('grupizo:email-worker', ['--once' => true])
            ->expectsOutput('Email worker could not process a job.')->doesntExpectOutput('private details')->assertFailed();
        $this->assertDatabaseHas('email_logs', ['id' => $id, 'status' => 'processing', 'attempts' => 1, 'error_message' => null]);
    }

    private function enqueue(string $to): int
    {
        $this->app->instance(WorkerRuntime::class, new WorkerRuntime(redisEnabled: false));
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $id = app(EmailTemplateQueue::class)->enqueue('account.welcome', $to, ['nome' => 'Pessoa']);
        self::assertIsInt($id);

        return $id;
    }
}
