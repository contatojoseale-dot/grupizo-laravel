<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Join;

/**
 * Resposta ao visitante de um link de campanha: o convite do WhatsApp para redirecionar, ou a página de aviso
 * (título, mensagem e código HTTP) quando não há destino agora.
 */
final class JoinOutcome
{
    private function __construct(
        public readonly ?string $inviteUrl,
        public readonly string $titleKey,
        public readonly string $messageKey,
        public readonly int $status,
    ) {
    }

    public static function redirect(string $inviteUrl): self
    {
        return new self($inviteUrl, '', '', 302);
    }

    public static function notice(string $titleKey, string $messageKey, int $status): self
    {
        return new self(null, $titleKey, $messageKey, $status);
    }
}
