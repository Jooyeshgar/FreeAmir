<?php

namespace App\Http\Requests\Management;

use App\Services\AiConfigService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAiSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('access-super-admin-panel') ?? false;
    }

    public function rules(AiConfigService $aiConfigService): array
    {
        $providers = array_keys($aiConfigService->supportedProviders());

        return [
            'ai_enabled' => ['nullable', 'boolean'],
            'ai_provider' => ['required', 'string', Rule::in($providers)],
            'ai_model' => ['required', 'string', 'max:128'],
            'ai_base_url' => [
                Rule::requiredIf(fn () => in_array($this->input('ai_provider'), ['openai-compatible', 'open-responses'], true)),
                'nullable',
                'url',
                'max:500',
            ],
            'ai_api_token' => ['nullable', 'string', 'max:500'],
            'ai_default_user_daily_tokens' => ['required', 'integer', 'min:1'],
            'ai_default_company_daily_tokens' => ['required', 'integer', 'min:1'],
            'ai_default_rpm' => ['required', 'integer', 'min:1', 'max:1000'],
        ];
    }
}
