<?php

namespace App\Health;

use App\Services\AiConfigService;
use Illuminate\Support\Facades\Cache;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Throwable;

/**
 * Sends a short request to the configured AI provider/model (OpenRouter in production)
 * and fails when the provider rejects it, is overloaded, or times out.
 */
class AiProviderCheck extends Check
{
    private const CACHE_KEY = 'health:ai-provider-probe';

    private const SUCCESS_CACHE_MINUTES = 30;

    public function run(): Result
    {
        $result = Result::make();
        $service = app(AiConfigService::class);

        if (! $service->isConfigured()) {
            return $result->ok()->shortSummary('skipped')->notificationMessage('AI is disabled or not configured.');
        }

        try {
            // A successful probe is reused for a while so the 5-minute schedule does not send
            // a paid LLM request every run; failures are never cached so recovery shows up fast.
            $test = Cache::get(self::CACHE_KEY) ?? $service->testConnection();

            if ($test['ok']) {
                Cache::put(self::CACHE_KEY, $test, now()->addMinutes(self::SUCCESS_CACHE_MINUTES));
            }
        } catch (Throwable $exception) {
            return $result->failed("AI provider check crashed: {$exception->getMessage()}");
        }

        $result->meta([
            'provider' => $test['provider'],
            'model' => $test['model'],
            'latency_ms' => $test['latency_ms'],
        ]);

        return $test['ok']
            ? $result->ok()->shortSummary("{$test['provider']}/{$test['model']} {$test['latency_ms']}ms")
            : $result->failed($test['message']);
    }
}
