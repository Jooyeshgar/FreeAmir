<?php

namespace App\Http\Requests\Management;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreAiRateLimitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('access-super-admin-panel') ?? false;
    }

    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'daily_token_limit' => ['required', 'integer', 'min:1'],
            'requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'is_enabled' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->filled('company_id') && ! $this->filled('user_id')) {
                $validator->errors()->add('company_id', __('Please select at least a company or a user.'));
            }
        });
    }
}
