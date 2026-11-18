<?php

declare(strict_types=1);

final class EmailHtmlSanitizer
{
    private const TAGS = ['a','b','blockquote','br','center','div','em','h1','h2','h3','h4','hr','i','img','li','ol','p','span','strong','table','tbody','td','th','thead','tr','u','ul'];
    private const ATTRS = ['align','alt','bgcolor','border','cellpadding','cellspacing','class','height','href','role','src','style','target','title','valign','width'];

    public static function clean(string $html): string
    {
        $html = trim(str_replace("\0", '', $html));
        if ($html === '') {
            return '';
        }
        if (Security::stringLength($html) > 60000) {
            throw new LogicException('O HTML deve ter no máximo 60.000 caracteres.');
        }
        if (!class_exists('DOMDocument')) {
            return self::fallback($html);
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML('<?xml encoding="UTF-8"><div id="grupizo-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $document->getElementById('grupizo-root');
        if (!$root instanceof DOMElement) {
            throw new LogicException('Não foi possível interpretar o HTML informado.');
        }
        self::cleanChildren($root);
        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $document->saveHTML($child);
        }
        // O libxml codifica chaves em atributos URL. Revertemos somente o formato
        // estrito de variável aceito pelo editor para a interpolação posterior.
        $output = preg_replace_callback('/%7B%7B([a-z][a-z0-9_]*)%7D%7D/i', static fn (array $match): string => '{{' . $match[1] . '}}', $output) ?? $output;
        return trim($output);
    }

    private static function cleanChildren(DOMNode $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (!in_array($tag, self::TAGS, true)) {
                if (in_array($tag, ['script','iframe','object','embed','form','input','button','textarea','select','meta','link','base','svg','math'], true)) {
                    $node->parentNode?->removeChild($node);
                    continue;
                }
                self::cleanChildren($node);
                while ($node->firstChild) {
                    $node->parentNode?->insertBefore($node->firstChild, $node);
                }
                $node->parentNode?->removeChild($node);
                continue;
            }
            foreach (iterator_to_array($node->attributes ?? []) as $attribute) {
                $name = strtolower($attribute->name);
                if (str_starts_with($name, 'on') || !in_array($name, self::ATTRS, true)) {
                    $node->removeAttribute($attribute->name);
                    continue;
                }
                $value = trim($attribute->value);
                if (in_array($name, ['href', 'src'], true) && !self::safeUrl($value, $name === 'href')) {
                    $node->removeAttribute($attribute->name);
                }
                if ($name === 'style') {
                    $node->setAttribute('style', self::safeStyle($value));
                }
                if ($name === 'target' && $value !== '_blank') {
                    $node->removeAttribute($attribute->name);
                }
            }
            if ($tag === 'a' && $node->getAttribute('target') === '_blank') {
                $node->setAttribute('rel', 'noopener noreferrer');
            }
            self::cleanChildren($node);
        }
    }

    private static function safeUrl(string $value, bool $allowMailto): bool
    {
        if ($value === '') {
            return false;
        }
        // URLs transacionais são preenchidas somente durante o envio. Mantemos o
        // marcador exato nesta primeira limpeza e validamos a URL interpolada de novo.
        $templateValue = rawurldecode($value);
        if (preg_match('/^{{\s*[a-z][a-z0-9_]*\s*}}(?:[\/?#][^\s]*)?$/i', $templateValue) === 1) {
            return true;
        }
        if ($allowMailto && preg_match('/^mailto:{{\s*[a-z][a-z0-9_]*\s*}}$/i', $templateValue) === 1) {
            return true;
        }
        $lower = strtolower(preg_replace('/[\x00-\x20]+/', '', $value) ?? $value);
        if (str_starts_with($lower, 'https://') || str_starts_with($lower, 'http://')) {
            return true;
        }
        return $allowMailto && str_starts_with($lower, 'mailto:');
    }

    private static function safeStyle(string $style): string
    {
        if (preg_match('/(?:expression|javascript:|url\s*\(|behavior|-moz-binding)/i', $style) === 1) {
            return '';
        }
        return substr($style, 0, 3000);
    }

    private static function fallback(string $html): string
    {
        $html = preg_replace('#<(script|iframe|object|embed|form|style|svg|math)[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
        $html = strip_tags($html, '<' . implode('><', self::TAGS) . '>');
        $html = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        $html = preg_replace('/(href|src)\s*=\s*(["\'])\s*(?:javascript:|data:text\/html)[^"\']*\2/i', '$1="#"', $html) ?? '';
        return trim($html);
    }
}
