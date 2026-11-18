<?php

declare(strict_types=1);

/**
 * Verifies that line coverage in Clover XML meets the minimum percentage threshold.
 */
$rawArgs = $_SERVER['argv'] ?? [];
$args = is_array($rawArgs) ? array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $rawArgs)) : [];

$cloverPath = $args[1] ?? '';
$minimumPercent = isset($args[2]) && is_numeric($args[2]) ? (float) $args[2] : 50.0;

if ($cloverPath === '' || !is_file($cloverPath)) {
    fwrite(STDERR, "Arquivo Clover não encontrado: {$cloverPath}\n");
    exit(1);
}

$xml = simplexml_load_file($cloverPath);
if ($xml === false || !isset($xml->project->metrics)) {
    fwrite(STDERR, "Relatório Clover inválido: {$cloverPath}\n");
    exit(1);
}

$metrics = $xml->project->metrics;
$statements = (int) ($metrics['statements'] ?? 0);
$covered = (int) ($metrics['coveredstatements'] ?? 0);

if ($statements <= 0) {
    fwrite(STDERR, "Nenhuma linha executável medida em app/.\n");
    exit(1);
}

$percent = ($covered / $statements) * 100.0;
fwrite(STDOUT, sprintf("Cobertura de linhas de app/: %.2f%% (%d/%d) — mínimo exigido: %.2f%%\n", $percent, $covered, $statements, $minimumPercent));

if ($percent + 1e-9 < $minimumPercent) {
    fwrite(STDERR, sprintf("Cobertura abaixo do mínimo de %.2f%%.\n", $minimumPercent));
    exit(1);
}
