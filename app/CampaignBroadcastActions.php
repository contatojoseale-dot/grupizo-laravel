<?php

declare(strict_types=1);

/**
 * Actions on a broadcast or poll that already went out, shared by the panel and the MCP approval flow:
 * delete it for everyone on WhatsApp, and resend it only to the Communities whose delivery failed.
 */
final class CampaignBroadcastActions
{
    /** @return array{revoked:int,failed:int} */
    public static function revoke(int $broadcastId, int $campaignId, int $userId): array
    {
        $broadcast = CampaignRepository::broadcastDetailForUser($broadcastId, $campaignId, $userId);
        if (!is_array($broadcast)) {
            throw new DomainException('Este disparo não está disponível.');
        }
        $targets = CampaignRepository::revocableBroadcastTargets($broadcast);
        if ($targets === []) {
            throw new LogicException(__('campaigns.detail.interface.broadcast_revoke_unavailable'));
        }
        $byConnection = [];
        foreach ($targets as $target) {
            $byConnection[rtrim((string) $target['connection_id'])][] = $target;
        }
        $revoked = [];
        $failed = 0;
        foreach ($byConnection as $connectionId => $connectionTargets) {
            $response = WhatsAppConnector::revokeMessages($connectionId, array_map(static fn (array $target): array => [
                'chatId' => (string) $target['destination_jid'], 'messageId' => (string) $target['provider_message_id'],
            ], $connectionTargets));
            $results = is_array($response['results'] ?? null) ? $response['results'] : [];
            foreach ($connectionTargets as $target) {
                $ok = false;
                foreach ($results as $result) {
                    if (($result['messageId'] ?? null) === $target['provider_message_id'] && ($result['status'] ?? '') === 'revoked') {
                        $ok = true;
                        break;
                    }
                }
                if ($ok) {
                    $revoked[] = (int) $target['id'];
                } else {
                    $failed++;
                }
            }
        }
        CampaignRepository::markBroadcastTargetsRevoked($broadcastId, $revoked);
        Audit::record('campaign_broadcast_revoked', $userId, ['campaign_id' => $campaignId, 'resource_type' => 'campaign',
            'resource_id' => $campaignId, 'broadcast_id' => $broadcastId, 'revoked' => count($revoked), 'failed' => $failed]);
        return ['revoked' => count($revoked), 'failed' => $failed];
    }

    /**
     * Resend to the failed Communities under a new connector operation; delivered and unconfirmed ones are never touched.
     * @return array{retried:int,operation_id:string,job_id:?string,status:string}
     */
    public static function retry(int $broadcastId, int $campaignId, int $userId): array
    {
        $broadcast = CampaignRepository::broadcastDetailForUser($broadcastId, $campaignId, $userId);
        if (!is_array($broadcast)) {
            throw new DomainException('Este disparo não está disponível.');
        }
        if (CampaignRepository::retryableBroadcastTargets($broadcast) === []) {
            throw new LogicException(__('campaigns.detail.interface.broadcast_retry_unavailable'));
        }
        WhatsAppConnectionSynchronizer::synchronize(CampaignWhatsAppAccountRepository::allForCampaign($campaignId, $userId));
        $operationId = 'campaign-broadcast-' . $broadcastId . '-retry-' . time();
        $communityIds = CampaignRepository::beginBroadcastRetry($broadcastId, $campaignId, $userId, $operationId);
        try {
            $assignment = CampaignWhatsAppAccountRepository::assignBroadcastTargets($broadcastId, $campaignId, $userId);
        } catch (Throwable $exception) {
            self::abortRetry($broadcastId);
            throw $exception;
        }
        $routes = array_values(array_filter($assignment['routes'], static fn (array $route): bool => in_array($route['communityId'], $communityIds, true)));
        $connectionId = rtrim((string) ($assignment['coordinator']['connection_id'] ?? ''));
        $options = json_decode((string) ($broadcast['poll_options_json'] ?? ''), true);
        $message = (string) ($broadcast['message_text'] ?? '');
        $job = is_array($options)
            ? WhatsAppConnector::queueCommunityPoll($connectionId, $communityIds, $message, $options, max(1, (int) ($broadcast['poll_selectable_count'] ?? 1)), $routes, $operationId)
            : WhatsAppConnector::queueCommunityBroadcast(
                $connectionId,
                $communityIds,
                $message,
                ($broadcast['image_path'] ?? '') !== '' ? $broadcast['image_path'] : null,
                (int) ($broadcast['disable_replies'] ?? 0) === 1,
                ($broadcast['audio_path'] ?? '') !== '' ? $broadcast['audio_path'] : null,
                $routes,
                $operationId
            );
        $error = WhatsAppConnector::lastError();
        if (!is_array($job)) {
            $statusCode = (int) ($error['status_code'] ?? 0);
            // A definite rejection (bad input, number offline) queued nothing: put the targets back as failed.
            if ($statusCode >= 400 && $statusCode < 500 && !in_array($statusCode, [408, 429], true)) {
                self::abortRetry($broadcastId);
                throw new LogicException((string) ($error['message'] ?? __('campaigns.detail.interface.broadcast_retry_failed')));
            }
            $job = WhatsAppConnector::broadcastOperationStatus($connectionId, $operationId);
        }
        $jobId = is_array($job) ? (string) ($job['jobId'] ?? $job['id'] ?? '') : '';
        if ($jobId === '') {
            // The connector may have accepted it: keep it uncertain and never resend automatically.
            CampaignRepository::markBroadcastUnknown($broadcastId, $campaignId, $userId);
            $status = 'unconfirmed';
        } else {
            CampaignRepository::markBroadcastScheduled($broadcastId, $campaignId, $userId, $jobId);
            $status = 'queued';
        }
        Audit::record('campaign_broadcast_retried', $userId, ['campaign_id' => $campaignId, 'resource_type' => 'campaign',
            'resource_id' => $campaignId, 'broadcast_id' => $broadcastId, 'targets' => count($communityIds), 'status' => $status]);
        return ['retried' => count($communityIds), 'operation_id' => $operationId, 'job_id' => $jobId === '' ? null : $jobId, 'status' => $status];
    }

    private static function abortRetry(int $broadcastId): void
    {
        $pdo = Database::connection();
        $pdo->prepare("UPDATE campaign_broadcast_targets SET status = 'failed' WHERE broadcast_id = :id AND status = 'pending'")->execute(['id' => $broadcastId]);
        $pdo->prepare("UPDATE campaign_broadcasts SET status = CASE WHEN EXISTS (SELECT 1 FROM campaign_broadcast_targets t WHERE t.broadcast_id = campaign_broadcasts.id AND t.status = 'sent') "
            . "THEN 'partially_sent' ELSE 'failed' END, completed_at = CURRENT_TIMESTAMP WHERE id = :id")->execute(['id' => $broadcastId]);
    }
}
