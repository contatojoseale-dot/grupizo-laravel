<?php

declare(strict_types=1);

namespace App\Domain\Domains;

use App\Domain\Accounts\AccountService;
use App\Domain\Clients\ClientService;
use App\Domain\Security\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use RuntimeException;
use Throwable;

final class CustomDomainService
{
    public function __construct(
        private readonly CustomHostnameProviderInterface $provider,
        private readonly CustomDomainRepository $repository,
        private readonly AccountService $accounts,
        private readonly ClientService $clients,
        private readonly AuditLogger $audit,
    ) {
    }

    public static function cnameTarget(): string
    {
        $configured = trim((string) config('grupizo.domains.campaign_cname_target', ''));
        if ($configured !== '') {
            return strtolower($configured);
        }

        $host = (string) (parse_url((string) config('app.url', 'http://localhost:8080'), PHP_URL_HOST) ?? 'localhost');

        return strtolower(trim($host));
    }

    public static function defaultCampaignHostname(): string
    {
        $configured = trim((string) config('grupizo.domains.campaign_default_host', ''));
        if ($configured !== '') {
            return strtolower($configured);
        }

        $host = (string) (parse_url((string) config('app.url', 'http://localhost:8080'), PHP_URL_HOST) ?? 'localhost');

        return strtolower(trim($host));
    }

