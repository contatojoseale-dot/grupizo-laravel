<?php

declare(strict_types=1);

final class EmailTemplateRepository
{
    /** @var array<string,array{label:string,description:string,order:int}> */
    private const CATEGORIES = [
        'account_security' => ['label' => 'Conta e segurança', 'description' => 'Acesso, credenciais e alertas de proteção da conta.', 'order' => 10],
        'team' => ['label' => 'Equipe', 'description' => 'Convites, acessos e mudanças relevantes de permissão.', 'order' => 20],
        'billing' => ['label' => 'Assinatura e pagamentos', 'description' => 'Ciclo da assinatura, cobranças e mudanças de plano.', 'order' => 30],
        'trial' => ['label' => 'Trial', 'description' => 'Início, lembretes e conversão do período de avaliação.', 'order' => 40],
        'cancellation' => ['label' => 'Cancelamento', 'description' => 'Solicitação, confirmação e reversão de cancelamentos.', 'order' => 50],
        'refunds' => ['label' => 'Reembolso', 'description' => 'Acompanhamento completo de solicitações de reembolso.', 'order' => 60],
        'invoices' => ['label' => 'Notas fiscais', 'description' => 'Emissão, disponibilidade e cancelamento de documentos fiscais.', 'order' => 70],
        'reports' => ['label' => 'Relatórios', 'description' => 'Avisos de geração e entrega de relatórios.', 'order' => 80],
        'support' => ['label' => 'Suporte', 'description' => 'Atualizações importantes do atendimento ao cliente.', 'order' => 90],
    ];

    private const GLOBAL_VARIABLES = ['nome', 'empresa', 'email', 'email_suporte', 'app_url', 'ano'];

    /** @return list<array<string,mixed>> */
    public static function all(string $query = '', string $category = '', string $status = ''): array
    {
        self::syncDefaults();
        $rows = Database::connection()->query('SELECT * FROM email_templates ORDER BY display_order, name')->fetchAll();
        $query = function_exists('mb_strtolower') ? mb_strtolower(trim($query), 'UTF-8') : strtolower(trim($query));
        return array_values(array_filter($rows, static function (array $row) use ($query, $category, $status): bool {
            if ($category !== '' && (string) $row['category_key'] !== $category) {
                return false;
            }
            if ($status === 'enabled' && !(bool) $row['is_enabled']) {
                return false;
            }
            if ($status === 'disabled' && (bool) $row['is_enabled']) {
                return false;
            }
            if ($status === 'customized' && !self::isCustomized($row)) {
                return false;
            }
            if ($query === '') {
                return true;
            }
            $haystack = implode(' ', [(string) $row['name'], (string) $row['description'], (string) $row['subject'], (string) $row['template_key']]);
            $haystack = function_exists('mb_strtolower') ? mb_strtolower($haystack, 'UTF-8') : strtolower($haystack);
            return str_contains($haystack, $query);
        }));
    }

    /** @return array<string,array{label:string,description:string,order:int}> */
    public static function categories(): array
    {
        return self::CATEGORIES;
    }

    /** @return array{total:int,enabled:int,customized:int,categories:int} */
    public static function summary(): array
    {
        $templates = self::all();
        return [
            'total' => count($templates),
            'enabled' => count(array_filter($templates, static fn (array $row): bool => (bool) $row['is_enabled'])),
            'customized' => count(array_filter($templates, static fn (array $row): bool => self::isCustomized($row))),
            'categories' => count(self::CATEGORIES),
        ];
    }

