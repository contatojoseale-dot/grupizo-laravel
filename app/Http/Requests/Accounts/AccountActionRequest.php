<?php

declare(strict_types=1);

namespace App\Http\Requests\Accounts;

use App\Domain\Security\IdentityDocumentValidator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Campos e regras das ações da lista de Contas (antes public/accounts.php). Como no original, algumas ações conferem
 * primeiro se o cliente ou o número existe e só depois validam os campos; o controller aplica as regras nessa ordem.
 */
final class AccountActionRequest extends FormRequest
{
    public const ACTIONS = ['create_client', 'delete_client', 'register_number', 'connect_whatsapp'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    public function action(): string
    {
        return $this->textInput('action');
    }

    /** Identificador do cliente, só se for um inteiro positivo. */
    public function clientId(): ?int
    {
        $value = filter_var($this->input('client_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? null : (int) $value;
    }

    public function clientName(): string
    {
        return trim($this->textInput('client_name'));
    }

    /** Identificador da conexão, só se tiver o formato válido (32 hexadecimais). */
    public function connectionId(): ?string
    {
        $value = $this->textInput('connection_id');

        return preg_match('/^[a-f0-9]{32}$/', $value) === 1 ? $value : null;
    }

    public function displayName(): string
    {
        return trim($this->textInput('display_name'));
    }

    public function phone(): string
    {
        return app(IdentityDocumentValidator::class)->normalizePhone($this->input('phone_number', ''));
    }

    public function clientNameProblem(): ?string
    {
        $length = mb_strlen($this->clientName());

        return $length < 2 || $length > 120 ? __('accounts.center.client_name') : null;
    }

    public function nameProblem(): ?string
    {
        $length = mb_strlen($this->displayName());

        return $length < 2 || $length > 100 ? __('accounts.validation.name') : null;
    }

    public function phoneProblem(): ?string
    {
        return app(IdentityDocumentValidator::class)->isValidPhone($this->phone()) ? null : __('accounts.validation.phone');
    }

    private function textInput(string $field): string
    {
        $value = $this->input($field, '');

        return is_string($value) ? $value : '';
    }
}
