<?php

declare(strict_types=1);

final class EmailTemplateService
{
    /** @param array<string,mixed> $variables */
    public static function send(string $templateKey, string $to, array $variables = []): bool
    {
        return EmailService::queueTemplate($templateKey, $to, $variables) !== false;
    }

    /** @param array<string,mixed> $variables @return array{subject:string,text:string,html:string} */
    public static function render(string $templateKey, array $variables = []): array
    {
        $template = EmailTemplateRepository::find($templateKey);
        if ($template === null) {
            throw new LogicException('Template de e-mail não encontrado.');
        }
        return self::renderTemplate($template, $variables);
    }

    /** @param array<string,mixed> $template @param array<string,mixed> $variables @return array{subject:string,text:string,html:string} */
    public static function renderTemplate(array $template, array $variables = [], ?string $draftSubject = null, ?string $draftBody = null, ?string $draftMode = null, ?string $draftHtml = null): array
    {
        $subject = $draftSubject ?? (string) $template['subject'];
        $mode = $draftMode ?? (string) ($template['content_mode'] ?? 'text');
        $body = $draftBody ?? (string) $template['body_text'];
        $htmlBody = $draftHtml ?? (string) ($template['html_content'] ?? '');
        if ($draftSubject !== null || $draftBody !== null || $draftMode !== null || $draftHtml !== null) {
            [$subject, $mode, $body, $htmlBody] = EmailTemplateRepository::validateContent($template, $subject, $mode, $body, $htmlBody);
        }
        $values = array_replace(self::defaultVariables(), self::stringVariables($variables));
        $subject = self::interpolate($subject, $values, true);
        if ($mode === 'html') {
            $templateHtml = EmailHtmlSanitizer::clean($htmlBody);
            $renderedHtml = EmailHtmlSanitizer::clean(self::interpolate($templateHtml, $values, false));
            $plain = trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?\s*>/i', "\n", $renderedHtml) ?? $renderedHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return ['subject' => $subject, 'text' => $plain, 'html' => $renderedHtml];
        }
        $text = self::interpolate($body, $values, false);
        $plain = preg_replace('/\[([^\]]+)]\((https?:\/\/[^\s)]+)\)/u', '$1: $2', $text) ?? $text;
        return ['subject' => $subject, 'text' => $plain, 'html' => self::emailDocument(
            $subject,
            $text,
            null,
            (string) ($values['email_suporte'] ?? ''),
            (string) ($values['app_url'] ?? Config::appUrl())
        )];
    }

