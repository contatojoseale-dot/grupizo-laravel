<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\EmailTemplateQueue;
use App\Domain\Security\PersonalData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\TestCase;

final class EmailTemplateQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.url' => 'https://painel.example.test']);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
    }

    public function testQueuesAnEncryptedSnapshotAndDoesNotExposeCodesInMetadata(): void
    {
        DB::table('email_settings')->where('id', 1)->update(['enabled' => false, 'max_retries' => 4]);
        DB::table('email_templates')->where('template_key', 'account.two_factor_code')
            ->update(['body_text' => 'Use {{code}}; confira seu endereço {{email}}.']);
        $identifier = app(EmailTemplateQueue::class)->enqueue('account.two_factor_code', '  PESSOA@example.test ', [
            'nome' => 'Pessoa',
            'code' => '527498',
            'email' => 'nao-usar@example.test',
        ]);
        self::assertIsInt($identifier);

        $row = DB::table('email_logs')->where('id', $identifier)->first();
        self::assertNotNull($row);
        self::assertSame('pessoa@example.test', $row->recipient);
        self::assertSame('queued', $row->status);
        self::assertSame(0, (int) $row->attempts);
        self::assertSame(4, (int) $row->max_attempts);
        self::assertTrue((bool) $row->sensitive);
        self::assertNull($row->sent_at);
        self::assertSame('account.two_factor_code', $row->subject);
        self::assertIsString($row->payload_encrypted);
        self::assertStringNotContainsString('527498', $row->payload_encrypted);
        $decoded = json_decode(app(PersonalData::class)->decrypt($row->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('pessoa@example.test', $decoded['to']);
        self::assertSame('527498 é seu código da Grupizo', $decoded['subject']);
        self::assertSame('Use 527498; confira seu endereço pessoa@example.test.', $decoded['text']);
        self::assertStringContainsString('527498', (string) $decoded['html']);
        Mail::assertNothingOutgoing();
    }

    public function testDoesNotQueueMissingDisabledOrInvalidRecipients(): void
    {
        $queue = app(EmailTemplateQueue::class);
        self::assertFalse($queue->enqueue('unknown', 'pessoa@example.test', []));
        self::assertFalse($queue->enqueue('report.monthly', 'pessoa@example.test', []));
        self::assertFalse($queue->enqueue('account.welcome', "pessoa@example.test\r\nBcc: other@example.test", []));

        $this->assertDatabaseCount('email_logs', 0);
        Mail::assertNothingOutgoing();
    }

    public function testKeepsNonSensitiveSubjectAndDoesNotPersistUnrenderableMessages(): void
    {
        $queue = app(EmailTemplateQueue::class);
        self::assertIsInt($queue->enqueue('account.welcome', 'pessoa@example.test', ['nome' => 'Pessoa']));
        $this->assertDatabaseHas('email_logs', [
            'template_key' => 'account.welcome', 'subject' => 'Boas-vindas à Grupizo, Pessoa!', 'sensitive' => false,
        ]);
        foreach ([[], ['nome' => str_repeat('á', 201)]] as $variables) {
            try {
                $queue->enqueue('account.welcome', 'pessoa@example.test', $variables);
                self::fail('An invalid rendered message must not be added.');
            } catch (LogicException) {
                $this->assertDatabaseCount('email_logs', 1);
            }
        }
        Mail::assertNothingOutgoing();
    }
}
