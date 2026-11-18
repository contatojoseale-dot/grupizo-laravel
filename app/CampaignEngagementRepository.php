<?php

declare(strict_types=1);

/**
 * Materializa engajamento a partir de oportunidades reais de campanha.
 * Os pesos e limites ficam centralizados aqui para evoluírem sem divergir entre telas.
 */
final class CampaignEngagementRepository
{
    private const WEIGHTS = ['read' => 50.0, 'reaction' => 25.0, 'poll' => 25.0];
    private const HIGH_THRESHOLD = 70.0;
    private const MEDIUM_THRESHOLD = 40.0;

    /** @param array<string,mixed> $event */
    public static function synchronizeEvent(string $connectionId, array $event): bool
    {
        $type = is_string($event['type'] ?? null) ? strtolower(trim($event['type'])) : '';
        $messageId = is_string($event['messageId'] ?? null) ? trim($event['messageId']) : '';
        $destinationJid = is_string($event['destinationJid'] ?? null) ? trim($event['destinationJid']) : '';
        if (!in_array($type, ['snapshot', 'read', 'reaction'], true)
            || $messageId === '' || strlen($messageId) > 160
            || preg_match('/^[0-9-]{8,96}@g\.us$/', $destinationJid) !== 1) {
            return false;
        }

        $target = self::targetForMessage($connectionId, $messageId, $destinationJid);
        if ($target === null) {
            return false;
        }
        $participants = is_array($event['participants'] ?? null) ? $event['participants'] : [];
        $occurredAt = self::eventDate($event['occurredAt'] ?? null);
        $active = ($event['active'] ?? true) !== false;
        return self::recordParticipants($target, $participants, $type, $active, $occurredAt);
    }

