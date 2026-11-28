<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Domain\Installation\InstallationEmailSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Mensagens de validação de e-mail da instalação (antes fixas em português) seguem o idioma da solicitação.
 */
final class InstallationErrorMessagesTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('invalidPortMessageByLocale')]
    public function testInvalidSmtpPortMessageFollowsTheRequestLanguage(string $locale, string $expected): void
    {
        app()->setLocale($locale);

        try {
            app(InstallationEmailSettingsService::class)->draft([
                'smtp_host' => 'smtp.example.test',
                'smtp_port' => 'abc',
            ]);
            self::fail('Expected an invalid SMTP port to be rejected.');
        } catch (LogicException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }
    }

    #[DataProvider('invalidSmtpHostMessageByLocale')]
    public function testInvalidSmtpHostMessageFollowsTheRequestLanguage(string $locale, string $expected): void
    {
        app()->setLocale($locale);

        try {
            app(InstallationEmailSettingsService::class)->draft([
                'smtp_host' => 'http://smtp.exemplo.test/caminho',
                'smtp_port' => '587',
            ]);
            self::fail('Expected an SMTP host with scheme and path to be rejected.');
        } catch (LogicException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidSmtpHostMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt_BR', 'Informe um servidor SMTP válido, sem http:// ou caminho.'],
            'en-US' => ['en_US', 'Enter a valid SMTP server, without http:// or a path.'],
            'es-ES' => ['es_ES', 'Ingresa un servidor SMTP válido, sin http:// ni ruta.'],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidPortMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt_BR', 'Informe uma porta SMTP válida.'],
            'en-US' => ['en_US', 'Enter a valid SMTP port.'],
            'es-ES' => ['es_ES', 'Ingresa un puerto SMTP válido.'],
        ];
    }
}
