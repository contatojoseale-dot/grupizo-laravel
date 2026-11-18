<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

/**
 * Para testes de código que abre as próprias transações (o domínio de campanhas portado do original): eles não
 * podem rodar dentro da transação do RefreshDatabase. As tabelas são esvaziadas antes e depois de cada teste,
 * para não sobrar nada para os testes seguintes, menos as que as migrations preenchem.
 */
trait TruncatesDatabase
{
    use DatabaseTruncation;

    /** @var list<string> */
    protected $exceptTables = ['migrations', 'egress_settings', 'email_settings'];

    /**
     * No PostgreSQL o TRUNCATE ... CASCADE também esvazia tabelas que referenciam users (como email_settings);
     * as linhas padrão que as migrations criam voltam aqui.
     */
    protected function afterTruncatingDatabase(): void
    {
        DB::table('egress_settings')->insertOrIgnore(['id' => 1, 'allow_direct_fallback' => false, 'updated_at' => now()]);
        DB::table('email_settings')->insertOrIgnore([
            'id' => 1, 'provider' => 'smtp', 'smtp_port' => 587, 'smtp_encryption' => 'tls', 'from_name' => 'Grupizo',
            'timeout_seconds' => 15, 'max_retries' => 3, 'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $this->truncateTablesForAllConnections();
            $this->afterTruncatingDatabase();
        }

        parent::tearDown();
    }
}