    public static function recordPollResponseForTarget(
        int $targetId,
        string $participantJid,
        ?string $participantPhone,
        ?string $participantName,
        bool $active,
        string $occurredAt,
    ): void {
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcast_targets.id, campaign_broadcast_targets.community_instance_id, campaign_broadcasts.campaign_id, '
            . 'campaign_broadcasts.poll_options_json, campaign_broadcast_targets.destination_jid, campaign_broadcast_targets.community_jid, '
            . 'whatsapp_accounts.phone_number AS sender_phone '
            . 'FROM campaign_broadcast_targets INNER JOIN campaign_broadcasts ON campaign_broadcasts.id = campaign_broadcast_targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = COALESCE(campaign_broadcast_targets.whatsapp_account_id, campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id) '
            . 'WHERE campaign_broadcast_targets.id = :target_id LIMIT 1'
        );
        $statement->execute(['target_id' => $targetId]);
        $target = $statement->fetch();
        if (!is_array($target)) {
            return;
        }
        self::recordParticipants($target, [[
            'jid' => $participantJid,
            'phone' => $participantPhone,
            'name' => $participantName,
        ]], 'poll', $active, self::eventDate($occurredAt));
    }

    /** @return array<string,mixed>|null */
    private static function targetForMessage(string $connectionId, string $messageId, string $destinationJid): ?array
    {
        $statement = Database::connection()->prepare(
            'SELECT campaign_broadcast_targets.id, campaign_broadcast_targets.community_instance_id, campaign_broadcasts.campaign_id, '
            . 'campaign_broadcasts.poll_options_json, campaign_broadcast_targets.destination_jid, campaign_broadcast_targets.community_jid, '
            . 'whatsapp_accounts.phone_number AS sender_phone '
            . 'FROM campaign_broadcast_targets '
            . 'INNER JOIN campaign_broadcasts ON campaign_broadcasts.id = campaign_broadcast_targets.broadcast_id '
            . 'INNER JOIN campaigns ON campaigns.id = campaign_broadcasts.campaign_id '
            . 'INNER JOIN whatsapp_accounts ON whatsapp_accounts.id = COALESCE(campaign_broadcast_targets.whatsapp_account_id, campaign_broadcasts.whatsapp_account_id, campaigns.whatsapp_account_id) '
            . 'WHERE whatsapp_accounts.connection_id = :connection_id AND campaign_broadcast_targets.provider_message_id = :message_id LIMIT 2'
        );
        $statement->execute(['connection_id' => $connectionId, 'message_id' => $messageId]);
        $rows = $statement->fetchAll();
        foreach ($rows as $row) {
            if (($row['destination_jid'] ?? null) === $destinationJid || ($row['community_jid'] ?? null) === $destinationJid) {
                return $row;
            }
        }
        // Some WhatsApp receipt events report an alias/parent JID instead of
        // the announcement JID used for the send. A provider message id is
        // unique inside one connection, so accept the fallback only when it
        // resolves to exactly one target; ambiguous matches remain rejected.
        return count($rows) === 1 ? $rows[0] : null;
    }

    /** @param array<string,mixed> $target @param list<mixed> $participants */
    private static function recordParticipants(array $target, array $participants, string $type, bool $active, string $occurredAt): bool
    {
        $campaignId = (int) ($target['campaign_id'] ?? 0);
        $communityId = (int) ($target['community_instance_id'] ?? 0);
        $targetId = (int) ($target['id'] ?? 0);
        if ($campaignId < 1 || $communityId < 1 || $targetId < 1) {
            return false;
        }
        $senderPhone = is_string($target['sender_phone'] ?? null)
            ? PhoneIdentity::deduplicationKey($target['sender_phone'])
            : null;
        $normalized = [];
        foreach ($participants as $participant) {
            if (!is_array($participant)) {
                continue;
            }
            $identity = self::normalizeParticipant($participant);
            if ($identity === null || ($senderPhone !== null && $identity['phone'] !== null
                && PhoneIdentity::equivalent($identity['phone'], $senderPhone))) {
                continue;
            }
            $normalized[$identity['identity']] = $identity;
        }
        if ($normalized === []) {
            return $type === 'snapshot';
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            // Serializa somente a Comunidade afetada. Sem este lock, dois
            // callbacks simultâneos poderiam gravar um agregado parcial por
            // terem calculado a média antes do commit um do outro.
            if (Database::driver() !== 'sqlite') {
                $communityLock = $pdo->prepare('SELECT id FROM campaign_community_instances WHERE id=:community_id FOR UPDATE');
                $communityLock->execute(['community_id' => $communityId]);
            }
            $pollLiteral = $target['poll_options_json'] !== null
                ? (Database::isPostgreSql() ? 'TRUE' : '1')
                : (Database::isPostgreSql() ? 'FALSE' : '0');
            $insertSql = match (Database::driver()) {
                'mysql' => 'INSERT IGNORE INTO campaign_engagement_opportunities '
                    . '(broadcast_target_id, campaign_id, community_instance_id, participant_identity, participant_jid, participant_phone, participant_name, subgroup_jid, subgroup_name, is_poll) '
                    . 'VALUES (:target_id, :campaign_id, :community_id, :identity, :jid, :phone, :name, :subgroup_jid, :subgroup_name, ' . $pollLiteral . ')',
                default => 'INSERT INTO campaign_engagement_opportunities '
                    . '(broadcast_target_id, campaign_id, community_instance_id, participant_identity, participant_jid, participant_phone, participant_name, subgroup_jid, subgroup_name, is_poll) '
                    . 'VALUES (:target_id, :campaign_id, :community_id, :identity, :jid, :phone, :name, :subgroup_jid, :subgroup_name, ' . $pollLiteral . ') '
                    . 'ON CONFLICT(broadcast_target_id, participant_identity) DO NOTHING',
            };
            $insert = $pdo->prepare($insertSql);
            $isPoll = $target['poll_options_json'] !== null;
            foreach ($normalized as $participant) {
                $insert->execute([
                    'target_id' => $targetId,
                    'campaign_id' => $campaignId,
                    'community_id' => $communityId,
                    'identity' => $participant['identity'],
                    'jid' => $participant['jid'],
                    'phone' => $participant['phone'],
                    'name' => $participant['name'],
                    'subgroup_jid' => $participant['subgroup_jid'],
                    'subgroup_name' => $participant['subgroup_name'],
                ]);
                $sets = [
                    'participant_jid = COALESCE(:jid, participant_jid)',
                    'participant_phone = COALESCE(:phone, participant_phone)',
                    'participant_name = COALESCE(:name, participant_name)',
                    'subgroup_jid = COALESCE(:subgroup_jid, subgroup_jid)',
                    'subgroup_name = COALESCE(:subgroup_name, subgroup_name)',
                    'updated_at = CURRENT_TIMESTAMP',
                ];
                if ($isPoll) {
                    $sets[] = 'is_poll = ' . (Database::isPostgreSql() ? 'TRUE' : '1');
                }
                $parameters = [
                    'jid' => $participant['jid'], 'phone' => $participant['phone'], 'name' => $participant['name'],
                    'subgroup_jid' => $participant['subgroup_jid'], 'subgroup_name' => $participant['subgroup_name'],
                    'target_id' => $targetId, 'identity' => $participant['identity'],
                ];
                if ($type === 'read' && $active) {
                    $sets[] = 'read_at = COALESCE(read_at, :event_at)';
                    $parameters['event_at'] = $occurredAt;
                } elseif ($type === 'reaction') {
                    $sets[] = $active ? 'reaction_at = COALESCE(reaction_at, :event_at)' : 'reaction_at = NULL';
                    if ($active) {
                        $parameters['event_at'] = $occurredAt;
                    }
                } elseif ($type === 'poll') {
                    $sets[] = $active ? 'poll_answered_at = COALESCE(poll_answered_at, :event_at)' : 'poll_answered_at = NULL';
                    if ($active) {
                        $parameters['event_at'] = $occurredAt;
                    }
                }
                $update = $pdo->prepare('UPDATE campaign_engagement_opportunities SET ' . implode(', ', $sets)
                    . ' WHERE broadcast_target_id = :target_id AND participant_identity = :identity');
                $update->execute($parameters);
            }
            $identitiesToRebuild = array_keys($normalized);
            if ($type === 'reaction') {
                // A message only becomes a reaction opportunity after at least
                // one member actually reacts to it. The first reaction (or the
                // removal of the last one) changes the denominator for every
                // member who was present when that message was sent.
                $targetIdentities = $pdo->prepare(
                    'SELECT participant_identity FROM campaign_engagement_opportunities WHERE broadcast_target_id=:target_id'
                );
                $targetIdentities->execute(['target_id' => $targetId]);
                $identitiesToRebuild = array_values(array_unique([
                    ...$identitiesToRebuild,
                    ...array_filter($targetIdentities->fetchAll(PDO::FETCH_COLUMN), 'is_string'),
                ]));
            }
            foreach ($identitiesToRebuild as $identity) {
                self::rebuildMember($pdo, $campaignId, $communityId, $identity);
            }
            self::rebuildCommunity($pdo, $campaignId, $communityId);
            $pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $participant @return array<string,?string>|null */
    private static function normalizeParticipant(array $participant): ?array
    {
        $jid = is_string($participant['jid'] ?? null) ? trim($participant['jid']) : null;
        if ($jid !== null && preg_match('/^[0-9A-Za-z._:-]{1,128}@(s\.whatsapp\.net|lid)$/', $jid) !== 1) {
            $jid = null;
        }
        $phone = is_string($participant['phone'] ?? null) ? PhoneIdentity::normalize($participant['phone']) : null;
        if ($phone === null && is_string($jid) && str_ends_with($jid, '@s.whatsapp.net')) {
            $phone = PhoneIdentity::normalize($jid);
        }
        $canonicalPhone = $phone === null ? null : PhoneIdentity::deduplicationKey($phone);
        if ($canonicalPhone === null && $jid === null) {
            return null;
        }
        $name = self::cleanText($participant['name'] ?? null, 120);
        $subgroupJid = is_string($participant['subgroupJid'] ?? null) && preg_match('/^[0-9-]{8,96}@g\.us$/', $participant['subgroupJid']) === 1
            ? $participant['subgroupJid'] : null;
        $subgroupName = self::cleanText($participant['subgroupName'] ?? null, 120);
        $identitySource = $canonicalPhone === null ? 'jid:' . strtolower((string) $jid) : 'phone:' . $canonicalPhone;
        return [
            'identity' => hash('sha256', $identitySource),
            'jid' => $jid,
            'phone' => $canonicalPhone,
            'name' => $name,
            'subgroup_jid' => $subgroupJid,
            'subgroup_name' => $subgroupName,
        ];
    }

    private static function rebuildMember(PDO $pdo, int $campaignId, int $communityId, string $identity): void
    {
        $pollPredicate = Database::isPostgreSql() ? 'is_poll = TRUE' : 'is_poll = 1';
        $statement = $pdo->prepare(
            'SELECT COUNT(*) AS read_opportunities, '
            . 'SUM(CASE WHEN opportunity.read_at IS NOT NULL THEN 1 ELSE 0 END) AS read_count, '
            . 'SUM(CASE WHEN EXISTS (SELECT 1 FROM campaign_engagement_opportunities reacted '
            . 'WHERE reacted.broadcast_target_id=opportunity.broadcast_target_id AND reacted.reaction_at IS NOT NULL) THEN 1 ELSE 0 END) AS reaction_opportunities, '
            . 'SUM(CASE WHEN opportunity.reaction_at IS NOT NULL THEN 1 ELSE 0 END) AS reaction_count, '
            . 'SUM(CASE WHEN opportunity.' . $pollPredicate . ' THEN 1 ELSE 0 END) AS poll_opportunities, '
            . 'SUM(CASE WHEN opportunity.poll_answered_at IS NOT NULL THEN 1 ELSE 0 END) AS poll_response_count, '
            . 'MAX(COALESCE(opportunity.poll_answered_at, opportunity.reaction_at, opportunity.read_at)) AS last_activity_at '
            . 'FROM campaign_engagement_opportunities opportunity WHERE opportunity.campaign_id = :campaign_id '
            . 'AND opportunity.community_instance_id = :community_id AND opportunity.participant_identity = :identity'
        );
        $statement->execute(['campaign_id' => $campaignId, 'community_id' => $communityId, 'identity' => $identity]);
        $row = $statement->fetch();
        if (!is_array($row) || (int) ($row['read_opportunities'] ?? 0) === 0) {
            return;
        }
        $metadataStatement = $pdo->prepare(
            'SELECT participant_jid, participant_phone, participant_name, subgroup_jid, subgroup_name '
            . 'FROM campaign_engagement_opportunities WHERE campaign_id=:campaign_id AND community_instance_id=:community_id '
            . 'AND participant_identity=:identity ORDER BY updated_at DESC, id DESC LIMIT 1'
        );
        $metadataStatement->execute(['campaign_id' => $campaignId, 'community_id' => $communityId, 'identity' => $identity]);
        $metadata = $metadataStatement->fetch();
        if (is_array($metadata)) {
            $row = array_merge($row, $metadata);
        }
        $score = self::score($row);
        $classification = self::classification($score);
        $parameters = [
            'campaign_id' => $campaignId, 'community_id' => $communityId, 'identity' => $identity,
            'jid' => $row['participant_jid'], 'phone' => $row['participant_phone'], 'name' => $row['participant_name'],
            'subgroup_jid' => $row['subgroup_jid'], 'subgroup_name' => $row['subgroup_name'],
            'read_opportunities' => (int) $row['read_opportunities'], 'read_count' => (int) $row['read_count'],
            'reaction_opportunities' => (int) $row['reaction_opportunities'], 'reaction_count' => (int) $row['reaction_count'],
            'poll_opportunities' => (int) $row['poll_opportunities'], 'poll_response_count' => (int) $row['poll_response_count'],
            'score' => $score, 'classification' => $classification, 'last_activity_at' => $row['last_activity_at'],
        ];
        $columns = '(campaign_id, community_instance_id, participant_identity, participant_jid, participant_phone, participant_name, subgroup_jid, subgroup_name, read_opportunities, read_count, reaction_opportunities, reaction_count, poll_opportunities, poll_response_count, engagement_score, engagement_classification, last_activity_at)';
        $values = '(:campaign_id, :community_id, :identity, :jid, :phone, :name, :subgroup_jid, :subgroup_name, :read_opportunities, :read_count, :reaction_opportunities, :reaction_count, :poll_opportunities, :poll_response_count, :score, :classification, :last_activity_at)';
        if (Database::isMySql()) {
            $sql = 'INSERT INTO campaign_engagement_member_aggregates ' . $columns . ' VALUES ' . $values
                . ' ON DUPLICATE KEY UPDATE participant_jid=VALUES(participant_jid), participant_phone=VALUES(participant_phone), participant_name=VALUES(participant_name), subgroup_jid=VALUES(subgroup_jid), subgroup_name=VALUES(subgroup_name), read_opportunities=VALUES(read_opportunities), read_count=VALUES(read_count), reaction_opportunities=VALUES(reaction_opportunities), reaction_count=VALUES(reaction_count), poll_opportunities=VALUES(poll_opportunities), poll_response_count=VALUES(poll_response_count), engagement_score=VALUES(engagement_score), engagement_classification=VALUES(engagement_classification), last_activity_at=VALUES(last_activity_at)';
        } else {
            $sql = 'INSERT INTO campaign_engagement_member_aggregates ' . $columns . ' VALUES ' . $values
                . ' ON CONFLICT(campaign_id, community_instance_id, participant_identity) DO UPDATE SET participant_jid=excluded.participant_jid, participant_phone=excluded.participant_phone, participant_name=excluded.participant_name, subgroup_jid=excluded.subgroup_jid, subgroup_name=excluded.subgroup_name, read_opportunities=excluded.read_opportunities, read_count=excluded.read_count, reaction_opportunities=excluded.reaction_opportunities, reaction_count=excluded.reaction_count, poll_opportunities=excluded.poll_opportunities, poll_response_count=excluded.poll_response_count, engagement_score=excluded.engagement_score, engagement_classification=excluded.engagement_classification, last_activity_at=excluded.last_activity_at, updated_at=CURRENT_TIMESTAMP';
        }
        $pdo->prepare($sql)->execute($parameters);
    }

    /** @param array<string,mixed> $counts */
    private static function score(array $counts): float
    {
        $weighted = 0.0;
        $availableWeight = 0.0;
        foreach ([['read', 'read_count', 'read_opportunities'], ['reaction', 'reaction_count', 'reaction_opportunities'], ['poll', 'poll_response_count', 'poll_opportunities']] as [$metric, $countKey, $opportunityKey]) {
            $opportunities = (int) ($counts[$opportunityKey] ?? 0);
            if ($opportunities < 1) {
                continue;
            }
            $availableWeight += self::WEIGHTS[$metric];
            $weighted += self::WEIGHTS[$metric] * min(1, (int) ($counts[$countKey] ?? 0) / $opportunities);
        }
        return $availableWeight > 0 ? round(100 * $weighted / $availableWeight, 2) : 0.0;
    }

    private static function classification(float $score): string
    {
        return $score >= self::HIGH_THRESHOLD ? 'high' : ($score >= self::MEDIUM_THRESHOLD ? 'medium' : 'low');
    }

    private static function rebuildCommunity(PDO $pdo, int $campaignId, int $communityId): void
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) AS participant_count, COALESCE(AVG(engagement_score),0) AS average_score, '
            . "SUM(CASE WHEN engagement_classification='high' THEN 1 ELSE 0 END) AS high_count, "
            . "SUM(CASE WHEN engagement_classification='medium' THEN 1 ELSE 0 END) AS medium_count, "
            . "SUM(CASE WHEN engagement_classification='low' THEN 1 ELSE 0 END) AS low_count, "
            . 'COALESCE(100.0 * SUM(read_count) / NULLIF(SUM(read_opportunities),0),0) AS average_read_rate, '
            . 'COALESCE(SUM(reaction_count),0) AS reaction_count, COALESCE(SUM(poll_response_count),0) AS poll_response_count '
            . 'FROM campaign_engagement_member_aggregates WHERE campaign_id=:campaign_id AND community_instance_id=:community_id'
        );
        $statement->execute(['campaign_id' => $campaignId, 'community_id' => $communityId]);
        $row = $statement->fetch() ?: [];
        $params = [
            'campaign_id' => $campaignId, 'community_id' => $communityId,
            'participant_count' => (int) ($row['participant_count'] ?? 0), 'average_score' => round((float) ($row['average_score'] ?? 0), 2),
            'high_count' => (int) ($row['high_count'] ?? 0), 'medium_count' => (int) ($row['medium_count'] ?? 0), 'low_count' => (int) ($row['low_count'] ?? 0),
            'average_read_rate' => round((float) ($row['average_read_rate'] ?? 0), 2), 'reaction_count' => (int) ($row['reaction_count'] ?? 0),
            'poll_response_count' => (int) ($row['poll_response_count'] ?? 0),
        ];
        $columns = '(campaign_id, community_instance_id, participant_count, average_score, high_count, medium_count, low_count, average_read_rate, reaction_count, poll_response_count)';
        $values = '(:campaign_id,:community_id,:participant_count,:average_score,:high_count,:medium_count,:low_count,:average_read_rate,:reaction_count,:poll_response_count)';
        $sql = Database::isMySql()
            ? 'INSERT INTO campaign_engagement_community_aggregates ' . $columns . ' VALUES ' . $values
                . ' ON DUPLICATE KEY UPDATE participant_count=VALUES(participant_count), average_score=VALUES(average_score), high_count=VALUES(high_count), medium_count=VALUES(medium_count), low_count=VALUES(low_count), average_read_rate=VALUES(average_read_rate), reaction_count=VALUES(reaction_count), poll_response_count=VALUES(poll_response_count)'
            : 'INSERT INTO campaign_engagement_community_aggregates ' . $columns . ' VALUES ' . $values
                . ' ON CONFLICT(campaign_id,community_instance_id) DO UPDATE SET participant_count=excluded.participant_count, average_score=excluded.average_score, high_count=excluded.high_count, medium_count=excluded.medium_count, low_count=excluded.low_count, average_read_rate=excluded.average_read_rate, reaction_count=excluded.reaction_count, poll_response_count=excluded.poll_response_count, updated_at=CURRENT_TIMESTAMP';
        $pdo->prepare($sql)->execute($params);
    }

    /** @return array<string,mixed>|false */
    public static function forUser(int $campaignId, int $userId, ?int $communityId, ?string $classification, int $page = 1, int $perPage = 25): array|false
    {
        $campaign = CampaignRepository::forUser($campaignId, $userId);
        if (!is_array($campaign)) {
            return false;
        }
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $where = ['campaign_engagement_member_aggregates.campaign_id = :campaign_id'];
        $params = ['campaign_id' => $campaignId];
        if ($communityId !== null) {
            $where[] = 'campaign_engagement_member_aggregates.community_instance_id = :community_id';
            $params['community_id'] = $communityId;
        }
        if (in_array($classification, ['high', 'medium', 'low'], true)) {
            $where[] = 'campaign_engagement_member_aggregates.engagement_classification = :classification';
            $params['classification'] = $classification;
        }
        $whereSql = implode(' AND ', $where);
        $summary = Database::connection()->prepare(
            'SELECT COUNT(*) AS participant_count, COALESCE(AVG(engagement_score),0) AS average_score, '
            . "SUM(CASE WHEN engagement_classification='high' THEN 1 ELSE 0 END) AS high_count, "
            . "SUM(CASE WHEN engagement_classification='medium' THEN 1 ELSE 0 END) AS medium_count, "
            . "SUM(CASE WHEN engagement_classification='low' THEN 1 ELSE 0 END) AS low_count, "
            . 'COALESCE(100.0 * SUM(read_count) / NULLIF(SUM(read_opportunities),0),0) AS average_read_rate, COALESCE(SUM(reaction_count),0) AS reaction_count, COALESCE(SUM(poll_response_count),0) AS poll_response_count '
            . 'FROM campaign_engagement_member_aggregates WHERE ' . $whereSql
        );
        $summary->execute($params);
        $summaryRow = $summary->fetch() ?: [];
        $total = (int) ($summaryRow['participant_count'] ?? 0);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $list = Database::connection()->prepare(
            'SELECT campaign_engagement_member_aggregates.*, campaign_community_instances.community_name, contacts.id AS contact_id, contacts.name AS contact_name '
            . 'FROM campaign_engagement_member_aggregates INNER JOIN campaign_community_instances ON campaign_community_instances.id=campaign_engagement_member_aggregates.community_instance_id '
            . 'LEFT JOIN contacts ON contacts.client_id=:client_id AND contacts.phone_normalized=campaign_engagement_member_aggregates.participant_phone '
            . 'WHERE ' . $whereSql . ' ORDER BY engagement_score DESC, participant_name ASC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage)
        );
        $list->execute(['client_id' => (int) $campaign['client_id'], ...$params]);
        $communities = Database::connection()->prepare('SELECT id, community_name FROM campaign_community_instances WHERE campaign_id=:campaign_id ORDER BY community_sequence');
        $communities->execute(['campaign_id' => $campaignId]);
        return [
            'summary' => self::formatSummary($summaryRow), 'items' => $list->fetchAll(), 'communities' => $communities->fetchAll(),
            'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
        ];
    }

    /** @return list<array<string,mixed>>|false */
    public static function exportForUser(int $campaignId, int $userId, ?int $communityId, ?string $classification): array|false
    {
        $campaign = CampaignRepository::forUser($campaignId, $userId);
        if (!is_array($campaign)) {
            return false;
        }
        $where = ['aggregate.campaign_id=:campaign_id'];
        $params = ['campaign_id' => $campaignId, 'client_id' => (int) $campaign['client_id']];
        if ($communityId !== null) {
            $where[] = 'aggregate.community_instance_id=:community_id';
            $params['community_id'] = $communityId;
        }
        if (in_array($classification, ['high','medium','low'], true)) {
            $where[] = 'aggregate.engagement_classification=:classification';
            $params['classification'] = $classification;
        }
        $statement = Database::connection()->prepare(
            'SELECT aggregate.*, community.community_name, contacts.name AS contact_name FROM campaign_engagement_member_aggregates aggregate '
            . 'INNER JOIN campaign_community_instances community ON community.id=aggregate.community_instance_id '
            . 'LEFT JOIN contacts ON contacts.client_id=:client_id AND contacts.phone_normalized=aggregate.participant_phone '
            . 'WHERE ' . implode(' AND ', $where) . ' ORDER BY aggregate.engagement_score DESC, aggregate.participant_name ASC'
        );
        $statement->execute($params);
        return $statement->fetchAll();
    }

    /** @param list<int> $aggregateIds */
    public static function applyTag(int $campaignId, int $userId, array $aggregateIds, int $tagId): int
    {
        $campaign = CampaignRepository::forUser($campaignId, $userId);
        if (!is_array($campaign)) {
            throw new LogicException('Campanha não encontrada.');
        }
        $aggregateIds = array_values(array_unique(array_filter(array_map('intval', $aggregateIds), static fn (int $id): bool => $id > 0)));
        if ($aggregateIds === []) {
            throw new LogicException('Selecione ao menos um participante.');
        }
        $placeholders = implode(',', array_fill(0, count($aggregateIds), '?'));
        $statement = Database::connection()->prepare(
            'SELECT aggregate.id, aggregate.participant_phone, aggregate.participant_name, aggregate.community_instance_id '
            . 'FROM campaign_engagement_member_aggregates aggregate WHERE aggregate.campaign_id=? AND aggregate.id IN (' . $placeholders . ')'
        );
        $statement->execute([$campaignId, ...$aggregateIds]);
        $contactIds = [];
        foreach ($statement->fetchAll() as $row) {
            if (!is_string($row['participant_phone'] ?? null) || $row['participant_phone'] === '') {
                continue;
            }
            $contactIds[] = ContactRepository::ensureEngagementContact(
                (int) $campaign['client_id'],
                $userId,
                $campaignId,
                (int) $row['community_instance_id'],
                $row['participant_phone'],
                is_string($row['participant_name'] ?? null) ? $row['participant_name'] : null,
            );
        }
        if ($contactIds === []) {
            throw new LogicException('Os participantes selecionados não possuem telefone identificável.');
        }
        ContactRepository::bulkTag((int) $campaign['client_id'], $userId, $contactIds, $tagId, false);
        return count(array_unique($contactIds));
    }

    /** @param array<string,mixed> $row @return array<string,int|float> */
    private static function formatSummary(array $row): array
    {
        return [
            'participant_count' => (int) ($row['participant_count'] ?? 0), 'average_score' => round((float) ($row['average_score'] ?? 0), 2),
            'high_count' => (int) ($row['high_count'] ?? 0), 'medium_count' => (int) ($row['medium_count'] ?? 0), 'low_count' => (int) ($row['low_count'] ?? 0),
            'average_read_rate' => round((float) ($row['average_read_rate'] ?? 0), 2), 'reaction_count' => (int) ($row['reaction_count'] ?? 0),
            'poll_response_count' => (int) ($row['poll_response_count'] ?? 0),
        ];
    }

    private static function cleanText(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        return $value !== '' && Security::stringLength($value) <= $max && preg_match('/\p{C}/u', $value) !== 1 ? $value : null;
    }

    private static function eventDate(mixed $value): string
    {
        try {
            $date = new DateTimeImmutable(is_string($value) ? $value : 'now', new DateTimeZone('UTC'));
            if ($date > new DateTimeImmutable('+10 minutes', new DateTimeZone('UTC'))) {
                throw new RuntimeException();
            }
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return gmdate('Y-m-d H:i:s');
        }
    }
}
