<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type Campaign array{id: int, name: string}
 * @phpstan-type Day array{date: string, add: int, remove: int}
 * @phpstan-type Analytics array{days: list<Day>, entrances: int, exits: int, net: int, evasion: float}
 */
final class DashboardOverview
{
    /**
     * @param array<string, mixed> $input
     * @return array{campaigns: list<Campaign>, selected: Campaign|null, period: DashboardPeriod, analytics: Analytics|null}
     */
    public function load(int $clientId, int $userId, array $input): array
    {
        $campaigns = $this->campaigns($clientId, $userId)->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->orderByDesc('id')->get(['id', 'name'])
            ->map(static fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])->all();
        $requested = filter_var($input['campaign'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $selected = $campaigns[0] ?? null;
        foreach ($campaigns as $campaign) {
            if ($campaign['id'] === $requested) {
                $selected = $campaign;
                break;
            }
        }

        $period = DashboardPeriod::forUser($userId, $input);
        $analytics = $selected === null ? null : $this->analytics($selected['id'], $clientId, $userId, $period);

        return ['campaigns' => $campaigns, 'selected' => $selected, 'period' => $period, 'analytics' => $analytics];
    }

    private function campaigns(int $clientId, int $userId): Builder
    {
        return DB::table('campaigns')->where('client_id', $clientId)
            ->whereIn('client_id', DB::table('effective_client_access')->select('client_id')->where('user_id', $userId));
    }

    /** @return Analytics */
    private function analytics(int $campaignId, int $clientId, int $userId, DashboardPeriod $period): array
    {
        $communities = DB::table('campaign_community_instances')
            ->where('campaign_id', $campaignId)
            ->whereIn('campaign_id', $this->campaigns($clientId, $userId)->select('id'))
            ->whereIn('status', ['active', 'full']);
        [$from, $to] = $period->utcBounds();
        $offset = DB::getDriverName() === 'pgsql' ? '+00:00' : '';
        $events = DB::table('campaign_community_member_events')
            ->where('campaign_id', $campaignId)
            ->whereIn('community_instance_id', (clone $communities)->select('id'))
            ->whereIn('event_type', ['add', 'remove'])
            ->where('occurred_at', '>=', $from . $offset)
            ->where('occurred_at', '<', $to . $offset);
        $counts = $this->dailyCounts($events, $period->start->getTimezone());

        $days = [];
        $entrances = 0;
        $exits = 0;
        for ($day = $period->start; $day <= $period->end; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $add = $counts[$date]['add'] ?? 0;
            $remove = $counts[$date]['remove'] ?? 0;
            $days[] = ['date' => $date, 'add' => $add, 'remove' => $remove];
            $entrances += $add;
            $exits += $remove;
        }
        $evasionBase = (int) $communities->sum('member_count') + $exits;

        return [
            'days' => $days,
            'entrances' => $entrances,
            'exits' => $exits,
            'net' => $entrances - $exits,
            'evasion' => $evasionBase > 0 ? 100 * $exits / $evasionBase : 0.0,
        ];
    }

    /** @return array<string, array<string, int>> */
    private function dailyCounts(Builder $events, DateTimeZone $timezone): array
    {
        $counts = [];
        if (DB::getDriverName() === 'pgsql') {
            $rows = $events->selectRaw(
                'DATE(occurred_at AT TIME ZONE ?) AS event_day, event_type, COUNT(*) AS total',
                [$timezone->getName()],
            )->groupBy('event_day', 'event_type')->get();
            foreach ($rows as $row) {
                $counts[(string) $row->event_day][(string) $row->event_type] = (int) $row->total;
            }

            return $counts;
        }

        $utc = new DateTimeZone('UTC');
        foreach ($events->select('occurred_at', 'event_type')->cursor() as $row) {
            $date = (new DateTimeImmutable((string) $row->occurred_at, $utc))->setTimezone($timezone)->format('Y-m-d');
            $type = (string) $row->event_type;
            $counts[$date][$type] = ($counts[$date][$type] ?? 0) + 1;
        }

        return $counts;
    }
}
