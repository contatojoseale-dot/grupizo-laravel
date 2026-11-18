<?php

declare(strict_types=1);

/** Canonical, content-addressed description shared by MCP drafts, schedules and sends. */
final class McpContentSnapshot
{
    /**
     * The caller must resolve an asset ID against the current client before execution.
     * No user-supplied filesystem path or temporary upload is accepted here.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function normalize(array $input): array
    {
        $type = $input['type'] ?? null;
        if (!is_string($type) || !in_array($type, ['text', 'image', 'audio', 'document', 'poll', 'model'], true)) {
            throw new InvalidArgumentException('Tipo de conteúdo não suportado.');
        }
        $allowed = match ($type) {
            'text' => ['type', 'text', 'disable_replies'],
            'image', 'audio', 'document' => ['type', 'text', 'asset_id', 'asset_sha256', 'disable_replies'],
            'poll' => ['type', 'question', 'options', 'selectable_count'],
            'model' => ['type', 'name', 'description', 'asset_id', 'asset_sha256', 'general_chat_enabled'],
        };
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw new InvalidArgumentException('O conteúdo contém parâmetros não permitidos para este formato.');
        }
        if ($type === 'poll') {
            $question = self::safeText($input['question'] ?? null, 1, 255, 'pergunta');
            $options = $input['options'] ?? null;
            if (!is_array($options) || !array_is_list($options) || count($options) < 2 || count($options) > 12) {
                throw new InvalidArgumentException('A enquete deve conter de 2 a 12 alternativas.');
            }
            $normalized = array_map(static fn (mixed $option): string => self::safeText($option, 1, 100, 'alternativa'), $options);
            if (count(array_unique($normalized)) !== count($normalized)) {
                throw new InvalidArgumentException('As alternativas devem ser distintas.');
            }
            $selectable = $input['selectable_count'] ?? null;
            if (!is_int($selectable) || $selectable < 1 || $selectable > count($normalized)) {
                throw new InvalidArgumentException('Quantidade de respostas selecionáveis inválida.');
            }
            return ['type' => 'poll', 'question' => $question, 'options' => $normalized, 'selectable_count' => $selectable];
        }
        if ($type === 'model') {
            $result = [
                'type' => 'model',
                'name' => self::safeText($input['name'] ?? null, 2, 120, 'nome'),
                'description' => self::safeText($input['description'] ?? '', 0, 1000, 'descrição'),
                'general_chat_enabled' => self::boolean($input, 'general_chat_enabled'),
            ];
            return self::withAsset($result, $input, false);
        }
        $text = self::safeText($input['text'] ?? '', $type === 'text' ? 1 : 0, 4000, 'texto');
        if ($type === 'audio' && $text !== '') {
            throw new InvalidArgumentException('A mensagem de voz deve ser enviada sem texto.');
        }
        $result = ['type' => $type, 'text' => $text, 'disable_replies' => self::boolean($input, 'disable_replies')];
        if ($type === 'audio' && $result['disable_replies']) {
            throw new InvalidArgumentException('A mensagem de voz não admite bloqueio de respostas.');
        }
        return $type === 'text' ? $result : self::withAsset($result, $input, true);
    }

    /** @param array<string,mixed> $normalized */
    public static function hash(array $normalized): string
    {
        return hash('sha256', json_encode(self::normalize($normalized), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<string,mixed> $result @param array<string,mixed> $input @return array<string,mixed> */
    private static function withAsset(array $result, array $input, bool $required): array
    {
        $hasId = array_key_exists('asset_id', $input);
        $hasHash = array_key_exists('asset_sha256', $input);
        if ($hasId !== $hasHash || ($required && !$hasId)) {
            throw new InvalidArgumentException('Informe a referência e o hash do arquivo armazenado.');
        }
        if ($hasId) {
            $id = $input['asset_id'];
            $hash = $input['asset_sha256'];
            if (!is_int($id) || $id < 1 || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                throw new InvalidArgumentException('Referência de arquivo inválida.');
            }
            $result['asset_id'] = $id;
            $result['asset_sha256'] = $hash;
        }
        return $result;
    }

    /** @param array<string,mixed> $input */
    private static function boolean(array $input, string $name): bool
    {
        $value = $input[$name] ?? false;
        if (!is_bool($value)) {
            throw new InvalidArgumentException('Valor booleano inválido.');
        }
        return $value;
    }

    private static function safeText(mixed $value, int $minimum, int $maximum, string $label): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Campo de ' . $label . ' inválido.');
        }
        $value = trim($value);
        if (Security::stringLength($value) < $minimum || Security::stringLength($value) > $maximum
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1) {
            throw new InvalidArgumentException('Campo de ' . $label . ' inválido.');
        }
        return $value;
    }
}
