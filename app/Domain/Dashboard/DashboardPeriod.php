<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final readonly class DashboardPeriod
{
    private function __construct(
        public string $choice,
        public bool $invalid,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public DateTimeImmutable $today,
    ) {
    }

    /** @param array<string, mixed> $input */
    public static function forUser(int $userId, array $input): self
    {
        $configured = DB::table('user_settings')->where('user_id', $userId)->value('timezone');
        $zone = is_string($configured) && in_array($configured, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)
            ? $configured
            : 'America/Sao_Paulo';
        $timezone = new DateTimeZone($zone);
        $today = Date::now($timezone)->toDateTimeImmutable()->setTime(0, 0);
        $choice = $input['period'] ?? null;
        if ($choice === 'custom') {
            $from = self::localDate($input['from'] ?? null, $timezone);
            $to = self::localDate($input['to'] ?? null, $timezone);
            if ($from !== null && $to !== null && $from <= $to && $to <= $today && $from >= $today->modify('-365 days')) {
                return new self('custom', false, $from, $to, $today);
            }
        }

        $days = in_array($choice, ['7', '90'], true) ? (int) $choice : 30;

        return new self((string) $days, $choice === 'custom', $today->modify('-' . ($days - 1) . ' days'), $today, $today);
    }

    /** @return array{string, string} */
    public function utcBounds(): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            $this->start->setTimezone($utc)->format('Y-m-d H:i:s'),
            $this->end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    private static function localDate(mixed $value, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
