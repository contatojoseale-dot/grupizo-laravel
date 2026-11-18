<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Accounts\AccountContext;
use App\Domain\Accounts\AccountService;
use App\Domain\Media\ManagedMedia;
use App\Domain\Media\PrivateImageResponder;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CompanyLogoController extends Controller
{
    public function show(
        Request $request,
        AccountService $accounts,
        ManagedMedia $media,
        PrivateImageResponder $responder,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $context = $request->attributes->get('account_context');
        $resolvedContext = $context instanceof AccountContext ? $context : $accounts->ensureForUser($user);

        $company = $accounts->company($resolvedContext->organizationId);
        $resolved = $media->resolveStoredPath($company['logo_path'], 'company-logos');

        return $responder->respond($request, $resolved);
    }
}
