<?php

declare(strict_types=1);

namespace App\Domain\Automations\WorkflowEngine;

/**
 * Mantém outputs exclusivamente dentro do context_json da execução atual.
 * Test Data e dados de produção nunca compartilham este armazenamento.
 */
final class ExecutionContext
{
    private const KEY = '_workflow_data';

    /**
     * @param array<string,mixed> $context
     * @return array<mixed>
     * @param array<mixed> $workflow
     */
    public static function initialize(array $context, array $workflow = []): array
    {
        if (isset($context[self::KEY]) && is_array($context[self::KEY])) {
            return $context;
        }
        $names = [];
        foreach ((array) ($workflow['nodes'] ?? []) as $node) {
            if (is_array($node) && isset($node['id'])) {
                $names[(string) $node['id']] = (string) ($node['name'] ?? $node['id']);
            }
        }
        $trigger = is_array($context['event'] ?? null) ? $context['event'] : [];
        $context[self::KEY] = [
            'version' => 1,
            'node_names' => $names,
            'nodes' => [],
            'current_input_items' => WorkflowItem::normalizeMany($trigger),
            'last_node_id' => null,
        ];
        return $context;
    }

    /**
     * @param array<string,mixed> $context
     * @return array<mixed>
     */
    public static function inputItems(array $context): array
    {
        $items = $context[self::KEY]['current_input_items'] ?? null;
        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /**
     * @param array<string,mixed> $context
     * @param array<mixed> $items
     * @return array<mixed>
     */
    public static function withInputItems(array $context, array $items, ?string $sourceNodeId = null): array
    {
        $context = self::initialize($context);
        $context[self::KEY]['current_input_items'] = WorkflowItem::normalizeMany($items);
        if ($sourceNodeId !== null && $sourceNodeId !== '') {
            $context[self::KEY]['last_node_id'] = $sourceNodeId;
        }
        return $context;
    }

    /** @param array<string,mixed> $context */
    public static function hasNode(array $context, string $nodeId): bool
    {
        return isset($context[self::KEY]['nodes'][$nodeId]) && is_array($context[self::KEY]['nodes'][$nodeId]);
    }

    /**
     * @param array<string,mixed> $context
     * @return array<mixed>
     */
    public static function nodeItems(array $context, string $nodeId): array
    {
        $items = $context[self::KEY]['nodes'][$nodeId]['items'] ?? null;
        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /**
     * @param array<string,mixed> $context
     * @return array<mixed>
     * @param array<mixed> $items
     * @param array<mixed> $node
     */
    public static function storeNode(array $context, array $node, array $items, string $branch = 'default'): array
    {
        $nodeId = (string) $node['id'];
        $context = self::initialize($context);
        $context[self::KEY]['node_names'][$nodeId] = (string) ($node['name'] ?? $nodeId);
        $context[self::KEY]['nodes'][$nodeId] = [
            'nodeId' => $nodeId,
            'nodeName' => (string) ($node['name'] ?? $nodeId),
            'nodeType' => (string) ($node['type'] ?? ''),
            'branch' => $branch,
            'items' => array_values($items),
        ];
        $context[self::KEY]['current_input_items'] = array_values($items);
        $context[self::KEY]['last_node_id'] = $nodeId;
        return $context;
    }

    /** @param array<string,mixed> $context */
    public static function nodeName(array $context, string $nodeId): string
    {
        return (string) ($context[self::KEY]['node_names'][$nodeId] ?? $nodeId);
    }

    /** @param array<string,mixed> $context */
    public static function nodeIdByName(array $context, string $name): ?string
    {
        $normalizedName = function_exists('mb_strtolower')
            ? mb_strtolower($name, 'UTF-8')
            : strtolower($name);
        foreach ((array) ($context[self::KEY]['node_names'] ?? []) as $nodeId => $nodeName) {
            $normalizedNodeName = function_exists('mb_strtolower')
                ? mb_strtolower((string) $nodeName, 'UTF-8')
                : strtolower((string) $nodeName);
            if (hash_equals($normalizedNodeName, $normalizedName)) {
                return (string) $nodeId;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $context */
    public static function lastNodeId(array $context): ?string
    {
        $value = $context[self::KEY]['last_node_id'] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }
}
