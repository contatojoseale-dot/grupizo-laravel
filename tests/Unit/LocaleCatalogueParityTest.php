<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class LocaleCatalogueParityTest extends TestCase
{
    public function testAllThreeLocalesHaveIdenticalFilesKeysStructureAndPlaceholders(): void
    {
        $langRoot = dirname(__DIR__, 2) . '/lang';
        $baselineLocale = 'pt_BR';
        $targetLocales = ['en_US', 'es_ES'];

        $baselineFiles = array_map('basename', glob($langRoot . '/' . $baselineLocale . '/*.php') ?: []);
        sort($baselineFiles);
        self::assertNotEmpty($baselineFiles);

        foreach ($targetLocales as $locale) {
            $localeFiles = array_map('basename', glob($langRoot . '/' . $locale . '/*.php') ?: []);
            sort($localeFiles);
            self::assertSame($baselineFiles, $localeFiles, "Catalogue file list mismatch for {$locale}");

            $errors = [];
            foreach ($baselineFiles as $file) {
                $baseline = require $langRoot . '/' . $baselineLocale . '/' . $file;
                $candidate = require $langRoot . '/' . $locale . '/' . $file;

                self::assertIsArray($baseline, "Invalid baseline catalogue {$file}");
                self::assertIsArray($candidate, "Invalid {$locale} catalogue {$file}");

                $this->compareTrees($baseline, $candidate, "{$locale}/{$file}", $errors);
            }

            self::assertSame([], $errors, implode("\n", $errors));
        }
    }

    /**
     * @param array<array-key, mixed> $baseline
     * @param array<array-key, mixed> $candidate
     * @param list<string> $errors
     */
    private function compareTrees(array $baseline, array $candidate, string $path, array &$errors): void
    {
        if (array_keys($baseline) !== array_keys($candidate)) {
            $missing = array_diff(array_keys($baseline), array_keys($candidate));
            $extra = array_diff(array_keys($candidate), array_keys($baseline));
            $errors[] = sprintf(
                'Keys/order mismatch at %s (missing: [%s], extra: [%s])',
                $path,
                implode(', ', array_map('strval', $missing)),
                implode(', ', array_map('strval', $extra))
            );
        }

        foreach ($baseline as $key => $value) {
            if (!array_key_exists($key, $candidate)) {
                continue;
            }
            $currentPath = $path . '.' . (string) $key;
            $other = $candidate[$key];

            if (is_array($value)) {
                if (!is_array($other)) {
                    $errors[] = "Expected array at {$currentPath}";
                    continue;
                }
                $this->compareTrees($value, $other, $currentPath, $errors);
                continue;
            }

            if (!is_string($value) || !is_string($other)) {
                $errors[] = "Expected string at {$currentPath}";
                continue;
            }

            preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $value, $basePlaceholders);
            preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $other, $otherPlaceholders);
            sort($basePlaceholders[0]);
            sort($otherPlaceholders[0]);

            if ($basePlaceholders[0] !== $otherPlaceholders[0]) {
                $errors[] = sprintf(
                    'Placeholder mismatch at %s (expected [%s], got [%s])',
                    $currentPath,
                    implode(', ', $basePlaceholders[0]),
                    implode(', ', $otherPlaceholders[0])
                );
            }
        }
    }
}
