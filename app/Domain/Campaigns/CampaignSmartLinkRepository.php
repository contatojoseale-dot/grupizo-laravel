<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Accounts\AccountService;
use App\Domain\Domains\CustomDomainRepository;
use App\Domain\Security\AuditLogger;
use App\Support\LegacyDb;
use LogicException;
use Throwable;

final class CampaignSmartLinkRepository
{
    private const RESERVED_SLUGS = [
        'accept-invite', 'accounts', 'admin', 'api', 'assets', 'automation', 'automations', 'blacklist', 'campaign',
        'campaigns', 'client-context', 'configuracoes', 'contacts', 'dashboard', 'dev', 'forgot-password', 'groups',
        'health', 'integrations', 'join', 'locale', 'login', 'logout', 'mcp', 'numbers', 'oauth', 'privacy',
        'register', 'relatorios', 'reports', 'reset-password', 'robots', 'settings', 'storage', 'suporte', 'support',
        'tasks', 'termos', 'terms', 'theme', 'up', 'verify-email', 'whatsapp',
    ];

    public function normalizeSlug(string $value): string
    {
        $value = trim($value);
        $value = strtr($value, [
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Ç' => 'C', 'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
            'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
        ]);
        if (function_exists('transliterator_transliterate')) {
            $normalized = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $value);
            if (is_string($normalized)) {
                $value = $normalized;
            }
        } else {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if (is_string($ascii)) {
                $value = strtolower($ascii);
            }
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
        if (strlen($slug) < 2 || strlen($slug) > 64 || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/', $slug) !== 1) {
            throw new LogicException('Use de 2 a 64 caracteres: letras, números e hífens.');
        }
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            throw new LogicException('Este final de link é reservado. Escolha outro.');
        }
        return $slug;
    }

    public function hostnameForClient(int $clientId): string
    {
        $domain = app(CustomDomainRepository::class)->activeForClient($clientId);
        if (is_array($domain)) {
            return (string) $domain['hostname'];
        }
        return $this->defaultHostname();
    }

    public function defaultHostname(): string
    {
        return strtolower(trim((string) (config('grupizo.domains.campaign_default_host', '') ?: parse_url((string) config('app.url', ''), PHP_URL_HOST))));
    }

    /** @return array<string,mixed>|false */
    public function primaryForCampaign(int $campaignId): array|false
    {
        $statement = LegacyDb::connection()->prepare("SELECT * FROM campaign_smart_links WHERE campaign_id = :campaign_id AND is_primary = TRUE AND status <> 'retired' LIMIT 1");
        $statement->execute(['campaign_id' => $campaignId]);
        return $statement->fetch();
    }

    public function isAvailable(string $hostname, string $slug, ?int $campaignId = null): bool
    {
        $statement = LegacyDb::connection()->prepare("SELECT campaign_id, is_primary FROM campaign_smart_links WHERE hostname = :hostname AND slug = :slug AND status <> 'retired' LIMIT 1");
        $statement->execute(['hostname' => $hostname, 'slug' => $slug]);
        $existing = $statement->fetch();
        return !is_array($existing)
            || ($campaignId !== null
                && (int) $existing['campaign_id'] === $campaignId
                && (int) ($existing['is_primary'] ?? 0) === 1);
    }

    /**
     * @param array<string,mixed> $campaign
     * @return array<mixed>
     */
    public function save(int $userId, array $campaign, string $rawSlug, bool $recordAudit = true): array
    {
        $campaignId = (int) $campaign['id'];
        $clientId = (int) $campaign['client_id'];
        $slug = $this->normalizeSlug($rawSlug);
        $hostname = $this->hostnameForClient($clientId);
        $membership = app(AccountService::class)->membershipForUser($userId);
        if (!is_array($membership) || ($membership['status'] ?? '') !== 'active') {
            throw new LogicException('Acesso não autorizado.');
        }
        $access = app(CampaignRepository::class)->forUser($campaignId, $userId);
        if (!is_array($access) || (int) $access['client_id'] !== $clientId) {
            throw new LogicException('Campanha não encontrada.');
        }
        $pdo = LegacyDb::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            LegacyDb::begin();
        }
        try {
            $lock = $pdo->prepare('SELECT id FROM campaigns WHERE id = :campaign_id' . (LegacyDb::supportsForUpdate() ? ' FOR UPDATE' : ''));
            $lock->execute(['campaign_id' => $campaignId]);
            if ($lock->fetchColumn() === false) {
                throw new LogicException('Campanha não encontrada.');
            }
            if (!$this->isAvailable($hostname, $slug, $campaignId)) {
                throw new LogicException('Este link já está em uso. Escolha outro final.');
            }
            $current = $this->primaryForCampaign($campaignId);
            if (is_array($current) && hash_equals((string) $current['hostname'], $hostname) && hash_equals((string) $current['slug'], $slug)) {
                $pdo->prepare("UPDATE campaign_smart_links SET status = 'active' WHERE id = :id")->execute(['id' => (int) $current['id']]);
                if ($ownsTransaction) {
                    LegacyDb::commit();
                }
                return $this->primaryForCampaign($campaignId) ?: $current;
            }
            if (is_array($current)) {
                $pdo->prepare("UPDATE campaign_smart_links SET is_primary = FALSE, status = 'retired', retired_at = CURRENT_TIMESTAMP WHERE id = :id")
                    ->execute(['id' => (int) $current['id']]);
            }
            $insert = $pdo->prepare(
                'INSERT INTO campaign_smart_links (organization_id, client_id, campaign_id, hostname, slug, created_by) '
                . 'VALUES (:organization_id, :client_id, :campaign_id, :hostname, :slug, :created_by)'
            );
            $insert->execute([
                'organization_id' => (int) $membership['organization_id'],
                'client_id' => $clientId,
                'campaign_id' => $campaignId,
                'hostname' => $hostname,
                'slug' => $slug,
                'created_by' => $userId,
            ]);
            $id = LegacyDb::lastInsertId($pdo);
            if ($ownsTransaction) {
                LegacyDb::commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            if (LegacyDb::isUniqueViolation($exception)) {
                throw new LogicException('Este link já está em uso. Escolha outro final.');
            }
            throw $exception;
        }
        if ($recordAudit) {
            app(AuditLogger::class)->record('campaign_smart_link_updated', $userId, ['campaign_id' => $campaignId, 'hostname' => $hostname, 'slug' => $slug]);
        }
        $statement = $pdo->prepare('SELECT * FROM campaign_smart_links WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->fetch() ?: ['id' => $id, 'hostname' => $hostname, 'slug' => $slug, 'status' => 'active'];
    }

    /** @param array<mixed> $link */
    public function url(array $link): string
    {
        return 'https://' . (string) $link['hostname'] . '/' . (string) $link['slug'];
    }

    /** @return array<string,mixed>|false */
    public function publicTarget(string $hostname, string $slug): array|false
    {
        $defaultHost = $this->defaultHostname();
        $domainCondition = $hostname === $defaultHost
            ? ''
            : " AND EXISTS (SELECT 1 FROM client_custom_domains WHERE hostname = :domain_hostname AND status = 'active' AND is_primary = TRUE AND deleted_at IS NULL)";
        $statement = LegacyDb::connection()->prepare(
            'SELECT campaign_smart_links.*, campaigns.status AS campaign_status, campaigns.structure_type, campaigns.group_capacity '
            . 'FROM campaign_smart_links LEFT JOIN campaigns ON campaigns.id = campaign_smart_links.campaign_id AND '.app(CampaignOperationalState::class)->sqlPredicate().' '
            . "WHERE campaign_smart_links.hostname = :hostname AND campaign_smart_links.slug = :slug AND campaign_smart_links.status <> 'retired'" . $domainCondition . ' LIMIT 1'
        );
        $parameters = ['hostname' => $hostname, 'slug' => $slug];
        if ($domainCondition !== '') {
            $parameters['domain_hostname'] = $hostname;
        }
        $statement->execute($parameters);
        $link = $statement->fetch();
        if (!is_array($link)) {
            return false;
        }
        if (($link['status'] ?? '') !== 'active' || ($link['campaign_status'] ?? '') !== 'active' || (int) ($link['campaign_id'] ?? 0) < 1) {
            return $link;
        }

        $kind = ($link['structure_type'] ?? '') === 'community' ? 'community' : 'group';
        if ($kind === 'community') {
            $target = LegacyDb::connection()->prepare(
                'SELECT campaign_community_instances.id, campaign_community_instances.invite_url, campaign_community_instances.member_count, campaign_community_instances.community_sequence '
                . 'FROM campaign_community_instances WHERE campaign_id = :campaign_id AND status = :status '
                . 'AND entries_paused = FALSE '
                . 'AND member_count < :capacity AND invite_url IS NOT NULL ORDER BY community_sequence ASC LIMIT ' . 50
            );
        } else {
            $target = LegacyDb::connection()->prepare(
                'SELECT campaign_group_instances.id, campaign_group_instances.invite_url, campaign_group_instances.member_count, campaign_group_instances.group_sequence '
                . 'FROM campaign_group_instances WHERE campaign_id = :campaign_id AND status = :status '
                . 'AND member_count < :capacity AND invite_url IS NOT NULL ORDER BY group_sequence ASC LIMIT ' . 50
            );
        }
        $capacity = max(1, (int) $link['group_capacity']);
        $target->execute(['campaign_id' => (int) $link['campaign_id'], 'status' => 'active', 'capacity' => $capacity]);
        $candidates = $target->fetchAll();
        $destination = app(CampaignLinkSeats::class)->choose($kind, $candidates, $capacity);
        if (is_array($destination)) {
            $link['invite_url'] = $destination['invite_url'];
            $link['target_kind'] = $kind;
            $link['target_id'] = (int) $destination['id'];
        }
        // Lets public/join.php keep these destinations in the burst cache.
        $link['link_kind'] = $kind;
        $link['link_capacity'] = $capacity;
        $link['link_candidates'] = $candidates;
        return $link;
    }
}
