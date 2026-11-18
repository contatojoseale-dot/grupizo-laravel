<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Security\AuditRetentionService;
use Illuminate\Console\Command;

final class PruneAuditLogsCommand extends Command
{
    protected $signature = 'grupizo:prune-audit-logs {--batch=2000 : Quantidade máxima por lote}';

    protected $description = 'Prune expired audit log records (honouring legal_hold) and expired automation execution logs.';

    public function handle(AuditRetentionService $retention): int
    {
        $batch = (int) $this->option('batch');
        $result = $retention->pruneExpired($batch);

        $this->line(sprintf(
            'Retenção concluída: %d auditoria(s) de conta/segurança, %d execução(ões) de automação.',
            $result['security_audit_log'],
            $result['automation_executions']
        ));

        return self::SUCCESS;
    }
}
