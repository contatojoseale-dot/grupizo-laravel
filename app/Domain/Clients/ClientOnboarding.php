<?php

declare(strict_types=1);

namespace App\Domain\Clients;

use Illuminate\Support\Facades\DB;

final class ClientOnboarding
{
    /**
     * @return array{currentStep: ?int, steps: array<int, string>, hero: string}
     */
    public static function fromCounts(int $accounts, int $connectedAccounts, int $campaigns): array
    {
        $complete = [
            1 => $accounts > 0,
            2 => $connectedAccounts > 0,
            3 => $campaigns > 0,
        ];

        $currentStep = null;
        foreach ($complete as $number => $done) {
            if (!$done) {
                $currentStep = $number;
                break;
            }
        }

        $steps = [];
        foreach ($complete as $number => $done) {
            $steps[$number] = $done ? 'complete' : ($number === $currentStep ? 'current' : 'pending');
        }

        return [
            'currentStep' => $currentStep,
            'steps' => $steps,
            'hero' => $currentStep === null ? 'complete' : 'step' . $currentStep,
        ];
    }

    /**
     * @return array{currentStep: ?int, steps: array<int, string>, hero: string}
     */
    public static function forClient(int $clientId): array
    {
        $accounts = DB::table('whatsapp_accounts')
            ->where('client_id', $clientId)
            ->count();

        $everConnected = DB::table('whatsapp_accounts')
            ->where('client_id', $clientId)
            ->where(static function ($query): void {
                $query->where('connection_status', 'connected')
                    ->orWhereNotNull('connected_at');
            })
            ->count();

        $campaigns = DB::table('campaigns')
            ->where('client_id', $clientId)
            ->count();

        return self::fromCounts($accounts, $everConnected, $campaigns);
    }
}
