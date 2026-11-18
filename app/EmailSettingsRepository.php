<?php

declare(strict_types=1);

final class EmailSettingsRepository
{
    /** @return array<string,mixed> */
    public static function current(bool $includePassword = false): array
    {
        $row = Database::connection()->query('SELECT * FROM email_settings WHERE id=1')->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('A configuração de e-mail não foi inicializada.');
        }
        $row['enabled'] = (bool) $row['enabled'];
        $row['password_configured'] = trim((string) ($row['smtp_password_encrypted'] ?? '')) !== '';
        if ($includePassword) {
            $row['smtp_password'] = $row['password_configured'] ? PersonalData::decrypt((string) $row['smtp_password_encrypted']) : '';
        }
        unset($row['smtp_password_encrypted']);
        return $row;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public static function draft(array $input, bool $useStoredPassword = true): array
    {
        $current = self::current($useStoredPassword);
        $provider = strtolower(trim((string) ($input['provider'] ?? $current['provider'] ?? 'smtp')));
        if ($provider !== 'smtp') {
            throw new LogicException('Este provedor ainda não está disponível. Use SMTP personalizado.');
        }
        $host = strtolower(trim((string) ($input['smtp_host'] ?? $current['smtp_host'] ?? '')));
        $host = preg_replace('#^smtp(?:s)?://#i', '', $host) ?? '';
        if ($host === '' || strlen($host) > 255 || preg_match('/^[a-z0-9.-]+$/i', $host) !== 1) {
            throw new LogicException('Informe um servidor SMTP válido, sem http:// ou caminho.');
        }
        $port = filter_var($input['smtp_port'] ?? $current['smtp_port'] ?? 587, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            throw new LogicException('Informe uma porta SMTP válida.');
        }
        $encryption = strtolower(trim((string) ($input['smtp_encryption'] ?? $current['smtp_encryption'] ?? 'tls')));
        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            throw new LogicException('Selecione uma segurança SMTP válida.');
        }
        $username = trim((string) ($input['smtp_username'] ?? $current['smtp_username'] ?? ''));
        if (strlen($username) > 320 || preg_match('/[\r\n]/', $username)) {
            throw new LogicException('O usuário SMTP informado é inválido.');
        }
        $password = array_key_exists('smtp_password', $input) && (string) $input['smtp_password'] !== ''
            ? (string) $input['smtp_password']
            : (string) ($current['smtp_password'] ?? '');
        if (strlen($password) > 1000) {
            throw new LogicException('A senha SMTP excede o limite permitido.');
        }
        if ($username !== '' && $password === '') {
            throw new LogicException('Informe a senha SMTP para autenticar este usuário.');
        }
        $fromName = trim((string) ($input['from_name'] ?? $current['from_name'] ?? 'Grupizo'));
        if ($fromName === '' || Security::stringLength($fromName) > 160 || preg_match('/[\r\n]/', $fromName)) {
            throw new LogicException('Informe um nome de remetente válido.');
        }
        $fromEmail = Security::normalizeEmail($input['from_email'] ?? $current['from_email'] ?? '');
        if (!Security::isValidEmail($fromEmail)) {
            throw new LogicException('Informe um e-mail de remetente válido.');
        }
        $replyTo = Security::normalizeEmail($input['reply_to'] ?? $current['reply_to'] ?? '');
        if ($replyTo !== '' && !Security::isValidEmail($replyTo)) {
            throw new LogicException('Informe um Reply-To válido.');
        }
        $timeout = max(3, min(60, (int) ($input['timeout_seconds'] ?? $current['timeout_seconds'] ?? 15)));
        $maxRetries = max(1, min(10, (int) ($input['max_retries'] ?? $current['max_retries'] ?? 3)));
        $enabled = array_key_exists('enabled', $input)
            ? filter_var($input['enabled'], FILTER_VALIDATE_BOOL)
            : (array_key_exists('provider', $input) ? false : (bool) ($current['enabled'] ?? false));
        return [
            'provider' => $provider, 'smtp_host' => $host, 'smtp_port' => (int) $port,
            'smtp_encryption' => $encryption, 'smtp_username' => $username, 'smtp_password' => $password,
            'from_name' => $fromName, 'from_email' => $fromEmail, 'reply_to' => $replyTo,
            'timeout_seconds' => $timeout, 'max_retries' => $maxRetries, 'enabled' => $enabled,
        ];
    }

    /** @param array<string,mixed> $input @return array{ok:bool,latency_ms:int,server:string} */
    public static function testDraft(array $input): array
    {
        return EmailService::testSettings(self::draft($input));
    }

    /** @param array<string,mixed> $input */
    public static function save(int $adminId, array $input, string $idempotencyKey, ?int $installationUserId = null): array
    {
        if ($installationUserId === null || !InstallationAdministration::isAdministrator($installationUserId)) {
            throw new LogicException('installation_administrator_required');
        }
        if (preg_match('/^[a-f0-9]{32,64}$/D', $idempotencyKey) !== 1) {
            throw new LogicException('invalid_idempotency_key');
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $claim = $pdo->prepare('INSERT INTO installation_configuration_writes(user_id,operation_key) VALUES(?,?)');
            $claim->execute([$installationUserId,$idempotencyKey]);
            if (Database::supportsForUpdate()) {
                $pdo->query('SELECT id FROM email_settings WHERE id=1 FOR UPDATE')->fetchColumn();
            }
            $settings = self::draft($input);
            $test = null;
            if ((bool) $settings['enabled']) {
                $test = EmailService::testSettings($settings);
            }
            $current = self::current(true);
            $snapshot = array_intersect_key($current, array_flip([
                'provider','smtp_host','smtp_port','smtp_encryption','smtp_username','smtp_password','from_name','from_email','reply_to','timeout_seconds','max_retries','enabled',
            ]));
            $version = $pdo->prepare('INSERT INTO email_setting_versions (provider,settings_encrypted,changed_by_admin_id) VALUES (:provider,:settings,:admin)');
            $version->execute(['provider' => (string) ($current['provider'] ?? 'smtp'), 'settings' => PersonalData::encrypt(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'admin' => null]);
            $statement = $pdo->prepare('UPDATE email_settings SET provider=:provider,smtp_host=:host,smtp_port=:port,smtp_encryption=:encryption,smtp_username=:username,smtp_password_encrypted=:password,from_name=:from_name,from_email=:from_email,reply_to=:reply_to,timeout_seconds=:timeout,max_retries=:retries,enabled=:enabled,last_test_at=:tested_at,last_test_status=:test_status,last_test_latency_ms=:latency,last_error=NULL,updated_by_admin_id=:admin,updated_at=:now WHERE id=1');
            $statement->execute([
                'provider' => $settings['provider'], 'host' => $settings['smtp_host'], 'port' => $settings['smtp_port'],
                'encryption' => $settings['smtp_encryption'], 'username' => $settings['smtp_username'] !== '' ? $settings['smtp_username'] : null,
                'password' => $settings['smtp_password'] !== '' ? PersonalData::encrypt((string) $settings['smtp_password']) : null,
                'from_name' => $settings['from_name'], 'from_email' => $settings['from_email'], 'reply_to' => $settings['reply_to'] !== '' ? $settings['reply_to'] : null,
                'timeout' => $settings['timeout_seconds'], 'retries' => $settings['max_retries'], 'enabled' => $settings['enabled'] ? 1 : 0,
                'tested_at' => $test === null ? ($current['last_test_at'] ?? null) : gmdate('Y-m-d H:i:s'),
                'test_status' => $test === null ? ($current['last_test_status'] ?? null) : 'success',
                'latency' => $test === null ? ($current['last_test_latency_ms'] ?? null) : $test['latency_ms'],
                'admin' => null, 'now' => gmdate('Y-m-d H:i:s'),
            ]);
            Audit::recordStrict('installation.email_settings.updated', $installationUserId, [
                'resource_type' => 'email_settings',
                'provider' => $settings['provider'], 'host_changed' => (string) ($current['smtp_host'] ?? '') !== $settings['smtp_host'],
                'port_before' => (int) ($current['smtp_port'] ?? 0), 'port_after' => $settings['smtp_port'],
                'credential_changed' => (string) ($input['smtp_password'] ?? '') !== '', 'enabled' => $settings['enabled'],
            ]);
            $pdo->commit();
            return self::current();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function recordTest(bool $success, int $latency, ?string $error = null): void
    {
        $statement = Database::connection()->prepare('UPDATE email_settings SET last_test_at=:now,last_test_status=:status,last_test_latency_ms=:latency,last_error=:error,updated_at=:now WHERE id=1');
        $statement->execute(['now' => gmdate('Y-m-d H:i:s'), 'status' => $success ? 'success' : 'failed', 'latency' => max(0, $latency), 'error' => $error === null ? null : substr($error, 0, 500)]);
    }

    public static function configured(?array $settings = null): bool
    {
        $settings ??= self::current();
        return (bool) ($settings['enabled'] ?? false)
            && trim((string) ($settings['smtp_host'] ?? '')) !== ''
            && filter_var($settings['from_email'] ?? '', FILTER_VALIDATE_EMAIL) !== false
            && (trim((string) ($settings['smtp_username'] ?? '')) === '' || (bool) ($settings['password_configured'] ?? false));
    }
}
