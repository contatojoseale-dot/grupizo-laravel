<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

/**
 * Keeps persisted WhatsApp account statuses aligned with the live Node connector
 * without turning transient network outages or authenticated socket reconnects
 * into false disconnections across the product.
 */
final class WhatsAppConnectionSynchronizer
{
    public function __construct(
        private readonly WhatsAppAccountRepository $accounts,
        private readonly WhatsAppConnector $connector,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $accounts
     * @return list<array<string, mixed>>
     */
    public function synchronize(array $accounts): array
    {
        if ($accounts === []) {
            return [];
        }

        $connectionIds = [];
        foreach ($accounts as $account) {
            $connectionId = is_string($account['connection_id'] ?? null) ? $account['connection_id'] : '';
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) === 1) {
                $connectionIds[] = $connectionId;
            }
        }

        $liveStatuses = $this->connector->connectionStatuses($connectionIds);
        if (!is_array($liveStatuses)) {
            // An unreachable connector process does not prove WhatsApp logged out.
            return $accounts;
        }

        return $this->synchronizeKnownStatuses($accounts, $liveStatuses);
    }

    /**
     * Applies a valid batch status response. Any requested connection missing from the
     * connector's response does not exist in the running connector process (e.g. restored DB
     * without WhatsApp auth files) and must not remain marked "connected".
     *
     * @param list<array<string, mixed>> $accounts
     * @param array<string, array<string, mixed>> $liveStatuses
     * @return list<array<string, mixed>>
     */
    public function synchronizeKnownStatuses(array $accounts, array $liveStatuses): array
    {
        foreach ($accounts as &$account) {
            $connectionId = (string) ($account['connection_id'] ?? '');
            $live = $liveStatuses[$connectionId] ?? null;
            if (!is_array($live)) {
                if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) !== 1) {
                    continue;
                }
                $live = ['status' => 'disconnected', 'authenticated' => false];
            }
            $account = $this->synchronizeAccount($account, $live);
        }
        unset($account);

        return $accounts;
    }

    /**
     * Persists an explicit connector status without turning an authenticated Baileys
     * socket recovery ("connecting" + authenticated=true) into a disconnection.
     *
     * @param array<string, mixed> $account
     * @param array<string, mixed> $live
     * @return array<string, mixed>
     */
    public function synchronizeAccount(array $account, array $live): array
    {
        $liveStatus = is_string($live['status'] ?? null) ? $live['status'] : '';
        if (!in_array($liveStatus, WhatsAppAccountRepository::STATUSES, true)) {
            return $account;
        }

        $storedStatus = (string) ($account['connection_status'] ?? 'registered');
        $authenticated = ($live['authenticated'] ?? false) === true;
        $effectiveStatus = $liveStatus;

        if ($liveStatus === 'connecting' && $authenticated && $storedStatus === 'connected') {
            $effectiveStatus = 'connected';
        }

        $phoneNumber = is_string($live['phoneNumber'] ?? null) && trim($live['phoneNumber']) !== ''
            ? trim($live['phoneNumber'])
            : null;
        $storedPhone = is_string($account['phone_number'] ?? null) ? $account['phone_number'] : '';

        if ($effectiveStatus !== $storedStatus || ($phoneNumber !== null && $phoneNumber !== $storedPhone)) {
            $this->accounts->updateStatus((int) $account['id'], $effectiveStatus, $phoneNumber);
        }

        $account['connection_status'] = $effectiveStatus;
        if ($phoneNumber !== null) {
            $account['phone_number'] = $phoneNumber;
        }

        return $account;
    }
}
