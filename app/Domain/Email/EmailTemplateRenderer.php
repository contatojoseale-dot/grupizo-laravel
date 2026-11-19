<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\I18n\LocaleResolver;
use App\Domain\Installation\InstallationEmailSettingsService;
use Illuminate\Contracts\View\Factory;
use LogicException;

final class EmailTemplateRenderer
{
    private const LINK = '/\[([^\]\r\n]+)]\((https?:\/\/[^\s)]+)\)/iu';

    public function __construct(
        private readonly EmailTemplateReader $templates,
        private readonly EmailTemplateContent $content,
        private readonly InstallationEmailSettingsService $settings,
        private readonly Factory $views,
    ) {
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{subject: string, text: string, html: string}
     */
    public function render(string $key, array $variables, ?string $locale = null, ?string $styleNonce = null): array
    {
        $template = $this->templates->find($key);
        if ($template === null) {
            throw new LogicException(__('email_templates.errors.template_missing'));
        }

        return $this->renderSnapshot($template, $variables, $locale, $styleNonce);
    }

    /**
     * @param array<string, mixed> $template
     * @param array<string, mixed> $variables
     * @return array{subject: string, text: string, html: string}
     */
    public function renderSnapshot(array $template, array $variables, ?string $locale = null, ?string $styleNonce = null): array
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $baseUrl = self::publicLink($baseUrl) ? $baseUrl : '';
        $settings = $this->settings->current();
        $support = $this->supportAddress($settings['reply_to'] ?? null, $settings['from_email'] ?? null, config('mail.from.address'));
        $year = gmdate('Y');
        $variables += ['app_url' => $baseUrl, 'email_suporte' => $support, 'ano' => $year];
        $subject = $this->content->renderSubject((string) $template['subject'], $variables);

        if ($template['content_mode'] === 'html') {
            $html = $this->content->renderHtml((string) ($template['html_content'] ?? ''), $variables);
            $withLineBreaks = preg_replace('/<br\s*\/?\s*>/i', "\n", $html) ?? $html;
            $text = trim(html_entity_decode(strip_tags($withLineBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return ['subject' => $subject, 'text' => $text, 'html' => $html];
        }

        $body = $this->content->renderText((string) $template['body_text'], $variables);
        $text = preg_replace_callback(self::LINK, static fn (array $match): string => self::publicLink($match[2])
            ? $match[1] . ': ' . $match[2]
            : $match[0], $body) ?? $body;
        $appLocale = LocaleResolver::toAppLocale(LocaleResolver::normalize($locale ?? config('app.locale')));
        $html = $this->views->make('emails.template-document', [
            'subject' => $subject,
            'blocks' => $this->blocks($body),
            'baseUrl' => $baseUrl,
            'logoUrl' => $baseUrl !== '' ? $baseUrl . '/assets/brand/app-icon.png' : '',
            'support' => $support,
            'year' => $year,
            'locale' => $appLocale,
            'languageTag' => LocaleResolver::toUiLocale($appLocale),
            'styleNonce' => $styleNonce,
        ])->render();

        return ['subject' => $subject, 'text' => $text, 'html' => $html];
    }

    /** @return list<array{action: bool, parts: list<array{text: string, url: ?string}>}> */
    private function blocks(string $body): array
    {
        $blocks = [];
        foreach (preg_split('/\n\s*\n/u', trim($body), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $paragraph) {
            $parts = [];
            $offset = 0;
            preg_match_all(self::LINK, $paragraph, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                [$raw, $position] = $match[0];
                if (!self::publicLink($match[2][0])) {
                    continue;
                }
                if ($position > $offset) {
                    $parts[] = ['text' => substr($paragraph, $offset, $position - $offset), 'url' => null];
                }
                $parts[] = ['text' => $match[1][0], 'url' => $match[2][0]];
                $offset = $position + strlen($raw);
            }
            if ($offset < strlen($paragraph)) {
                $parts[] = ['text' => substr($paragraph, $offset), 'url' => null];
            }
            $blocks[] = ['action' => count($parts) === 1 && $parts[0]['url'] !== null, 'parts' => $parts];
        }

        return $blocks;
    }

    private static function publicLink(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true);
    }

    private function supportAddress(mixed ...$addresses): string
    {
        foreach ($addresses as $address) {
            if (is_string($address) && filter_var(trim($address), FILTER_VALIDATE_EMAIL) !== false) {
                return trim($address);
            }
        }

        return '';
    }
}
