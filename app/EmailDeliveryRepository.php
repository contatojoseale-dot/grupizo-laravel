<?php

declare(strict_types=1);

final class EmailDeliveryRepository
{
    /** @param array{to:string,subject:string,text:string,html:?string} $message */
    public static function enqueue(?string $templateKey, array $message, bool $sensitive = false): int
    {
        $to = Security::normalizeEmail($message['to'] ?? '');
        if (!Security::isValidEmail($to)) {
            throw new LogicException('Destinatário de e-mail inválido.');
        }
        $subject = trim(preg_replace('/[\r\n]+/', ' ', (string) ($message['subject'] ?? '')) ?? '');
        if ($subject === '' || Security::stringLength($subject) > 200) {
            throw new LogicException('Assunto de e-mail inválido.');
        }
        $settings = EmailSettingsRepository::current();
        $payload = ['to' => $to, 'subject' => $subject, 'text' => (string) ($message['text'] ?? ''), 'html' => isset($message['html']) ? (string) $message['html'] : null];
        $statement = Database::connection()->prepare('INSERT INTO email_logs (template_key,recipient,subject,provider,status,attempts,max_attempts,sensitive,payload_encrypted,available_at,queued_at,created_at,updated_at) VALUES (:template,:recipient,:subject,:provider,\'queued\',0,:max_attempts,:sensitive,:payload,:now,:now,:now,:now)');
        $now = gmdate('Y-m-d H:i:s');
        $statement->execute([
            'template' => $templateKey, 'recipient' => $to, 'subject' => $subject,
            'provider' => (string) ($settings['provider'] ?? 'smtp'), 'max_attempts' => max(1, (int) ($settings['max_retries'] ?? 3)),
            'sensitive' => $sensitive ? 1 : 0, 'payload' => PersonalData::encrypt(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'now' => $now,
        ]);
        $id = Database::lastInsertId();
        WorkerRuntime::signal('email', $id);
        return $id;
    }

    /** @return array<string,mixed>|null */
    public static function claimNext(): ?array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $stale = gmdate('Y-m-d H:i:s', time() - 900);
            $query = "SELECT * FROM email_logs WHERE ((status='queued' AND available_at<=:now) OR (status='processing' AND locked_at<:stale)) ORDER BY available_at,id LIMIT 1";
            if (Database::isPostgreSql()) {
                $query .= ' FOR UPDATE SKIP LOCKED';
            } elseif (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $select = $pdo->prepare($query);
            $select->execute(['now' => $now, 'stale' => $stale]);
            $job = $select->fetch();
            if (!is_array($job)) {
                $pdo->commit();
                return null;
            }
            $token = bin2hex(random_bytes(24));
            $update = $pdo->prepare("UPDATE email_logs SET status='processing',attempts=attempts+1,processing_at=:now,locked_at=:now,lock_token=:token,updated_at=:now WHERE id=:id");
            $update->execute(['now' => $now, 'token' => $token, 'id' => (int) $job['id']]);
            $pdo->commit();
            $job['attempts'] = (int) $job['attempts'] + 1;
            $job['lock_token'] = $token;
            return $job;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array{to:string,subject:string,text:string,html:?string} */
    public static function payload(array $job): array
    {
        $encrypted = (string) ($job['payload_encrypted'] ?? '');
        if ($encrypted === '') {
            throw new RuntimeException('O conteúdo seguro deste envio não está mais disponível.');
        }
        $decoded = json_decode(PersonalData::decrypt($encrypted), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('O conteúdo seguro do e-mail é inválido.');
        }
        return ['to' => (string) $decoded['to'], 'subject' => (string) $decoded['subject'], 'text' => (string) $decoded['text'], 'html' => isset($decoded['html']) ? (string) $decoded['html'] : null];
    }

    public static function markSent(array $job): void
    {
        $statement = Database::connection()->prepare("UPDATE email_logs SET status='sent',sent_at=:now,error_code=NULL,error_message=NULL,locked_at=NULL,lock_token=NULL,payload_encrypted=CASE WHEN sensitive THEN NULL ELSE payload_encrypted END,updated_at=:now WHERE id=:id AND lock_token=:token");
        $statement->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => (int) $job['id'], 'token' => (string) $job['lock_token']]);
        Database::connection()->exec('UPDATE email_settings SET last_error=NULL WHERE id=1');
    }

