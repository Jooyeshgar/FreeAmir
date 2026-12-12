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

        try {
            if (! $service->all()['enabled']) {
                return $result->ok()->shortSummary('skipped');
            }

            $runtime = $service->applyRuntimeConfig();
            $provider = config("ai.providers.{$runtime['provider']}");
            $fingerprint = hash_hmac('sha256', serialize([$runtime, $provider]), (string) config('app.key'));
            $cacheKey = self::CACHE_KEY.':'.$fingerprint;
            $test = Cache::get($cacheKey);

            if ($test === null) {
                $test = $service->testConnection();

                if ($test['ok']) {
                    Cache::put($cacheKey, $test, now()->addMinutes(self::SUCCESS_CACHE_MINUTES));
                }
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
