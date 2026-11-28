<?php

declare(strict_types=1);

namespace App\Domain\Domains;

use App\Domain\Accounts\AccountService;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

final class CustomDomainRepository
{
    public function __construct(
        private readonly AccountService $accounts,
    ) {
    }

    /**
     * @return list<array{
     *     id: int,
     *     name: string,
     *     domain_id: ?int,
     *     hostname: ?string,
     *     provider_hostname_id: ?string,
     *     domain_status: ?string,
     *     ssl_status: ?string,
     *     verification_data: ?string,
     *     provider_error_message: ?string,
     *     last_checked_at: ?string,
     *     verified_at: ?string,
     *     replacement_id: ?int,
     *     replacement_hostname: ?string,
     *     replacement_status: ?string,
     *     replacement_ssl_status: ?string
     * }>
     */
    public function clientsForOwner(int $userId): array
    {
        $membership = $this->accounts->membershipForUser($userId);
        if ($membership === null || $membership['role'] !== 'owner' || $membership['status'] !== 'active') {
            return [];
        }

        $rows = DB::table('clients')
            ->leftJoin('client_custom_domains as primary_domain', static function (JoinClause $join): void {
                $join->on('primary_domain.client_id', '=', 'clients.id')
                    ->where('primary_domain.is_primary', '=', true)
                    ->whereNull('primary_domain.deleted_at');
            })
            ->leftJoin('client_custom_domains as replacement', static function (JoinClause $join): void {
                $join->on('replacement.replaces_domain_id', '=', 'primary_domain.id')
                    ->where('replacement.is_primary', '=', false)
                    ->whereNull('replacement.deleted_at');
            })
            ->where('clients.user_id', $membership['owner_user_id'])
            ->orderBy('clients.created_at')
            ->orderBy('clients.id')
            ->get([
                'clients.id',
                'clients.name',
                'primary_domain.id as domain_id',
                'primary_domain.hostname',
                'primary_domain.provider_hostname_id',
                'primary_domain.status as domain_status',
                'primary_domain.ssl_status',
                'primary_domain.verification_data',
                'primary_domain.provider_error_message',
                'primary_domain.last_checked_at',
                'primary_domain.verified_at',
                'replacement.id as replacement_id',
                'replacement.hostname as replacement_hostname',
                'replacement.status as replacement_status',
                'replacement.ssl_status as replacement_ssl_status',
            ]);

        $clients = [];
        foreach ($rows as $row) {
            $clients[] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'domain_id' => $row->domain_id !== null ? (int) $row->domain_id : null,
                'hostname' => $row->hostname !== null ? (string) $row->hostname : null,
                'provider_hostname_id' => $row->provider_hostname_id !== null ? (string) $row->provider_hostname_id : null,
                'domain_status' => $row->domain_status !== null ? (string) $row->domain_status : null,
                'ssl_status' => $row->ssl_status !== null ? (string) $row->ssl_status : null,
                'verification_data' => $row->verification_data !== null ? (string) $row->verification_data : null,
                'provider_error_message' => $row->provider_error_message !== null ? (string) $row->provider_error_message : null,
                'last_checked_at' => $row->last_checked_at !== null ? (string) $row->last_checked_at : null,
                'verified_at' => $row->verified_at !== null ? (string) $row->verified_at : null,
                'replacement_id' => $row->replacement_id !== null ? (int) $row->replacement_id : null,
                'replacement_hostname' => $row->replacement_hostname !== null ? (string) $row->replacement_hostname : null,
                'replacement_status' => $row->replacement_status !== null ? (string) $row->replacement_status : null,
                'replacement_ssl_status' => $row->replacement_ssl_status !== null ? (string) $row->replacement_ssl_status : null,
            ];
        }

