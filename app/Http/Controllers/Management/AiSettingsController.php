<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\AiRateLimit;
use App\Models\Company;
use App\Models\User;
use App\Services\AiConfigService;
use App\Services\AiRateLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Illuminate\View\View;

class AiSettingsController extends Controller
{
    public function __construct(
        private readonly AiConfigService $aiConfigService,
        private readonly AiRateLimitService $rateLimitService,
    ) {}

    public function index(Request $request): View
    {
        $request->session()->put('interface_mode', 'management');

        $settings = $this->aiConfigService->all();
        $providers = $this->aiConfigService->supportedProviders();
        $rateLimits = AiRateLimit::with(['company:id,name', 'user:id,name,email'])
            ->latest()
            ->get();
        $todayUsage = $this->rateLimitService->todayUsageTotals();
        $companies = Company::query()->orderBy('name')->get(['id', 'name']);
        $users = User::query()->orderBy('name')->get(['id', 'name', 'email']);

        return view('super-admin.ai-settings', compact(
            'settings',
            'providers',
            'rateLimits',
            'todayUsage',
            'companies',
            'users',
        ));
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('access-super-admin-panel');

        $providers = array_keys($this->aiConfigService->supportedProviders());
        $validated = $request->validate([
            'ai_enabled' => ['nullable', 'boolean'],
            'ai_memory_enabled' => ['nullable', 'boolean'],
            'ai_provider' => ['required', 'string', Rule::in($providers)],
            'ai_model' => ['required', 'string', 'max:128'],
            'ai_base_url' => [
                Rule::requiredIf(fn () => in_array($request->input('ai_provider'), ['openai-compatible', 'open-responses'], true)),
                'nullable',
                'url',
                'max:500',
            ],
            'ai_api_token' => ['nullable', 'string', 'max:500'],
            'ai_default_user_daily_tokens' => ['required', 'integer', 'min:1'],
            'ai_default_company_daily_tokens' => ['required', 'integer', 'min:1'],
            'ai_default_rpm' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);

        $this->aiConfigService->update($validated);

        return redirect()
            ->route('management.ai-settings.index')
            ->with('success', __('AI settings updated successfully.'));
    }

    public function testConnection(Request $request): JsonResponse
    {
        Gate::authorize('access-super-admin-panel');

        $providers = array_keys($this->aiConfigService->supportedProviders());
        $validated = $request->validate([
            'ai_provider' => ['nullable', 'string', Rule::in($providers)],
            'ai_model' => ['nullable', 'string', 'max:128'],
            'ai_base_url' => ['nullable', 'url', 'max:500'],
            'ai_api_token' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->aiConfigService->testConnection($validated);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    public function storeRateLimit(Request $request): RedirectResponse
    {
        Gate::authorize('access-super-admin-panel');

        $validated = validator($request->all(), [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'daily_token_limit' => ['required', 'integer', 'min:1'],
            'requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'is_enabled' => ['nullable', 'boolean'],
        ])->after(function (Validator $validator) use ($request): void {
            if (! $request->filled('company_id') && ! $request->filled('user_id')) {
                $validator->errors()->add('company_id', __('Please select at least a company or a user.'));
            }
        })->validate();

        $this->rateLimitService->upsertOverride(
            companyId: isset($validated['company_id']) ? (int) $validated['company_id'] : null,
            userId: isset($validated['user_id']) ? (int) $validated['user_id'] : null,
            dailyTokenLimit: (int) $validated['daily_token_limit'],
            requestsPerMinute: isset($validated['requests_per_minute']) ? (int) $validated['requests_per_minute'] : null,
            isEnabled: $request->boolean('is_enabled', true),
        );

        return redirect()
            ->route('management.ai-settings.index')
            ->with('success', __('AI rate limit saved successfully.'));
    }

    public function destroyRateLimit(AiRateLimit $aiRateLimit): RedirectResponse
    {
        $aiRateLimit->delete();

        return redirect()
            ->route('management.ai-settings.index')
            ->with('success', __('AI rate limit deleted successfully.'));
    }
}
