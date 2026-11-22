<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Media\ManagedMedia;
use App\Domain\Media\PrivateImageResponder;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imagem privada da campanha (antes public/campaign-image.php). Só responde a quem tem acesso ao cliente da campanha.
 */
final class CampaignImageController extends Controller
{
    public function show(Request $request, CampaignRepository $campaigns, ManagedMedia $media, PrivateImageResponder $responder): Response
    {
        $campaignId = filter_var($request->query('campaign'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $user = $request->user();
        if (!is_int($campaignId) || !$user instanceof User) {
            abort(404);
        }

        $path = $campaigns->campaignImagePathForUser($campaignId, (int) $user->id);

        return $responder->respond($request, $media->resolveStoredPath(is_string($path) ? $path : null, 'campaign-images'));
    }
}
