<?php

namespace App\Services;

use App\Ai\Agents\AiConnectionTestAgent;
use App\Models\Config;
use App\Models\Scopes\FiscalYearScope;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Laravel\Ai\AiManager;
use Laravel\Ai\Streaming\Events\Error as StreamError;
use Throwable;

class AiConfigService
{
    public const DEFAULT_USER_DAILY_TOKENS = 50_000;

    public const DEFAULT_COMPANY_DAILY_TOKENS = 500_000;

    public const DEFAULT_RPM = 15;

    private const SETTING_KEYS = [
        'ai_enabled',
        'ai_memory_enabled',
        'ai_provider',
        'ai_model',
        'ai_base_url',
        'ai_api_token',
        'ai_default_user_daily_tokens',
        'ai_default_company_daily_tokens',
        'ai_default_rpm',
    ];

    private const TEXT_PROVIDER_META = [
        'openai' => ['label' => 'OpenAI', 'default_model' => 'gpt-4.1-mini', 'requires_key' => true, 'supports_url' => true],
        'anthropic' => ['label' => 'Anthropic (Claude)', 'default_model' => 'claude-sonnet-4-5', 'requires_key' => true, 'supports_url' => true],
        'gemini' => ['label' => 'Google Gemini', 'default_model' => 'gemini-2.5-flash', 'requires_key' => true, 'supports_url' => true],
        'openrouter' => ['label' => 'OpenRouter', 'default_model' => 'openai/gpt-4.1-mini', 'requires_key' => true, 'supports_url' => true],
        'openai-compatible' => ['label' => 'OpenAI-Compatible', 'default_model' => 'gpt-4.1-mini', 'requires_key' => false, 'supports_url' => true],
        'open-responses' => ['label' => 'Open Responses', 'default_model' => 'gpt-4.1-mini', 'requires_key' => false, 'supports_url' => true],
        'deepseek' => ['label' => 'DeepSeek', 'default_model' => 'deepseek-chat', 'requires_key' => true, 'supports_url' => false],
        'groq' => ['label' => 'Groq', 'default_model' => 'llama-3.3-70b-versatile', 'requires_key' => true, 'supports_url' => false],
        'mistral' => ['label' => 'Mistral', 'default_model' => 'mistral-small-latest', 'requires_key' => true, 'supports_url' => false],
        'ollama' => ['label' => 'Ollama (Local)', 'default_model' => 'llama3.2', 'requires_key' => false, 'supports_url' => true],
        'xai' => ['label' => 'xAI (Grok)', 'default_model' => 'grok-3-mini', 'requires_key' => true, 'supports_url' => false],
        'cohere' => ['label' => 'Cohere', 'default_model' => 'command-a-03-2025', 'requires_key' => true, 'supports_url' => true],
        'azure' => ['label' => 'Azure OpenAI', 'default_model' => 'gpt-4.1-mini', 'requires_key' => true, 'supports_url' => true],
        'bedrock' => ['label' => 'AWS Bedrock', 'default_model' => 'anthropic.claude-3-5-sonnet-20241022-v2:0', 'requires_key' => true, 'supports_url' => false],
        'laravel-cloud' => ['label' => 'Laravel Cloud', 'default_model' => 'openai/gpt-4.1-mini', 'requires_key' => true, 'supports_url' => true],
    ];

    /**
     * Providers supported natively by laravel/ai for text/agent generation.
     *
     * @return array<string, array{label: string, default_model: string, requires_key: bool, supports_url: bool, default_url: ?string}>
     */
    public function supportedProviders(): array
    {
        $configured = config('ai.providers', []);
        $providers = [];

        foreach (self::TEXT_PROVIDER_META as $key => $meta) {
            if (! array_key_exists($key, $configured)) {
                continue;
            }

            $providers[$key] = [
                ...$meta,
                'default_url' => $configured[$key]['url'] ?? null,
            ];
        }

        return $providers;
    }