    /** @return array<string,string> */
    public static function sampleVariables(): array
    {
        return self::defaultVariables() + [
            'expiration_hours' => '24', 'confirmation_url' => Config::appUrl() . '/verify-email.php?exemplo=1',
            'recovery_url' => Config::appUrl() . '/reset-password.php?exemplo=1', 'changed_at' => '10/09/2026 às 14:30',
            'security_url' => Config::appUrl() . '/settings-security.php', 'code' => '482 913', 'expiration_minutes' => '10',
            'login_at' => '10/09/2026 às 14:30', 'device' => 'Chrome no Windows', 'location' => 'São Paulo, SP',
            'old_email' => 'antigo@empresa.com.br', 'new_email' => 'novo@empresa.com.br', 'access_status' => 'restaurado',
            'reason' => 'Atualização concluída com segurança', 'next_step' => 'Você já pode acessar normalmente.',
            'inviter_name' => 'José', 'expiration_days' => '7', 'invitation_url' => Config::appUrl() . '/accept-invite.php?exemplo=1',
            'member_name' => 'Mariana Souza', 'member_email' => 'mariana@empresa.com.br', 'team_url' => Config::appUrl() . '/settings-team.php',
            'removed_by' => 'José', 'changed_by' => 'José', 'permission_summary' => 'Campanhas e relatórios dos clientes liberados',
            'plan_name' => 'Plus', 'amount' => 'R$ 297,00', 'billing_cycle' => 'mensal', 'next_billing_date' => '10/10/2026',
            'billing_url' => Config::appUrl() . '/settings-billing.php', 'transaction_code' => 'GP-938382381',
            'receipt_url' => Config::appUrl() . '/settings-billing.php?comprovante=exemplo', 'due_date' => '12/09/2026',
            'payment_url' => Config::appUrl() . '/settings-billing.php?pagamento=exemplo', 'retry_date' => '13/09/2026',
            'old_plan' => 'Free', 'new_plan' => 'Plus', 'effective_date' => '10/10/2026', 'period_end' => '10/10/2026',
            'trial_end_date' => '13/09/2026', 'plans_url' => Config::appUrl() . '/plans.php', 'requested_at' => '10/09/2026 às 14:30',
            'protocol' => 'GZ-20260910-1842', 'active_until' => '10/10/2026', 'refund_url' => Config::appUrl() . '/settings-billing.php?reembolso=exemplo',
            'review_days' => '5', 'support_ticket' => '#1842', 'processed_at' => '10/09/2026 às 16:20',
            'payment_method' => 'cartão final 4242', 'invoice_number' => 'NF-2026-001842', 'company_document' => '12.345.678/0001-90',
            'invoice_url' => Config::appUrl() . '/settings-billing.php?nota=exemplo', 'billing_period' => 'setembro de 2026',
            'cancelled_at' => '10/09/2026 às 16:20', 'report_name' => 'Performance de setembro', 'campaign_name' => 'Lançamento Plus',
            'report_period' => '01/09/2026 a 30/09/2026', 'report_url' => Config::appUrl() . '/report.php?id=exemplo',
            'recipient_email' => 'diretoria@empresa.com.br', 'sent_at' => '10/09/2026 às 16:20', 'report_month' => 'setembro de 2026',
            'member_total' => '4.892', 'growth_rate' => '12,4%', 'evasion_rate' => '2,1%', 'ticket_code' => '#1842',
            'ticket_subject' => 'Dúvida sobre a campanha', 'priority' => 'Normal', 'ticket_url' => Config::appUrl() . '/settings.php?suporte=1842',
            'agent_name' => 'Equipe de Suporte', 'reply_preview' => 'Analisamos sua configuração e deixamos as orientações no chamado.',
            'closed_at' => '10/09/2026 às 17:00',
        ];
    }

    public static function editableHtmlFromText(string $text, ?string $subject = null): string
    {
        // O modo HTML precisa começar com o mesmo documento completo que será
        // exibido no preview e enviado. Os marcadores permanecem no código para
        // que o administrador possa trocar imagens, textos e links sem perder
        // as variáveis transacionais do template.
        return self::emailDocument(
            $subject !== null && trim($subject) !== '' ? $subject : 'Assunto do e-mail',
            $text,
            null,
            '{{email_suporte}}',
            '{{app_url}}'
        );
    }

    /** @return array<string,string> */
    private static function defaultVariables(): array
    {
        $supportEmail = (string) (Config::get('SUPPORT_EMAIL', Config::get('MAIL_FROM', '')) ?? '');
        try {
            $settings = EmailSettingsRepository::current();
            $configuredReply = trim((string) ($settings['reply_to'] ?? ''));
            $configuredFrom = trim((string) ($settings['from_email'] ?? ''));
            if ($configuredReply !== '') {
                $supportEmail = $configuredReply;
            } elseif ($configuredFrom !== '') {
                $supportEmail = $configuredFrom;
            }
        } catch (Throwable) {
            // Migrations e ferramentas de bootstrap podem renderizar templates antes da tabela existir.
        }
        return [
            'nome' => 'José', 'empresa' => 'Empresa Exemplo', 'email' => 'jose@empresa.com.br',
            'email_suporte' => $supportEmail,
            'app_url' => Config::appUrl(), 'ano' => gmdate('Y'),
        ];
    }

