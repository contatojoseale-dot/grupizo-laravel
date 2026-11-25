<?php

declare(strict_types=1);

namespace App\Domain\I18n;

use Illuminate\Contracts\Translation\Translator as TranslatorContract;

final class ClientTranslations
{
    /**
     * Textos do feedback global (public/assets/js/feedback.js e toasts.js), enviados em todas as páginas.
     *
     * @var list<string>
     */
    public const FEEDBACK_KEYS = [
        'common.close',
        'common.notifications',
        'common.feedback.loading',
        'common.feedback.processing',
        'common.feedback.navigating',
        'common.feedback.uploading',
        'common.feedback.timeout',
        'common.feedback.network',
        'common.feedback.offline',
        'common.feedback.online',
        'common.feedback.session_expired',
        'common.feedback.forbidden',
        'common.feedback.not_found',
        'common.feedback.too_large',
        'common.feedback.rate_limited',
        'common.feedback.server',
        'common.feedback.failed',
        'common.feedback.retry',
        'common.feedback.actions.retrying',
    ];

    public function __construct(
        private readonly TranslatorContract $translator,
    ) {
    }

    /**
     * Exports an explicit allowlist of string translation keys for window.GrupizoI18n.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    public function messages(array $keys): array
    {
        $messages = [];
        foreach (array_values(array_unique($keys)) as $key) {
            if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*)+$/D', $key) !== 1) {
                continue;
            }
            $translated = $this->translator->get($key);
            $messages[$key] = is_string($translated) ? $translated : $key;
        }

        return $messages;
    }
}
