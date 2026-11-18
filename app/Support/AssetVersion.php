<?php

declare(strict_types=1);

namespace App\Support;

use LogicException;
use RuntimeException;

final class AssetVersion
{
    /**
     * Builds cache-busted stylesheet URLs under /assets/css, preserving the
     * exact validation contract of the reference application.
     *
     * @param list<string> $stylesheets
     * @return list<string>
     */
    public static function stylesheetUrls(array $stylesheets): array
    {
        $cssRoot = public_path('assets/css');
        $urls = [];

        foreach (array_values(array_unique($stylesheets)) as $stylesheet) {
            if (preg_match('#^[a-z0-9/_-]+\.css$#iD', $stylesheet) !== 1) {
                throw new LogicException('Invalid stylesheet path: ' . $stylesheet);
            }

            $absolutePath = $cssRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stylesheet);
            if (!is_file($absolutePath)) {
                throw new RuntimeException('Stylesheet not found: ' . $stylesheet);
            }

            $urls[] = '/assets/css/' . $stylesheet . '?v=' . (int) filemtime($absolutePath);
        }

        return $urls;
    }

    public static function scriptUrl(string $script): string
    {
        if (preg_match('#^[a-z0-9/_-]+\.js$#iD', $script) !== 1) {
            throw new LogicException('Invalid script path: ' . $script);
        }

        $absolutePath = public_path('assets/js/' . str_replace('/', DIRECTORY_SEPARATOR, $script));
        if (!is_file($absolutePath)) {
            throw new RuntimeException('Script not found: ' . $script);
        }

        return '/assets/js/' . $script . '?v=' . (int) filemtime($absolutePath);
    }

    public static function projectIconSvg(string $filename): string
    {
        if (preg_match('#^[a-z0-9_-]+\.svg$#iD', $filename) !== 1) {
            throw new LogicException('Invalid icon filename: ' . $filename);
        }

        $path = public_path('assets/icons/' . $filename);
        if (!is_file($path)) {
            return '';
        }

        $contents = file_get_contents($path);

        return is_string($contents) ? $contents : '';
    }
}
