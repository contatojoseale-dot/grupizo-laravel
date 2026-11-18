<?php

declare(strict_types=1);

namespace App\Domain\Security;

final class PasswordPolicy
{
    private const BLOCKED_PASSWORDS = [
        'password',
        'password123!',
        'senha123456',
        '123456789012',
        'qwertyuiop',
        'admin123456',
    ];

    public function normalizeEmail(mixed $email): string
    {
        $value = is_scalar($email) ? trim((string) $email) : '';

        return mb_strtolower($value, 'UTF-8');
    }

    public function isValidEmail(string $email): bool
    {
        return $email !== '' && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function stringLength(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    public function error(string $password, string $email = ''): ?string
    {
        if (strlen($password) < 8) {
            return __('auth.password.errors.minimum');
        }

        if (strlen($password) > 128) {
            return __('auth.password.errors.maximum');
        }

        $normalized = strtolower($password);
        $emailLocalPart = strtolower((string) (explode('@', $email)[0] ?? ''));
        if (
            in_array($normalized, self::BLOCKED_PASSWORDS, true)
            || ($emailLocalPart !== '' && str_contains($normalized, $emailLocalPart))
        ) {
            return __('auth.password.errors.guessable');
        }

        $characterGroups = $this->characterGroups($password);
        if ($characterGroups < 3) {
            return __('auth.password.errors.groups');
        }

        if (preg_match('/(0123|1234|2345|3456|4567|5678|6789|7890|abcd|qwer)/i', $password) === 1) {
            return __('auth.password.errors.sequence');
        }

        return null;
    }

    /**
     * @return array{score: int, label: string}
     */
    public function strength(string $password, string $email = ''): array
    {
        if ($password === '') {
            return ['score' => 0, 'label' => __('auth.password.empty')];
        }

        $score = 0;
        if (strlen($password) >= 8) {
            $score++;
        }
        if (strlen($password) >= 12) {
            $score++;
        }
        $groups = $this->characterGroups($password);
        $score += max(0, $groups - 1);
        if ($this->error($password, $email) !== null) {
            $score = min($score, 1);
        }
        $score = min(4, $score);

        return [
            'score' => $score,
            'label' => match ($score) {
                0, 1 => __('auth.password.weak'),
                2 => __('auth.password.fair'),
                3 => __('auth.password.good'),
                default => __('auth.password.strong'),
            },
        ];
    }

    public function hash(string $password): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID, $this->argonOptions());
        }

        return password_hash($password, PASSWORD_BCRYPT, [
            'cost' => max(4, (int) config('grupizo.passwords.bcrypt_cost', 12)),
        ]);
    }

    public function needsRehash(string $hash): bool
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->argonOptions());
        }

        return password_needs_rehash($hash, PASSWORD_BCRYPT, [
            'cost' => max(4, (int) config('grupizo.passwords.bcrypt_cost', 12)),
        ]);
    }

    public function verify(string $password, string $hash): bool
    {
        return $hash !== '' && password_verify($password, $hash);
    }

    public function timingSafeVerify(?string $hash, string $password): bool
    {
        $targetHash = is_string($hash) && $hash !== ''
            ? $hash
            : $this->hash('timing-safe-placeholder-password');

        return password_verify($password, $targetHash);
    }

    private function characterGroups(string $password): int
    {
        $groups = 0;
        $groups += preg_match('/[a-z]/u', $password) === 1 ? 1 : 0;
        $groups += preg_match('/[A-Z]/u', $password) === 1 ? 1 : 0;
        $groups += preg_match('/\d/u', $password) === 1 ? 1 : 0;
        $groups += preg_match('/[^\p{L}\p{N}\s]/u', $password) === 1 ? 1 : 0;

        return $groups;
    }

    /**
     * @return array{memory_cost: int, time_cost: int, threads: int}
     */
    private function argonOptions(): array
    {
        return [
            'memory_cost' => max(1024, (int) config('grupizo.passwords.argon_memory', 65536)),
            'time_cost' => max(1, (int) config('grupizo.passwords.argon_time', 3)),
            'threads' => 1,
        ];
    }
}
