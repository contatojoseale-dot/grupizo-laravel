<?php

declare(strict_types=1);

namespace App\Domain\Media;

use finfo;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves an already-authorized private image with ETag / Last-Modified and private browser caching.
 */
final class PrivateImageResponder
{
    /**
     * @param list<string> $allowedMimeTypes
     */
    public function respond(
        Request $request,
        ?string $resolvedFile,
        array $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'],
    ): Response {
        if ($resolvedFile === null || !is_file($resolvedFile) || !is_readable($resolvedFile)) {
            abort(404);
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($resolvedFile);
        if (!is_string($mimeType) || !in_array($mimeType, $allowedMimeTypes, true)) {
            abort(404);
        }

        $fileSize = filesize($resolvedFile);
        $modifiedAt = filemtime($resolvedFile);
        if (!is_int($fileSize) || !is_int($modifiedAt)) {
            abort(404);
        }

        $etag = '"' . hash('sha256', $fileSize . ':' . $modifiedAt) . '"';
        $versionParam = $request->query('v');
        $hasVersion = is_string($versionParam) && $versionParam !== '';
        $maxAge = $hasVersion ? 31_536_000 : 300;
        $cacheControl = 'private, max-age=' . $maxAge . ($hasVersion ? ', immutable' : ', must-revalidate');
        $lastModified = gmdate('D, d M Y H:i:s', $modifiedAt) . ' GMT';

        $headers = [
            'Content-Type' => $mimeType,
            'Cache-Control' => $cacheControl,
            'ETag' => $etag,
            'Last-Modified' => $lastModified,
            'Vary' => 'Cookie',
        ];

        $ifNoneMatch = $request->header('If-None-Match');
        $ifModifiedSince = $request->header('If-Modified-Since');
        $notModified = is_string($ifNoneMatch) && str_contains($ifNoneMatch, $etag);

        if (!$notModified && !is_string($ifNoneMatch) && is_string($ifModifiedSince)) {
            $requestTime = strtotime($ifModifiedSince);
            $notModified = $requestTime !== false && $requestTime >= $modifiedAt;
        }

        if ($notModified) {
            return new Response('', 304, $headers);
        }

        $contents = file_get_contents($resolvedFile);
        if (!is_string($contents)) {
            abort(404);
        }

        $headers['Content-Length'] = (string) strlen($contents);

        return new Response($contents, 200, $headers);
    }
}
