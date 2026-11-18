<?php

declare(strict_types=1);

namespace App\Domain\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AuditLogger
{
    public function __construct(
        private readonly RequestFingerprint $fingerprint,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function record(string $event, ?int $userId = null, array $context = [], ?Request $request = null): void
    {
        try {
            $this->recordStrict($event, $userId, $context, $request);
        } catch (Throwable) {
            // Audit failures must neither leak internal details nor block primary security controls.
            Log::warning('Failed to record security audit event.', ['event' => $event]);
        }
    }

    /**
     * Records without absorbing failures; used inside transactions for sensitive operations.
     *
     * @param array<string, mixed> $context
     */
    public function recordStrict(string $event, ?int $userId = null, array $context = [], ?Request $request = null): void
    {
        $safeContext = AuditCatalog::safeMetadata($context);
        $organizationId = $this->resolveOrganizationId($userId, $safeContext);
        $resourceType = is_scalar($safeContext['resource_type'] ?? null) ? (string) $safeContext['resource_type'] : '';
        $category = AuditCatalog::categoryFor($event, $resourceType);

        DB::table('security_audit_log')->insert([
            'event_name' => $event,
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'event_category' => $category,
            'request_id' => $this->fingerprint->requestId($request, $safeContext),
            'execution_id' => AuditCatalog::executionId($safeContext),
            'ip_hash' => $this->fingerprint->ipHash($request),
            'user_agent_hash' => $this->fingerprint->userAgentHash($request),
            'context_json' => $safeContext === []
                ? null
                : json_encode($safeContext, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'expires_at' => AuditCatalog::expiresAt($category, $event),
            'legal_hold' => false,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolveOrganizationId(?int $userId, array $context): ?int
    {
        foreach (['organization_id', 'tenant_id'] as $key) {
            $value = filter_var($context[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value !== false) {
                return (int) $value;
            }
        }

        $clientId = filter_var($context['client_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($clientId !== false) {
            $orgId = DB::table('clients')
                ->join('organizations', 'organizations.owner_user_id', '=', 'clients.user_id')
                ->where('clients.id', (int) $clientId)
                ->value('organizations.id');
            if ($orgId !== null) {
                return (int) $orgId;
            }
        }

        foreach ([
            'campaign_id' => 'campaigns',
            'automation_id' => 'automations',
            'whatsapp_account_id' => 'whatsapp_accounts',
        ] as $key => $table) {
            $id = filter_var($context[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                continue;
            }
            $orgId = DB::table($table)
                ->join('clients', 'clients.id', '=', $table . '.client_id')
                ->join('organizations', 'organizations.owner_user_id', '=', 'clients.user_id')
                ->where($table . '.id', (int) $id)
                ->value('organizations.id');
            if ($orgId !== null) {
                return (int) $orgId;
            }
        }

        if ($userId !== null && $userId > 0) {
            $ownedOrg = DB::table('organizations')
                ->where('owner_user_id', $userId)
                ->value('id');
            if ($ownedOrg !== null) {
                return (int) $ownedOrg;
            }

            $memberOrg = DB::table('organization_members')
                ->where('user_id', $userId)
                ->orderBy('organization_id')
                ->value('organization_id');
            if ($memberOrg !== null) {
                return (int) $memberOrg;
            }
        }

        return null;
    }
}
