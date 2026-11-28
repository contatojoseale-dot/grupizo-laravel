<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Clients\ClientContext;
use App\Domain\Clients\ClientOnboarding;
use App\Domain\Dashboard\DashboardOverview;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DashboardController extends Controller
{
    public function index(Request $request, ClientContext $clientContext, DashboardOverview $dashboard): View|StreamedResponse
    {
        $user = $request->user();
        $appName = (string) config('app.name', 'Grupizo');

        $displayName = $appName;
        $activeClient = null;
        if ($user instanceof User) {
            $candidate = $user->profile_type === 'pj'
                ? trim((string) ($user->company_name ?? ''))
                : trim((string) ($user->first_name ?? ''));
            $displayName = $candidate !== '' ? $candidate : $user->email;
            $activeClient = $clientContext->current((int) $user->id, $request);
        }

        $onboarding = $activeClient !== null
            ? ClientOnboarding::forClient($activeClient['id'])
            : ClientOnboarding::fromCounts(0, 0, 0);

        $overview = $activeClient !== null && $user instanceof User && $onboarding['currentStep'] === null
            ? $dashboard->load($activeClient['id'], (int) $user->id, $request->query())
            : null;
        if ($request->query('export') === 'csv' && $overview !== null && $overview['analytics'] !== null) {
            return $this->export($overview['analytics']['days']);
        }

        return view('dashboard', [
            'pageTitle' => __('dashboard.title'),
            'activePage' => 'Dashboard',
            'displayName' => $displayName,
            'overview' => $overview,
            'onboarding' => $onboarding,
            'flashSuccess' => $request->session()->get('success'),
        ]);
    }

    /** @param list<array{date: string, add: int, remove: int}> $days */
    private function export(array $days): StreamedResponse
    {
        return response()->streamDownload(static function () use ($days): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                __('dashboard.operational.csv.date'),
                __('dashboard.operational.metrics.entries'),
                __('dashboard.operational.metrics.exits'),
                __('dashboard.operational.chart.members'),
            ], escape: '');
            foreach ($days as $day) {
                fputcsv($output, [$day['date'], $day['add'], $day['remove'], ''], escape: '');
            }
            fputcsv($output, [], escape: '');
            fputcsv($output, ['#', __('dashboard.operational.metrics.evasion_help')], escape: '');
            fputcsv($output, ['#', __('dashboard.operational.chart.history_unavailable')], escape: '');
            fclose($output);
        }, 'grupizo-dashboard.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