    /** @return array<string,mixed>|null */
    public static function find(string $key): ?array
    {
        self::syncDefaults();
        $statement = Database::connection()->prepare('SELECT * FROM email_templates WHERE template_key=:key');
        $statement->execute(['key' => $key]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $row['variables'] = self::decodeVariables((string) $row['variables_json']);
        $row['is_customized'] = self::isCustomized($row);
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public static function revisions(string $key, int $limit = 8): array
    {
        $statement = Database::connection()->prepare(
            'SELECT revisions.*, admins.display_name AS admin_name FROM email_template_revisions revisions '
            . 'LEFT JOIN admin_users admins ON admins.id=revisions.changed_by_admin_id '
            . 'WHERE revisions.template_key=:key ORDER BY revisions.created_at DESC,revisions.id DESC LIMIT ' . max(1, min(30, $limit))
        );
        $statement->execute(['key' => $key]);
        return $statement->fetchAll();
    }

    public static function save(int $adminId, string $key, string $subject, string $body, bool $enabled, string $idempotencyKey): void
    {
        $template = self::find($key);
        if ($template === null) {
            throw new LogicException('Template de e-mail não encontrado.');
        }
        self::saveContent($adminId, $key, $subject, (string) ($template['content_mode'] ?? 'text'), $body, (string) ($template['html_content'] ?? ''), $enabled, $idempotencyKey);
    }

    public static function saveContent(int $adminId, string $key, string $subject, string $mode, string $body, string $html, bool $enabled, string $idempotencyKey): void
    {
        $template = self::find($key);
        if ($template === null) {
            throw new LogicException('Template de e-mail não encontrado.');
        }
        [$subject, $mode, $body, $html] = self::validateContent($template, $subject, $mode, $body, $html);
        if ((bool) ($template['is_required'] ?? false)) {
            $enabled = true;
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if (!AdminAuditRepository::claimIdempotency($adminId, 'email_template.save', $idempotencyKey)) {
                throw new LogicException('Esta alteração já foi processada.');
            }
            $query = 'SELECT subject,content_mode,body_text,html_content,is_enabled FROM email_templates WHERE template_key=:key';
            if (Database::supportsForUpdate()) {
                $query .= ' FOR UPDATE';
            }
            $currentStatement = $pdo->prepare($query);
            $currentStatement->execute(['key' => $key]);
            $current = $currentStatement->fetch();
            if (!is_array($current)) {
                throw new LogicException('Template de e-mail não encontrado.');
            }
            self::recordRevision($pdo, $key, $current, $adminId);
            $update = $pdo->prepare('UPDATE email_templates SET subject=:subject,content_mode=:mode,body_text=:body,html_content=:html,is_enabled=:enabled,updated_by_admin_id=:admin,updated_at=:now WHERE template_key=:key');
            $update->execute(['subject' => $subject, 'mode' => $mode, 'body' => $body, 'html' => $html !== '' ? $html : null, 'enabled' => $enabled ? 1 : 0, 'admin' => $adminId, 'now' => gmdate('Y-m-d H:i:s'), 'key' => $key]);
            AdminAuditRepository::recordStrict($adminId, 'email_template.updated', 'email_template', $key, null, [
                'subject_changed' => !hash_equals((string) $current['subject'], $subject),
                'body_changed' => !hash_equals((string) $current['body_text'], $body),
                'html_changed' => !hash_equals((string) ($current['html_content'] ?? ''), $html),
                'mode_before' => (string) ($current['content_mode'] ?? 'text'),
                'mode_after' => $mode,
                'enabled_before' => (bool) $current['is_enabled'],
                'enabled_after' => $enabled,
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function restoreDefault(int $adminId, string $key, string $idempotencyKey): void
    {
        $template = self::find($key);
        if ($template === null) {
            throw new LogicException('Template de e-mail não encontrado.');
        }
        self::saveContent($adminId, $key, (string) $template['default_subject'], 'text', (string) $template['default_body_text'], (string) ($template['default_html_content'] ?? ''), (bool) $template['is_enabled'], $idempotencyKey);
        AdminAuditRepository::record($adminId, 'email_template.restored', 'email_template', $key);
    }

    public static function restoreRevision(int $adminId, string $key, int $revisionId, string $idempotencyKey): void
    {
        $statement = Database::connection()->prepare('SELECT * FROM email_template_revisions WHERE id=:id AND template_key=:key');
        $statement->execute(['id' => $revisionId, 'key' => $key]);
        $revision = $statement->fetch();
        if (!is_array($revision)) {
            throw new LogicException('Versão do template não encontrada.');
        }
        self::saveContent(
            $adminId,
            $key,
            (string) $revision['subject'],
            (string) ($revision['content_mode'] ?? 'text'),
            (string) $revision['body_text'],
            (string) ($revision['html_content'] ?? ''),
            (bool) $revision['is_enabled'],
            $idempotencyKey,
        );
        AdminAuditRepository::record($adminId, 'email_template.revision_restored', 'email_template', $key, null, ['revision_id' => $revisionId]);
    }

    /** @param array<string,mixed> $template @return array{string,string} */
    public static function validateDraft(array $template, string $subject, string $body): array
    {
        [$subject, , $body] = self::validateContent($template, $subject, 'text', $body, (string) ($template['html_content'] ?? ''));
        return [$subject, $body];
    }

    /** @param array<string,mixed> $template @return array{string,string,string,string} */
    public static function validateContent(array $template, string $subject, string $mode, string $body, string $html): array
    {
        $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? '');
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['text', 'html'], true)) {
            throw new LogicException('Selecione o modo Texto ou HTML.');
        }
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        $html = trim(str_replace(["\r\n", "\r"], "\n", $html));
        if (Security::stringLength($subject) < 3 || Security::stringLength($subject) > 200) {
            throw new LogicException('O assunto deve ter entre 3 e 200 caracteres.');
        }
        if ($mode === 'text' && (Security::stringLength($body) < 20 || Security::stringLength($body) > 12000)) {
            throw new LogicException('O conteúdo em texto deve ter entre 20 e 12.000 caracteres.');
        }
        if ($mode === 'html') {
            if (Security::stringLength($html) < 20 || Security::stringLength($html) > 60000) {
                throw new LogicException('O conteúdo HTML deve ter entre 20 e 60.000 caracteres.');
            }
            $html = EmailHtmlSanitizer::clean($html);
        }
        $allowed = self::decodeVariables((string) ($template['variables_json'] ?? '[]'));
        $unknown = array_values(array_diff(self::extractVariables($subject . "\n" . $body . "\n" . $html), $allowed));
        if ($unknown !== []) {
            throw new LogicException('Variável não permitida: {{' . $unknown[0] . '}}.');
        }
        return [$subject, $mode, $body, $html];
    }

    /** @param array<string,mixed> $row */
    public static function isCustomized(array $row): bool
    {
        return !hash_equals((string) $row['default_subject'], (string) $row['subject'])
            || !hash_equals((string) $row['default_body_text'], (string) $row['body_text'])
            || (string) ($row['content_mode'] ?? 'text') !== 'text'
            || trim((string) ($row['html_content'] ?? '')) !== trim((string) ($row['default_html_content'] ?? ''));
    }

    public static function syncDefaults(): void
    {
        static $synced = false;
        if ($synced) {
            return;
        }
        $pdo = Database::connection();
        $existing = array_fill_keys(array_map('strval', $pdo->query('SELECT template_key FROM email_templates')->fetchAll(PDO::FETCH_COLUMN)), true);
        $insert = $pdo->prepare('INSERT INTO email_templates (template_key,category_key,category_label,name,description,subject,body_text,default_subject,default_body_text,variables_json,is_enabled,is_required,display_order) VALUES (:key,:category,:category_label,:name,:description,:subject,:body,:default_subject,:default_body,:variables,:enabled,:required,:display_order)');
        foreach (self::definitions() as $definition) {
            if (isset($existing[$definition['key']])) {
                continue;
            }
            $parameters = [
                'key' => $definition['key'], 'category' => $definition['category'], 'category_label' => self::CATEGORIES[$definition['category']]['label'],
                'name' => $definition['name'], 'description' => $definition['description'], 'default_subject' => $definition['subject'],
                'default_body' => $definition['body'], 'variables' => json_encode($definition['variables'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'required' => $definition['required'] ? 1 : 0, 'display_order' => self::CATEGORIES[$definition['category']]['order'] * 100 + $definition['order'],
            ];
            try {
                $insert->execute($parameters + ['subject' => $definition['subject'], 'body' => $definition['body'], 'enabled' => $definition['enabled'] ? 1 : 0]);
            } catch (PDOException $exception) {
                if (!Database::isUniqueViolation($exception)) {
                    throw $exception;
                }
            }
        }
        $synced = true;
    }

    /** @return list<array{key:string,category:string,name:string,description:string,subject:string,body:string,variables:list<string>,enabled:bool,required:bool,order:int}> */
    private static function definitions(): array
    {
        $definitions = [];
        $add = static function (string $key, string $category, string $name, string $description, string $subject, string $message, ?string $ctaLabel = null, ?string $ctaVariable = null, bool $enabled = true, bool $required = false) use (&$definitions): void {
            $body = "Olá, {{nome}}!\n\n" . $message;
            if ($ctaLabel !== null && $ctaVariable !== null) {
                $body .= "\n\n[{$ctaLabel}]({{{$ctaVariable}}})";
            }
            $body .= "\n\nSe precisar de ajuda, fale com a gente em {{email_suporte}}.\n\nEquipe Grupizo";
            $variables = array_values(array_unique(array_merge(self::GLOBAL_VARIABLES, self::extractVariables($subject . "\n" . $body))));
            $definitions[] = ['key' => $key, 'category' => $category, 'name' => $name, 'description' => $description, 'subject' => $subject, 'body' => $body, 'variables' => $variables, 'enabled' => $enabled, 'required' => $required, 'order' => count(array_filter($definitions, static fn (array $item): bool => $item['category'] === $category)) + 1];
        };

        $add('account.email_confirmation', 'account_security', 'Confirmação de e-mail', 'Valida o endereço usado no cadastro.', 'Confirme seu e-mail na Grupizo', 'Confirme seu e-mail para ativar a conta da {{empresa}}. Este link expira em {{expiration_hours}} horas.', 'Confirmar meu e-mail', 'confirmation_url', true, true);
        $add('account.welcome', 'account_security', 'Boas-vindas', 'Recebe o cliente depois da ativação da conta.', 'Boas-vindas à Grupizo, {{nome}}!', 'Sua conta está pronta. Você já pode organizar clientes, conectar o WhatsApp e criar sua primeira campanha.', 'Acessar minha conta', 'app_url');
        $add('account.password_recovery', 'account_security', 'Recuperação de senha', 'Envia o link seguro de redefinição.', 'Redefina sua senha na Grupizo', 'Recebemos uma solicitação para redefinir sua senha. O link expira em {{expiration_hours}} hora. Se não foi você, ignore esta mensagem.', 'Criar nova senha', 'recovery_url', true, true);
        $add('account.password_changed', 'account_security', 'Senha alterada', 'Confirma uma troca de senha concluída.', 'Sua senha foi alterada', 'A senha da sua conta foi alterada em {{changed_at}}. Se você não reconhece essa ação, proteja sua conta imediatamente.', 'Revisar segurança', 'security_url');
        $add('account.two_factor_code', 'account_security', 'Código de autenticação / 2FA', 'Entrega um código temporário de acesso.', '{{code}} é seu código da Grupizo', 'Use o código {{code}} para continuar. Ele expira em {{expiration_minutes}} minutos e nunca deve ser compartilhado.');
        $add('account.suspicious_login', 'account_security', 'Novo login ou dispositivo', 'Alerta sobre um acesso que merece revisão.', 'Novo acesso à sua conta Grupizo', 'Detectamos um acesso em {{login_at}}, usando {{device}} de {{location}}. Se foi você, nenhuma ação é necessária.', 'Revisar acessos', 'security_url');
        $add('account.email_changed', 'account_security', 'E-mail da conta alterado', 'Confirma a troca do endereço principal.', 'O e-mail da sua conta foi alterado', 'O e-mail de acesso mudou de {{old_email}} para {{new_email}} em {{changed_at}}. Se você não reconhece essa alteração, fale conosco agora.');
        $add('account.access_status', 'account_security', 'Conta bloqueada ou restaurada', 'Informa bloqueio ou liberação do acesso.', 'Atualização importante sobre sua conta', 'O acesso à sua conta está {{access_status}}. Motivo: {{reason}}. {{next_step}}');

        $add('team.invitation', 'team', 'Convite para entrar na empresa', 'Convida uma pessoa para a equipe.', 'Você foi convidado para a equipe da {{empresa}}', '{{inviter_name}} convidou você para colaborar na {{empresa}}. O convite expira em {{expiration_days}} dias.', 'Aceitar convite', 'invitation_url', true, true);
        $add('team.invitation_accepted', 'team', 'Convite aceito', 'Avisa o responsável que uma pessoa entrou.', '{{member_name}} entrou na equipe da {{empresa}}', '{{member_name}} ({{member_email}}) aceitou o convite e agora tem acesso à empresa.', 'Gerenciar equipe', 'team_url');
        $add('team.member_removed', 'team', 'Usuário removido da empresa', 'Confirma a remoção de um acesso.', 'Seu acesso à {{empresa}} foi removido', 'Seu acesso à empresa {{empresa}} foi removido por {{removed_by}} em {{changed_at}}. Sua conta pessoal permanece segura.');
        $add('team.permissions_changed', 'team', 'Permissões alteradas', 'Enviado somente em mudanças relevantes de acesso.', 'Suas permissões na {{empresa}} foram alteradas', 'Suas permissões foram atualizadas por {{changed_by}}. Novo acesso: {{permission_summary}}.', 'Ver meus acessos', 'team_url');

        $add('billing.subscription_created', 'billing', 'Assinatura criada', 'Confirma o início de uma assinatura.', 'Sua assinatura {{plan_name}} foi criada', 'A assinatura do plano {{plan_name}} foi criada por {{amount}} no ciclo {{billing_cycle}}. Próxima cobrança: {{next_billing_date}}.', 'Ver assinatura', 'billing_url');
        $add('billing.payment_approved', 'billing', 'Pagamento aprovado', 'Confirma um pagamento compensado.', 'Pagamento de {{amount}} aprovado', 'Recebemos o pagamento de {{amount}} referente ao plano {{plan_name}}. Código da transação: {{transaction_code}}.', 'Ver comprovante', 'receipt_url');
        $add('billing.payment_pending', 'billing', 'Pagamento pendente', 'Informa que a cobrança ainda aguarda conclusão.', 'Seu pagamento está pendente', 'A cobrança de {{amount}} do plano {{plan_name}} ainda está pendente. Vencimento: {{due_date}}.', 'Acompanhar pagamento', 'payment_url');
        $add('billing.payment_declined', 'billing', 'Pagamento recusado', 'Solicita a revisão do meio de pagamento.', 'Não conseguimos aprovar seu pagamento', 'A cobrança de {{amount}} foi recusada. Motivo informado: {{reason}}. Atualize a forma de pagamento para evitar interrupções.', 'Atualizar pagamento', 'billing_url');
        $add('billing.recurring_failure', 'billing', 'Falha em cobrança recorrente', 'Avisa sobre uma tentativa automática sem sucesso.', 'Falha na renovação da sua assinatura', 'Não conseguimos cobrar {{amount}}. Faremos uma nova tentativa em {{retry_date}}; atualize seus dados antes dessa data.', 'Resolver cobrança', 'billing_url');
        $add('billing.suspended', 'billing', 'Assinatura suspensa', 'Informa suspensão por inadimplência.', 'Sua assinatura foi suspensa', 'A assinatura {{plan_name}} foi suspensa por falta de pagamento. Seus dados permanecem preservados conforme nossa política.', 'Reativar assinatura', 'billing_url');
        $add('billing.reactivated', 'billing', 'Assinatura reativada', 'Confirma o retorno do acesso contratado.', 'Sua assinatura está ativa novamente', 'O plano {{plan_name}} foi reativado e os recursos contratados já estão disponíveis.', 'Acessar a Grupizo', 'app_url');
        $add('billing.plan_upgrade', 'billing', 'Upgrade de plano', 'Confirma a mudança para um plano superior.', 'Upgrade para {{new_plan}} confirmado', 'Seu plano mudou de {{old_plan}} para {{new_plan}}. O novo valor é {{amount}} por {{billing_cycle}} e os novos limites já estão ativos.', 'Ver novo plano', 'billing_url');
        $add('billing.plan_downgrade', 'billing', 'Downgrade de plano', 'Confirma a mudança para um plano inferior.', 'Alteração para {{new_plan}} confirmada', 'Seu plano mudará de {{old_plan}} para {{new_plan}} em {{effective_date}}. Até lá, os limites atuais continuam válidos.', 'Revisar alteração', 'billing_url');
        $add('billing.plan_change_scheduled', 'billing', 'Alteração de plano agendada', 'Registra uma troca programada para outra data.', 'Sua alteração de plano foi agendada', 'A mudança para {{new_plan}} está agendada para {{effective_date}}. Você pode revisar ou desfazer a solicitação antes dessa data.', 'Gerenciar assinatura', 'billing_url');
        $add('billing.subscription_renewed', 'billing', 'Assinatura renovada', 'Confirma a renovação e oferece comprovante.', 'Assinatura renovada com sucesso', 'Sua assinatura {{plan_name}} foi renovada por {{amount}}. O novo período vai até {{period_end}}.', 'Abrir comprovante', 'receipt_url');

        $add('trial.started', 'trial', 'Trial iniciado', 'Orienta o cliente no primeiro dia de teste.', 'Seu período de teste começou', 'Você tem acesso ao plano {{plan_name}} até {{trial_end_date}}. Aproveite para conectar seu WhatsApp e testar uma campanha.', 'Começar agora', 'app_url');
        $add('trial.ends_in_3_days', 'trial', 'Trial termina em 3 dias', 'Lembra o cliente com antecedência.', 'Seu período de teste termina em 3 dias', 'O acesso de avaliação termina em {{trial_end_date}}. Escolha um plano para manter suas campanhas e automações ativas.', 'Escolher plano', 'plans_url');
        $add('trial.ends_tomorrow', 'trial', 'Trial termina amanhã', 'Lembrete opcional na véspera do encerramento.', 'Seu período de teste termina amanhã', 'Seu trial termina em {{trial_end_date}}. Assine agora para manter a operação sem interrupção.', 'Ver planos', 'plans_url', false);
        $add('trial.ended', 'trial', 'Trial encerrado', 'Informa o fim do acesso de avaliação.', 'Seu período de teste terminou', 'O trial do plano {{plan_name}} terminou. Seus dados foram preservados e voltarão a ficar disponíveis quando você escolher um plano.', 'Reativar acesso', 'plans_url');
        $add('trial.converted', 'trial', 'Trial convertido em assinatura', 'Comemora a conversão para cliente pagante.', 'Sua assinatura Grupizo está ativa', 'Seu trial foi convertido no plano {{plan_name}}. Obrigado por continuar com a gente! Próxima cobrança: {{next_billing_date}}.', 'Acessar a Grupizo', 'app_url');

        $add('cancellation.requested', 'cancellation', 'Cancelamento solicitado', 'Confirma o recebimento da solicitação.', 'Recebemos sua solicitação de cancelamento', 'Registramos o pedido para o plano {{plan_name}} em {{requested_at}}. Protocolo: {{protocol}}.', 'Acompanhar solicitação', 'billing_url');
        $add('cancellation.confirmed', 'cancellation', 'Cancelamento confirmado', 'Confirma que a assinatura foi cancelada.', 'Cancelamento da assinatura confirmado', 'A assinatura {{plan_name}} foi cancelada. Seus dados seguirão a política de retenção informada nos termos.', 'Ver detalhes', 'billing_url');
        $add('cancellation.active_until', 'cancellation', 'Acesso ativo até uma data', 'Explica o período restante após cancelar.', 'Sua assinatura ficará ativa até {{active_until}}', 'O cancelamento está confirmado, mas você pode usar todos os recursos do plano {{plan_name}} até {{active_until}}.', 'Continuar usando', 'app_url');
        $add('cancellation.reversed', 'cancellation', 'Cancelamento desfeito', 'Confirma a retirada do pedido de cancelamento.', 'Seu cancelamento foi desfeito', 'A assinatura {{plan_name}} continuará ativa e a próxima cobrança está prevista para {{next_billing_date}}.', 'Ver assinatura', 'billing_url');

        $add('refund.request_received', 'refunds', 'Solicitação recebida', 'Confirma a abertura do pedido de reembolso.', 'Recebemos sua solicitação de reembolso', 'O pedido de {{amount}} foi registrado com o protocolo {{protocol}}. A análise pode levar até {{review_days}} dias úteis.', 'Acompanhar pedido', 'refund_url');
        $add('refund.approved', 'refunds', 'Reembolso aprovado', 'Comunica a aprovação da devolução.', 'Seu reembolso foi aprovado', 'O reembolso de {{amount}} foi aprovado. O prazo para aparecer na sua conta depende do meio de pagamento.', 'Ver detalhes', 'refund_url');
        $add('refund.declined', 'refunds', 'Reembolso recusado', 'Explica a conclusão negativa da análise.', 'Atualização sobre seu pedido de reembolso', 'O pedido {{protocol}} não foi aprovado. Motivo: {{reason}}. Se tiver dúvidas, responda ao chamado {{support_ticket}}.');
        $add('refund.processed', 'refunds', 'Reembolso processado', 'Confirma que a devolução foi enviada.', 'Reembolso de {{amount}} processado', 'O reembolso foi processado em {{processed_at}} para o meio de pagamento {{payment_method}}. Referência: {{transaction_code}}.', 'Abrir comprovante', 'receipt_url');

        $add('invoice.issued', 'invoices', 'Nota fiscal emitida', 'Avisa que o documento fiscal foi gerado.', 'Nota fiscal {{invoice_number}} emitida', 'A nota fiscal referente ao pagamento de {{amount}} foi emitida para {{company_document}}.', 'Baixar nota fiscal', 'invoice_url');
        $add('invoice.available', 'invoices', 'Nota fiscal disponível', 'Entrega o acesso ao arquivo da nota.', 'Sua nota fiscal está disponível', 'O documento fiscal {{invoice_number}}, referente ao período {{billing_period}}, já pode ser consultado.', 'Acessar nota fiscal', 'invoice_url');
        $add('invoice.cancelled', 'invoices', 'Nota fiscal cancelada', 'Informa um cancelamento fiscal quando necessário.', 'Nota fiscal {{invoice_number}} cancelada', 'A nota fiscal {{invoice_number}} foi cancelada em {{cancelled_at}}. Motivo: {{reason}}. Uma substituta será emitida quando aplicável.');

        $add('report.ready', 'reports', 'Relatório solicitado pronto', 'Avisa quando a geração termina.', 'Seu relatório {{report_name}} está pronto', 'O relatório da campanha {{campaign_name}}, referente a {{report_period}}, terminou de ser gerado.', 'Abrir relatório', 'report_url');
        $add('report.delivered', 'reports', 'Relatório enviado', 'Confirma a entrega ou o anexo solicitado.', 'Relatório {{report_name}} enviado', 'O relatório da campanha {{campaign_name}} foi enviado para {{recipient_email}} em {{sent_at}}.');
        $add('report.monthly', 'reports', 'Relatório mensal', 'Resumo mensal enviado apenas para clientes optantes.', 'Resumo mensal da campanha {{campaign_name}}', 'Seu relatório de {{report_month}} está pronto: {{member_total}} membros atuais, {{growth_rate}} de crescimento e {{evasion_rate}} de evasão.', 'Ver relatório completo', 'report_url', false);

        $add('support.ticket_created', 'support', 'Chamado criado', 'Confirma a abertura de um atendimento.', 'Chamado {{ticket_code}} recebido', 'Recebemos sua solicitação sobre {{ticket_subject}}. Prioridade: {{priority}}. Nossa equipe responderá pelo mesmo chamado.', 'Acompanhar chamado', 'ticket_url');
        $add('support.new_reply', 'support', 'Nova resposta do suporte', 'Avisa quando o atendimento recebe uma resposta.', 'Nova resposta no chamado {{ticket_code}}', '{{agent_name}} respondeu ao seu chamado sobre {{ticket_subject}}: {{reply_preview}}', 'Ler resposta', 'ticket_url');
        $add('support.ticket_closed', 'support', 'Chamado encerrado', 'Confirma a conclusão do atendimento.', 'Chamado {{ticket_code}} encerrado', 'O chamado sobre {{ticket_subject}} foi encerrado em {{closed_at}}. Se o problema continuar, você pode reabrir ou iniciar um novo atendimento.', 'Ver atendimento', 'ticket_url');

        return $definitions;
    }

    /** @return list<string> */
    private static function extractVariables(string $value): array
    {
        preg_match_all('/{{\s*([a-z][a-z0-9_]*)\s*}}/i', $value, $matches);
        return array_values(array_unique(array_map('strtolower', $matches[1] ?? [])));
    }

    /** @return list<string> */
    private static function decodeVariables(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<string,mixed> $current */
    private static function recordRevision(PDO $pdo, string $key, array $current, int $adminId): void
    {
        $statement = $pdo->prepare('INSERT INTO email_template_revisions (template_key,subject,content_mode,body_text,html_content,is_enabled,changed_by_admin_id) VALUES (:key,:subject,:mode,:body,:html,:enabled,:admin)');
        $statement->execute(['key' => $key, 'subject' => $current['subject'], 'mode' => (string) ($current['content_mode'] ?? 'text'), 'body' => $current['body_text'], 'html' => $current['html_content'] ?? null, 'enabled' => (bool) $current['is_enabled'] ? 1 : 0, 'admin' => $adminId]);
    }
}
