<?php

declare(strict_types=1);

namespace App\Http\Requests\Campaigns;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Ações da lista de Campanhas: criar, editar e excluir. Regras e mensagens do original (public/campaigns.php). A
 * imagem é validada pelo ManagedMedia, que confere o tipo real e as dimensões do arquivo.
 */
final class CampaignActionRequest extends FormRequest
{
    public const ACTIONS = ['create_campaign', 'edit_campaign', 'delete_campaign'];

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
        $action = $this->input('action', '');

        return is_string($action) ? $action : '';
    }

    public function campaignId(): ?int
    {
        return $this->positiveInteger('campaign_id');
    }

    public function accountId(): ?int
    {
        return $this->positiveInteger('whatsapp_account_id');
    }

    public function name(): string
    {
        $name = $this->input('name', '');

        return is_string($name) ? trim($name) : '';
    }

    public function removeImage(): bool
    {
        return $this->input('remove_campaign_image') === '1';
    }

    public function campaignImage(): ?UploadedFile
    {
        $file = $this->file('campaign_image');

        return $file instanceof UploadedFile ? $file : null;
    }

    private function positiveInteger(string $field): ?int
    {
        $value = filter_var($this->input($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    private function firstProblem(): ?string
    {
        $action = $this->action();
        if (!in_array($action, self::ACTIONS, true)) {
            return __('common.errors.invalid_request');
        }
        if ($action === 'create_campaign' && $this->accountId() === null) {
            return __('campaigns.errors.select_sender');
        }
        if ($action !== 'create_campaign' && $this->campaignId() === null) {
            return __('campaigns.errors.not_found');
        }
        if ($action === 'delete_campaign') {
            return null;
        }
        $name = $this->name();
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\p{C}]/u', $name) === 1) {
            return __('campaigns.errors.name_length');
        }

        return null;
    }
}
