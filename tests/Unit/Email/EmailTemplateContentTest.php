<?php

declare(strict_types=1);

namespace Tests\Unit\Email;

use App\Domain\Email\EmailTemplateContent;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class EmailTemplateContentTest extends TestCase
{
    public function testValidationNormalizesTextDraftAndAcceptsDeclaredVariables(): void
    {
        $content = new EmailTemplateContent();

        self::assertSame([
            'subject' => 'Olá {{ Nome }}',
            'mode' => 'text',
            'text' => "Bem-vindo à nossa equipe.\nAbra seu painel hoje.",
            'html' => '',
        ], $content->validate(" Olá\r\n  {{ Nome }} ", ' TEXT ', " Bem-vindo à nossa equipe.\r\nAbra seu painel hoje.\r\n", '', ['nome']));
    }

    public function testValidationFiltersHtmlAndKeepsLinkPlaceholders(): void
    {
        $content = new EmailTemplateContent();
        $draft = $content->validate('Seu painel', 'html', '', '<a href="{{link}}">Acesse o painel</a><script>não deve aparecer</script>', ['link']);

        self::assertSame('<a href="{{link}}">Acesse o painel</a>', $draft['html']);
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function invalidDrafts(): iterable
    {
        yield 'mode' => ['Assunto', 'unknown', 'Um texto de exemplo válido.', '', 'mode'];
        yield 'subject' => ['áá', 'text', 'Um texto de exemplo válido.', '', 'subject'];
        yield 'long subject' => [str_repeat('á', 201), 'text', 'Um texto de exemplo válido.', '', 'subject'];
        yield 'text' => ['Assunto', 'text', 'curto', '', 'text'];
        yield 'long text' => ['Assunto', 'text', str_repeat('á', 12001), '', 'text'];
        yield 'html' => ['Assunto', 'html', '', '<p>curto</p>', 'html'];
        yield 'long html' => ['Assunto', 'html', '', str_repeat('á', 60001), 'html'];
        yield 'unknown variable' => ['Olá {{ NOME }}', 'text', 'Um texto de exemplo válido.', '', 'unknown_variable'];
    }

    #[DataProvider('invalidDrafts')]
    public function testRejectsInvalidDrafts(string $subject, string $mode, string $text, string $html, string $reason): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage((string) __('email_templates.errors.' . $reason, ['variable' => 'nome']));

        (new EmailTemplateContent())->validate($subject, $mode, $text, $html, []);
    }

    public function testRendersCaseInsensitivePlaceholdersWithoutChangingTextNewlines(): void
    {
        $content = new EmailTemplateContent();

        self::assertSame("Olá Ana,\nseu código é 123.", $content->renderText("Olá {{ NOME }},\nseu código é {{code}}.", [
            'nome' => ' Ana ',
            'code' => 123,
        ]));
        self::assertSame('Atualização em breve', $content->renderSubject('Atualização {{ message }}', ['message' => "em\r\nbreve"]));
    }

    public function testRejectsMissingVariables(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(__('email_templates.errors.missing_variable', ['variable' => 'link']));

        (new EmailTemplateContent())->renderText('{{LINK}}', ['link' => null]);
    }

    public function testHtmlChecksResolvedLinksAgain(): void
    {
        $content = new EmailTemplateContent();
        $html = '<a href="{{link}}">Acesse o painel</a>';

        self::assertSame('<a href="https://example.test/painel">Acesse o painel</a>', $content->renderHtml($html, ['link' => 'https://example.test/painel']));
        self::assertSame('<a>Acesse o painel</a>', $content->renderHtml($html, ['link' => 'data:,invalid']));
    }
}
