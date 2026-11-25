<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\Join\CampaignJoinResolver;
use App\Domain\Campaigns\Join\JoinOutcome;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Link público de campanha aberto pelos visitantes (antes public/join.php), às vezes milhares de vezes numa live:
 * não usa sessão. `/slug` é o link inteligente da campanha; `/join?c=token` é o formato antigo.
 */
final class CampaignJoinController extends Controller
{
    private const NO_STORE = [
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(private readonly CampaignJoinResolver $resolver)
    {
    }

    public function slug(Request $request, string $slug): RedirectResponse|Response
    {
        $cached = $this->resolver->cached($request->getHost(), $slug);

        return $this->respond($cached !== null ? JoinOutcome::redirect($cached) : $this->resolver->bySlug($request->getHost(), $slug));
    }

    public function token(Request $request): RedirectResponse|Response
    {
        $token = $request->query('c');

        return $this->respond($this->resolver->byToken(is_string($token) ? $token : ''));
    }

    private function respond(JoinOutcome $outcome): RedirectResponse|Response
    {
        if ($outcome->inviteUrl !== null) {
            return new RedirectResponse($outcome->inviteUrl, 302, self::NO_STORE + ['Referrer-Policy' => 'no-referrer']);
        }

        return response()->view('public.join', [
            'title' => __($outcome->titleKey),
            'message' => __($outcome->messageKey),
        ], $outcome->status, self::NO_STORE + [
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        ]);
    }
}
