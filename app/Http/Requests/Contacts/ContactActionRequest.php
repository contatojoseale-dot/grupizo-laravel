<?php

declare(strict_types=1);

namespace App\Http\Requests\Contacts;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Ações da tela de Contatos. As regras e as mensagens são as do sistema original (public/contacts.php): cada ação
 * valida só os campos que usa e o primeiro problema encontrado é a mensagem mostrada.
 */
final class ContactActionRequest extends FormRequest
{
    public const ACTIONS = [
        'update_contact_name',
        'import_contacts',
        'bulk_add_tag',
        'bulk_remove_tag',
        'bulk_delete',
        'contact_broadcast',
    ];

    private const CSV_MAX_BYTES = 2 * 1024 * 1024;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $error = $this->firstProblem();
            if ($error !== null) {
                $validator->errors()->add('action', $error);
            }
        }];
    }

    public function action(): string
    {
        return (string) $this->input('action', '');
    }

    /** @return list<int> */
    public function contactIds(): array
    {
        $value = $this->input('contact_ids', []);

        return is_array($value)
            ? array_values(array_unique(array_filter(
                array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $value),
                static fn (int $id): bool => $id > 0,
            )))
            : [];
    }

    public function positiveInt(string $field): ?int
    {
        $value = filter_var($this->input($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    public function text(string $field): string
    {
        $value = $this->input($field, '');

        return is_string($value) ? trim($value) : '';
    }

    public function csvFile(): ?UploadedFile
    {
        $file = $this->file('contacts_csv');

        return $file instanceof UploadedFile ? $file : null;
    }

    private function firstProblem(): ?string
    {
        $action = $this->action();
        if (!in_array($action, self::ACTIONS, true)) {
            return __('contacts.errors.unknown_action');
        }

        return match ($action) {
            'update_contact_name' => $this->positiveInt('contact_id') === null ? __('contacts.errors.not_found') : null,
            'import_contacts' => $this->csvProblem(),
            'bulk_add_tag' => $this->contactIds() === [] || ($this->positiveInt('tag_id') === null && $this->text('new_tag_name') === '')
                ? __('contacts.errors.select_tag')
                : null,
            'bulk_remove_tag' => $this->contactIds() === [] || $this->positiveInt('tag_id') === null
                ? __('contacts.errors.select_tag')
                : null,
            'bulk_delete' => $this->contactIds() === [] ? __('contacts.errors.select_contact') : null,
            'contact_broadcast' => $this->broadcastProblem(),
        };
    }

    private function csvProblem(): ?string
    {
        $file = $this->csvFile();
        if ($file === null) {
            return __('contacts.errors.csv_required');
        }
        if (!$file->isValid() || $file->getSize() < 1 || $file->getSize() > self::CSV_MAX_BYTES) {
            return __('contacts.errors.csv_size');
        }

        return null;
    }

    private function broadcastProblem(): ?string
    {
        $length = mb_strlen($this->text('message'));

        return $this->contactIds() === [] || $length < 1 || $length > 4000 || $this->positiveInt('whatsapp_account_id') === null
            ? __('contacts.errors.broadcast_invalid')
            : null;
    }
}
