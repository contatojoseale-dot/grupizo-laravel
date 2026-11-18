<?php

declare(strict_types=1);

namespace App\Http\Requests\Numbers;

use App\Domain\Security\IdentityDocumentValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Campos e regras das ações da tela de Números (antes public/numbers.php). Várias ações conferem primeiro se o número é
 * do cliente e só depois validam os campos; por isso o controller aplica estas regras na ordem do original.
 */
final class NumberActionRequest extends FormRequest
{
    public const ACTIONS = [
        'register_number', 'rename_number', 'edit_number', 'connect_whatsapp', 'refresh_qr',
        'configure_whatsapp', 'bulk_configure_whatsapp', 'disconnect_whatsapp', 'delete_number',
    ];

    private const MAX_BULK = 50;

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

    public function whatsappName(): string
    {
        return trim($this->textInput('whatsapp_name'));
    }

    public function profilePicture(): ?UploadedFile
    {
        $file = $this->file('profile_picture');

        return $file instanceof UploadedFile ? $file : null;
    }

    public function removePicture(): bool
    {
        return $this->textInput('remove_profile_picture') === '1';
    }

    public function bulkConfirmed(): bool
    {
        return $this->textInput('bulk_confirmed') === '1';
    }

    /**
     * Números escolhidos na configuração em lote, sem repetição, ou null se algum item for inválido.
     *
     * @return list<string>|null
     */
    public function bulkConnectionIds(): ?array
    {
        $raw = $this->input('connection_ids', []);
        if (!is_array($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $value) {
            if (!is_string($value) || preg_match('/^[a-f0-9]{32}$/', $value) !== 1) {
                return null;
            }
            $ids[$value] = $value;
        }

        return array_values($ids);
    }

    public function nameProblem(string $invalidMessageKey = 'accounts.validation.name'): ?string
    {
        $length = mb_strlen($this->displayName());

        return $length < 2 || $length > 100 ? __($invalidMessageKey) : null;
    }

    public function phoneProblem(): ?string
    {
        return app(IdentityDocumentValidator::class)->isValidPhone($this->phone()) ? null : __('accounts.validation.phone');
    }

    public function profileNameProblem(): ?string
    {
        $name = $this->whatsappName();

        return $name !== '' && (mb_strlen($name) > 25 || preg_match('/[\p{C}]/u', $name) === 1)
            ? __('accounts.validation.profile_name')
            : null;
    }

    /** A foto chegou com erro de envio (o tipo e as dimensões são conferidos pelo ManagedMedia). */
    public function pictureReceiveProblem(): ?string
    {
        $picture = $this->profilePicture();

        return $picture !== null && !$picture->isValid() ? __('accounts.errors.picture_receive') : null;
    }

    public function bulkSelectionProblem(): ?string
    {
        $ids = $this->bulkConnectionIds();

        return $ids === null || $ids === [] || count($ids) > self::MAX_BULK ? __('accounts.validation.bulk_selection') : null;
    }

    private function textInput(string $field): string
    {
        $value = $this->input($field, '');

        return is_string($value) ? $value : '';
    }
}
