<?php

declare(strict_types=1);

namespace App\Domain\Security;

use RuntimeException;

final class AppKeyResolver
{
    public function isProduction(): bool
    {
        return strtolower((string) config('app.env', 'local')) === 'production';
    }

    public function appKey(): string
    {
        $value = (string) config('app.key', '');
        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);
            if ($decoded !== false && strlen($decoded) >= 32) {
                return $decoded;
            }
        } elseif (strlen($value) >= 32) {
            return $value;
        }

        if ($this->isProduction()) {
            throw new RuntimeException('Configuração de segurança incompleta.');
        }

        // Local development/test fallback only; never accepted in production.
        return hash('sha256', 'grupizo-local-development-key', true);
    }

    public function dataEncryptionKey(): string
    {
        $value = (string) config('grupizo.personal_data_key', '');
        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);
            if ($decoded !== false && strlen($decoded) === 32) {
                return $decoded;
            }
        } elseif (strlen($value) === 32) {
            return $value;
        }

        if ($this->isProduction()) {
            throw new RuntimeException('Configuração de proteção de dados incompleta.');
        }

        return hash('sha256', 'grupizo-local-data-encryption-key', true);
    }
}
