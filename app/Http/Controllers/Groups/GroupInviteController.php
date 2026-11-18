<?php

declare(strict_types=1);

namespace App\Http\Controllers\Groups;

use App\Domain\Clients\ClientContext;
use App\Domain\Groups\GroupRepository;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Convite atual de um grupo ou comunidade do catálogo (antes public/open-whatsapp-invite.php). Com format=json responde
 * ao botão de renovar convite da tela de Grupos; sem ele, abre o convite no WhatsApp.
 */
final class GroupInviteController extends Controller
{
    private const INVITE_PATTERN = '#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#D';

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly GroupRepository $groups,
        private readonly WhatsAppConnector $connector,
    ) {
    }

    public function show(Request $request, AuditLogger $audit): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $userId = $user instanceof User ? (int) $user->id : 0;
        $wantsJson = $request->query('format') === 'json';
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }

        try {
            $inviteUrl = $this->currentInvite($request, $client['id'], $userId, $audit);
        } catch (LogicException $exception) {
            if (!$wantsJson) {
                return redirect()->route('groups.index')->with('error', $exception->getMessage());
            }
            $error = $this->connector->lastError();
            $status = is_array($error) ? (int) ($error['status_code'] ?? 422) : 422;

            return $this->json([
                'error' => $exception->getMessage(),
                'code' => is_array($error) ? ($error['code'] ?? 'VALIDATION_FAILED') : 'VALIDATION_FAILED',
                'retryable' => is_array($error) && ($error['retryable'] ?? false) === true,
            ], in_array($status, [409, 422, 429, 503], true) ? $status : 422);
        } catch (Throwable $exception) {
            Log::error('Falha ao consultar convite do WhatsApp.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);
            if (!$wantsJson) {
                return redirect()->route('groups.index')->with('error', __('groups.invite_api.open_failed'));
            }

            return $this->json(['error' => __('groups.invite_api.copy_failed')], 500);
        }

        return $wantsJson ? $this->json(['inviteUrl' => $inviteUrl], 200) : redirect()->away($inviteUrl);
    }

    private function currentInvite(Request $request, int $clientId, int $userId, AuditLogger $audit): string
    {
        $catalogId = filter_var($request->query('item'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($catalogId)) {
            throw new LogicException(__('groups.invite_api.select_item'));
        }
        $entity = $this->groups->findOwned($catalogId, $clientId, $userId);
        if (!is_array($entity)) {
            throw new LogicException(__('groups.invite_api.ownership'));
        }
        $status = $this->connector->connectionStatus((string) $entity['connection_id']);
        if (!is_array($status) || ($status['status'] ?? null) !== 'connected') {
            throw new LogicException(__('groups.invite_api.reconnect'));
        }

        $isCommunity = ($entity['entity_type'] ?? 'group') === 'community';
        $invite = $isCommunity
            ? $this->connector->communityInvite((string) $entity['connection_id'], (string) $entity['group_jid'])
            : $this->connector->groupInvite((string) $entity['connection_id'], (string) $entity['group_jid']);
        $inviteUrl = is_array($invite) && is_string($invite['inviteUrl'] ?? null) ? $invite['inviteUrl'] : '';
        if (preg_match(self::INVITE_PATTERN, $inviteUrl) !== 1) {
            $error = $this->connector->lastError();
            if (($error['code'] ?? null) === 'WHATSAPP_DESTINATION_INACCESSIBLE') {
                $this->groups->markUnavailable($catalogId, $clientId, $userId, 'inaccessible', 'WHATSAPP_DESTINATION_INACCESSIBLE');
            }
            throw new LogicException(is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : __('groups.invite_api.invalid_invite'));
        }

        $this->groups->updateInviteSnapshot($catalogId, $clientId, $userId, $inviteUrl);
        $audit->record('whatsapp_invite_requested', $userId, [
            'group_catalog_id' => $catalogId,
            'entity_type' => $isCommunity ? 'community' : 'group',
        ], $request);

        return $inviteUrl;
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status): JsonResponse
    {
        return response()
            ->json($payload, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('Cache-Control', 'no-store, private');
    }
}
