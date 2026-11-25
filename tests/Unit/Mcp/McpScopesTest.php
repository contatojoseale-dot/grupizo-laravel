<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Domain\Mcp\McpScopes;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Catálogo de escopos do MCP: leitura sempre disponível, escrita só com as chaves MCP_WRITE_* ligadas, e um rótulo,
 * uma descrição e um ícone para cada escopo exibido na tela de consentimento.
 */
final class McpScopesTest extends TestCase
{
    public function testOnlyReadScopesAreAvailableWithoutWriteFlags(): void
    {
        config(['grupizo.legacy_env' => []]);
        $scopes = app(McpScopes::class);

        self::assertFalse($scopes->writeEnabled());
        self::assertSame($scopes->allRead(), array_values(array_intersect($scopes->available(), $scopes->allRead())));
        foreach ($scopes->available() as $scope) {
            self::assertFalse($scopes->isWrite($scope), $scope . ' é escrita e apareceu sem as chaves de escrita.');
        }
        self::assertTrue($scopes->isWrite(McpScopes::EDIT_CONTACTS));
        self::assertFalse($scopes->isWrite(McpScopes::READ_CONTACTS));
    }

    public function testWriteFlagsUnlockTheirScopesAndEveryScopeHasTexts(): void
    {
        $flags = [];
        foreach (array_keys((array) config('grupizo.legacy_env')) as $key) {
            if (str_starts_with($key, 'MCP_')) {
                $flags[$key] = 'true';
            }
        }
        config(['grupizo.legacy_env' => $flags]);
        $scopes = app(McpScopes::class);

        self::assertTrue($scopes->writeEnabled());
        $available = $scopes->available();
        self::assertContains(McpScopes::EDIT_CONTACTS, $available);
        self::assertContains(McpScopes::CONFIGURE_WELCOME, $available);
        self::assertGreaterThan(count($scopes->allRead()), count($available));

        foreach ($scopes->all() as $scope) {
            self::assertNotSame('', $scopes->labelKey($scope), 'Escopo sem rótulo: ' . $scope);
            self::assertNotSame('', $scopes->descriptionKey($scope), 'Escopo sem descrição: ' . $scope);
            self::assertNotSame('', $scopes->iconPath($scope), 'Escopo sem ícone: ' . $scope);
        }
    }

    public function testValidationKeepsKnownScopesAndRejectsUnknownOnes(): void
    {
        config(['grupizo.legacy_env' => []]);
        $scopes = app(McpScopes::class);

        self::assertSame([McpScopes::READ_CAMPAIGNS], $scopes->validate([McpScopes::READ_CAMPAIGNS]));
        $this->expectException(InvalidArgumentException::class);
        $scopes->validate(['escopo:inexistente']);
    }
}
