<?php

declare(strict_types=1);

namespace App\Domain\Automations\WorkflowEngine;

/** Contrato de dados compartilhado por todos os nodes da Automação. */
final class WorkflowItem
{
    /**
     * @param mixed $json
     * @param null|array<mixed> $pairedItem
     * @return array<mixed>
     * @param null|array<mixed> $binary
     */
    public static function make(mixed $json, ?array $pairedItem = null, ?array $binary = null): array
    {
        $item = ['json' => $json];
        if ($pairedItem !== null) {
            $item['pairedItem'] = $pairedItem;
        }
        if ($binary !== null && $binary !== []) {
            $item['binary'] = $binary;
        }
        return $item;
    }

    /**
     * @param mixed $value
     * @return array<mixed>
     */
    public static function normalizeMany(mixed $value, ?string $sourceNodeId = null): array
    {
        if (is_array($value) && self::looksLikeItems($value)) {
            return array_values(array_map(static fn (array $item): array => self::normalizeOne($item), $value));
        }
        if (is_array($value) && array_is_list($value)) {
            $items = [];
            foreach ($value as $index => $entry) {
                $paired = $sourceNodeId === null ? null : ['nodeId' => $sourceNodeId, 'item' => $index];
                $items[] = self::make($entry, $paired);
            }
            return $items;
        }
        return [self::make($value)];
    }

    /**
     * @param array<string,mixed> $item
     * @return array<mixed>
     */
    public static function normalizeOne(array $item): array
    {
        $normalized = ['json' => $item['json'] ?? null];
        if (isset($item['binary']) && is_array($item['binary'])) {
            $normalized['binary'] = $item['binary'];
        }
        if (isset($item['pairedItem']) && is_array($item['pairedItem'])) {
            $normalized['pairedItem'] = $item['pairedItem'];
        }
        return $normalized;
    }

    /** @param mixed $value */
    private static function looksLikeItems(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_array($item) || !array_key_exists('json', $item)) {
                return false;
            }
        }
        return true;
    }
}
