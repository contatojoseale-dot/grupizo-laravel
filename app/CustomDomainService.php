<?php

declare(strict_types=1);

final class CustomDomainService
{
    public function __construct(private readonly CustomHostnameProviderInterface $provider)
    {
    }

    public static function cloudflare(): self
    {
        return new self(new CloudflareCustomHostnameService());
    }

    public static function cnameTarget(): string
    {
        return strtolower(trim((string) (Config::get('CAMPAIGN_CNAME_TARGET', '') ?: parse_url(Config::appUrl(), PHP_URL_HOST))));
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
        if (strlen($hostname) > 253 || preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $hostname) !== 1) {
            throw new LogicException('Informe um domínio ou subdomínio válido, sem https:// ou caminhos.');
        }
        $reserved = [
            parse_url(Config::appUrl(), PHP_URL_HOST),
            Config::get('APP_DOMAIN', ''),
            Config::get('CLOUDFLARE_SAAS_FALLBACK_ORIGIN', ''),
            Config::get('CAMPAIGN_CNAME_TARGET', ''),
            Config::get('CAMPAIGN_DEFAULT_HOST', ''),
        ];
        foreach ($reserved as $candidate) {
            $candidate = strtolower(trim((string) $candidate));
            if ($candidate !== '' && hash_equals($candidate, $hostname)) {
                throw new LogicException('Este endereço é reservado pela Grupizo.');
            }
        }
        return $hostname;
    }

    /** @return array<string,mixed> */
    public function register(int $userId, int $clientId, string $rawHostname): array
    {
        $membership = AccountRepository::membershipForUser($userId);
        if (!is_array($membership) || ($membership['role'] ?? '') !== 'owner' || ($membership['status'] ?? '') !== 'active') {
            throw new LogicException('Somente o proprietário pode configurar domínios.');
        }
        $client = ClientRepository::findOwned($clientId, $userId);
        if (!is_array($client) || (int) ($client['user_id'] ?? 0) !== (int) $membership['owner_user_id']) {
            throw new LogicException('Cliente não encontrado nesta empresa.');
        }
        $hostname = self::normalizeHostname($rawHostname);
        $primary = CustomDomainRepository::primaryForClient($clientId);
        if (is_array($primary) && hash_equals((string) $primary['hostname'], $hostname)) {
            return $this->provisionOrRefresh($primary, $userId);
        }
        if (is_array($primary) && ($primary['status'] ?? '') !== 'active') {
            throw new LogicException('Remova ou conclua a configuração atual antes de informar outro domínio.');
        }
        if (is_array($primary)) {
            $existingReplacement = array_values(array_filter(
                CustomDomainRepository::clientsForOwner($userId),
                static fn (array $row): bool => (int) $row['id'] === $clientId && !empty($row['replacement_id'])
            ));
            if ($existingReplacement !== []) {
                throw new LogicException('Já existe uma alteração de domínio em andamento para este cliente.');
            }
        }

        try {
            $id = CustomDomainRepository::insert(
                (int) $membership['organization_id'],
                $clientId,
                $userId,
                $hostname,
                !is_array($primary),
                is_array($primary) ? (int) $primary['id'] : null,
            );
        } catch (Throwable $exception) {
            if (Database::isUniqueViolation($exception)) {
                throw new LogicException('Este domínio já está sendo usado em outro cliente.');
            }
            throw $exception;
        }
        $row = CustomDomainRepository::byId($id);
        if (!is_array($row)) {
            throw new RuntimeException('Não foi possível salvar o domínio.');
        }
        Audit::record('custom_domain_requested', $userId, ['client_id' => $clientId, 'hostname' => $hostname, 'resource_type' => 'custom_domain']);
        return $this->provisionOrRefresh($row, $userId);
    }

    /** @return array<string,mixed> */
    public function refreshOwned(int $id, int $userId): array
    {
        $row = CustomDomainRepository::ownedById($id, $userId);
        if (!is_array($row)) {
            throw new LogicException('Domínio não encontrado.');
        }
        return $this->provisionOrRefresh($row, $userId);
    }

    /** @return array<string,mixed> */
    public function refreshSystem(int $id): array
    {
        $row = CustomDomainRepository::byId($id);
        if (!is_array($row)) {
            throw new LogicException('Domínio não encontrado.');
        }
        return $this->provisionOrRefresh($row, null);
    }

    public function removeOwned(int $id, int $userId): void
    {
        $row = CustomDomainRepository::ownedById($id, $userId);
        if (!is_array($row)) {
            throw new LogicException('Domínio não encontrado.');
        }
        if ((int) ($row['is_primary'] ?? 0) === 1 && is_array(CustomDomainRepository::replacementForPrimary((int) $row['id']))) {
            throw new LogicException('Cancele primeiro a alteração de domínio que está em andamento.');
        }
        $providerId = trim((string) ($row['provider_hostname_id'] ?? ''));
        if ($providerId !== '') {
            $this->provider->remove($providerId);
        }
        CustomDomainRepository::movePrimaryLinksToHostname((int) $row['client_id'], CampaignSmartLinkRepository::defaultHostname());
        CustomDomainRepository::retireLinksForHostname((int) $row['client_id'], (string) $row['hostname']);
        CustomDomainRepository::softRemove((int) $row['id']);
        Audit::record('custom_domain_removed', $userId, ['client_id' => (int) $row['client_id'], 'hostname' => (string) $row['hostname'], 'resource_type' => 'custom_domain']);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function provisionOrRefresh(array $row, ?int $userId): array
    {
        $previousStatus = (string) ($row['status'] ?? '');
        try {
            $providerId = trim((string) ($row['provider_hostname_id'] ?? ''));
            if ($providerId === '') {
                $provider = $this->provider->create((string) $row['hostname']);
                CustomDomainRepository::attachProvider((int) $row['id'], $provider);
            } else {
                $provider = $this->provider->details($providerId);
                CustomDomainRepository::updateProviderState((int) $row['id'], $provider);
            }
            $updated = CustomDomainRepository::byId((int) $row['id']);
            if (!is_array($updated)) {
                throw new RuntimeException('O domínio não está mais disponível.');
            }
            if (($updated['status'] ?? '') === 'active' && (int) ($updated['is_primary'] ?? 0) !== 1) {
                $old = CustomDomainRepository::promoteReplacement((int) $updated['id']);
                if (is_array($old)) {
                    $oldProviderId = trim((string) ($old['provider_hostname_id'] ?? ''));
                    if ($oldProviderId !== '') {
                        try {
                            $this->provider->remove($oldProviderId);
                        } catch (Throwable) {
                        }
                    }
                    CustomDomainRepository::softRemove((int) $old['id']);
                    CustomDomainRepository::retireLinksForHostname((int) $old['client_id'], (string) $old['hostname']);
                    Audit::record('custom_domain_replaced', $userId, ['client_id' => (int) $updated['client_id'], 'hostname' => (string) $updated['hostname'], 'resource_type' => 'custom_domain']);
                }
            } elseif (($updated['status'] ?? '') === 'active' && $previousStatus !== 'active') {
                CustomDomainRepository::movePrimaryLinksToHostname((int) $updated['client_id'], (string) $updated['hostname']);
                Audit::record('custom_domain_activated', $userId, ['client_id' => (int) $updated['client_id'], 'hostname' => (string) $updated['hostname'], 'resource_type' => 'custom_domain']);
            }
            return CustomDomainRepository::byId((int) $updated['id']) ?: $updated;
        } catch (Throwable $exception) {
            CustomDomainRepository::markCheckFailure((int) $row['id'], $exception->getMessage(), $previousStatus === 'active');
            Audit::record('custom_domain_verification_failed', $userId, ['client_id' => (int) $row['client_id'], 'hostname' => (string) $row['hostname'], 'status' => 'failed', 'resource_type' => 'custom_domain']);
            if ($exception instanceof LogicException) {
                throw $exception;
            }
            throw new LogicException('Não foi possível validar o domínio agora. ' . $exception->getMessage());
        }
    }
}
