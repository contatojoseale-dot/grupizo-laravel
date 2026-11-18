<?php

declare(strict_types=1);

namespace App\Domain\I18n;

use Countable;
use Illuminate\Translation\Translator;

final class GrupizoTranslator extends Translator
{
    /**
     * Supports Grupizo's ['one' => '...', 'other' => '...'] plural dictionaries
     * alongside standard Laravel choice strings.
     *
     * @param string $key
     * @param Countable|int|float|array<array-key, mixed> $number
     * @param array<string, string|int|float> $replace
     * @param string|null $locale
     */
    public function choice($key, $number, array $replace = [], $locale = null): string
    {
        $resolvedLocale = $this->localeForChoice($key, $locale);
        $line = $this->get($key, [], $resolvedLocale);

        $count = is_countable($number) ? count($number) : $number;
        if (!isset($replace['count'])) {
            $replace['count'] = $count;
        }

        if (is_array($line) && is_string($line['one'] ?? null) && is_string($line['other'] ?? null)) {
            $selected = (int) $count === 1 ? $line['one'] : $line['other'];

            return $this->makeReplacements($selected, $replace);
        }

        return parent::choice($key, $count, $replace, $locale);
    }
}
