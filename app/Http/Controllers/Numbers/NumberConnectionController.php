<?php

declare(strict_types=1);

namespace App\Http\Controllers\Numbers;

use App\Domain\Media\PrivateImageResponder;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\WhatsApp\WhatsAppProfilePictureCache;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Leituras de um número feitas pelo JavaScript da tela de Números: o status ao vivo, com QR Code e nome do perfil
 * (antes public/api/whatsapp-connection-status.php), e a foto de perfil guardada (antes whatsapp-profile-image.php).
 */
final class NumberConnectionController extends Controller
{
    private const LIVE_STATUSES = ['registered', 'connecting', 'awaiting_qr', 'connected', 'disconnected'];

    public function __construct(
        private readonly WhatsAppAccountRepository $accounts,
        private readonly WhatsAppProfilePictureCache $pictures,
    ) {
    }

    public function status(Request $request, WhatsAppConnector $connector, WhatsAppConnectionSynchronizer $synchronizer): JsonResponse
    {
        $connectionId = $this->connectionId($request);
        $account = $connectionId === null ? null : $this->accounts->findOwnedByConnectionId($connectionId, $this->userId($request));
        if ($connectionId === null || $account === null) {
            return $this->json(['error' => 'Not found.'], 404);
        }

        // O conector guarda as conexões em memória. Depois de reiniciar, a sessão é recarregada das credenciais locais
        // em vez de mostrar "indisponível" sem necessidade.
        $status = $connector->connectionStatus($connectionId) ?? $connector->startConnection($connectionId);
        if ($status === null) {
            return $this->json(['status' => 'unavailable'], 503);
        }

        $connectionStatus = (string) ($status['status'] ?? 'connecting');
        if (in_array($connectionStatus, self::LIVE_STATUSES, true)) {
            $synchronizer->synchronizeAccount($account, $status);
        }
        $profileName = is_string($status['profileName'] ?? null) ? trim($status['profileName']) : '';
        if ($profileName === '' || mb_strlen($profileName) > 25 || preg_match('/[\p{C}]/u', $profileName) === 1) {
            $profileName = null;
        }

        return $this->json([
            'connectionId' => $connectionId,
            'status' => $connectionStatus,
            'qrDataUrl' => is_string($status['qrDataUrl'] ?? null) ? $status['qrDataUrl'] : null,
            'qrExpiresAt' => is_string($status['qrExpiresAt'] ?? null) ? $status['qrExpiresAt'] : null,
            'profileName' => $profileName,
            'profilePictureUrl' => $this->pictures->publicUrl($connectionId),
        ], 200);
    }

    public function profileImage(Request $request, PrivateImageResponder $responder): Response
    {
        $connectionId = $this->connectionId($request);
        $account = $connectionId === null ? null : $this->accounts->findOwnedByConnectionId($connectionId, $this->userId($request));
        $cached = $account !== null && $connectionId !== null ? $this->pictures->find($connectionId) : null;

        return $responder->respond($request, is_array($cached) ? (string) ($cached['path'] ?? '') : null);
    }

    private function connectionId(Request $request): ?string
    {
        $value = $request->query('connection');

        return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/', $value) === 1 ? $value : null;
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status): JsonResponse
    {
        return response()->json($payload, $status, [], JSON_UNESCAPED_SLASHES)->header('Cache-Control', 'no-store');
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
