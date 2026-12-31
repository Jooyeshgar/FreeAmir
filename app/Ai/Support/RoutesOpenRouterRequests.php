<?php

namespace App\Ai\Support;

use Laravel\Ai\Enums\Lab;

/**
 * Restricts which OpenRouter providers may receive a request. Agents using this
 * trait must implement Laravel\Ai\Contracts\HasProviderOptions.
 */
trait RoutesOpenRouterRequests
{
    /**
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        if (($provider instanceof Lab ? $provider->value : $provider) !== 'openrouter') {
            return [];
        }

        $routing = [];

        if (config('ai.openrouter_routing.zdr')) {
            $routing['zdr'] = true;
            $routing['data_collection'] = 'deny';
        }

        $maxPrice = array_filter([
            'prompt' => (float) config('ai.openrouter_routing.max_prompt_price'),
            'completion' => (float) config('ai.openrouter_routing.max_completion_price'),
        ]);

        if ($maxPrice !== []) {
            $routing['max_price'] = $maxPrice;
        }

        return $routing === [] ? [] : ['provider' => $routing];
    }
}
