<?php

declare(strict_types=1);

/**
 * Sends an already-authorized image with private browser caching.
 *
 * Image endpoints authenticate before calling this class. Closing the PHP
 * session here releases its file lock, allowing several card images to load
 * in parallel instead of serializing every request behind the same session.
 */
final class PrivateImageResponse
{
    /** @param list<string> $allowedMimeTypes */
    public static function send(string $file, array $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp']): never
    {
        if (!is_file($file) || !is_readable($file)) {
            http_response_code(404);
            exit;
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file);
        if (!is_string($mimeType) || !in_array($mimeType, $allowedMimeTypes, true)) {
            http_response_code(404);
            exit;
        }

        $fileSize = filesize($file);
        $modifiedAt = filemtime($file);
        if (!is_int($fileSize) || !is_int($modifiedAt)) {
            http_response_code(404);
            exit;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $etag = '"' . hash('sha256', $fileSize . ':' . $modifiedAt) . '"';
        $hasVersion = isset($_GET['v']) && is_string($_GET['v']) && $_GET['v'] !== '';
        $maxAge = $hasVersion ? 31_536_000 : 300;

        header_remove('Pragma');
        header('Content-Type: ' . $mimeType);
        header('Cache-Control: private, max-age=' . $maxAge . ($hasVersion ? ', immutable' : ', must-revalidate'));
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modifiedAt) . ' GMT');
        header('Vary: Cookie');

        $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null;
        $notModified = is_string($ifNoneMatch) && str_contains($ifNoneMatch, $etag);
        if (!$notModified && !is_string($ifNoneMatch) && is_string($ifModifiedSince)) {
            $requestTime = strtotime($ifModifiedSince);
            $notModified = $requestTime !== false && $requestTime >= $modifiedAt;
        }

        if ($notModified) {
            http_response_code(304);
            exit;
        }

        header('Content-Length: ' . $fileSize);
        readfile($file);
        exit;
    }
}
