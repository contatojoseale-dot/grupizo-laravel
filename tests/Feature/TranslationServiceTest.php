<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\I18n\ClientTranslations;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

final class TranslationServiceTest extends TestCase
{
    public function testTranslatorSupportsStringsDirectPluralLeavesAndTransChoiceAcrossLocales(): void
    {
        App::setLocale('pt_BR');
        self::assertSame('Grupos e Comunidades', __('groups.title'));
        self::assertSame('0 clientes cadastrados', trans_choice('sidebar.clients.registered_clients', 0));
        self::assertSame('1 cliente cadastrado', trans_choice('sidebar.clients.registered_clients', 1));
        self::assertSame('3 clientes cadastrados', trans_choice('sidebar.clients.registered_clients', 3));

        App::setLocale('en_US');
        self::assertSame('Groups and Communities', __('groups.title'));
        self::assertSame('0 registered clients', trans_choice('sidebar.clients.registered_clients', 0));
        self::assertSame('1 registered client', trans_choice('sidebar.clients.registered_clients', 1));
        self::assertSame('2 registered clients', trans_choice('sidebar.clients.registered_clients', 2));

        App::setLocale('es_ES');
        self::assertSame('1 cliente registrado', trans_choice('sidebar.clients.registered_clients', 1));
        self::assertSame('4 clientes registrados', trans_choice('sidebar.clients.registered_clients', 4));

        // Direct .one / .other leaf lookup used by existing JS and templates.
        self::assertIsString(__('campaigns.metrics.communities.one'));
        self::assertNotSame('campaigns.metrics.communities.one', __('campaigns.metrics.communities.one'));
    }

    public function testClientTranslationsExportsOnlyRequestedSafeKeys(): void
    {
        App::setLocale('en_US');
        $exporter = $this->app->make(ClientTranslations::class);

        $exported = $exporter->messages([
            'groups.title',
            'accounts.number_count.one',
            '../invalid/path',
            'groups.title',
        ]);

        self::assertSame([
            'groups.title' => 'Groups and Communities',
            'accounts.number_count.one' => ':count number',
        ], $exported);
    }
}
