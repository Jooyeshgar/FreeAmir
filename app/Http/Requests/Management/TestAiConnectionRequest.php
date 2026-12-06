<?php

namespace App\Http\Requests\Management;

use App\Services\AiConfigService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TestAiConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('access-super-admin-panel') ?? false;
    }

    public function rules(AiConfigService $aiConfigService): array
    {
        $providers = array_keys($aiConfigService->supportedProviders());

        return [
            'ai_provider' => ['nullable', 'string', Rule::in($providers)],
            'ai_model' => ['nullable', 'string', 'max:128'],
            'ai_base_url' => ['nullable', 'url', 'max:500'],
            'ai_api_token' => ['nullable', 'string', 'max:500'],
        ];
    }
}