    public static function normalizeHostname(string $value): string
    {
        $hostname = strtolower(rtrim(trim($value), '.'));
        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7E]/', $hostname) === 1) {
            $ascii = idn_to_ascii($hostname, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii)) {
                $hostname = strtolower($ascii);
            }
        }

        if (
            strlen($hostname) > 253
            || preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $hostname) !== 1
        ) {
            throw new LogicException((string) __('settings.domains.errors.hostname_invalid'));
        }

        $reserved = [
            parse_url((string) config('app.url', 'http://localhost:8080'), PHP_URL_HOST),
            config('grupizo.domains.app_domain', ''),
            config('grupizo.domains.cloudflare_saas_fallback_origin', ''),
            config('grupizo.domains.campaign_cname_target', ''),
            config('grupizo.domains.campaign_default_host', ''),
        ];

        foreach ($reserved as $candidate) {
            $normalizedCandidate = is_scalar($candidate) ? strtolower(trim((string) $candidate)) : '';
            if ($normalizedCandidate !== '' && hash_equals($normalizedCandidate, $hostname)) {
                throw new LogicException((string) __('settings.domains.errors.reserved'));
            }
        }

        return $hostname;
    }

    /**
     * @return array<string, mixed>
     */
    public function register(int $userId, int $clientId, string $rawHostname): array
    {
        $membership = $this->accounts->membershipForUser($userId);
        if ($membership === null || $membership['role'] !== 'owner' || $membership['status'] !== 'active') {
            throw new LogicException((string) __('settings.domains.errors.owner_only'));
        }

        $client = $this->clients->findAccessible($clientId, $userId);
        if ($client === null || $client['user_id'] !== $membership['owner_user_id']) {
            throw new LogicException((string) __('settings.domains.errors.client_not_found'));
        }

        $hostname = self::normalizeHostname($rawHostname);
        $primary = $this->repository->primaryForClient($clientId);

        if ($primary !== null && hash_equals((string) $primary['hostname'], $hostname)) {
            return $this->provisionOrRefresh($primary, $userId);
        }

        if ($primary !== null && ($primary['status'] ?? '') !== 'active') {
            throw new LogicException((string) __('settings.domains.errors.change_pending'));
        }

        if ($primary !== null) {
            $existingReplacement = $this->repository->replacementForPrimary((int) $primary['id']);
            if ($existingReplacement !== null) {
                throw new LogicException((string) __('settings.domains.errors.change_in_progress'));
            }
        }

        try {
            $id = $this->repository->insert(
                $membership['organization_id'],
                $clientId,
                $userId,
                $hostname,
                $primary === null,
                $primary !== null ? (int) $primary['id'] : null
            );
        } catch (UniqueConstraintViolationException) {
            throw new LogicException((string) __('settings.domains.errors.in_use'));
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() === '23505') {
                throw new LogicException((string) __('settings.domains.errors.in_use'));
            }

            throw $exception;
        }

        $row = $this->repository->byId($id);
        if ($row === null) {
            throw new RuntimeException((string) __('settings.domains.errors.save_failed'));
        }

        $this->audit->record('custom_domain_requested', $userId, [
            'client_id' => $clientId,
            'hostname' => $hostname,
            'resource_type' => 'custom_domain',
        ]);

        return $this->provisionOrRefresh($row, $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function refreshOwned(int $id, int $userId): array
    {
        $row = $this->repository->ownedById($id, $userId);
        if ($row === null) {
            throw new LogicException((string) __('settings.domains.errors.not_found'));
        }

        return $this->provisionOrRefresh($row, $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function refreshSystem(int $id): array
    {
        $row = $this->repository->byId($id);
        if ($row === null) {
            throw new LogicException((string) __('settings.domains.errors.not_found'));
        }

        return $this->provisionOrRefresh($row, null);
    }

    public function removeOwned(int $id, int $userId): void
    {
        $row = $this->repository->ownedById($id, $userId);
        if ($row === null) {
            throw new LogicException((string) __('settings.domains.errors.not_found'));
        }

        if ((bool) ($row['is_primary'] ?? false) && $this->repository->replacementForPrimary((int) $row['id']) !== null) {
            throw new LogicException((string) __('settings.domains.errors.cancel_change_first'));
        }

        $providerId = trim((string) ($row['provider_hostname_id'] ?? ''));
        if ($providerId !== '') {
            $this->provider->remove($providerId);
        }

        $this->repository->movePrimaryLinksToHostname((int) $row['client_id'], self::defaultCampaignHostname());
        $this->repository->retireLinksForHostname((int) $row['client_id'], (string) $row['hostname']);
        $this->repository->softRemove((int) $row['id']);

        $this->audit->record('custom_domain_removed', $userId, [
            'client_id' => (int) $row['client_id'],
            'hostname' => (string) $row['hostname'],
            'resource_type' => 'custom_domain',
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function provisionOrRefresh(array $row, ?int $userId): array
    {
        $previousStatus = (string) ($row['status'] ?? '');

        try {
            $providerId = trim((string) ($row['provider_hostname_id'] ?? ''));
            if ($providerId === '') {
                $provider = $this->provider->create((string) $row['hostname']);
                $this->repository->attachProvider((int) $row['id'], $provider);
            } else {
                $provider = $this->provider->details($providerId);
                $this->repository->updateProviderState((int) $row['id'], $provider);
            }

            $updated = $this->repository->byId((int) $row['id']);
            if ($updated === null) {
                throw new RuntimeException((string) __('settings.domains.errors.unavailable'));
            }

            if (($updated['status'] ?? '') === 'active' && !(bool) ($updated['is_primary'] ?? false)) {
                $old = $this->repository->promoteReplacement((int) $updated['id']);
                if ($old !== null) {
                    $oldProviderId = trim((string) ($old['provider_hostname_id'] ?? ''));
                    if ($oldProviderId !== '') {
                        try {
                            $this->provider->remove($oldProviderId);
                        } catch (Throwable) {
                            // Keep local promotion committed even if remote cleanup is retried later.
                        }
                    }
                    $this->repository->softRemove((int) $old['id']);
                    $this->repository->retireLinksForHostname((int) $old['client_id'], (string) $old['hostname']);
                    $this->audit->record('custom_domain_replaced', $userId, [
                        'client_id' => (int) $updated['client_id'],
                        'hostname' => (string) $updated['hostname'],
                        'resource_type' => 'custom_domain',
                    ]);
                }
            } elseif (($updated['status'] ?? '') === 'active' && $previousStatus !== 'active') {
                $this->repository->movePrimaryLinksToHostname((int) $updated['client_id'], (string) $updated['hostname']);
                $this->audit->record('custom_domain_activated', $userId, [
                    'client_id' => (int) $updated['client_id'],
                    'hostname' => (string) $updated['hostname'],
                    'resource_type' => 'custom_domain',
                ]);
            }

            return $this->repository->byId((int) $updated['id']) ?? $updated;
        } catch (Throwable $exception) {
            $this->repository->markCheckFailure((int) $row['id'], $exception->getMessage(), $previousStatus === 'active');
            $this->audit->record('custom_domain_verification_failed', $userId, [
                'client_id' => (int) $row['client_id'],
                'hostname' => (string) $row['hostname'],
                'status' => 'failed',
                'resource_type' => 'custom_domain',
            ]);

            if ($exception instanceof LogicException) {
                throw $exception;
            }

            throw new LogicException((string) __('settings.domains.errors.validation_failed') . ' ' . $exception->getMessage());
        }
    }
}
