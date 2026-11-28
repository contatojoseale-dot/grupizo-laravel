<?php

declare(strict_types=1);

namespace App\Domain\Clients;

use Illuminate\Support\Facades\DB;

final class ClientOnboarding
{
    /**
     * @return array{currentStep: ?int, steps: array<int, string>, hero: string}
     */
    public static function fromCounts(
        int $accounts,
        int $connectedAccounts,
        int $campaigns,
        bool $previouslyConnected = false,
    ): array {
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

        $hero = match (true) {
            $currentStep === null => 'complete',
            $currentStep === 2 && $previouslyConnected => 'disconnected',
            default => 'step' . $currentStep,
        };

        return [
            'currentStep' => $currentStep,
            'steps' => $steps,
            'hero' => $hero,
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

        $connectedAccounts = DB::table('whatsapp_accounts')
            ->where('client_id', $clientId)
            ->where('connection_status', 'connected')
            ->count();

        $previouslyConnected = $connectedAccounts === 0 && DB::table('whatsapp_accounts')
            ->where('client_id', $clientId)
            ->whereNotNull('connected_at')
            ->exists();

        $campaigns = DB::table('campaigns')
            ->where('client_id', $clientId)
            ->count();

        return self::fromCounts($accounts, $connectedAccounts, $campaigns, $previouslyConnected);
    }
}
