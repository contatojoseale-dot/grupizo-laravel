<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailTemplateReader;
use App\Domain\Email\EmailTemplateWriter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

final class EmailTemplateWriterTest extends TestCase
{
    use RefreshDatabase;

    public function testOnlyInstallationAdministratorsCanEditOrRestore(): void
    {
        $actor = User::factory()->create();
        $this->template('welcome');
        $writer = app(EmailTemplateWriter::class);
        foreach ([
            fn () => $writer->save($actor->id, 'welcome', $this->key('a'), 'Novo título', 'text', 'Uma saudação para {{nome}}.', '', true),
            fn () => $writer->restoreDefault($actor->id, 'welcome', $this->key('b')),
            fn () => $writer->restoreRevision($actor->id, 'welcome', 1, $this->key('c')),
        ] as $action) {
            try {
                $action();
                self::fail('Non-administrators must not change installation templates.');
            } catch (LogicException $error) {
                self::assertSame('installation_administrator_required', $error->getMessage());
            }
        }

        $this->assertDatabaseCount('email_template_revisions', 0);
        $this->assertDatabaseCount('installation_configuration_writes', 0);
        $this->assertDatabaseCount('security_audit_log', 0);
    }

    public function testSaveKeepsRequiredTemplatesEnabledAndStoresOnlyMetadataInAudit(): void
    {
        $actor = $this->administrator();
        $this->template('welcome', ['is_required' => true]);
        $writer = app(EmailTemplateWriter::class);
        $writer->save($actor->id, 'welcome', $this->key('a'), " Novo\r\n título ", 'html', '', '<p>Mensagem privada para {{nome}}.</p><script>removido</script>', false);

        $this->assertDatabaseHas('email_templates', [
            'template_key' => 'welcome', 'subject' => 'Novo título', 'is_enabled' => true,
            'html_content' => '<p>Mensagem privada para {{nome}}.</p>', 'updated_by_admin_id' => $actor->id,
        ]);
        $this->assertDatabaseHas('email_template_revisions', [
            'template_key' => 'welcome', 'subject' => 'Bem-vindo', 'changed_by_admin_id' => $actor->id,
        ]);
        $context = DB::table('security_audit_log')->where('event_name', 'installation.email_template.updated')->value('context_json');
        self::assertIsString($context);
        self::assertStringContainsString('welcome', $context);
        self::assertStringNotContainsString('Mensagem privada', $context);
        self::assertStringNotContainsString('Novo título', $context);

        try {
            $writer->restoreDefault($actor->id, 'welcome', $this->key('a'));
            self::fail('A replay must not create another revision.');
        } catch (LogicException $error) {
            self::assertSame(__('email_templates.errors.duplicate_write'), $error->getMessage());
        }
        $this->assertDatabaseCount('email_template_revisions', 1);
        $this->assertDatabaseCount('security_audit_log', 1);
    }

    public function testRestoreUsesOnlyRevisionsOfTheSameModelAndPreservesHistory(): void
    {
        $actor = $this->administrator();
        $this->template('welcome');
        $this->template('other');
        $writer = app(EmailTemplateWriter::class);
        $writer->save($actor->id, 'welcome', $this->key('a'), 'Novo título', 'text', 'Uma saudação para {{nome}}.', '', false);
        $revisionId = (int) DB::table('email_template_revisions')->where('template_key', 'welcome')->value('id');

        try {
            $writer->restoreRevision($actor->id, 'other', $revisionId, $this->key('b'));
            self::fail('A revision from another model must not be restored.');
        } catch (LogicException $error) {
            self::assertSame(__('email_templates.errors.revision_missing'), $error->getMessage());
        }

        $writer->restoreDefault($actor->id, 'welcome', $this->key('b'));
        $this->assertDatabaseHas('email_templates', ['template_key' => 'welcome', 'subject' => 'Bem-vindo', 'is_enabled' => false]);
        $writer->restoreRevision($actor->id, 'welcome', $revisionId, $this->key('c'));
        $this->assertDatabaseHas('email_templates', ['template_key' => 'welcome', 'subject' => 'Bem-vindo', 'is_enabled' => true]);
        $this->assertDatabaseHas('email_templates', ['template_key' => 'other', 'subject' => 'Bem-vindo', 'is_enabled' => true]);
        self::assertCount(3, app(EmailTemplateReader::class)->revisions('welcome'));
        $this->assertDatabaseHas('security_audit_log', ['event_name' => 'installation.email_template.restored']);
        $this->assertDatabaseHas('security_audit_log', ['event_name' => 'installation.email_template.revision_restored']);
    }

    public function testInvalidTemplateRollsBackTheOperationKeyAndMakesNoChanges(): void
    {
        $actor = $this->administrator();
        $this->template('welcome');
        $writer = app(EmailTemplateWriter::class);

        try {
            $writer->save($actor->id, 'welcome', $this->key('a'), 'Título novo', 'text', 'Uma saudação para {{indevida}}.', '', false);
            self::fail('An undeclared variable must not be saved.');
        } catch (LogicException $error) {
            self::assertSame(__('email_templates.errors.unknown_variable', ['variable' => 'indevida']), $error->getMessage());
        }
        $this->assertDatabaseCount('installation_configuration_writes', 0);
        $this->assertDatabaseCount('email_template_revisions', 0);
        $this->assertDatabaseCount('security_audit_log', 0);
        $this->assertDatabaseHas('email_templates', ['template_key' => 'welcome', 'subject' => 'Bem-vindo']);
        $writer->save($actor->id, 'welcome', $this->key('a'), 'Título novo', 'text', 'Uma saudação para {{nome}}.', '', true);
        $this->assertDatabaseCount('installation_configuration_writes', 1);
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        DB::table('installation_administrators')->insert(['user_id' => $user->id]);

        return $user;
    }

    /** @param array<string, mixed> $overrides */
    private function template(string $key, array $overrides = []): void
    {
        DB::table('email_templates')->insert($overrides + [
            'template_key' => $key, 'category_key' => 'team', 'category_label' => 'Equipe',
            'name' => 'Convite', 'description' => 'Modelo de convite', 'subject' => 'Bem-vindo',
            'default_subject' => 'Bem-vindo', 'body_text' => 'Olá {{nome}}, chegou seu convite.',
            'default_body_text' => 'Olá {{nome}}, chegou seu convite.', 'variables_json' => '["nome"]',
        ]);
    }

    private function key(string $character): string
    {
        return str_repeat($character, 32);
    }
}
