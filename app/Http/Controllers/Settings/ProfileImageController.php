<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Accounts\AccountService;
use App\Domain\Media\ManagedMedia;
use App\Domain\Media\PrivateImageResponder;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProfileImageController extends Controller
{
    public function show(
        Request $request,
        AccountService $accounts,
        ManagedMedia $media,
        PrivateImageResponder $responder,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $profile = $accounts->profile((int) $user->id);
        $resolved = $media->resolveStoredPath($profile['profile_image_path'], 'profile-images');

        return $responder->respond($request, $resolved);
    }
}
