<?php

declare(strict_types=1);

namespace App\Http\Requests\Preferences;

use App\Domain\Preferences\ThemeResolver;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

final class UpdateThemeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'theme' => ['required', 'string', Rule::in(ThemeResolver::KNOWN)],
        ];
    }

    public function validatedTheme(): string
    {
        /** @var string $theme */
        $theme = $this->validated('theme');

        return ThemeResolver::normalize($theme);
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json(['error' => __('sidebar.appearance.unavailable')], 422)
        );
    }
}