    /**
     * @return array{
     *     enabled: bool,
     *     provider: string,
     *     model: string,
     *     base_url: ?string,
     *     has_token: bool,
     *     masked_token: ?string,
     *     default_user_daily_tokens: int,
     *     default_company_daily_tokens: int,
     *     default_rpm: int,
     * }
     */
    public function all(): array
    {
        $stored = $this->storedValues();
        $providers = $this->supportedProviders();
        $defaultProvider = (string) config('ai.default', 'openai');
        $provider = $stored['ai_provider'] ?? $defaultProvider;

        if (! array_key_exists($provider, $providers)) {
            $provider = array_key_first($providers) ?? 'openai';
        }

        $token = $this->decryptToken($stored['ai_api_token'] ?? null);

        return [
            'enabled' => filter_var($stored['ai_enabled'] ?? 'false', FILTER_VALIDATE_BOOLEAN),
            'memory_enabled' => array_key_exists('ai_memory_enabled', $stored)
                ? filter_var($stored['ai_memory_enabled'], FILTER_VALIDATE_BOOLEAN)
                : (bool) config('ai-memory.enabled', true),
            'provider' => $provider,
            'model' => (string) ($stored['ai_model'] ?? ($providers[$provider]['default_model'] ?? 'gpt-4.1-mini')),
            'base_url' => isset($stored['ai_base_url']) && $stored['ai_base_url'] !== '' ? (string) $stored['ai_base_url'] : null,
            'has_token' => $token !== null && $token !== '',
            'masked_token' => $this->maskToken($token),
            'default_user_daily_tokens' => max(1, (int) ($stored['ai_default_user_daily_tokens'] ?? self::DEFAULT_USER_DAILY_TOKENS)),
            'default_company_daily_tokens' => max(1, (int) ($stored['ai_default_company_daily_tokens'] ?? self::DEFAULT_COMPANY_DAILY_TOKENS)),
            'default_rpm' => max(1, (int) ($stored['ai_default_rpm'] ?? self::DEFAULT_RPM)),
        ];
    }

    public function update(array $data): void
    {
        $entries = [
            'ai_enabled' => ! empty($data['ai_enabled']) ? 'true' : 'false',
            'ai_provider' => (string) $data['ai_provider'],
            'ai_model' => trim((string) $data['ai_model']),
            'ai_base_url' => filled($data['ai_base_url'] ?? null) ? trim((string) $data['ai_base_url']) : null,
            'ai_default_user_daily_tokens' => (string) ((int) $data['ai_default_user_daily_tokens']),
            'ai_default_company_daily_tokens' => (string) ((int) $data['ai_default_company_daily_tokens']),
            'ai_default_rpm' => (string) ((int) $data['ai_default_rpm']),
        ];

        if (array_key_exists('ai_memory_enabled', $data)) {
            $entries['ai_memory_enabled'] = ! empty($data['ai_memory_enabled']) ? 'true' : 'false';
        }

        if (filled($data['ai_api_token'] ?? null)) {
            $entries['ai_api_token'] = Crypt::encryptString(trim((string) $data['ai_api_token']));
        }

        foreach ($entries as $key => $value) {
            Config::withoutGlobalScope(FiscalYearScope::class)->updateOrCreate(
                ['key' => $key, 'fiscal_year_id' => null],
                ['value' => $value, 'type' => 3, 'category' => 1, 'desc' => __($key)],
            );
        }
    }

    public function isMemoryEnabled(): bool
    {
        $stored = Config::withoutGlobalScope(FiscalYearScope::class)
            ->whereNull('fiscal_year_id')
            ->where('key', 'ai_memory_enabled')
            ->value('value');

        if ($stored === null) {
            return (bool) config('ai-memory.enabled', true);
        }

        return filter_var($stored, FILTER_VALIDATE_BOOLEAN);
    }

    public function isConfigured(): bool
    {
        $settings = $this->all();
        if (! $settings['enabled'] || $settings['model'] === '') {
            return false;
        }

        $providers = $this->supportedProviders();
        $providerMeta = $providers[$settings['provider']] ?? null;
        if ($providerMeta === null) {
            return false;
        }

        if ($providerMeta['requires_key'] && ! $settings['has_token']) {
            return false;
        }

        if (in_array($settings['provider'], ['openai-compatible', 'open-responses'], true) && blank($settings['base_url'])) {
            return false;
        }

        return true;
    }

