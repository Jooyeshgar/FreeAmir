<?php

namespace Tests\Feature;

use App\Ai\Agents\AiConnectionTestAgent;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenRouterRoutingTest extends TestCase
{
    public function test_configured_limits_are_sent_with_openrouter_requests(): void
    {
        config([
            'ai.providers.openrouter.key' => 'test-key',
            'ai.openrouter_routing' => ['zdr' => true, 'max_prompt_price' => '0.3', 'max_completion_price' => '1.2'],
        ]);
        $this->fakeAnswer();

        AiConnectionTestAgent::make()->prompt('hi', provider: 'openrouter', model: 'test/model');

        Http::assertSent(fn (Request $request) => $request['provider'] === [
            'zdr' => true,
            'data_collection' => 'deny',
            'max_price' => ['prompt' => 0.3, 'completion' => 1.2],
        ]);
    }

    public function test_nothing_is_added_without_configured_limits(): void
    {
        config([
            'ai.providers.openrouter.key' => 'test-key',
            'ai.openrouter_routing' => ['zdr' => false, 'max_prompt_price' => null, 'max_completion_price' => ''],
        ]);
        $this->fakeAnswer();

        AiConnectionTestAgent::make()->prompt('hi', provider: 'openrouter', model: 'test/model');

        Http::assertSent(fn (Request $request) => ! isset($request['provider']));
    }

    private function fakeAnswer(): void
    {
        Http::fake(['*' => Http::response([
            'id' => 'gen-1',
            'model' => 'test/model',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ])]);
    }
}
