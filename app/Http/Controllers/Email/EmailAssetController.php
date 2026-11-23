<?php

declare(strict_types=1);

namespace App\Http\Controllers\Email;

use App\Domain\Email\LocalEmailAssetStorage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class EmailAssetController
{
    public function __invoke(Request $request, LocalEmailAssetStorage $storage): BinaryFileResponse
    {
        $name = $request->query('file');
        $image = is_string($name) ? $storage->findPublic(trim($name)) : null;
        abort_if($image === null, 404);

        return response()->file($image['path'], [
            'Content-Type' => $image['mime'],
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }
}