    /**
     * Apply stored settings (plus optional unsaved form overrides) to runtime config('ai.*').
     *
     * @return array{provider: string, model: string, base_url: ?string, token: ?string}
     */
    public function applyRuntimeConfig(array $overrides = []): array
    {
        $stored = $this->storedValues();
        $settings = $this->all();

        $provider = filled($overrides['ai_provider'] ?? null)
            ? (string) $overrides['ai_provider']
            : $settings['provider'];
        $model = filled($overrides['ai_model'] ?? null)
            ? trim((string) $overrides['ai_model'])
            : $settings['model'];
        $baseUrl = array_key_exists('ai_base_url', $overrides)
            ? (filled($overrides['ai_base_url']) ? trim((string) $overrides['ai_base_url']) : null)
            : $settings['base_url'];
        $token = filled($overrides['ai_api_token'] ?? null)
            ? trim((string) $overrides['ai_api_token'])
            : $this->decryptToken($stored['ai_api_token'] ?? null);

        config(['ai.default' => $provider]);

        if ($token !== null && $token !== '') {
            config(["ai.providers.{$provider}.key" => $token]);
        } elseif ($provider === 'ollama') {
            config(["ai.providers.{$provider}.key" => '']);
        }

        if ($baseUrl !== null && $baseUrl !== '') {
            config(["ai.providers.{$provider}.url" => rtrim($baseUrl, '/')]);
        }

        if (in_array($provider, ['openai-compatible', 'open-responses'], true) && $model !== '') {
            config(["ai.providers.{$provider}.models.text.default" => $model]);
        }

        if (app()->bound(AiManager::class)) {
            app(AiManager::class)->forgetInstance($provider);
        }

        return [
            'provider' => $provider,
            'model' => $model,
            'base_url' => $baseUrl,
            'token' => $token,
        ];
    }

    /**
     * Test connectivity against the configured or overridden AI provider.
     *
     * @return array{ok: bool, message: string, latency_ms: int, provider: string, model: string}
     */
    public function testConnection(array $overrides = []): array
    {
        $runtime = $this->applyRuntimeConfig($overrides);
        $providerMeta = $this->supportedProviders()[$runtime['provider']] ?? null;

        if ($providerMeta === null) {
            return [
                'ok' => false,
                'message' => __('Unsupported AI provider.'),
                'latency_ms' => 0,
                'provider' => $runtime['provider'],
                'model' => $runtime['model'],
            ];
        }

        if ($runtime['model'] === '') {
            return [
                'ok' => false,
                'message' => __('Default model is required.'),
                'latency_ms' => 0,
                'provider' => $runtime['provider'],
                'model' => $runtime['model'],
            ];
        }

        if ($providerMeta['requires_key'] && blank($runtime['token'])) {
            return [
                'ok' => false,
                'message' => __('API token is required for the selected provider.'),
                'latency_ms' => 0,
                'provider' => $runtime['provider'],
                'model' => $runtime['model'],
            ];
        }

        if (in_array($runtime['provider'], ['openai-compatible', 'open-responses'], true) && blank($runtime['base_url'])) {
            return [
                'ok' => false,
                'message' => __('Base URL is required for the selected provider.'),
                'latency_ms' => 0,
                'provider' => $runtime['provider'],
                'model' => $runtime['model'],
            ];
        }

        $startedAt = hrtime(true);

        try {
            // Streaming matches how the chat talks to the provider; some OpenAI-compatible
            // routers stream by default and break non-streaming calls.
            $stream = AiConnectionTestAgent::make()->stream(
                'Reply with OK.',
                provider: $runtime['provider'],
                model: $runtime['model'],
                timeout: 15,
            );

            foreach ($stream as $event) {
                if ($event instanceof StreamError) {
                    throw new \RuntimeException($event->message);
                }
            }

            $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            return [
                'ok' => true,
                'message' => __('AI connection succeeded (:model).', ['model' => $runtime['model']]),
                'latency_ms' => $latencyMs,
                'provider' => $runtime['provider'],
                'model' => $runtime['model'],
            ];
        } catch (Throwable $exception) {
            report($exception);
            $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            $error = $exception->getMessage();

            return [
                'ok' => false,
                'message' => __('AI connection failed: :error', ['error' => $error]),
                'latency_ms' => $latencyMs,
                'provider' => $runtime['provider'],
                'model' => $runtime['model'],
            ];
        }
    }

    /**
     * @return array<string, ?string>
     */
    private function storedValues(): array
    {
        return Config::withoutGlobalScope(FiscalYearScope::class)
            ->whereNull('fiscal_year_id')
            ->whereIn('key', self::SETTING_KEYS)
            ->pluck('value', 'key')
            ->all();
    }

    private function decryptToken(?string $encrypted): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }
    }

    private function maskToken(?string $token): ?string
    {
        if ($token === null || $token === '') {
            return null;
        }

        $length = strlen($token);
        if ($length <= 8) {
            return str_repeat('•', $length);
        }

        return substr($token, 0, 4).str_repeat('•', 8).substr($token, -4);
    }
}
