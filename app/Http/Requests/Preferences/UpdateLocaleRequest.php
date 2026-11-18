<?php

declare(strict_types=1);

namespace App\Http\Requests\Preferences;

use App\Domain\I18n\LocaleResolver;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

final class UpdateLocaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'locale' => ['required', 'string', Rule::in(LocaleResolver::ENABLED)],
        ];
    }

    public function validatedLocale(): string
    {
        /** @var string $locale */
        $locale = $this->validated('locale');

        return LocaleResolver::normalize($locale);
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json(['error' => __('common.language.unavailable')], 422)
        );
    }
}
