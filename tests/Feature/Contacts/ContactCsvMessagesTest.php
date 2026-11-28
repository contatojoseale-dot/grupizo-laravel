<?php

declare(strict_types=1);

namespace Tests\Feature\Contacts;

use App\Domain\Contacts\ContactCsvParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Erro de arquivo CSV de contatos (antes fixo em português) segue o idioma da solicitação.
 */
final class ContactCsvMessagesTest extends TestCase
{
    #[DataProvider('invalidCsvMessageByLocale')]
    public function testInvalidCsvMessageFollowsTheRequestLanguage(string $locale, string $expected): void
    {
        app()->setLocale($locale);

        try {
            ContactCsvParser::parse(false);
            self::fail('Expected an unreadable CSV handle to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidCsvMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt_BR', 'Arquivo CSV inválido.'],
            'en-US' => ['en_US', 'Invalid CSV file.'],
            'es-ES' => ['es_ES', 'Archivo CSV no válido.'],
        ];
    }
}
