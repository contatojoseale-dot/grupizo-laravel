<?php

declare(strict_types=1);

namespace App\Domain\Security;

final class AuditCatalog
{
    /**
     * @return array<string, string>
     */
    public static function categories(): array
    {
        return [
            'all' => 'Todos',
            'access' => 'Acessos',
            'security' => 'Segurança',
            'users' => 'Usuários',
            'permissions' => 'Permissões',
            'financial' => 'Financeiro',
            'whatsapp' => 'WhatsApp',
            'campaigns' => 'Campanhas',
            'automations' => 'Automações',
            'administration' => 'Administração',
        ];
    }

    public static function categoryFor(string $eventType, string $resourceType = ''): string
    {
        $value = strtolower($eventType . ' ' . $resourceType);
        if (preg_match('/permission|authorization|role|papel|permiss/', $value) === 1) {
            return 'permissions';
        }
        if (preg_match('/login|logout|session|captcha|access|device/', $value) === 1) {
            return 'access';
        }
        if (preg_match('/password|security|blocked|block|2fa|two.factor|suspicious|verification/', $value) === 1) {
            return 'security';
        }
        if (preg_match('/subscription|payment|refund|billing|invoice|plan|trial|coupon|charge|finance/', $value) === 1) {
            return 'financial';
        }
        if (preg_match('/whatsapp|number|qr|community|group/', $value) === 1) {
            return 'whatsapp';
        }
        if (preg_match('/campaign|broadcast|contact|report/', $value) === 1) {
            return 'campaigns';
        }
        if (preg_match('/automation|workflow|webhook|execution/', $value) === 1) {
            return 'automations';
        }
        if (preg_match('/user|member|team|account|email/', $value) === 1) {
            return 'users';
        }

        return 'administration';
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function statusFor(string $eventType, array $metadata = []): string
    {
        $rawExplicit = $metadata['status'] ?? $metadata['result'] ?? '';
        $explicit = is_scalar($rawExplicit) ? strtolower((string) $rawExplicit) : '';
        if (in_array($explicit, ['failed', 'failure', 'error', 'denied', 'rejected', 'refused', 'invalid'], true)) {
            return 'failure';
        }
        if (in_array($explicit, ['warning', 'pending', 'cancelled', 'canceled', 'expired'], true)) {
            return 'warning';
        }

        $value = strtolower($eventType);
        if (preg_match('/failed|failure|error|denied|rejected|refused|invalid|blocked/', $value) === 1) {
            return 'failure';
        }
        if (preg_match('/pending|cancelled|canceled|expired|suspended|revoked|disconnected/', $value) === 1) {
            return 'warning';
        }

        return 'success';
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'success' => 'Sucesso',
            'failure' => 'Falha',
            'warning' => 'Atenção',
            default => 'Informativo',
        };
    }

    public static function label(string $eventType): string
    {
        $labels = [
            'login_succeeded' => 'Login realizado',
            'login_failed' => 'Tentativa de login recusada',
            'logout' => 'Saída da conta',
            'password_reset_requested' => 'Recuperação de senha solicitada',
            'password_reset_completed' => 'Senha recuperada',
            'team_member_password_reset_requested' => 'Redefinição de senha de convidado solicitada',
            'password_changed' => 'Senha alterada',
            'email_verified' => 'E-mail confirmado',
            'email_verification_requested' => 'Confirmação de e-mail solicitada',
            'session_revoked' => 'Sessão desconectada',
            'account_created' => 'Conta criada',
            'member_invited' => 'Usuário convidado',
            'member_removed' => 'Usuário removido',
            'permission_updated' => 'Permissões alteradas',
            'campaign_created' => 'Campanha criada',
            'campaign_updated' => 'Campanha alterada',
            'automation_created' => 'Automação criada',
            'automation_updated' => 'Automação alterada',
            'automation_execution_started' => 'Execução de automação iniciada',
            'automation_execution_completed' => 'Execução de automação concluída',
            'automation_execution_failed' => 'Execução de automação falhou',
            'whatsapp_connected' => 'WhatsApp conectado',
            'whatsapp_disconnected' => 'WhatsApp desconectado',
            'custom_domain_requested' => 'Domínio personalizado solicitado',
            'custom_domain_activated' => 'Domínio personalizado ativado',
            'custom_domain_replaced' => 'Domínio personalizado alterado',
            'custom_domain_removed' => 'Domínio personalizado removido',
            'custom_domain_verification_failed' => 'Verificação de domínio falhou',
            'campaign_smart_link_updated' => 'Link da campanha alterado',
        ];

        if (isset($labels[$eventType])) {
            return $labels[$eventType];
        }

        return ucfirst(str_replace(['.', '_'], [' · ', ' '], $eventType));
    }

    public static function retentionDays(string $category, string $eventType = ''): int
    {
        $slot = match ($category) {
            'access' => 'access',
            'security', 'permissions' => 'security',
            'automations' => 'automation',
            default => str_contains(strtolower($eventType), 'error') ? 'error' : 'audit',
        };

        $defaults = [
            'access' => 183,
            'security' => 183,
            'audit' => 365,
            'automation' => 30,
            'error' => 60,
        ];

        $configured = (string) config('grupizo.audit_retention.' . $slot, '');

        return self::durationDays($configured, $defaults[$slot]);
    }

    public static function expiresAt(string $category, string $eventType = ''): string
    {
        return gmdate('Y-m-d H:i:s', time() + self::retentionDays($category, $eventType) * 86400);
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function safeMetadata(array $metadata): array
    {
        $safe = [];
        foreach ($metadata as $key => $value) {
            $name = (string) $key;
            if (preg_match('/password|senha|secret|token|jwt|cookie|authorization|credential|app.?key|encryption.?key|private.?key|session.?id|qr|card.?number|cvv/i', $name) === 1) {
                $safe[$name] = '[PROTEGIDO]';
                continue;
            }
            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $safe[$name] = self::safeMetadata($nested);
            } elseif (is_string($value)) {
                $safe[$name] = mb_substr($value, 0, 2000, 'UTF-8');
            } elseif (is_scalar($value) || $value === null) {
                $safe[$name] = $value;
            } else {
                $safe[$name] = '[VALOR NÃO SERIALIZÁVEL]';
            }
        }

        return $safe;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function executionId(array $metadata = []): ?string
    {
        foreach (['execution_id', 'automation_execution_id', 'job_id'] as $key) {
            $raw = $metadata[$key] ?? '';
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            if ($value !== '') {
                return substr($value, 0, 120);
            }
        }

        return null;
    }

    private static function durationDays(string $value, int $fallback): int
    {
        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return $fallback;
        }
        if (preg_match('/^(\d+)[\s_-]*(day|days|dia|dias)$/', $normalized, $match) === 1) {
            return max(1, (int) $match[1]);
        }
        if (preg_match('/^(\d+)[\s_-]*(month|months|mes|meses|mês)$/u', $normalized, $match) === 1) {
            $months = (int) $match[1];

            return max(1, $months * 30 + intdiv($months, 2));
        }
        if (preg_match('/^(\d+)[\s_-]*(year|years|ano|anos)$/', $normalized, $match) === 1) {
            return max(1, (int) $match[1] * 365);
        }

        return $fallback;
    }
}
