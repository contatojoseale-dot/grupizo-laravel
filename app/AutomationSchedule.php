<?php

declare(strict_types=1);

/** Agenda workflows por expressões cron de cinco campos, sem processo preso. */
final class AutomationSchedule
{
    public static function enqueueDue(?DateTimeImmutable $utcNow = null): int
    {
        $utcNow ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $statement = Database::connection()->query(
            "SELECT id, client_id, created_by, published_workflow_json FROM automations WHERE status = 'active' AND trigger_type = 'schedule' AND published_workflow_json IS NOT NULL"
        );
        $queued = 0;
        foreach ($statement->fetchAll() as $automation) {
            try {
                $workflow = AutomationWorkflow::decode((string) $automation['published_workflow_json'], true);
                $config = (array) (AutomationWorkflow::trigger($workflow)['config'] ?? []);
                $timezoneName = (string) ($config['timezone'] ?? 'America/Sao_Paulo');
                $timezone = new DateTimeZone($timezoneName);
                $local = $utcNow->setTimezone($timezone);
                $cron = trim((string) ($config['cron'] ?? '0 9 * * *'));
                if (!self::matches($cron, $local)) {
                    continue;
                }
                $minuteKey = $utcNow->format('YmdHi');
                $queued += AutomationEventBus::publish(
                    (int) $automation['client_id'],
                    'schedule',
                    ['scheduled_at' => $local->format(DATE_ATOM), 'timezone' => $timezoneName, 'cron' => $cron],
                    'schedule:' . (int) $automation['id'] . ':' . $minuteKey,
                    'schedule:' . (int) $automation['id'],
                    (int) $automation['id'],
                );
            } catch (Throwable $exception) {
                error_log('Falha ao avaliar agenda da automação ' . (int) $automation['id'] . ': ' . $exception->getMessage());
            }
        }
        return $queued;
    }

    public static function matches(string $expression, DateTimeImmutable $time): bool
    {
        $fields = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($fields) !== 5) {
            throw new LogicException('Use uma expressão cron com cinco campos.');
        }
        $values = [(int) $time->format('i'), (int) $time->format('G'), (int) $time->format('j'), (int) $time->format('n'), (int) $time->format('w')];
        $ranges = [[0,59],[0,23],[1,31],[1,12],[0,6]];
        foreach ($fields as $index => $field) {
            if (!self::fieldMatches($field, $values[$index], $ranges[$index][0], $ranges[$index][1])) {
                return false;
            }
        }
        return true;
    }

    private static function fieldMatches(string $field, int $value, int $minimum, int $maximum): bool
    {
        foreach (explode(',', $field) as $part) {
            if (preg_match('/^(\*|\d+)(?:-(\d+))?(?:\/(\d+))?$/', $part, $match) !== 1) {
                throw new LogicException('A expressão cron possui um campo inválido.');
            }
            $start = $match[1] === '*' ? $minimum : (int) $match[1];
            $end = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : ($match[1] === '*' ? $maximum : $start);
            $step = isset($match[3]) && $match[3] !== '' ? (int) $match[3] : 1;
            if ($start < $minimum || $end > $maximum || $start > $end || $step < 1 || $step > $maximum + 1) {
                throw new LogicException('A expressão cron está fora do intervalo permitido.');
            }
            if ($value >= $start && $value <= $end && (($value - $start) % $step) === 0) {
                return true;
            }
        }
        return false;
    }
}
