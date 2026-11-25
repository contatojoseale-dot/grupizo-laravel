<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyDb;

/** Operator-installed, expiring delegation for one controlled E2E grant. Never writable through MCP. */
final class McpTemporaryTestConsent
{
    /**
     * @param array<mixed> $params
     * @param array<mixed> $policy
     */
    public function allows(
        array $policy,
        int $user,
        int $grant,
        int $client,
        string $oauthClient,
        string $tool,
        array $params,
        int $now
    ): bool {
        if (($policy['version'] ?? null) !== 1 || ($policy['user_id'] ?? null) !== $user
            || ($policy['authorization_id'] ?? null) !== $grant || ($policy['client_id'] ?? null) !== $client
            || ($policy['oauth_client_id'] ?? null) !== $oauthClient
            || !is_int($policy['starts_at'] ?? null) || !is_int($policy['expires_at'] ?? null)
            || $now < $policy['starts_at'] || $now >= $policy['expires_at']
            || $policy['expires_at'] <= $policy['starts_at']
            || $policy['expires_at'] - $policy['starts_at'] > 86400
            || !in_array($tool, $policy['tools'] ?? [], true)) {
            return false;
        }
        // Exact resource allowlists, in addition to ordinary ownership/scope checks.
        $walk = function (array $values) use (&$walk, $policy, $tool): bool {
            foreach ($values as $key => $value) {
                $list = match((string)$key) {
                    'campaignId','campaign_id' => 'campaign_ids',
                    'catalogId','catalog_id' => 'catalog_ids',
                    'contactId','contact_id' => 'contact_ids',
                    'groupId','group_id' => 'catalog_ids',
                    'targetId' => $tool === 'grupizo_group_message_send' ? 'catalog_ids' : ($tool === 'grupizo_contact_message_send' ? 'contact_ids' : null),
                    default => null,
                };
                if ($list !== null && $value !== null && !in_array($value, $policy[$list] ?? [], true)) {
                    return false;
                }
                if (is_array($value) && !$walk($value)) {
                    return false;
                }
            }
            return true;
        };
        return $walk($params);
    }

    /** @param array<mixed> $params */
    public function apply(McpTokenContext $context, int $client, string $tool, array $params, string $approval): bool
    {
        $path = '/run/grupizo-mcp-test-consent.json';
        if (!is_file($path) || is_link($path) || fileowner($path) !== 0 || (fileperms($path) & 0022) !== 0) {
            return false;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || strlen($raw) > 16384) {
            return false;
        }
        $policy = json_decode($raw, true);
        if (!is_array($policy)) {
            return false;
        }
        $q = LegacyDb::connection()->prepare('SELECT oauth_client_id FROM mcp_authorizations WHERE id=? AND user_id=? AND revoked_at IS NULL');
        $q->execute([$context->authorizationId(),$context->userId()]);
        $oauth = $q->fetchColumn();
        if (!is_string($oauth) || !$this->allows($policy, $context->userId(), $context->authorizationId(), $client, $oauth, $tool, $params, time())) {
            return false;
        }
        LegacyDb::connection()->prepare('UPDATE mcp_operation_approvals SET expires_at_epoch=:expiry WHERE id=:id AND status=:pending AND expires_at_epoch>:expiry_check')
            ->execute(['expiry' => $policy['expires_at'],'expiry_check' => $policy['expires_at'],'id' => $approval,'pending' => 'pending']);
        app(McpApprovals::class)->decide($approval, $context->userId(), true, ['expires_at' => $policy['expires_at']]);
        return true;
    }
}
