<?php

declare(strict_types=1);

/**
 * Loads the application's classes on demand. In the Docker image Composer's authoritative classmap covers app/
 * (generated at build time). Without it (a development checkout whose vendor/ predates a class), a fallback map
 * is built once per process by scanning app/ for class, interface, trait and enum declarations.
 */
final class GrupizoAutoload
{
    /** @var array<string,string>|null */
    private static ?array $map = null;
    private static string $root = '';

    public static function register(string $root): void
    {
        self::$root = $root;
        $composer = $root . '/vendor/autoload.php';
        if (is_file($composer)) {
            require_once $composer;
        }
        $classmap = $root . '/vendor/composer/autoload_classmap.php';
        $coversApp = is_file($classmap) && isset((require $classmap)['GrupizoAutoload']);
        if (!$coversApp) {
            spl_autoload_register([self::class, 'load']);
        }
    }

    public static function load(string $class): void
    {
        $file = self::map()[$class] ?? null;
        if ($file !== null) {
            require_once $file;
        }
    }

    /** @return array<string,string> */
    private static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        self::$map = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$root . '/app', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $source, $matches)) {
                foreach ($matches[1] as $name) {
                    self::$map[$name] ??= $file->getPathname();
                }
            }
        }
        return self::$map;
    }
}
