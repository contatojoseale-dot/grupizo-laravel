<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Media\ManagedMedia;
use App\Domain\Media\PrivateImageResponder;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use finfo;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Arquivos privados da campanha, servidos só a quem tem acesso ao cliente dela: imagem da campanha (antes
 * public/campaign-image.php), capa do modelo de Comunidade
 * (antes public/campaign-community-image.php), capa de uma Comunidade (campaign-community-instance-image.php),
 * imagem ou áudio de um disparo (campaign-broadcast-media.php) e mensagem de voz (campaign-broadcast-audio.php).
 */
final class CampaignMediaController extends Controller
{
    use ReadsCampaignRequest;

    private const AUDIO_TYPES = ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/wav', 'audio/x-wav', 'video/ogg', 'application/ogg'];

    public function __construct(
        private readonly CampaignRepository $campaigns,
        private readonly ManagedMedia $media,
    ) {
    }

    public function campaignImage(Request $request, PrivateImageResponder $responder): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign') ?? abort(404);
        $path = $this->campaigns->campaignImagePathForUser($campaignId, $this->userId($request));

        return $responder->respond($request, $this->media->resolveStoredPath(is_string($path) ? $path : null, 'campaign-images'));
    }

    public function communityImage(Request $request, PrivateImageResponder $responder): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign') ?? abort(404);
        $path = $this->campaigns->communityImagePathForUser($campaignId, $this->userId($request));

        return $responder->respond($request, $this->media->resolveStoredPath(is_string($path) ? $path : null, 'campaign-community-uploads'));
    }

    public function communityInstanceImage(Request $request, PrivateImageResponder $responder): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign') ?? abort(404);
        $instanceId = $this->positiveQuery($request, 'community') ?? abort(404);
        $community = $this->campaigns->communityInstanceForUser($instanceId, $campaignId, $this->userId($request));
        $path = is_array($community) && is_string($community['community_image_path'] ?? null) ? $community['community_image_path'] : null;

        return $responder->respond($request, $this->media->resolveStoredPath($path, 'campaign-community-uploads'));
    }

    public function broadcastMedia(Request $request): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign') ?? abort(404);
        $broadcastId = $this->positiveQuery($request, 'broadcast') ?? abort(404);
        $kind = $request->query('kind');
        if (!in_array($kind, ['image', 'audio'], true)) {
            abort(404);
        }
        $broadcast = $this->campaigns->broadcastDetailForUser($broadcastId, $campaignId, $this->userId($request));
        $stored = is_array($broadcast) ? ($broadcast[$kind === 'image' ? 'image_path' : 'audio_path'] ?? null) : null;
        $file = $this->media->resolveStoredPath(is_string($stored) ? $stored : null, $kind === 'image' ? 'campaign-message-uploads' : 'campaign-voice-note-uploads');
        if ($file === null) {
            abort(404);
        }
        $type = (new finfo(FILEINFO_MIME_TYPE))->file($file);
        $type = is_string($type) ? $type : 'application/octet-stream';
        $allowed = $kind === 'image' ? ['image/jpeg', 'image/png', 'image/webp'] : self::AUDIO_TYPES;
        if (!in_array($type, $allowed, true)) {
            abort(415);
        }

        return new BinaryFileResponse($file, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    /** Mensagem de voz em OGG, com suporte a Range (o player do navegador pede trechos do arquivo). */
    public function broadcastAudio(Request $request): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign') ?? abort(404);
        $broadcastId = $this->positiveQuery($request, 'broadcast') ?? abort(404);
        $stored = $this->campaigns->broadcastAudioPathForUser($broadcastId, $campaignId, $this->userId($request));
        $file = $this->media->resolveStoredPath(is_string($stored) ? $stored : null, 'campaign-voice-note-uploads');
        if ($file === null || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'ogg') {
            abort(404);
        }

        $response = new BinaryFileResponse($file, 200, [
            'Content-Type' => 'audio/ogg',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ], false, 'inline');
        $response->setContentDisposition('inline', 'mensagem-de-voz.ogg');
        $response->headers->set('Accept-Ranges', 'bytes');

        return $response;
    }
}
