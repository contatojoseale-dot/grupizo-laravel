<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\EmailTemplateRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

final class EmailTemplateRendererTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://painel.example.test/', 'app.locale' => 'pt_BR', 'mail.from.address' => 'fallback@example.test']);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
    }

    public function testFormatsStoredTextModelWithPlainAlternativeAndInstallationBrand(): void
    {
        DB::table('email_settings')->where('id', 1)->update([
            'reply_to' => 'suporte@example.test', 'from_email' => 'remetente@example.test',
        ]);
        $result = app(EmailTemplateRenderer::class)->render('account.password_recovery', [
            'nome' => '<Ana>', 'expiration_hours' => 1, 'recovery_url' => 'https://painel.example.test/reset?foo=1&bar=2',
        ], 'pt-BR', 'nonce-ficticio');

        self::assertSame('Redefina sua senha na Grupizo', $result['subject']);
        self::assertStringContainsString('Criar nova senha: https://painel.example.test/reset?foo=1&bar=2', $result['text']);
        self::assertStringContainsString('href="https://painel.example.test/reset?foo=1&amp;bar=2"', $result['html']);
        self::assertStringContainsString('class="gz-button"', $result['html']);
        self::assertStringContainsString('https://painel.example.test/assets/brand/app-icon.png', $result['html']);
        self::assertStringContainsString('mailto:suporte@example.test', $result['html']);
        self::assertStringContainsString('nonce="nonce-ficticio"', $result['html']);
        self::assertStringContainsString('@media (max-width: 520px)', $result['html']);
        self::assertStringContainsString('&lt;Ana&gt;', $result['html']);
        self::assertStringNotContainsString('<Ana>', $result['html']);
        self::assertStringNotContainsString('email-asset.php', $result['html']);
    }

    public function testCustomHtmlIsCleanedAndVariablesRemainText(): void
    {
        DB::table('email_templates')->where('template_key', 'account.welcome')->update([
            'content_mode' => 'html', 'html_content' => '<p>Olá {{nome}}!<br><a href="{{link}}">Continuar</a><script>remover</script></p>',
        ]);
        $result = app(EmailTemplateRenderer::class)->render('account.welcome', [
            'nome' => '<b>Ana</b>', 'link' => 'data:,not-a-link',
        ]);

        self::assertStringContainsString('&lt;b&gt;Ana&lt;/b&gt;', $result['html']);
        self::assertStringContainsString("!\nContinuar", $result['text']);
        self::assertStringNotContainsString('<script', $result['html']);
        self::assertStringNotContainsString('href=', $result['html']);
        self::assertStringNotContainsString('gz-card', $result['html']);
    }

    public function testPlainModelRejectsUnsupportedLinksAndLocalizesDocument(): void
    {
        DB::table('email_templates')->where('template_key', 'account.welcome')->update([
            'body_text' => "Link \nna mesma linha.\n\n[Não linkar]({{url}})",
        ]);
        $result = app(EmailTemplateRenderer::class)->render('account.welcome', [
            'nome' => 'Ana', 'url' => 'https://editor:secret@example.test/redirect',
        ], 'en-US');

        self::assertStringContainsString('lang="en-US"', $result['html']);
        self::assertStringContainsString('This is an automated message from Grupizo.', $result['html']);
        self::assertStringContainsString('<br>', $result['html']);
        self::assertStringNotContainsString('href="https://editor', $result['html']);
        self::assertStringNotContainsString('class="gz-button"', $result['html']);
    }

    public function testMissingModelIsNotSilentlyCreated(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(__('email_templates.errors.template_missing'));

        app(EmailTemplateRenderer::class)->render('unknown', []);
    }

    public function testRecipientValuesAreNotFilledWithSampleData(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(__('email_templates.errors.missing_variable', ['variable' => 'nome']));

        app(EmailTemplateRenderer::class)->render('account.welcome', []);
    }
}
