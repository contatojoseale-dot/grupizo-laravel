<?php

declare(strict_types=1);

namespace App\Domain\Automations\WorkflowEngine;

use App\Domain\Automations\AutomationRepository;

/**
 * Resolvedor central de parâmetros. A gramática é deliberadamente limitada:
 * não utiliza eval/new Function e não possui acesso ao SO, PHP ou ambiente.
 */
final class ExpressionEngine
{
    /** @param array<string,mixed> $context */
    public function resolve(mixed $value, array $context, string $currentNodeId = '', int $itemIndex = 0): mixed
    {
        if (is_array($value)) {
            if (isset($value['mode']) && is_string($value['mode']) && in_array($value['mode'], ['fixed', 'expression', 'template'], true)) {
                return $this->resolveStructured($value, $context, $currentNodeId, $itemIndex);
            }
            if (isset($value['mode']) && (array_key_exists('expression', $value) || array_key_exists('parts', $value))) {
                throw new ExpressionResolutionException('O modo da expressão não é reconhecido.', ['nodeId' => $currentNodeId]);
            }
            $resolved = [];
            foreach ($value as $key => $child) {
                $resolved[$key] = $this->resolve($child, $context, $currentNodeId, $itemIndex);
            }
            return $resolved;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('/^\{\{\s*(.*?)\s*\}\}$/s', $value, $match) === 1) {
            return $this->evaluate(trim($match[1]), $context, $currentNodeId, $itemIndex);
        }
        return preg_replace_callback('/\{\{\s*(.*?)\s*\}\}/s', function (array $match) use ($context, $currentNodeId, $itemIndex): string {
            $resolved = $this->evaluate(trim((string) $match[1]), $context, $currentNodeId, $itemIndex);
            if ($resolved === null) {
                return '';
            }
            if (is_bool($resolved)) {
                return $resolved ? 'true' : 'false';
            }
            return is_scalar($resolved) ? (string) $resolved : app(AutomationRepository::class)->json($resolved);
        }, $value) ?? $value;
    }

    /**
     * @param array<string,mixed> $value
     * @param array<mixed> $context
     */
    private function resolveStructured(array $value, array $context, string $currentNodeId, int $itemIndex): mixed
    {
        return match ($value['mode']) {
            'fixed' => $value['value'] ?? null,
            'expression' => $this->resolveReference((array) ($value['expression'] ?? []), $context, $currentNodeId, $itemIndex),
            'template' => implode('', array_map(function (mixed $part) use ($context, $currentNodeId, $itemIndex): string {
                if (!is_array($part)) {
                    return '';
                }
                $resolved = ($part['type'] ?? '') === 'text'
                    ? $this->resolve((string) ($part['value'] ?? ''), $context, $currentNodeId, $itemIndex)
                    : $this->resolveReference($part, $context, $currentNodeId, $itemIndex);
                if ($resolved === null) {
                    return '';
                }
                return is_scalar($resolved) ? (string) $resolved : app(AutomationRepository::class)->json($resolved);
            }, (array) ($value['parts'] ?? []))),
            default => throw new ExpressionResolutionException('O modo da expressão não é reconhecido.', ['nodeId' => $currentNodeId]),
        };
    }

