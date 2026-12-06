<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\Management\StoreAiRateLimitRequest;
use App\Http\Requests\Management\TestAiConnectionRequest;
use App\Http\Requests\Management\UpdateAiSettingsRequest;
use App\Models\AiRateLimit;
use App\Models\Company;
use App\Models\User;
use App\Services\AiConfigService;
use App\Services\AiRateLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function update(UpdateAiSettingsRequest $request): RedirectResponse
    {
        $this->aiConfigService->update($request->validated());

        return redirect()
            ->route('management.ai-settings.index')
            ->with('success', __('AI settings updated successfully.'));
    }

    public function testConnection(TestAiConnectionRequest $request): JsonResponse
    {
        $result = $this->aiConfigService->testConnection($request->validated());

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    public function storeRateLimit(StoreAiRateLimitRequest $request): RedirectResponse
    {
        $validated = $request->validated();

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
