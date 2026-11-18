<?php

declare(strict_types=1);

final class ClientOnboarding
{
    /** @return array{currentStep: ?int, steps: array<int, string>, hero: string} */
    public static function fromCounts(int $accounts, int $connectedAccounts, int $campaigns): array
    {
        $complete = [1 => $accounts > 0, 2 => $connectedAccounts > 0, 3 => $campaigns > 0];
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

        return ['currentStep' => $currentStep, 'steps' => $steps, 'hero' => $currentStep === null ? 'complete' : 'step' . $currentStep];
    }

    /** @return array{currentStep: ?int, steps: array<int, string>, hero: string} */
    public static function forClient(int $clientId, int $userId): array
    {
        $accounts = WhatsAppConnectionSynchronizer::synchronize(
            WhatsAppAccountRepository::allForClientOwned($clientId, $userId)
        );
        $campaigns = CampaignRepository::summaryForUser($userId, $clientId);
        return self::fromAccounts($accounts, $campaigns['total']);
    }

    /**
     * @param list<array<string, mixed>> $accounts
     * @return array{currentStep: ?int, steps: array<int, string>, hero: string}
     */
    public static function fromAccounts(array $accounts, int $campaigns): array
    {
        $everConnected = 0;
        foreach ($accounts as $account) {
            if (($account['connection_status'] ?? null) === 'connected' || !empty($account['connected_at'])) {
                ++$everConnected;
            }
        }
        return self::fromCounts(count($accounts), $everConnected, $campaigns);
    }
}