    public static function markFailure(array $job, Throwable $exception, bool $transient): void
    {
        $attempts = (int) ($job['attempts'] ?? 1);
        $max = (int) ($job['max_attempts'] ?? 3);
        $retry = $transient && $attempts < $max;
        $delays = [60, 300, 900, 1800, 3600];
        $delay = $delays[min(max(0, $attempts - 1), count($delays) - 1)];
        $message = EmailService::safeError($exception);
        $wipe = !$retry && (bool) ($job['sensitive'] ?? false);
        $wipeExpression = Database::isPostgreSql() ? 'CAST(:wipe AS BOOLEAN)' : ':wipe=1';
        $statement = Database::connection()->prepare("UPDATE email_logs SET status=:status,error_code=:code,error_message=:message,available_at=:available,locked_at=NULL,lock_token=NULL,payload_encrypted=CASE WHEN {$wipeExpression} THEN NULL ELSE payload_encrypted END,updated_at=:now WHERE id=:id AND lock_token=:token");
        $now = gmdate('Y-m-d H:i:s');
        $statement->execute([
            'status' => $retry ? 'queued' : 'failed', 'code' => substr(get_class($exception), 0, 80), 'message' => $message,
            'available' => gmdate('Y-m-d H:i:s', time() + ($retry ? $delay : 0)), 'wipe' => $wipe ? 1 : 0,
            'now' => $now, 'id' => (int) $job['id'], 'token' => (string) $job['lock_token'],
        ]);
        $settings = Database::connection()->prepare('UPDATE email_settings SET last_error=:error WHERE id=1');
        $settings->execute(['error' => $message]);
    }

    /** @return array{sent:int,delivered:int,failed:int,queued:int,total:int} */
    public static function metrics(int $days = 30): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - max(1, min(365, $days)) * 86400);
        $statement = Database::connection()->prepare("SELECT COUNT(*) AS total,COALESCE(SUM(CASE WHEN status IN ('sent','delivered') THEN 1 ELSE 0 END),0) AS sent,COALESCE(SUM(CASE WHEN status='delivered' THEN 1 ELSE 0 END),0) AS delivered,COALESCE(SUM(CASE WHEN status IN ('failed','bounced','rejected') THEN 1 ELSE 0 END),0) AS failed,COALESCE(SUM(CASE WHEN status IN ('queued','processing') THEN 1 ELSE 0 END),0) AS queued FROM email_logs WHERE created_at>=:since");
        $statement->execute(['since' => $since]);
        $row = $statement->fetch() ?: [];
        return ['sent' => (int) ($row['sent'] ?? 0), 'delivered' => (int) ($row['delivered'] ?? 0), 'failed' => (int) ($row['failed'] ?? 0), 'queued' => (int) ($row['queued'] ?? 0), 'total' => (int) ($row['total'] ?? 0)];
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit = 10): array
    {
        $statement = Database::connection()->prepare('SELECT * FROM email_logs ORDER BY created_at DESC,id DESC LIMIT ' . max(1, min(100, $limit)));
        $statement->execute();
        return $statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public static function latestFailure(): ?array
    {
        $statement = Database::connection()->query("SELECT id,template_key,recipient,error_message,updated_at FROM email_logs WHERE status IN ('failed','bounced','rejected') ORDER BY updated_at DESC,id DESC LIMIT 1");
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM email_logs WHERE id=:id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function search(array $filters, int $limit = 100): array
    {
        $where = [];
        $params = [];
        if (($filters['status'] ?? '') !== '') {
            $where[] = 'status=:status';
            $params['status'] = (string) $filters['status'];
        }
        if (($filters['template'] ?? '') !== '') {
            $where[] = 'template_key=:template';
            $params['template'] = (string) $filters['template'];
        }
        if (($filters['recipient'] ?? '') !== '') {
            $where[] = 'LOWER(recipient) LIKE :recipient';
            $params['recipient'] = '%' . strtolower((string) $filters['recipient']) . '%';
        }
        if (($filters['provider'] ?? '') !== '') {
            $where[] = 'provider=:provider';
            $params['provider'] = (string) $filters['provider'];
        }
        if ((int) ($filters['days'] ?? 0) > 0) {
            $where[] = 'created_at>=:since';
            $params['since'] = gmdate('Y-m-d H:i:s', time() - min(365, (int) $filters['days']) * 86400);
        }
        $sql = 'SELECT * FROM email_logs' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY created_at DESC,id DESC LIMIT ' . max(1, min(500, $limit));
        $statement = Database::connection()->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    }

    public static function retry(int $adminId, int $id): void
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = 'SELECT * FROM email_logs WHERE id=:id';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $statement = $pdo->prepare($query);
            $statement->execute(['id' => $id]);
            $job = $statement->fetch();
            if (!is_array($job) || (string) $job['status'] !== 'failed') {
                throw new LogicException('Somente envios com falha podem ser reenviados.');
            }
            if ((bool) $job['sensitive']) {
                throw new LogicException('Este e-mail contém credencial temporária. Gere um novo pelo fluxo original.');
            }
            if (trim((string) ($job['payload_encrypted'] ?? '')) === '') {
                throw new LogicException('O conteúdo deste envio não está mais disponível.');
            }
            $update = $pdo->prepare("UPDATE email_logs SET status='queued',attempts=0,error_code=NULL,error_message=NULL,available_at=:now,queued_at=:now,updated_at=:now WHERE id=:id");
            $update->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
            AdminAuditRepository::recordStrict($adminId, 'email_delivery.requeued', 'email_log', $id);
            $pdo->commit();
            WorkerRuntime::signal('email', $id);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}
