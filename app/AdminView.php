<?php

declare(strict_types=1);

final class AdminView
{
    public static function money(int|float $cents): string
    {
        return 'R$ ' . number_format(((float) $cents) / 100, 2, ',', '.');
    }

    public static function quantity(int|float $value, int $decimals = 0): string
    {
        return number_format((float) $value, $decimals, ',', '.');
    }

    public static function bytes(int|float|null $bytes): string
    {
        if ($bytes === null) {
            return 'Não coletado';
        }
        $value = max(0.0, (float) $bytes);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;
        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }
        return number_format($value, $index === 0 ? 0 : 1, ',', '.') . ' ' . $units[$index];
    }

    public static function infrastructureStatusLabel(string $status): string
    {
        return match ($status) {
            'operational' => 'Operacional', 'degraded' => 'Degradado', 'unavailable' => 'Indisponível', default => 'Não monitorado'
        };
    }

    public static function infrastructureStatusClass(string $status): string
    {
        return match ($status) {
            'operational' => 'is-success', 'degraded' => 'is-warning', 'unavailable' => 'is-danger', default => 'is-neutral'
        };
    }

    public static function date(?string $value): string
    {
        if (!$value) {
            return '—';
        }
        $timestamp = strtotime($value);
        return $timestamp === false ? '—' : date('d/m/Y', $timestamp);
    }

    public static function dateTime(?string $value): string
    {
        if (!$value) {
            return '—';
        }
        $timestamp = strtotime($value);
        return $timestamp === false ? '—' : date('d/m/Y H:i', $timestamp);
    }

    public static function paymentMethod(?string $method): string
    {
        return match (strtolower(trim((string) $method))) {
            'credit_card', 'card', 'cartao', 'cartão' => 'Cartão',
            'pix' => 'PIX',
            'boleto', 'bank_slip' => 'Boleto',
            default => $method ? ucfirst(str_replace('_', ' ', $method)) : '—',
        };
    }

    public static function transactionType(string $type): string
    {
        return match (strtolower(trim($type))) {
            'subscription', 'payment' => 'Assinatura',
            'upgrade' => 'Upgrade',
            'one_off' => 'Cobrança avulsa',
            'refund' => 'Reembolso',
            'chargeback' => 'Estorno',
            'credit' => 'Crédito',
            'adjustment' => 'Ajuste',
            default => ucfirst(str_replace('_', ' ', $type)),
        };
    }

    public static function durationBetween(?string $from, ?string $to): string
    {
        if (!$from || !$to) {
            return '—';
        }
        try {
            $start = new DateTimeImmutable($from);
            $end = new DateTimeImmutable($to);
        } catch (Throwable) {
            return '—';
        }
        if ($end < $start) {
            return '—';
        }
        $difference = $start->diff($end);
        if ($difference->y > 0) {
            return $difference->y . ' ano' . ($difference->y === 1 ? '' : 's') . ($difference->m > 0 ? ' e ' . $difference->m . ' mês' . ($difference->m === 1 ? '' : 'es') : '');
        }
        if ($difference->m > 0) {
            return $difference->m . ' mês' . ($difference->m === 1 ? '' : 'es');
        }
        return max(1, $difference->days) . ' dia' . ($difference->days === 1 ? '' : 's');
    }

    /**
     * Apresentação única dos status financeiros usada em todas as telas Admin.
     *
     * @return array{key:string,label:string,tone:string,icon:string}
     */
    public static function transactionStatus(string $resourceType, string $status, ?string $paymentMethod = null): array
    {
        $resourceType = strtolower(trim($resourceType));
        $status = strtolower(trim($status));
        $method = strtolower(trim((string) $paymentMethod));

        if ($resourceType === 'refund') {
            return match ($status) {
                'requested' => ['key' => 'refund_requested', 'label' => 'Pendente', 'tone' => 'warning', 'icon' => '•'],
                'in_review' => ['key' => 'refund_review', 'label' => 'Em análise', 'tone' => 'warning', 'icon' => '•'],
                'approved' => ['key' => 'refund_approved', 'label' => 'Aprovado', 'tone' => 'warning', 'icon' => '•'],
                'processed', 'refunded' => ['key' => 'refund_completed', 'label' => 'Reembolso efetuado', 'tone' => 'danger', 'icon' => '↶'],
                'denied' => ['key' => 'refund_denied', 'label' => 'Reembolso negado', 'tone' => 'danger', 'icon' => '×'],
                'failed' => ['key' => 'refund_failed', 'label' => 'Falhou', 'tone' => 'danger', 'icon' => '×'],
                default => ['key' => $status ?: 'unknown', 'label' => self::statusLabel($status), 'tone' => 'neutral', 'icon' => '•'],
            };
        }

        if (in_array($status, ['approved', 'paid', 'succeeded'], true)) {
            return ['key' => 'payment_approved', 'label' => 'Pagamento aprovado', 'tone' => 'success', 'icon' => '✓'];
        }
        if (in_array($status, ['expired', 'cancelled'], true)) {
            return $method === 'pix'
                ? ['key' => 'pix_expired', 'label' => 'Pix expirado', 'tone' => 'danger', 'icon' => '×']
                : ['key' => 'boleto_expired', 'label' => 'Boleto expirado', 'tone' => 'danger', 'icon' => '×'];
        }
        if (in_array($status, ['failed', 'declined', 'denied', 'refused'], true)) {
            return ['key' => 'payment_declined', 'label' => 'Pagamento recusado', 'tone' => 'danger', 'icon' => '×'];
        }
        if ($method === 'boleto' && in_array($status, ['pending', 'generated', 'waiting'], true)) {
            return ['key' => 'boleto_generated', 'label' => 'Boleto gerado', 'tone' => 'warning', 'icon' => '•'];
        }
        if ($method === 'pix' && in_array($status, ['pending', 'generated', 'waiting'], true)) {
            return ['key' => 'pix_generated', 'label' => 'Pix gerado', 'tone' => 'warning', 'icon' => '•'];
        }
        if (in_array($status, ['pending', 'generated', 'waiting'], true)) {
            return ['key' => 'payment_pending', 'label' => 'Aguardando pagamento', 'tone' => 'warning', 'icon' => '•'];
        }

        return ['key' => $status ?: 'unknown', 'label' => self::statusLabel($status), 'tone' => 'neutral', 'icon' => '•'];
    }

    public static function relativeTime(?string $value): string
    {
        if (!$value || ($timestamp = strtotime($value)) === false) {
            return 'Nunca';
        }
        $seconds = max(0, time() - $timestamp);
        if ($seconds < 60) {
            return 'Agora';
        }
        if ($seconds < 3600) {
            return 'Há ' . max(1, intdiv($seconds, 60)) . ' min';
        }
        if ($seconds < 86400) {
            return 'Há ' . max(1, intdiv($seconds, 3600)) . ' h';
        }
        if ($seconds < 604800) {
            return 'Há ' . max(1, intdiv($seconds, 86400)) . ' dia' . (intdiv($seconds, 86400) === 1 ? '' : 's');
        }
        return self::date($value);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'active' => 'Ativa', 'trial' => 'Teste', 'past_due', 'overdue' => 'Em atraso',
            'cancelled' => 'Cancelada', 'refunded' => 'Reembolsada', 'paused' => 'Pausada',
            'scheduled', 'scheduled_cancel' => 'Cancelamento agendado', 'reverted' => 'Revertido',
            'approved', 'paid', 'succeeded' => 'Aprovado', 'pending', 'requested' => 'Pendente',
            'in_review' => 'Em análise', 'denied' => 'Negado', 'processed' => 'Processado',
            'failed' => 'Falhou', 'declined', 'refused' => 'Recusado', 'expired' => 'Expirado', 'queued' => 'Na fila', 'processing', 'running' => 'Executando', 'waiting' => 'Aguardando', 'blocked_quota' => 'Limite excedido',
            'sent' => 'Enviado', 'delivered' => 'Entregue', 'bounced' => 'Devolvido', 'complained' => 'Marcado como spam', 'rejected' => 'Rejeitado',
            'inactive' => 'Inativa', 'draft' => 'Rascunho', 'error' => 'Com erro',
            'connected' => 'Conectado', 'disconnected' => 'Desconectado', 'registered' => 'Registrado',
            'connecting' => 'Reconectando', 'awaiting_qr' => 'QR pendente',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    public static function statusClass(string $status): string
    {
        return match ($status) {
            'active', 'approved', 'paid', 'succeeded', 'connected', 'processed', 'sent', 'delivered' => 'is-success',
            'trial', 'pending', 'requested', 'in_review', 'connecting', 'awaiting_qr', 'paused', 'scheduled', 'scheduled_cancel' => 'is-warning',
            'queued', 'processing', 'running', 'waiting', 'registered', 'inactive', 'draft' => 'is-neutral',
            'reverted' => 'is-success',
            'past_due', 'overdue', 'cancelled', 'refunded', 'denied', 'failed', 'declined', 'refused', 'expired', 'disconnected', 'blocked_quota', 'error', 'bounced', 'complained', 'rejected' => 'is-danger',
            default => 'is-neutral',
        };
    }

    public static function actionLabel(string $action): string
    {
        return match ($action) {
            'admin.login' => 'Login administrativo',
            'admin.logout' => 'Saída do painel',
            'admin.created' => 'Administrador criado',
            'admin.login_failed' => 'Tentativa administrativa recusada',
            'admin_user.created' => 'Administrador interno criado',
            'admin_user.access_updated' => 'Acesso administrativo alterado',
            'admin_session.revoked' => 'Sessão administrativa desconectada',
            'security_block.created' => 'Bloqueio de segurança criado',
            'security_block.revoked' => 'Bloqueio de segurança removido',
            'system.metrics_refreshed' => 'Métricas de infraestrutura atualizadas',
            'system_settings.updated' => 'Configurações internas alteradas',
            'tenant.search' => 'Busca de cliente',
            'tenant.viewed' => 'Ficha do cliente acessada',
            'tenant.diagnostic.executed' => 'Diagnóstico da empresa executado',
            'tenant.document.viewed' => 'Documento da empresa visualizado',
            'tenant.company.updated' => 'Dados da empresa alterados',
            'support.global_search' => 'Busca global do suporte',
            'support.started' => 'Sessão de suporte iniciada',
            'support.activated' => 'Modo suporte acessado',
            'support.write_enabled' => 'Alterações habilitadas no suporte',
            'support.write_disabled' => 'Somente leitura restaurada',
            'support.write_request' => 'Ação realizada no modo suporte',
            'support.ended' => 'Sessão de suporte encerrada',
            'support.note.created' => 'Nota interna adicionada',
            'trial.extended' => 'Trial estendido',
            'limit_override.created' => 'Limite extra concedido',
            'limit_override.revoked' => 'Limite extra revogado',
            'operations.alerts_refreshed' => 'Indicadores operacionais atualizados',
            'operational_alert.acknowledged' => 'Alerta operacional reconhecido',
            'operational_alert.resolved' => 'Alerta operacional resolvido',
            'automation.retry_requested' => 'Reexecução de automação solicitada',
            'whatsapp.reconnect_requested' => 'Reconexão do WhatsApp solicitada',
            'whatsapp.reconnect_succeeded' => 'Reconexão do WhatsApp confirmada',
            'whatsapp.reconnect_failed' => 'Reconexão do WhatsApp falhou',
            'subscription.viewed' => 'Histórico da assinatura acessado',
            'subscription.plan_changed' => 'Plano da assinatura alterado',
            'transaction.viewed' => 'Transação financeira acessada',
            'plan.saved' => 'Plano e preços alterados',
            'feature_flag.saved' => 'Feature Flag salva',
            'feature_flag.status' => 'Status da Feature Flag alterado',
            'coupon.saved' => 'Cupom salvo',
            'coupon.status' => 'Status do cupom alterado',
            'announcement.saved' => 'Aviso do sistema salvo',
            'announcement.status' => 'Status do aviso alterado',
            'refund.approved' => 'Reembolso aprovado',
            'refund.denied' => 'Reembolso negado',
            'authorization.denied' => 'Acesso administrativo negado',
            default => ucfirst(str_replace(['.', '_'], [' · ', ' '], $action)),
        };
    }

    public static function formatDocument(?string $encrypted): string
    {
        if (!$encrypted) {
            return '—';
        }
        try {
            $digits = PersonalData::decrypt($encrypted);
        } catch (Throwable) {
            return 'Protegido';
        }
        if (strlen($digits) === 14) {
            return substr($digits, 0, 2) . '.' . substr($digits, 2, 3) . '.' . substr($digits, 5, 3) . '/' . substr($digits, 8, 4) . '-' . substr($digits, 12, 2);
        }
        if (strlen($digits) === 11) {
            return substr($digits, 0, 3) . '.' . substr($digits, 3, 3) . '.' . substr($digits, 6, 3) . '-' . substr($digits, 9, 2);
        }
        return 'Protegido';
    }

    public static function maskDocument(string $formatted): string
    {
        $digits = preg_replace('/\D+/', '', $formatted) ?: '';
        if (strlen($digits) === 14) {
            return '**.***.***/' . substr($digits, 8, 4) . '-' . substr($digits, 12, 2);
        }
        if (strlen($digits) === 11) {
            return '***.***.' . substr($digits, 6, 3) . '-' . substr($digits, 9, 2);
        }
        return $formatted;
    }

    public static function phone(?string $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?: '';
        if ($digits === '') {
            return '—';
        }
        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55' . $digits;
        }
        if (str_starts_with($digits, '55') && (strlen($digits) === 12 || strlen($digits) === 13)) {
            $area = substr($digits, 2, 2);
            $local = substr($digits, 4);
            $split = strlen($local) === 9 ? 5 : 4;
            return '+55 ' . $area . ' ' . substr($local, 0, $split) . '-' . substr($local, $split);
        }
        return '+' . $digits;
    }

    public static function roleLabel(string $role): string
    {
        return match (strtolower(trim($role))) {
            'owner' => 'Proprietário',
            'admin' => 'Administrador',
            'member' => 'Membro',
            default => ucfirst(str_replace('_', ' ', $role)),
        };
    }
}
