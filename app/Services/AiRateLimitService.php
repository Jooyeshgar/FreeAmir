<?php

namespace App\Services;

use App\Models\AiRateLimit;
use App\Models\AiTokenUsage;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

class AiRateLimitService
{
    public function __construct(private readonly AiConfigService $aiConfigService) {}

    /**
     * Evaluate active per-user and per-company token limits and RPM limit without consuming an RPM hit.
     *
     * @return array{
     *     allowed: bool,
     *     status: int,
     *     reason: ?string,
     *     user_used: int,
     *     user_limit: int,
     *     user_remaining: int,
     *     company_used: int,
     *     company_limit: int,
     *     company_remaining: int,
     *     rpm_limit: int,
     * }
     */
    public function checkQuota(User $user, int $companyId): array
    {
        $defaults = $this->aiConfigService->all();

        $companyUserOverride = $this->findOverride($companyId, $user->id);
        $userOverride = $this->findOverride(null, $user->id);
        $companyOverride = $this->findOverride($companyId, null);

        $effectiveUserRule = $companyUserOverride ?? $userOverride;

        $userLimit = $effectiveUserRule?->daily_token_limit ?? $defaults['default_user_daily_tokens'];
        $companyLimit = $companyOverride?->daily_token_limit ?? $defaults['default_company_daily_tokens'];
        $rpmLimit = $effectiveUserRule?->requests_per_minute
            ?? $companyOverride?->requests_per_minute
            ?? $defaults['default_rpm'];

        $today = now()->toDateString();

        $userUsed = (int) AiTokenUsage::query()
            ->where('user_id', $user->id)
            ->whereDate('usage_date', $today)
            ->sum('total_tokens');

        $companyUsed = (int) AiTokenUsage::query()
            ->where('company_id', $companyId)
            ->whereDate('usage_date', $today)
            ->sum('total_tokens');

        $userRemaining = max(0, $userLimit - $userUsed);
        $companyRemaining = max(0, $companyLimit - $companyUsed);

        $allowed = true;
        $status = 200;
        $reason = null;

        if (($effectiveUserRule && ! $effectiveUserRule->is_enabled) || ($companyOverride && ! $companyOverride->is_enabled)) {
            $allowed = false;
            $status = 403;
            $reason = __('AI assistant access is disabled for your user or company.');
        } elseif ($rpmLimit > 0 && RateLimiter::tooManyAttempts($this->rateLimiterKey($user->id, $companyId), $rpmLimit)) {
            $allowed = false;
            $status = 429;
            $reason = __('Too many AI requests per minute. Please wait a moment and try again.');
        } elseif ($userUsed >= $userLimit) {
            $allowed = false;
            $status = 429;
            $reason = __('Your daily AI token limit has been reached.');
        } elseif ($companyUsed >= $companyLimit) {
            $allowed = false;
            $status = 429;
            $reason = __('The company daily AI token limit has been reached.');
        }

        return [
            'allowed' => $allowed,
            'status' => $status,
            'reason' => $reason,
            'user_used' => $userUsed,
            'user_limit' => $userLimit,
            'user_remaining' => $userRemaining,
            'company_used' => $companyUsed,
            'company_limit' => $companyLimit,
            'company_remaining' => $companyRemaining,
            'rpm_limit' => $rpmLimit,
        ];
    }

    public function hitRateLimit(User $user, int $companyId): void
    {
        RateLimiter::hit($this->rateLimiterKey($user->id, $companyId), 60);
    }

    public function recordUsage(
        string $streamId,
        User $user,
        int $companyId,
        ?int $fiscalYearId,
        string $provider,
        string $model,
        int $promptTokens,
        int $completionTokens,
        ?int $totalTokens = null,
    ): AiTokenUsage {
        $promptTokens = max(0, $promptTokens);
        $completionTokens = max(0, $completionTokens);
        $resolvedTotal = $totalTokens !== null ? max(0, $totalTokens) : ($promptTokens + $completionTokens);

        return AiTokenUsage::firstOrCreate(['stream_id' => $streamId], [
            'user_id' => $user->id,
            'company_id' => $companyId,
            'fiscal_year_id' => $fiscalYearId,
            'provider' => $provider,
            'model' => $model,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $resolvedTotal,
            'usage_date' => now()->toDateString(),
        ]);
    }

    public function findOverride(?int $companyId, ?int $userId): ?AiRateLimit
    {
        return AiRateLimit::query()
            ->when($companyId === null, fn ($q) => $q->whereNull('company_id'), fn ($q) => $q->where('company_id', $companyId))
            ->when($userId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $userId))
            ->first();
    }

    public function upsertOverride(?int $companyId, ?int $userId, int $dailyTokenLimit, ?int $requestsPerMinute, bool $isEnabled = true): AiRateLimit
    {
        $existing = $this->findOverride($companyId, $userId);

        if ($existing) {
            $existing->update([
                'daily_token_limit' => $dailyTokenLimit,
                'requests_per_minute' => $requestsPerMinute,
                'is_enabled' => $isEnabled,
            ]);

            return $existing;
        }

        return AiRateLimit::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'daily_token_limit' => $dailyTokenLimit,
            'requests_per_minute' => $requestsPerMinute,
            'is_enabled' => $isEnabled,
        ]);
    }

    /**
     * Today's token usage aggregated by user ID and company ID for management reporting.
     *
     * @return array{by_user: array<int, int>, by_company: array<int, int>}
     */
    public function todayUsageTotals(): array
    {
        $today = now()->toDateString();

        $byUser = AiTokenUsage::query()
            ->whereDate('usage_date', $today)
            ->selectRaw('user_id, SUM(total_tokens) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id')
            ->map(fn ($total) => (int) $total)
            ->all();

        $byCompany = AiTokenUsage::query()
            ->whereDate('usage_date', $today)
            ->selectRaw('company_id, SUM(total_tokens) as total')
            ->groupBy('company_id')
            ->pluck('total', 'company_id')
            ->map(fn ($total) => (int) $total)
            ->all();

        return [
            'by_user' => $byUser,
            'by_company' => $byCompany,
        ];
    }

    private function rateLimiterKey(int $userId, int $companyId): string
    {
        return "ai-chat:{$companyId}:{$userId}";
    }
}
