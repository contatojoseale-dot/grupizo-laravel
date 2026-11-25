<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use Illuminate\Http\UploadedFile;

/**
 * O que uma ação da tela da campanha recebe: a campanha (já autorizada no cliente ativo), o usuário, os campos e os
 * arquivos do formulário. O identificador de operação substitui o hash do token CSRF rotativo do original: repete
 * em envios duplicados da mesma página e muda depois de cada ação concluída.
 */
final class CampaignPanelInput
{
    /**
     * @param array<string, mixed> $campaign linha de CampaignRepository::forUser
     * @param array<string, mixed> $fields
     * @param array<string, UploadedFile> $files
     */
    public function __construct(
        public readonly int $campaignId,
        public readonly int $userId,
        public readonly array $campaign,
        private readonly array $fields,
        private readonly array $files,
        private readonly string $operationNonce,
    ) {
    }

    /** O campo veio no formulário (mesmo vazio). */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->fields);
    }

    public function raw(string $name): mixed
    {
        return $this->fields[$name] ?? null;
    }

    public function text(string $name): string
    {
        $value = $this->fields[$name] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    public function trimmed(string $name): string
    {
        return trim($this->text($name));
    }

    public function flag(string $name): bool
    {
        return $this->text($name) === '1';
    }

    public function positiveInt(string $name): ?int
    {
        $value = filter_var($this->fields[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    /** Campo opcional: null quando vazio, false quando inválido, o número quando válido. */
    public function optionalPositiveInt(string $name): int|false|null
    {
        $raw = $this->trimmed($name);
        if ($raw === '') {
            return null;
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : false;
    }

    /** @return list<int> identificadores positivos únicos, na ordem enviada */
    public function positiveIntList(string $name): array
    {
        $raw = $this->fields[$name] ?? [];
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (is_int($id)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array<mixed>|null */
    public function list(string $name): ?array
    {
        $value = $this->fields[$name] ?? null;

        return is_array($value) ? $value : null;
    }

    public function file(string $name): ?UploadedFile
    {
        return $this->files[$name] ?? null;
    }

    /** O navegador enviou um arquivo neste campo (mesmo que inválido). */
    public function hasFile(string $name): bool
    {
        $file = $this->file($name);

        return $file !== null && $file->getError() !== UPLOAD_ERR_NO_FILE;
    }

    public function operationId(string $action, string $suffix = ''): string
    {
        return substr(hash('sha256', $this->userId . '|' . $this->campaignId . '|' . $action . '|' . $suffix . '|' . $this->operationNonce), 0, 48);
    }
}
