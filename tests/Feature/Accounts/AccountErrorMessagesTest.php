<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Domain\Accounts\AccountService;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Mensagens de erro de conta e membros (antes fixas em português) seguem o idioma da solicitação.
 */
final class AccountErrorMessagesTest extends TestCase
{
    #[DataProvider('invalidMemberStatusMessageByLocale')]
    public function testInvalidMemberStatusMessageFollowsTheRequestLanguage(string $locale, string $expected): void
    {
        app()->setLocale($locale);

        try {
            app(AccountService::class)->setMemberStatus(1, 1, 'arquivado');
            self::fail('Expected an unknown member status to be rejected.');
        } catch (LogicException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidMemberStatusMessageByLocale(): array
    {
        return [
            'pt-BR' => ['pt_BR', 'Status de membro inválido.'],
            'en-US' => ['en_US', 'Invalid member status.'],
            'es-ES' => ['es_ES', 'Estado de miembro no válido.'],
        ];
    }
}