    /**
     * @param array<string,mixed> $reference
     * @param array<mixed> $context
     */
    public function resolveReference(array $reference, array $context, string $currentNodeId = '', int $itemIndex = 0): mixed
    {
        if (($reference['type'] ?? 'nodeReference') !== 'nodeReference') {
            throw new ExpressionResolutionException('A referência de variável é inválida.', ['nodeId' => $currentNodeId]);
        }
        $nodeId = (string) ($reference['nodeId'] ?? '');
        if ($nodeId === '') {
            throw new ExpressionResolutionException('A referência não informa o node de origem.', ['nodeId' => $currentNodeId]);
        }
        $items = ExecutionContext::nodeItems($context, $nodeId);
        if ($items === []) {
            throw new ExpressionResolutionException('Não há dados disponíveis para o node "' . ExecutionContext::nodeName($context, $nodeId) . '".', [
                'nodeId' => $currentNodeId, 'sourceNodeId' => $nodeId, 'accessor' => $reference['accessor'] ?? 'item',
            ]);
        }
        $accessor = (string) ($reference['accessor'] ?? 'item');
        if ($accessor === 'all') {
            $path = $this->normalizePath((array) ($reference['path'] ?? []));
            if ($path === []) {
                return $items;
            }
            return array_map(
                fn (array $item): mixed => $this->walk($item, $path, $currentNodeId, $nodeId, $accessor, $itemIndex),
                $items,
            );
        } else {
            $selectedIndex = match ($accessor) {
                'first' => 0,
                'last' => count($items) - 1,
                default => $this->linkedItemIndex($context, $nodeId, $itemIndex, count($items)),
            };
            $selected = $items[$selectedIndex] ?? null;
        }
        return $this->walk($selected, $this->normalizePath((array) ($reference['path'] ?? [])), $currentNodeId, $nodeId, $accessor, $itemIndex);
    }