        return $clients;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function primaryForClient(int $clientId): ?array
    {
        $row = DB::table('client_custom_domains')
            ->where('client_id', $clientId)
            ->where('is_primary', true)
            ->whereNull('deleted_at')
            ->first();

        return $row !== null ? $this->normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function activeForClient(int $clientId): ?array
    {
        $row = DB::table('client_custom_domains')
            ->where('client_id', $clientId)
            ->where('is_primary', true)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->first();

        return $row !== null ? $this->normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function ownedById(int $id, int $userId): ?array
    {
        $row = DB::table('client_custom_domains')
            ->join('organizations', 'organizations.id', '=', 'client_custom_domains.organization_id')
            ->where('client_custom_domains.id', $id)
            ->where('organizations.owner_user_id', $userId)
            ->whereNull('client_custom_domains.deleted_at')
            ->first(['client_custom_domains.*']);

        return $row !== null ? $this->normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function byId(int $id): ?array
    {
        $row = DB::table('client_custom_domains')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first();

        return $row !== null ? $this->normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function replacementForPrimary(int $primaryId): ?array
    {
        $row = DB::table('client_custom_domains')
            ->where('replaces_domain_id', $primaryId)
            ->whereNull('deleted_at')
            ->first();

        return $row !== null ? $this->normalizeRow($row) : null;
    }

    public function insert(
        int $organizationId,
        int $clientId,
        int $userId,
        string $hostname,
        bool $primary,
        ?int $replacesId,
    ): int {
        $now = gmdate('Y-m-d H:i:s');

        return (int) DB::table('client_custom_domains')->insertGetId([
            'organization_id' => $organizationId,
            'client_id' => $clientId,
            'hostname' => $hostname,
            'provider' => 'cloudflare',
            'status' => 'provisioning',
            'is_primary' => $primary,
            'replaces_domain_id' => $replacesId,
            'check_attempts' => 0,
            'next_check_at' => $now,
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param array<string, mixed> $provider
     */
    public function attachProvider(int $id, array $provider): void
    {
        $providerId = trim((string) ($provider['id'] ?? ''));
        if ($providerId === '') {
            throw new RuntimeException((string) __('settings.domains.errors.provider_missing_id'));
        }

        $mapped = self::mapProviderState($provider);
        $now = gmdate('Y-m-d H:i:s');

        DB::table('client_custom_domains')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->update([
                'provider_hostname_id' => $providerId,
                'status' => $mapped['status'],
                'ssl_status' => $mapped['ssl_status'],
                'verification_data' => json_encode(self::verificationData($provider), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'provider_error_code' => null,
                'provider_error_message' => null,
                'next_check_at' => $now,
                'verified_at' => $mapped['status'] === 'active' ? $now : null,
                'updated_at' => $now,
            ]);
    }

    /**
     * @param array<string, mixed> $provider
     */
    public function updateProviderState(int $id, array $provider): string
    {
        $mapped = self::mapProviderState($provider);
        $delay = match ($mapped['status']) {
            'active' => 86400,
            'error' => 3600,
            default => 60,
        };

        $nowTimestamp = time();
        $now = gmdate('Y-m-d H:i:s', $nowTimestamp);
        $nextCheck = gmdate('Y-m-d H:i:s', $nowTimestamp + $delay);
        $existingVerifiedAt = DB::table('client_custom_domains')->where('id', $id)->value('verified_at');

        DB::table('client_custom_domains')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->update([
                'status' => $mapped['status'],
                'ssl_status' => $mapped['ssl_status'],
                'verification_data' => json_encode(self::verificationData($provider), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'provider_error_code' => $mapped['error_code'],
                'provider_error_message' => $mapped['error_message'],
                'check_attempts' => DB::raw('check_attempts + 1'),
                'last_checked_at' => $now,
                'next_check_at' => $nextCheck,
                'verified_at' => $mapped['status'] === 'active'
                    ? ($existingVerifiedAt ?: $now)
                    : $existingVerifiedAt,
                'updated_at' => $now,
            ]);

        return $mapped['status'];
    }

    public function markCheckFailure(int $id, string $message, bool $preserveActive): void
    {
        $currentStatus = (string) (DB::table('client_custom_domains')->where('id', $id)->value('status') ?? '');
        $nextStatus = $preserveActive && $currentStatus === 'active' ? 'active' : 'error';
        $nowTimestamp = time();

        DB::table('client_custom_domains')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->update([
                'status' => $nextStatus,
                'provider_error_message' => mb_substr($message, 0, 500, 'UTF-8'),
                'last_checked_at' => gmdate('Y-m-d H:i:s', $nowTimestamp),
                'next_check_at' => gmdate('Y-m-d H:i:s', $nowTimestamp + 600),
                'check_attempts' => DB::raw('check_attempts + 1'),
                'updated_at' => gmdate('Y-m-d H:i:s', $nowTimestamp),
            ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function dueForCheck(int $limit = 20): array
    {
        $clamped = max(1, min(100, $limit));
        $rows = DB::table('client_custom_domains')
            ->whereNull('deleted_at')
            ->whereNotNull('provider_hostname_id')
            ->whereIn('status', ['pending_dns', 'verifying', 'pending_ssl', 'active', 'error'])
            ->where('next_check_at', '<=', gmdate('Y-m-d H:i:s'))
            ->orderBy('next_check_at')
            ->orderBy('id')
            ->limit($clamped)
            ->get();

        $due = [];
        foreach ($rows as $row) {
            $due[] = $this->normalizeRow($row);
        }

        return $due;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function promoteReplacement(int $replacementId): ?array
    {
        return DB::transaction(function () use ($replacementId): ?array {
            $replacementQuery = DB::table('client_custom_domains')
                ->where('id', $replacementId)
                ->whereNull('deleted_at');
            if ($this->supportsForUpdate()) {
                $replacementQuery->lockForUpdate();
            }
            $newRow = $replacementQuery->first();

            if (
                $newRow === null
                || (string) $newRow->status !== 'active'
                || (bool) $newRow->is_primary
                || (int) ($newRow->replaces_domain_id ?? 0) < 1
            ) {
                return null;
            }

            $oldQuery = DB::table('client_custom_domains')
                ->where('id', (int) $newRow->replaces_domain_id)
                ->whereNull('deleted_at');
            if ($this->supportsForUpdate()) {
                $oldQuery->lockForUpdate();
            }
            $oldRow = $oldQuery->first();
            if ($oldRow === null) {
                return null;
            }

            $now = gmdate('Y-m-d H:i:s');
            DB::table('client_custom_domains')
                ->where('id', (int) $oldRow->id)
                ->update([
                    'is_primary' => false,
                    'status' => 'removing',
                    'updated_at' => $now,
                ]);
            DB::table('client_custom_domains')
                ->where('id', $replacementId)
                ->update([
                    'is_primary' => true,
                    'replaces_domain_id' => null,
                    'updated_at' => $now,
                ]);

            $this->migrateLinksBetweenHostnames(
                (int) $newRow->client_id,
                (string) $oldRow->hostname,
                (string) $newRow->hostname
            );

            return $this->normalizeRow($oldRow);
        });
    }

    public function softRemove(int $id): void
    {
        $now = gmdate('Y-m-d H:i:s');
        DB::table('client_custom_domains')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->update([
                'status' => 'removed',
                'is_primary' => false,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function retireLinksForHostname(int $clientId, string $hostname): void
    {
        $now = gmdate('Y-m-d H:i:s');
        DB::table('campaign_smart_links')
            ->where('client_id', $clientId)
            ->where('hostname', $hostname)
            ->where('status', '<>', 'retired')
            ->update([
                'status' => 'retired',
                'is_primary' => false,
                'retired_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function movePrimaryLinksToHostname(int $clientId, string $hostname): void
    {
        DB::transaction(function () use ($clientId, $hostname): void {
            $query = DB::table('campaign_smart_links')
                ->where('client_id', $clientId)
                ->where('hostname', '<>', $hostname)
                ->whereNotNull('campaign_id')
                ->where('is_primary', true)
                ->where('status', '<>', 'retired');

            if ($this->supportsForUpdate()) {
                $query->lockForUpdate();
            }

            $links = $query->get();
            $now = gmdate('Y-m-d H:i:s');

            foreach ($links as $link) {
                DB::table('campaign_smart_links')
                    ->where('id', (int) $link->id)
                    ->update([
                        'is_primary' => false,
                        'status' => 'retired',
                        'retired_at' => $now,
                        'updated_at' => $now,
                    ]);

                $slug = $this->availableReplacementSlug($hostname, (string) $link->slug, (int) $link->campaign_id);
                DB::table('campaign_smart_links')->insert([
                    'organization_id' => (int) $link->organization_id,
                    'client_id' => (int) $link->client_id,
                    'campaign_id' => (int) $link->campaign_id,
                    'hostname' => $hostname,
                    'slug' => $slug,
                    'status' => (string) $link->status,
                    'is_primary' => true,
                    'created_by' => $link->created_by !== null ? (int) $link->created_by : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    private function migrateLinksBetweenHostnames(int $clientId, string $oldHostname, string $newHostname): void
    {
        $query = DB::table('campaign_smart_links')
            ->where('client_id', $clientId)
            ->where('hostname', $oldHostname)
            ->whereNotNull('campaign_id')
            ->where('is_primary', true)
            ->where('status', '<>', 'retired');

        if ($this->supportsForUpdate()) {
            $query->lockForUpdate();
        }

        $links = $query->get();
        $now = gmdate('Y-m-d H:i:s');

        DB::table('campaign_smart_links')
            ->where('client_id', $clientId)
            ->where('hostname', $oldHostname)
            ->where('is_primary', true)
            ->where('status', '<>', 'retired')
            ->update([
                'is_primary' => false,
                'status' => 'retired',
                'retired_at' => $now,
                'updated_at' => $now,
            ]);

        foreach ($links as $link) {
            $slug = $this->availableReplacementSlug($newHostname, (string) $link->slug, (int) $link->campaign_id);
            DB::table('campaign_smart_links')->insert([
                'organization_id' => (int) $link->organization_id,
                'client_id' => (int) $link->client_id,
                'campaign_id' => (int) $link->campaign_id,
                'hostname' => $newHostname,
                'slug' => $slug,
                'status' => (string) $link->status,
                'is_primary' => true,
                'created_by' => $link->created_by !== null ? (int) $link->created_by : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function availableReplacementSlug(string $hostname, string $preferred, int $campaignId): string
    {
        $base = substr($preferred, 0, 64);
        $candidate = $base;
        $suffix = 1;

        while (true) {
            $occupied = DB::table('campaign_smart_links')
                ->where('hostname', $hostname)
                ->where('slug', $candidate)
                ->where('status', '<>', 'retired')
                ->exists();

            if (!$occupied) {
                return $candidate;
            }

            $suffixText = '-' . $campaignId . ($suffix > 1 ? '-' . $suffix : '');
            $candidate = rtrim(substr($base, 0, 64 - strlen($suffixText)), '-') . $suffixText;
            $suffix++;
        }
    }

    /**
     * @param array<string, mixed> $provider
     * @return array{status: string, ssl_status: ?string, error_code: ?string, error_message: ?string}
     */
    private static function mapProviderState(array $provider): array
    {
        $hostnameStatus = strtolower((string) ($provider['status'] ?? 'pending'));
        $ssl = is_array($provider['ssl'] ?? null) ? $provider['ssl'] : [];
        $sslStatus = strtolower((string) ($ssl['status'] ?? 'pending_validation'));
        $errors = is_array($provider['verification_errors'] ?? null) ? $provider['verification_errors'] : [];
        $errorMessage = $errors === [] ? null : mb_substr(implode(' ', array_map('strval', $errors)), 0, 500, 'UTF-8');

        $status = match (true) {
            $hostnameStatus === 'active' && $sslStatus === 'active' => 'active',
            in_array($hostnameStatus, ['blocked', 'moved', 'deleted'], true),
            in_array($sslStatus, ['validation_timed_out', 'expired'], true) => 'error',
            $hostnameStatus === 'active' => 'pending_ssl',
            $hostnameStatus === 'pending' || str_contains($hostnameStatus, 'validation') => 'pending_dns',
            default => 'verifying',
        };

        return [
            'status' => $status,
            'ssl_status' => $sslStatus !== '' ? $sslStatus : null,
            'error_code' => $status === 'error' ? $hostnameStatus : null,
            'error_message' => $errorMessage,
        ];
    }

    /**
     * @param array<string, mixed> $provider
     * @return array<string, mixed>
     */
    private static function verificationData(array $provider): array
    {
        $safe = [];
        foreach (['ownership_verification', 'ownership_verification_http'] as $key) {
            if (is_array($provider[$key] ?? null)) {
                $safe[$key] = $provider[$key];
            }
        }
        if (is_array($provider['ssl'] ?? null) && is_array($provider['ssl']['validation_records'] ?? null)) {
            $safe['ssl_validation_records'] = $provider['ssl']['validation_records'];
        }

        return $safe;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeRow(stdClass $row): array
    {
        /** @var array<string, mixed> $data */
        $data = (array) $row;
        $data['id'] = (int) ($data['id'] ?? 0);
        $data['organization_id'] = (int) ($data['organization_id'] ?? 0);
        $data['client_id'] = (int) ($data['client_id'] ?? 0);
        $data['is_primary'] = (bool) ($data['is_primary'] ?? false);

        return $data;
    }

    private function supportsForUpdate(): bool
    {
        return DB::connection()->getDriverName() !== 'sqlite';
    }
}
