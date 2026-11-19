<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\I18n\LocaleResolver;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Lang;
use LogicException;

final class EmailTemplateCatalog
{
    private const GLOBAL_VARIABLES = ['nome', 'empresa', 'email', 'email_suporte', 'app_url', 'ano'];

    private const CATEGORIES = [
        'account_security' => [10, [
            'account.email_confirmation' => 'confirmation_url',
            'account.welcome' => 'app_url',
            'account.password_recovery' => 'recovery_url',
            'account.password_changed' => 'security_url',
            'account.two_factor_code' => null,
            'account.suspicious_login' => 'security_url',
            'account.email_changed' => null,
            'account.access_status' => null,
        ]],
        'team' => [20, [
            'team.invitation' => 'invitation_url',
            'team.invitation_accepted' => 'team_url',
            'team.member_removed' => null,
            'team.permissions_changed' => 'team_url',
        ]],
        'reports' => [80, [
            'report.ready' => 'report_url',
            'report.delivered' => null,
            'report.monthly' => 'report_url',
        ]],
    ];

    private const REQUIRED = ['account.email_confirmation', 'account.password_recovery', 'team.invitation'];

    public function __construct(private readonly DatabaseManager $database)
    {
    }

    public function provision(string $locale): int
    {
        if (!LocaleResolver::enabled($locale)) {
            throw new LogicException('Unsupported email template catalogue locale.');
        }
        $translation = Lang::get('email_template_defaults', [], LocaleResolver::toAppLocale($locale), false);
        if (!is_array($translation)) {
            throw new LogicException('Missing email template catalogue.');
        }

        $rows = [];
        foreach (self::CATEGORIES as $category => [$order, $templates]) {
            $position = 0;
            foreach ($templates as $key => $ctaVariable) {
                $position++;
                $template = $translation['templates'][$key] ?? null;
                if (!is_array($template)) {
                    throw new LogicException('Missing email template definition: ' . $key);
                }
                $subject = $this->text($template, 'subject');
                $body = $this->text($translation, 'greeting') . "\n\n" . $this->text($template, 'message');
                if ($ctaVariable !== null) {
                    $body .= "\n\n[" . $this->text($template, 'cta') . ']({{' . $ctaVariable . '}})';
                }
                $body .= "\n\n" . $this->text($translation, 'help') . "\n\n" . $this->text($translation, 'signature');
                $vars = array_values(array_unique([...self::GLOBAL_VARIABLES, ...EmailTemplateContent::variablesIn($subject . "\n" . $body)]));
                $rows[] = [
                    'template_key' => $key,
                    'category_key' => $category,
                    'category_label' => $this->text($translation['categories'] ?? [], $category),
                    'name' => $this->text($template, 'name'),
                    'description' => $this->text($template, 'description'),
                    'subject' => $subject,
                    'default_subject' => $subject,
                    'body_text' => $body,
                    'default_body_text' => $body,
                    'variables_json' => json_encode($vars, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'is_enabled' => $key !== 'report.monthly',
                    'is_required' => in_array($key, self::REQUIRED, true),
                    'display_order' => $order * 100 + $position,
                ];
            }
        }

        // The primary key arbitrates concurrent runs without changing anyone's existing drafts or revisions.
        return $this->database->connection()->table('email_templates')->insertOrIgnore($rows);
    }

    private function text(mixed $section, string $key): string
    {
        $value = is_array($section) ? ($section[$key] ?? null) : null;
        if (!is_string($value) || trim($value) === '') {
            throw new LogicException('Missing email template text: ' . $key);
        }

        return $value;
    }
}
