<?php

declare(strict_types=1);

namespace App\Domain\Email;

use LogicException;
use RuntimeException;
use Stringable;

final class EmailTemplateContent
{
    private const VARIABLE = '/{{\s*([a-z][a-z0-9_]*)\s*}}/i';

    /**
     * @param list<string> $allowedVariables
     * @return array{subject: string, mode: string, text: string, html: string}
     */
    public function validate(string $subject, string $mode, string $text, string $html, array $allowedVariables): array
    {
        $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? '');
        $mode = strtolower(trim($mode));
        $text = $this->normalizeBody($text);
        $html = $this->normalizeBody($html);

        if (!in_array($mode, ['text', 'html'], true)) {
            throw new LogicException(__('email_templates.errors.mode'));
        }
        if (!$this->hasLength($subject, 3, 200)) {
            throw new LogicException(__('email_templates.errors.subject'));
        }
        if ($mode === 'text' && !$this->hasLength($text, 20, 12000)) {
            throw new LogicException(__('email_templates.errors.text'));
        }
        if ($mode === 'html') {
            if (!$this->hasLength($html, 20, 60000)) {
                throw new LogicException(__('email_templates.errors.html'));
            }
            $html = EmailHtmlSanitizer::clean($html);
        }

        foreach (self::variablesIn($subject . "\n" . $text . "\n" . $html) as $variable) {
            if (!in_array($variable, $allowedVariables, true)) {
                throw new LogicException(__('email_templates.errors.unknown_variable', ['variable' => $variable]));
            }
        }

        return ['subject' => $subject, 'mode' => $mode, 'text' => $text, 'html' => $html];
    }

    /** @return list<string> */
    public static function variablesIn(string $content): array
    {
        preg_match_all(self::VARIABLE, $content, $matches);

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /** @param array<string, mixed> $variables */
    public function renderSubject(string $subject, array $variables): string
    {
        $rendered = $this->interpolate($subject, $variables);

        return trim(preg_replace('/[\r\n]+/', ' ', $rendered) ?? $rendered);
    }

    /** @param array<string, mixed> $variables */
    public function renderText(string $text, array $variables): string
    {
        return $this->interpolate($text, $variables);
    }

    /** @param array<string, mixed> $variables */
    public function renderHtml(string $html, array $variables): string
    {
        // Link placeholders survive the first pass; the resolved URL must pass the same filter.
        return EmailHtmlSanitizer::clean($this->interpolate(EmailHtmlSanitizer::clean($html), $variables, escapeHtml: true));
    }

    /** @param array<string, mixed> $variables */
    private function interpolate(string $content, array $variables, bool $escapeHtml = false): string
    {
        $result = preg_replace_callback(self::VARIABLE, static function (array $match) use ($variables, $escapeHtml): string {
            $key = strtolower($match[1]);
            $value = $variables[$key] ?? null;
            if (!is_scalar($value) && !$value instanceof Stringable) {
                throw new LogicException(__('email_templates.errors.missing_variable', ['variable' => $key]));
            }

            $value = trim((string) $value);

            return $escapeHtml ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $value;
        }, $content);

        if ($result === null) {
            throw new RuntimeException(__('email_templates.errors.render'));
        }

        return $result;
    }

    private function hasLength(string $value, int $min, int $max): bool
    {
        $length = mb_strlen($value, 'UTF-8');

        return $length >= $min && $length <= $max;
    }

    private function normalizeBody(string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $value));
    }
}
