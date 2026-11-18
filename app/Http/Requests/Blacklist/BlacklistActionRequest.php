<?php

declare(strict_types=1);

namespace App\Http\Requests\Blacklist;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Ações da tela de Lista de Bloqueio, com as regras do sistema original (public/blacklist.php). O telefone, o nome e o
 * motivo são validados pelo BlacklistRepository, que devolve a mensagem certa para cada caso.
 */
final class BlacklistActionRequest extends FormRequest
{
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
            $action = $this->action();
            if (!in_array($action, ['add', 'remove'], true)) {
                $validator->errors()->add('action', __('blacklist.errors.unknown_action'));
            } elseif ($action === 'remove' && $this->entryId() === null) {
                $validator->errors()->add('action', __('blacklist.errors.not_found'));
            }
        }];
    }

    public function action(): string
    {
        return (string) $this->input('action', '');
    }

    public function entryId(): ?int
    {
        $value = filter_var($this->input('entry_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    public function optionalText(string $field): ?string
    {
        $value = $this->input($field);

        return is_string($value) ? $value : null;
    }
}
