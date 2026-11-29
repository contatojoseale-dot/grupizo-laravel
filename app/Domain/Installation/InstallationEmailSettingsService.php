<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Domain\Accounts\InstallationAdministration;
use App\Domain\Email\LocalMailRelay;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordPolicy;
use App\Domain\Security\PersonalData;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class InstallationEmailSettingsService
{
    public function __construct(
        private readonly InstallationAdministration $administration,
        private readonly PasswordPolicy $passwords,
        private readonly PersonalData $personalData,
        private readonly AuditLogger $audit,
        private readonly SmtpConnectionTesterInterface $smtpTester,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function current(bool $includePassword = false): array
    {
        $row = DB::table('email_settings')->where('id', 1)->first();
        if ($row === null) {
            throw new RuntimeException((string) __('installation.errors.not_initialized'));
        }

        /** @var array<string, mixed> $data */
        $data = (array) $row;
        $encryptedPassword = is_string($data['smtp_password_encrypted'] ?? null)
            ? trim($data['smtp_password_encrypted'])
            : '';

        $data['enabled'] = (bool) ($data['enabled'] ?? false);
        $data['password_configured'] = $encryptedPassword !== '';
        if ($includePassword) {
            $data['smtp_password'] = $encryptedPassword !== ''
                ? $this->personalData->decrypt($encryptedPassword)
                : '';
        }
        unset($data['smtp_password_encrypted']);

        return $data;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     provider: string,
     *     smtp_host: string,
     *     smtp_port: int,
     *     smtp_encryption: string,
     *     smtp_username: string,
     *     smtp_password: string,
     *     from_name: string,
     *     from_email: string,
     *     reply_to: string,
     *     timeout_seconds: int,
     *     max_retries: int,
     *     enabled: bool
     * }
     */
    public function draft(array $input, bool $useStoredPassword = true): array
    {
        $current = $this->current($useStoredPassword);
        $providerRaw = $input['provider'] ?? $current['provider'] ?? 'smtp';
        $provider = is_scalar($providerRaw) ? strtolower(trim((string) $providerRaw)) : '';
        if ($provider !== 'smtp') {
            throw new LogicException((string) __('installation.errors.provider_unavailable'));
        }

        $hostRaw = $input['smtp_host'] ?? $current['smtp_host'] ?? '';
        $host = is_scalar($hostRaw) ? strtolower(trim((string) $hostRaw)) : '';
        $host = preg_replace('#^smtp(?:s)?://#i', '', $host) ?? '';
        if ($host === '' || strlen($host) > 255 || preg_match('/^[a-z0-9.-]+$/i', $host) !== 1) {
            throw new LogicException((string) __('installation.errors.smtp_host_invalid'));
        }

        $port = filter_var(
            $input['smtp_port'] ?? $current['smtp_port'] ?? 587,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]]
        );
        if ($port === false) {
            throw new LogicException((string) __('installation.errors.port_invalid'));
        }

        $encryptionRaw = $input['smtp_encryption'] ?? $current['smtp_encryption'] ?? 'tls';
        $encryption = is_scalar($encryptionRaw) ? strtolower(trim((string) $encryptionRaw)) : '';
        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            throw new LogicException((string) __('installation.errors.security_invalid'));
        }

        $usernameRaw = $input['smtp_username'] ?? $current['smtp_username'] ?? '';
        if ($host === LocalMailRelay::HOST && array_key_exists('smtp_username', $input) && $input['smtp_username'] === null) {
            $usernameRaw = '';
        }
        $username = is_scalar($usernameRaw) ? trim((string) $usernameRaw) : '';
        if (strlen($username) > 320 || preg_match('/[\r\n]/', $username) === 1) {
            throw new LogicException((string) __('installation.errors.username_invalid'));
        }

        $providedPassword = array_key_exists('smtp_password', $input) && is_scalar($input['smtp_password'])
            ? (string) $input['smtp_password']
            : '';
        $storedPassword = is_string($current['smtp_password'] ?? null) ? $current['smtp_password'] : '';
        $password = $providedPassword !== '' ? $providedPassword : $storedPassword;

        if (strlen($password) > 1000) {
            throw new LogicException('A senha SMTP excede o limite permitido.');
        }
        if ($username !== '' && $password === '') {
            throw new LogicException((string) __('installation.errors.password_required'));
        }

        $fromNameRaw = $input['from_name'] ?? $current['from_name'] ?? 'Grupizo';
        $fromName = is_scalar($fromNameRaw) ? trim((string) $fromNameRaw) : '';
        if ($fromName === '' || $this->passwords->stringLength($fromName) > 160 || preg_match('/[\r\n]/', $fromName) === 1) {
            throw new LogicException((string) __('installation.errors.sender_name_invalid'));
        }

        $fromEmail = $this->passwords->normalizeEmail($input['from_email'] ?? $current['from_email'] ?? '');
        if (!$this->passwords->isValidEmail($fromEmail)) {
            throw new LogicException((string) __('installation.errors.sender_email_invalid'));
        }

        $replyTo = $this->passwords->normalizeEmail($input['reply_to'] ?? $current['reply_to'] ?? '');
        if ($replyTo !== '' && !$this->passwords->isValidEmail($replyTo)) {
            throw new LogicException((string) __('installation.errors.reply_to_invalid'));
        }

        $timeoutRaw = $input['timeout_seconds'] ?? $current['timeout_seconds'] ?? 15;
        $timeout = max(3, min(60, is_numeric($timeoutRaw) ? (int) $timeoutRaw : 15));

        $retriesRaw = $input['max_retries'] ?? $current['max_retries'] ?? 3;
        $maxRetries = max(1, min(10, is_numeric($retriesRaw) ? (int) $retriesRaw : 3));

        $enabled = array_key_exists('enabled', $input)
            ? filter_var($input['enabled'], FILTER_VALIDATE_BOOL)
            : (array_key_exists('provider', $input) ? false : (bool) ($current['enabled'] ?? false));

        $draft = [
            'provider' => $provider,
            'smtp_host' => $host,
            'smtp_port' => (int) $port,
            'smtp_encryption' => $encryption,
            'smtp_username' => $username,
            'smtp_password' => $password,
            'from_name' => $fromName,
            'from_email' => $fromEmail,
            'reply_to' => $replyTo,
            'timeout_seconds' => $timeout,
            'max_retries' => $maxRetries,
            'enabled' => $enabled,
        ];

        if ($host === LocalMailRelay::HOST) {
            if ($enabled && !LocalMailRelay::allows($draft)) {
                throw new LogicException((string) __('installation.errors.local_relay_invalid'));
            }
            $draft['smtp_password'] = '';
        }

        return $draft;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function save(array $input, string $idempotencyKey, int $installationUserId): array
    {
        if (!$this->administration->isAdministrator($installationUserId)) {
            throw new LogicException('installation_administrator_required');
        }
        if (preg_match('/^[a-f0-9]{32,64}$/D', $idempotencyKey) !== 1) {
            throw new LogicException('invalid_idempotency_key');
        }

        return DB::transaction(function () use ($input, $idempotencyKey, $installationUserId): array {
            $now = gmdate('Y-m-d H:i:s');
            DB::table('installation_configuration_writes')->insert([
                'user_id' => $installationUserId,
                'operation_key' => $idempotencyKey,
                'created_at' => $now,
            ]);

            if (DB::connection()->getDriverName() !== 'sqlite') {
                DB::table('email_settings')->where('id', 1)->lockForUpdate()->value('id');
            }

            $settings = $this->draft($input);
            $testResult = null;
            if ($settings['enabled']) {
                $testResult = $this->smtpTester->testConnection($settings);
            }

            $current = $this->current(true);
            $snapshot = array_intersect_key($current, array_flip([
                'provider',
                'smtp_host',
                'smtp_port',
                'smtp_encryption',
                'smtp_username',
                'smtp_password',
                'from_name',
                'from_email',
                'reply_to',
                'timeout_seconds',
                'max_retries',
                'enabled',
            ]));

            DB::table('email_setting_versions')->insert([
                'provider' => (string) ($current['provider'] ?? 'smtp'),
                'settings_encrypted' => $this->personalData->encrypt(
                    json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                ),
                'changed_by_admin_id' => null,
                'created_at' => $now,
            ]);

            DB::table('email_settings')->where('id', 1)->update([
                'provider' => $settings['provider'],
                'smtp_host' => $settings['smtp_host'],
                'smtp_port' => $settings['smtp_port'],
                'smtp_encryption' => $settings['smtp_encryption'],
                'smtp_username' => $settings['smtp_username'] !== '' ? $settings['smtp_username'] : null,
                'smtp_password_encrypted' => $settings['smtp_password'] !== ''
                    ? $this->personalData->encrypt($settings['smtp_password'])
                    : null,
                'from_name' => $settings['from_name'],
                'from_email' => $settings['from_email'],
                'reply_to' => $settings['reply_to'] !== '' ? $settings['reply_to'] : null,
                'timeout_seconds' => $settings['timeout_seconds'],
                'max_retries' => $settings['max_retries'],
                'enabled' => $settings['enabled'],
                'last_test_at' => $testResult === null ? ($current['last_test_at'] ?? null) : $now,
                'last_test_status' => $testResult === null ? ($current['last_test_status'] ?? null) : 'success',
                'last_test_latency_ms' => $testResult === null ? ($current['last_test_latency_ms'] ?? null) : $testResult['latency_ms'],
                'last_error' => null,
                'updated_by_admin_id' => null,
                'updated_at' => $now,
            ]);

            $rawInputPassword = array_key_exists('smtp_password', $input) && is_scalar($input['smtp_password'])
                ? (string) $input['smtp_password']
                : '';

            $this->audit->recordStrict('installation.email_settings.updated', $installationUserId, [
                'resource_type' => 'email_settings',
                'provider' => $settings['provider'],
                'host_changed' => (string) ($current['smtp_host'] ?? '') !== $settings['smtp_host'],
                'port_before' => is_numeric($current['smtp_port'] ?? null) ? (int) $current['smtp_port'] : 0,
                'port_after' => $settings['smtp_port'],
                'credential_changed' => $rawInputPassword !== '',
                'enabled' => $settings['enabled'],
            ]);

            return $this->current();
        });
    }

    /**
     * @param array<string, mixed>|null $settings
     */
    public function configured(?array $settings = null): bool
    {
        $resolved = $settings ?? $this->current();

        return (bool) ($resolved['enabled'] ?? false)
            && is_string($resolved['smtp_host'] ?? null)
            && trim($resolved['smtp_host']) !== ''
            && ($resolved['smtp_host'] !== LocalMailRelay::HOST || LocalMailRelay::allows($resolved))
            && is_string($resolved['from_email'] ?? null)
            && filter_var($resolved['from_email'], FILTER_VALIDATE_EMAIL) !== false
            && (
                !is_string($resolved['smtp_username'] ?? null)
                || trim($resolved['smtp_username']) === ''
                || (bool) ($resolved['password_configured'] ?? false)
            );
    }
}