    /** @param array<string,mixed> $context */
    private function evaluate(string $expression, array $context, string $currentNodeId, int $itemIndex): mixed
    {
        if ($expression === '') {
            throw new ExpressionResolutionException('A expressão está vazia.', ['nodeId' => $currentNodeId]);
        }
        if (preg_match('/^\$json(?<path>(?:\.[A-Za-z_][A-Za-z0-9_-]*|\[(?:\d+|["\'][^"\']+["\'])\])*)$/', $expression, $match) === 1) {
            $input = ExecutionContext::inputItems($context);
            $item = $input[$itemIndex] ?? $input[0] ?? null;
            return $this->walk($item, array_merge(['json'], $this->parsePath($match['path'])), $currentNodeId, ExecutionContext::lastNodeId($context), 'item', $itemIndex);
        }
        if (preg_match('/^\$input\.(first|last|all)\(\)(?<path>(?:\.[A-Za-z_][A-Za-z0-9_-]*|\[(?:\d+|["\'][^"\']+["\'])\])*)$/', $expression, $match) === 1) {
            $items = ExecutionContext::inputItems($context);
            $value = match ($match[1]) {
                'first' => $items[0] ?? null,
                'last' => $items === [] ? null : $items[count($items) - 1],
                default => $items,
            };
            return $this->walk($value, $this->parsePath($match['path']), $currentNodeId, ExecutionContext::lastNodeId($context), $match[1], $itemIndex);
        }
        if (preg_match('/^\$\(\s*(["\'])(.*?)\1\s*\)\.(item|first\(\)|last\(\)|all\(\))(?<path>(?:\.[A-Za-z_][A-Za-z0-9_-]*|\[(?:\d+|["\'][^"\']+["\'])\])*)$/', $expression, $match) === 1) {
            $nodeId = ExecutionContext::nodeIdByName($context, $match[2]);
            if ($nodeId === null) {
                throw new ExpressionResolutionException('O node "' . $match[2] . '" não foi encontrado.', ['nodeId' => $currentNodeId, 'sourceNodeName' => $match[2]]);
            }
            $accessor = str_replace('()', '', $match[3]);
            return $this->resolveReference(['type' => 'nodeReference', 'nodeId' => $nodeId, 'accessor' => $accessor, 'path' => $this->parsePath($match['path'])], $context, $currentNodeId, $itemIndex);
        }
        if (preg_match('/^\$node\[(["\'])([A-Za-z0-9_-]{1,64})\1\]\.(item|first\(\)|last\(\)|all\(\))(?<path>(?:\.[A-Za-z_][A-Za-z0-9_-]*|\[(?:\d+|["\'][^"\']+["\'])\])*)$/', $expression, $match) === 1) {
            return $this->resolveReference(['type' => 'nodeReference', 'nodeId' => $match[2], 'accessor' => str_replace('()', '', $match[3]), 'path' => $this->parsePath($match['path'])], $context, $currentNodeId, $itemIndex);
        }
        // Compatibilidade com os tokens antigos: event.*, contact.*, variables.* e steps.*.
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $expression) === 1) {
            return $this->walk($context, explode('.', $expression), $currentNodeId, null, 'legacy', $itemIndex, false);
        }
        $safeExpression = function_exists('mb_substr')
            ? mb_substr($expression, 0, 240, 'UTF-8')
            : substr($expression, 0, 240);
        throw new ExpressionResolutionException('A expressão utiliza uma sintaxe não permitida.', ['nodeId' => $currentNodeId, 'expression' => $safeExpression]);
    }

    /**
     * @param mixed $value
     * @param array<mixed> $path
     */
    private function walk(mixed $value, array $path, string $nodeId, ?string $sourceNodeId, string $accessor, int $itemIndex, bool $strict = true): mixed
    {
        $current = $value;
        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                if (!$strict) {
                    return null;
                }
                throw new ExpressionResolutionException('Não foi possível obter o campo "' . implode('.', array_map('strval', $path)) . '".', [
                    'nodeId' => $nodeId, 'sourceNodeId' => $sourceNodeId, 'path' => $path, 'missingSegment' => $segment,
                    'accessor' => $accessor, 'itemIndex' => $itemIndex,
                ]);
            }
            $current = $current[$segment];
        }
        return $current;
    }

    /** @return list<string|int> */
    private function parsePath(string $path): array
    {
        if ($path === '') {
            return [];
        }
        preg_match_all('/\.([A-Za-z_][A-Za-z0-9_-]*)|\[(\d+)|\[(["\'])(.*?)\3\]/', $path, $matches, PREG_SET_ORDER);
        $segments = [];
        foreach ($matches as $match) {
            if (($match[1] ?? '') !== '') {
                $segments[] = $match[1];
            } elseif (($match[2] ?? '') !== '') {
                $segments[] = (int) $match[2];
            } else {
                $segments[] = (string) ($match[4] ?? '');
            }
        }
        return $segments;
    }

    /**
     * @param list<mixed> $path
     * @return array<mixed>
     */
    private function normalizePath(array $path): array
    {
        $normalized = [];
        foreach ($path as $segment) {
            if (is_int($segment) || (is_string($segment) && ctype_digit($segment))) {
                $normalized[] = (int) $segment;
            } elseif (is_string($segment) && preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $segment) === 1) {
                $normalized[] = $segment;
            } else {
                throw new ExpressionResolutionException('O caminho da variável contém um segmento inválido.');
            }
        }
        return $normalized;
    }

    /** @param array<string,mixed> $context */
    private function linkedItemIndex(array $context, string $sourceNodeId, int $currentIndex, int $sourceCount): int
    {
        $current = ExecutionContext::inputItems($context)[$currentIndex] ?? null;
        $visited = [];
        while (is_array($current) && is_array($current['pairedItem'] ?? null)) {
            $paired = $current['pairedItem'];
            $pairedNodeId = (string) ($paired['nodeId'] ?? '');
            $pairedIndex = max(0, (int) ($paired['item'] ?? 0));
            if ($pairedNodeId === $sourceNodeId) {
                return max(0, min($sourceCount - 1, $pairedIndex));
            }
            if ($pairedNodeId === '' || isset($visited[$pairedNodeId . ':' . $pairedIndex])) {
                break;
            }
            $visited[$pairedNodeId . ':' . $pairedIndex] = true;
            $current = ExecutionContext::nodeItems($context, $pairedNodeId)[$pairedIndex] ?? null;
        }
        return max(0, min($sourceCount - 1, $currentIndex));
    }
}
