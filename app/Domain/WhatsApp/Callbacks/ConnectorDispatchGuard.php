<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Callbacks;

use App\Domain\Campaigns\CampaignCommunityConfigurationWorkflow;
use App\Domain\Campaigns\CampaignGroupProvisionWorkflow;
use App\Domain\Campaigns\WelcomeConfigurationGate;
use App\Domain\Mcp\McpBlacklistTools;
use App\Domain\Mcp\McpCommunityPermissionTools;
use App\Domain\Mcp\McpGroupPhotoTools;
use App\Domain\Mcp\McpScheduleCancellation;
use InvalidArgumentException;

/**
 * Pergunta do conector antes de executar um trabalho agendado ou aprovado: ele ainda pode sair? (antes
 * public/api/mcp-schedule-dispatch-guard.php). Cancelamentos, edições e aprovações revogadas respondem "não".
 */
final class ConnectorDispatchGuard
{
    private const KINDS = ['broadcast', 'model_update', 'mcp_photo', 'mcp_permissions', 'mcp_blocklist', 'welcome_configuration', 'group_provision'];

    public function __construct(
        private readonly WelcomeConfigurationGate $welcome,
        private readonly CampaignCommunityConfigurationWorkflow $configurations,
        private readonly McpScheduleCancellation $schedules,
    ) {
    }

    /**
     * @param array<mixed> $payload
     * @throws InvalidArgumentException quando o pedido não tem o formato esperado
     */
    public function allowed(array $payload): bool
    {
        $kind = is_string($payload['kind'] ?? null) ? $payload['kind'] : '';
        $connection = is_string($payload['connectionId'] ?? null) ? $payload['connectionId'] : '';
        $job = is_scalar($payload['jobId'] ?? null) ? (string) $payload['jobId'] : '';
        $operationId = $payload['operationId'] ?? null;
        $jobPattern = match ($kind) {
            'group_provision' => '/^[a-f0-9]{32}$/D',
            'welcome_configuration' => '/^[1-9][0-9]{0,14}$/D',
            'mcp_photo', 'mcp_permissions', 'mcp_blocklist' => '/^[a-f0-9]{48}$/D',
            default => '/^[0-9a-f-]{36}$/iD',
        };
        if (
            !in_array($kind, self::KINDS, true)
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $connection) !== 1
            || preg_match($jobPattern, $job) !== 1
            || ($operationId !== null && (!is_string($operationId) || strlen($operationId) > 128))
        ) {
            throw new InvalidArgumentException('Pedido de liberação inválido.');
        }

        return match ($kind) {
            'group_provision' => CampaignGroupProvisionWorkflow::dispatchAllowed($connection, $job),
            'welcome_configuration' => $this->welcome->dispatchAllowed($connection, $job, $operationId),
            'mcp_blocklist' => McpBlacklistTools::dispatchAllowed($connection, $job),
            'mcp_permissions' => McpCommunityPermissionTools::dispatchAllowed($connection, $job) || $this->configurations->dispatchAllowed($connection, $job),
            'mcp_photo' => McpGroupPhotoTools::dispatchAllowed($connection, $job),
            default => $this->schedules->dispatchAllowed($kind, $connection, $job, $operationId),
        };
    }
}
