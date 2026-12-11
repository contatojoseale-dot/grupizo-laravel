<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Callbacks;

use App\Domain\Automations\AutomationEventBus;
use App\Domain\Blacklist\BlacklistRepository;
use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Contacts\ContactRepository;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Eventos que o conector envia pelo callback de membros (antes public/api/whatsapp-community-member-event.php):
 * pedido de reconciliação, número conectado ou desconectado, checagem da lista de bloqueio, mensagem recebida, nome
 * de contato e entrada, saída ou recontagem de membros de uma Comunidade.
 *
 * A decisão é tomada aqui a partir da conexão autenticada; o conector nunca informa usuário nem cliente.
 */
final class ConnectorEventReceiver
{
    private const GROUP_JID = '/^[0-9-]{8,96}@g\.us$/';

    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly ContactRepository $contacts,
        private readonly BlacklistRepository $blacklist,
        private readonly AutomationEventBus $automations,
    ) {
    }

    /**
     * @param array<mixed> $payload
     * @return array{0: int, 1: array<mixed>|null} código HTTP e corpo JSON (null para 204)
     */
    public function receive(array $payload): array
    {
        $connectionId = is_string($payload['connectionId'] ?? null) ? $payload['connectionId'] : '';
        $event = is_array($payload['event'] ?? null) ? $payload['event'] : null;
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) !== 1) {
            return $this->invalid();
        }
        $type = is_array($event) && is_string($event['type'] ?? null) ? $event['type'] : '';
        if ($type === 'reconcile_request') {
            // O mesmo callback devolve ao conector as Comunidades a reconciliar depois de reconectar ou no ciclo dele.
            return [200, ['communities' => $this->campaigns->activeCommunityJidsForConnector($connectionId)]];
        }
        $event ??= [];

        return match ($type) {
            'connection_connected' => $this->connected($connectionId, $event),
            'connection_disconnected' => $this->disconnected($connectionId, $event),
            'blacklist_check', 'blacklist_enforcement_check' => $this->blacklistCheck($connectionId, $event, $type),
            'message_received' => $this->messageReceived($connectionId, $event),
            'contact_name' => $this->contactName($connectionId, $event),
            default => $this->memberEvent($connectionId, $event, $type),
        };
    }

    /**
     * @param array<mixed> $event
     * @return array{0: int, 1: array<mixed>|null}
     */
    private function connected(string $connectionId, array $event): array
    {
        $occurredAt = $this->occurredAt($event);
        if ($occurredAt === null) {
            return $this->invalidTimestamp();
        }
        $phone = is_string($event['phoneNumber'] ?? null) ? preg_replace('/\D+/', '', $event['phoneNumber']) : null;
        $phone = is_string($phone) && preg_match('/^[0-9]{10,15}$/', $phone) === 1 ? $phone : null;
        $clientId = $this->automations->clientIdForConnection($connectionId);
        if (is_int($clientId) && $clientId > 0) {
            $now = gmdate('Y-m-d H:i:s');
            $account = static fn () => DB::table('whatsapp_accounts')->where(['connection_id' => $connectionId, 'client_id' => $clientId]);
            // Sem telefone válido no evento, o número salvo continua o mesmo; a primeira conexão fica registrada.
            DB::transaction(static function () use ($account, $now, $phone): void {
                $account()->update(['connection_status' => 'connected', 'updated_at' => $now] + ($phone !== null ? ['phone_number' => $phone] : []));
                $account()->whereNull('connected_at')->update(['connected_at' => $now]);
            });
        }

        return [204, null];
    }

    /**
     * @param array<mixed> $event
     * @return array{0: int, 1: array<mixed>|null}
     */
    private function disconnected(string $connectionId, array $event): array
    {
        $occurredAt = $this->occurredAt($event);
        if ($occurredAt === null) {
            return $this->invalidTimestamp();
        }
        $code = filter_var($event['disconnectCode'] ?? null, FILTER_VALIDATE_INT);
        $message = is_string($event['disconnectMessage'] ?? null) ? mb_substr(trim($event['disconnectMessage']), 0, 240) : null;
        $clientId = $this->automations->clientIdForConnection($connectionId);
        if (is_int($clientId) && $clientId > 0) {
            DB::table('whatsapp_accounts')->where(['connection_id' => $connectionId, 'client_id' => $clientId])
                ->update(['connection_status' => 'disconnected', 'updated_at' => gmdate('Y-m-d H:i:s')]);
            $this->automations->publish($clientId, 'whatsapp.disconnected', [
                'connection_id' => $connectionId,
                'disconnect_code' => $code === false ? null : $code,
                'disconnect_message' => $message,
                'occurred_at' => $occurredAt->format(DATE_ATOM),
            ], 'wa-disconnected:' . hash('sha256', $connectionId . '|' . $occurredAt->format('Y-m-d H:i:s.u') . '|' . ($code === false ? '' : (string) $code)));
        }

        return [204, null];
    }

    /**
     * @param array<mixed> $event
     * @return array{0: int, 1: array<mixed>|null}
     */
    private function blacklistCheck(string $connectionId, array $event, string $type): array
    {
        $groupJid = is_string($event['groupId'] ?? null) ? $event['groupId'] : '';
        $participantJid = is_string($event['participantJid'] ?? null) ? $event['participantJid'] : '';
        if (($type === 'blacklist_check' && preg_match(self::GROUP_JID, $groupJid) !== 1)
            || preg_match('/^[0-9]{10,15}(?::[0-9]{1,5})?@s\.whatsapp\.net$/', $participantJid) !== 1) {
            return $this->invalid();
        }
        if ($this->occurredAt($event) === null) {
            return $this->invalidTimestamp();
        }
        $decision = $this->blacklist->decisionForConnection($connectionId, $participantJid);
        if (!$decision['blocked']) {
            return [204, null];
        }

        return [200, ['blocked' => true, 'connectionIds' => $decision['connection_ids'] ?? []]];
    }

    /**
     * @param array<mixed> $event
     * @return array{0: int, 1: array<mixed>|null}
     */
    private function messageReceived(string $connectionId, array $event): array
    {
        $messageId = is_string($event['messageId'] ?? null) ? trim($event['messageId']) : '';
        $targetJid = is_string($event['targetJid'] ?? null) ? $event['targetJid'] : '';
        $origin = is_string($event['origin'] ?? null) ? $event['origin'] : '';
        if ($messageId === '' || strlen($messageId) > 128
            || (preg_match('/^[0-9A-Za-z_.:-]+@(?:s\.whatsapp\.net|g\.us)$/', $targetJid) !== 1
                && ($origin !== 'private' || preg_match('/^[0-9]+(?::[0-9]+)?@lid$/', $targetJid) !== 1))
            || !in_array($origin, ['private', 'groups', 'communities'], true)) {
            return $this->invalid();
        }
        $occurredAt = (new DateTimeImmutable($this->text($event, 'occurredAt')))->setTimezone(new DateTimeZone('UTC'));
        $clientId = $this->automations->clientIdForConnection($connectionId);
        if (is_int($clientId) && $clientId > 0) {
            $participantJid = is_string($event['participantJid'] ?? null) ? $event['participantJid'] : null;
            $participantPhone = $participantJid !== null
                && preg_match('/^([0-9]{1,20})(?::[0-9]{1,5})?@s\.whatsapp\.net$/', $participantJid, $phoneMatch) === 1
                ? $phoneMatch[1]
                : null;
            $this->automations->publish($clientId, 'whatsapp.message.received', [
                'connection_id' => $connectionId,
                'message_id' => $messageId,
                'origin' => $origin,
                'target_jid' => $targetJid,
                'community_id' => is_string($event['communityId'] ?? null) ? $event['communityId'] : null,
                'participant_jid' => $participantJid,
                'participant_phone' => $participantPhone,
                'participant_name' => $this->trimmedOrNull($event, 'participantName'),
                'from_me' => ($event['fromMe'] ?? false) === true,
                'text' => is_string($event['text'] ?? null) ? mb_substr($event['text'], 0, 32_000) : '',
                'message_type' => is_string($event['messageType'] ?? null) ? mb_substr($event['messageType'], 0, 80) : 'unknown',
                'occurred_at' => $occurredAt->format(DATE_ATOM),
            ], 'wa-message:' . hash('sha256', $connectionId . '|' . $messageId));
        }

        return [204, null];
    }

    /**
     * @param array<mixed> $event
     * @return array{0: int, 1: array<mixed>|null}
     */
    private function contactName(string $connectionId, array $event): array
    {
        $participantJid = is_string($event['participantJid'] ?? null) ? $event['participantJid'] : null;
        $name = is_string($event['name'] ?? null) ? trim($event['name']) : '';
        if ($participantJid === null || preg_match('/^[0-9]{1,20}(?::[0-9]{1,5})?@s\.whatsapp\.net$/', $participantJid) !== 1
            || $name === '' || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1) {
            return $this->invalid();
        }
        if ($this->occurredAt($event) === null) {
            return $this->invalidTimestamp();
        }
        $this->contacts->updateNameFromConnector($connectionId, $participantJid, $name);

        return [204, null];
    }

    /**
     * Entrada, saída ou recontagem numa Comunidade: métricas, captura automática de contato e eventos de automação.
     * Falhas na captura ou na fila de automações não podem derrubar o registro das métricas.
     *
     * @param array<mixed> $event
     * @return array{0: int, 1: array<mixed>|null}
     */
    private function memberEvent(string $connectionId, array $event, string $type): array
    {
        $communityJid = $this->text($event, 'communityId');
        $groupJid = $this->text($event, 'groupId');
        $participantJid = is_string($event['participantJid'] ?? null) ? $event['participantJid'] : null;
        $groupName = $this->trimmedOrNull($event, 'groupName');
        $participantName = $this->trimmedOrNull($event, 'participantName');
        $memberCount = filter_var($event['memberCount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65_535]]);
        $isParticipantEvent = in_array($type, ['add', 'remove'], true);
        if (preg_match(self::GROUP_JID, $communityJid) !== 1 || preg_match(self::GROUP_JID, $groupJid) !== 1
            || !in_array($type, ['add', 'remove', 'reconcile'], true) || !is_int($memberCount)
            || ($isParticipantEvent && ($participantJid === null || preg_match('/^(?:[0-9]{1,20}(?::[0-9]{1,5})?@s\.whatsapp\.net|[0-9A-Za-z._-]{1,128}@lid)$/', $participantJid) !== 1))
            || (!$isParticipantEvent && $participantJid !== null)
            || ($groupName !== null && strlen($groupName) > 480)
            || ($participantName !== null && (mb_strlen($participantName) > 120 || preg_match('/[\p{C}]/u', $participantName) === 1))) {
            return $this->invalid();
        }
        $occurredAt = $this->occurredAt($event);
        if ($occurredAt === null) {
            return $this->invalidTimestamp();
        }
        $this->campaigns->recordCommunityMemberEventFromConnector($connectionId, $communityJid, $groupJid, $groupName === '' ? null : $groupName, $participantJid, $type, $memberCount, $occurredAt);
        if ($type === 'add' && $participantJid !== null) {
            try {
                $this->contacts->captureAutomaticMember($connectionId, $communityJid, $participantJid);
            } catch (Throwable $exception) {
                // Uma sincronização manual reconcilia o contato depois.
                Log::warning('Falha ao capturar contato automaticamente.', ['exception' => $exception::class]);
            }
        }
        if ($isParticipantEvent && $participantJid !== null) {
            $this->publishMemberEvent($connectionId, $communityJid, $groupJid, $groupName, $participantJid, $participantName, $type, $memberCount, $occurredAt);
        }

        return [204, null];
    }

    private function publishMemberEvent(
        string $connectionId,
        string $communityJid,
        string $groupJid,
        ?string $groupName,
        string $participantJid,
        ?string $participantName,
        string $type,
        int $memberCount,
        DateTimeImmutable $occurredAt,
    ): void {
        try {
            $clientId = $this->automations->clientIdForConnection($connectionId);
            if (!is_int($clientId) || $clientId < 1) {
                return;
            }
            $this->automations->publish(
                $clientId,
                $type === 'add' ? 'community.member.joined' : 'community.member.left',
                [
                    'connection_id' => $connectionId,
                    'community_id' => $communityJid,
                    'group_id' => $groupJid,
                    'group_name' => $groupName,
                    'participant_jid' => $participantJid,
                    'participant_phone' => str_ends_with($participantJid, '@s.whatsapp.net') ? preg_replace('/:\d+(?=@)|@s\.whatsapp\.net$/', '', $participantJid) : null,
                    'participant_name' => $participantName,
                    'member_count' => $memberCount,
                    'occurred_at' => $occurredAt->format(DATE_ATOM),
                ],
                'wa-member:' . hash('sha256', implode('|', [$connectionId, $communityJid, $groupJid, $participantJid, $type, $occurredAt->format('Y-m-d H:i:s.u')])),
                'whatsapp:' . hash('sha256', $connectionId . '|' . $communityJid),
            );
        } catch (Throwable $exception) {
            // O evento e as métricas já foram gravados; a fila de automações pode estar fora por instantes.
            Log::warning('Falha ao publicar evento de automação.', ['exception' => $exception::class]);
        }
    }

    /**
     * Data do evento em UTC, aceita só entre 31 dias atrás e 10 minutos à frente. Data mal formada lança exceção
     * (o callback responde invalid_payload, como no original).
     *
     * @param array<mixed> $event
     */
    private function occurredAt(array $event): ?DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $occurredAt = (new DateTimeImmutable($this->text($event, 'occurredAt')))->setTimezone($utc);
        $now = new DateTimeImmutable('now', $utc);

        return $occurredAt < $now->modify('-31 days') || $occurredAt > $now->modify('+10 minutes') ? null : $occurredAt;
    }

    /** @param array<mixed> $event */
    private function text(array $event, string $key): string
    {
        return is_string($event[$key] ?? null) ? $event[$key] : '';
    }

    /** @param array<mixed> $event */
    private function trimmedOrNull(array $event, string $key): ?string
    {
        return is_string($event[$key] ?? null) ? trim($event[$key]) : null;
    }

    /** @return array{0: int, 1: array<mixed>} */
    private function invalid(): array
    {
        return [422, ['error' => 'invalid_payload']];
    }

    /** @return array{0: int, 1: array<mixed>} */
    private function invalidTimestamp(): array
    {
        return [422, ['error' => 'invalid_timestamp']];
    }
}