    /** @param array<string,mixed> $variables @return array<string,string> */
    private static function stringVariables(array $variables): array
    {
        $result = [];
        foreach ($variables as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                continue;
            }
            if (is_scalar($value) || $value instanceof Stringable) {
                $result[$key] = trim((string) $value);
            }
        }
        return $result;
    }

    /** @param array<string,string> $variables */
    private static function interpolate(string $content, array $variables, bool $singleLine): string
    {
        $result = preg_replace_callback('/{{\s*([a-z][a-z0-9_]*)\s*}}/i', static function (array $match) use ($variables): string {
            $key = strtolower((string) $match[1]);
            if (!array_key_exists($key, $variables)) {
                throw new LogicException('Falta informar a variável {{' . $key . '}} para este e-mail.');
            }
            return $variables[$key];
        }, $content);
        if (!is_string($result)) {
            throw new RuntimeException('Não foi possível processar o template de e-mail.');
        }
        if ($singleLine) {
            $result = trim(preg_replace('/[\r\n]+/', ' ', $result) ?? $result);
        }
        return $result;
    }

    private static function emailDocument(string $subject, string $body, ?string $customHtml = null, ?string $supportEmail = null, ?string $appUrl = null): string
    {
        $content = $customHtml ?? '';
        if ($customHtml === null) {
            $blocks = preg_split('/\n\s*\n/u', trim($body)) ?: [];
            foreach ($blocks as $block) {
                $block = trim($block);
                if ($block === '') {
                    continue;
                }
                if (preg_match('/^\[([^\]]+)]\(((?:https?:\/\/[^\s)]+|{{\s*[a-z][a-z0-9_]*\s*}}(?:[^\s)]*)?))\)$/u', $block, $link) === 1) {
                    $content .= '<table class="gz-action" role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;margin:34px 0 36px"><tr><td align="center" bgcolor="#1677ff" style="border-radius:10px;background-color:#1677ff"><a class="gz-button" href="' . Security::escape($link[2]) . '" target="_blank" rel="noopener noreferrer" style="display:block;padding:17px 28px;border-radius:10px;background:#1677ff;color:#ffffff;font-size:17px;font-weight:700;line-height:1;text-decoration:none">' . Security::escape($link[1]) . '</a></td></tr></table>';
                    continue;
                }
                $content .= '<p class="gz-copy" style="margin:0 0 18px;color:#27384f;font-size:17px;line-height:1.65">' . nl2br(self::inlineMarkup($block), false) . '</p>';
            }
        }
        $baseUrl = rtrim($appUrl !== null && $appUrl !== '' ? $appUrl : Config::appUrl(), '/');
        $logo = $baseUrl . '/assets/brand/app-icon.svg';
        $hero = $baseUrl . '/email-asset.php?file=email_d1b8838cb1dd7418ec5d7723a9b9d3fc.png';
        $support = trim((string) $supportEmail);
        $nonce = Security::escape(Security::nonce());
        $previewStyles = 'html,body{margin:0;padding:0;background:#f4f7fb;font-family:Arial,Helvetica,sans-serif;color:#0f2341}.gz-shell{background:#f4f7fb}.gz-outer{padding:40px 16px}.gz-card{width:100%;max-width:600px;background:#ffffff;border-radius:18px;box-shadow:0 10px 35px rgba(15,35,65,.08);overflow:hidden}.gz-head{padding:42px 40px 22px}.gz-logo{display:block}.gz-brand{padding-left:10px;color:#0f2341;font-size:42px;line-height:42px;font-weight:700;letter-spacing:-2px}.gz-hero{display:block;width:170px;max-width:100%;height:auto;margin:0 auto}.gz-hero-cell{padding:8px 40px 24px}.gz-content{padding:0 48px}.gz-title{margin:0 0 24px;color:#0f2341;font-size:32px;line-height:1.2;font-weight:700;text-align:center}.gz-copy{margin:0 0 18px;color:#27384f;font-size:17px;line-height:1.65}.gz-copy a{color:#1677ff;text-decoration:none}.gz-action{width:100%;margin:34px 0 36px}.gz-button{display:block;padding:17px 28px;border-radius:10px;background:#1677ff;color:#fff;font-size:17px;font-weight:700;line-height:1;text-decoration:none}.gz-separator{height:1px;width:100%;background:#e3e8ef}.gz-footer{padding:28px 48px 36px;color:#8090a6;font-size:13px;line-height:1.6;text-align:center}.gz-footer a{color:#1677ff;text-decoration:none}.gz-external{width:100%;max-width:600px;color:#a1adbd;font-size:11px;line-height:1.5;text-align:center}@media(max-width:520px){.gz-outer{padding:20px 10px}.gz-head{padding:30px 24px 18px}.gz-brand{font-size:34px;line-height:34px}.gz-hero-cell{padding-left:24px;padding-right:24px}.gz-content{padding-left:28px;padding-right:28px}.gz-title{font-size:27px}.gz-copy{font-size:16px}.gz-footer{padding-left:28px;padding-right:28px}}';
        $supportHtml = $support !== ''
            ? 'Precisa de ajuda? Entre em contato com <a href="mailto:' . Security::escape($support) . '">' . Security::escape($support) . '</a>'
            : 'Precisa de ajuda? Entre em contato com o suporte da Grupizo.';
        $appUrlHtml = Security::escape($baseUrl);
        return '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . Security::escape($subject) . '</title><style nonce="' . $nonce . '">' . $previewStyles . '</style></head>'
            . '<body style="margin:0;padding:0;background:#f4f7fb;font-family:Arial,Helvetica,sans-serif;color:#0f2341"><table class="gz-shell" role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;background:#f4f7fb"><tr><td align="center" style="padding:40px 16px">'
            . '<table class="gz-card" role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:18px;box-shadow:0 10px 35px rgba(15,35,65,.08);overflow:hidden"><tr><td class="gz-head" align="center" style="padding:42px 40px 22px">'
            . '<table role="presentation" cellspacing="0" cellpadding="0" border="0"><tr><td valign="middle" style="padding-right:10px"><img class="gz-logo" src="' . Security::escape($logo) . '" width="42" height="42" alt="Grupizo" style="display:block;width:42px;height:42px;border:0;outline:none;text-decoration:none"></td><td valign="middle" class="gz-brand" style="font-size:42px;line-height:42px;font-weight:700;letter-spacing:-2px;color:#0f2341">Grupizo</td></tr></table>'
            . '</td></tr><tr><td class="gz-hero-cell" align="center" style="padding:8px 40px 24px"><img class="gz-hero" src="' . Security::escape($hero) . '" width="170" alt="Grupizo" style="display:block;width:170px;max-width:100%;height:auto;margin:0 auto;border:0;outline:none;text-decoration:none"></td></tr>'
            . '<tr><td class="gz-content" style="padding:0 48px"><h1 class="gz-title" style="margin:0 0 24px;color:#0f2341;font-size:32px;line-height:1.2;font-weight:700;text-align:center">' . Security::escape($subject) . '</h1>' . $content . '</td></tr>'
            . '<tr><td style="padding:0 48px"><div class="gz-separator" style="height:1px;background:#e3e8ef;width:100%"></div></td></tr>'
            . '<tr><td class="gz-footer" align="center" style="padding:28px 48px 36px;color:#8090a6;font-size:13px;line-height:1.6;text-align:center">Esta é uma comunicação automática da Grupizo.<br>' . $supportHtml . '<br><a href="' . $appUrlHtml . '" target="_blank" rel="noopener noreferrer" style="color:#9aa7b8;text-decoration:none">' . $appUrlHtml . '</a><br><span style="font-size:12px;color:#9aa7b8">&copy; ' . gmdate('Y') . ' Grupizo. Todos os direitos reservados.</span></td></tr></table>'
            . '<table class="gz-external" role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;color:#a1adbd;font-size:11px;line-height:1.5;text-align:center"><tr><td style="padding:18px 20px 0">Este é um e-mail automático enviado pela Grupizo.</td></tr></table>'
            . '</td></tr></table></body></html>';
    }

    private static function inlineMarkup(string $text): string
    {
        $output = '';
        $offset = 0;
        preg_match_all('/\[([^\]]+)]\((https?:\/\/[^\s)]+)\)/u', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] ?? [] as $index => $match) {
            $full = (string) $match[0];
            $position = (int) $match[1];
            $output .= Security::escape(substr($text, $offset, $position - $offset));
            $label = (string) $matches[1][$index][0];
            $url = (string) $matches[2][$index][0];
            $output .= '<a href="' . Security::escape($url) . '" style="color:#69a7ff">' . Security::escape($label) . '</a>';
            $offset = $position + strlen($full);
        }
        return $output . Security::escape(substr($text, $offset));
    }
}
