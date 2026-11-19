<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\EmailTemplateContent;
use App\Domain\Email\EmailTemplateReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

final class EmailTemplateCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function testProvisioningIncludesOnlySelfHostedDefaultsAndDeclaresEveryPlaceholder(): void
    {
        $catalog = app(EmailTemplateCatalog::class);
        $reader = app(EmailTemplateReader::class);
        $content = app(EmailTemplateContent::class);

        self::assertSame(15, $catalog->provision('pt-BR'));
        self::assertSame(['account_security', 'team', 'reports'], array_values(array_unique(array_column($reader->all(), 'category_key'))));
        self::assertNull($reader->find('billing.payment_approved'));
        $recovery = $reader->find('account.password_recovery');
        self::assertNotNull($recovery);
        self::assertTrue((bool) $recovery['is_required']);
        self::assertSame('Redefina sua senha na Grupizo', $recovery['subject']);
        self::assertStringContainsString('[Criar nova senha]({{recovery_url}})', (string) $recovery['body_text']);
        self::assertContains('recovery_url', $recovery['variables']);
        $this->assertDatabaseHas('email_templates', ['template_key' => 'report.monthly', 'is_enabled' => false]);

        foreach ($reader->all() as $row) {
            $subject = (string) $row['subject'];
            $body = (string) $row['body_text'];
            $validated = $content->validate($subject, 'text', $body, '', EmailTemplateReader::decodeVariables((string) $row['variables_json']));
            self::assertSame($subject, $validated['subject']);
            self::assertSame($body, $validated['text']);
        }
    }

    public function testRepeatProvisionPreservesCustomizedRowsAndRevisionsAndFillsOnlyMissingKeys(): void
    {
        $catalog = app(EmailTemplateCatalog::class);
        self::assertSame(15, $catalog->provision('pt_BR'));
        DB::table('email_templates')->where('template_key', 'account.welcome')->update([
            'subject' => 'Bem-vindo à minha instalação', 'is_enabled' => false,
        ]);
        DB::table('email_template_revisions')->insert([
            'template_key' => 'account.welcome', 'subject' => 'Revisão anterior',
            'body_text' => 'Conteúdo anterior.', 'is_enabled' => true,
        ]);
        $before = DB::table('email_templates')->where('template_key', 'account.welcome')->first();
        DB::table('email_templates')->where('template_key', 'report.ready')->delete();

        self::assertSame(1, $catalog->provision('en-US'));
        self::assertSame(0, $catalog->provision('es-ES'));
        self::assertEquals($before, DB::table('email_templates')->where('template_key', 'account.welcome')->first());
        $this->assertDatabaseCount('email_template_revisions', 1);
        $this->assertDatabaseHas('email_templates', ['template_key' => 'report.ready', 'category_label' => 'Reports']);
    }

    public function testTemplatePlaceholdersMatchAcrossLocales(): void
    {
        $baseline = $this->placeholders('pt_BR');

        self::assertCount(15, $baseline);
        self::assertSame($baseline, $this->placeholders('en_US'));
        self::assertSame($baseline, $this->placeholders('es_ES'));
    }

    public function testCommandCanUseInstallationLocaleAndRejectsUnsupportedExplicitLocale(): void
    {
        config(['app.locale' => 'es_ES']);
        $this->artisan('grupizo:provision-email-templates', ['--locale' => 'fr-FR'])->assertExitCode(1);
        $this->assertDatabaseCount('email_templates', 0);

        $this->artisan('grupizo:provision-email-templates')->assertExitCode(0);
        $this->assertDatabaseHas('email_templates', [
            'template_key' => 'account.password_recovery', 'subject' => 'Restablece tu contraseña en Grupizo',
        ]);
    }

    /** @return array<string, list<string>> */
    private function placeholders(string $locale): array
    {
        $values = Lang::get('email_template_defaults.templates', [], $locale, false);
        self::assertIsArray($values);
        $result = [];
        foreach ($values as $key => $item) {
            self::assertIsString($key);
            self::assertIsArray($item);
            $vars = EmailTemplateContent::variablesIn($item['subject'] . "\n" . $item['message']);
            sort($vars);
            $result[$key] = $vars;
        }

        return $result;
    }
}
