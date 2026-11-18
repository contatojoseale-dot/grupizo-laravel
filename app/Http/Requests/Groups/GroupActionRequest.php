<?php

declare(strict_types=1);

namespace App\Http\Requests\Groups;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Ações da tela de Grupos. Regras e mensagens do sistema original (public/groups.php). A imagem é validada pelo
 * ManagedMedia, que confere o tipo real e as dimensões do arquivo.
 */
final class GroupActionRequest extends FormRequest
{
    public const ACTIONS = ['synchronize', 'edit', 'send', 'remove'];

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

    public function groupId(): ?int
    {
        $value = filter_var($this->input('group_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    /** Nome com espaços em sequência reduzidos a um, como no original. */
    public function groupName(): string
    {
        return trim(preg_replace('/\s+/u', ' ', $this->textInput('group_name')) ?? '');
    }

    public function groupDescription(): string
    {
        return trim($this->textInput('group_description'));
    }

    public function message(): string
    {
        return trim($this->textInput('message'));
    }

    public function operationId(): string
    {
        return $this->textInput('operation_id');
    }

    public function uploadedImage(string $field): ?UploadedFile
    {
        $file = $this->file($field);

        return $file instanceof UploadedFile ? $file : null;
    }

    private function textInput(string $field): string
    {
        $value = $this->input($field, '');

        return is_string($value) ? $value : '';
    }

    private function firstProblem(): ?string
    {
        $action = $this->action();
        if ($action === 'synchronize') {
            return null;
        }
        if ($this->groupId() === null) {
            return __('groups.validation.group');
        }
        if (!in_array($action, self::ACTIONS, true)) {
            return __('groups.errors.action_unknown');
        }
        if ($action === 'edit') {
            $name = $this->groupName();
            $description = $this->groupDescription();
            $invalid = mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1
                || mb_strlen($description) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $description) === 1;

            return $invalid ? __('groups.validation.edit') : null;
        }
        if ($action === 'send') {
            $message = $this->message();
            $invalid = preg_match('/^[A-Za-z0-9:._-]{8,128}$/D', $this->operationId()) !== 1
                || ($message === '' && $this->uploadedImage('message_image') === null)
                || mb_strlen($message) > 4000
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1;

            return $invalid ? __('groups.validation.message') : null;
        }

        return null;
    }
}
