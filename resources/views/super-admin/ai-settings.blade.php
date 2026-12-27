<x-super-admin-layout :title="__('AI Settings')">
    <x-show-message-bags />

    <section class="mb-6 flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-600 dark:text-emerald-400">{{ __('AI Assistant') }}</p>
            <h1 class="mt-1 text-2xl font-bold tracking-tight">{{ __('AI Settings') }}</h1>
            <p class="mt-2 max-w-2xl text-sm text-slate-500 dark:text-slate-400">
                {{ __('Configure the Laravel AI provider, model, base URL, encrypted API token, connection check, and token-based rate limits per user and company.') }}
            </p>
        </div>
        <span @class([
            'badge gap-2 px-3 py-3',
            'badge-success badge-outline' => $settings['enabled'] && $settings['has_token'],
            'badge-warning badge-outline' => ! $settings['enabled'] || ! $settings['has_token'],
        ])>
            <span @class([
                'h-2 w-2 rounded-full',
                'bg-success' => $settings['enabled'] && $settings['has_token'],
                'bg-warning' => ! $settings['enabled'] || ! $settings['has_token'],
            ])></span>
            {{ $settings['enabled'] ? __('AI Enabled') : __('AI Disabled') }}
        </span>
    </section>

    <form method="POST" action="{{ route('management.ai-settings.update') }}" class="space-y-6"
        x-data="aiSettingsForm(@js([
            'providers' => $providers,
            'provider' => old('ai_provider', $settings['provider']),
            'model' => old('ai_model', $settings['model']),
            'baseUrl' => old('ai_base_url', $settings['base_url'] ?? ''),
            'testUrl' => route('management.ai-settings.test'),
        ]))">
        @csrf
        @method('PUT')

        <section class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200/80 px-5 py-4 dark:border-slate-800">
                <div>
                    <h2 class="font-bold">{{ __('Provider & API Token') }}</h2>
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Supports providers and base URLs natively supported by laravel/ai.') }}</p>
                </div>
                <label class="flex cursor-pointer items-center gap-2 text-sm font-medium">
                    <input type="hidden" name="ai_enabled" value="0">
                    <input type="checkbox" name="ai_enabled" value="1" class="toggle toggle-primary toggle-sm" @checked(old('ai_enabled', $settings['enabled']))>
                    <span>{{ __('Enable AI Assistant') }}</span>
                </label>
            </header>

            <div class="grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-3">
                <label class="space-y-1.5">
                    <span class="block text-xs font-semibold text-slate-600 dark:text-slate-300">{{ __('AI Provider') }}</span>
                    <select name="ai_provider" x-model="provider" @change="onProviderChange()" class="select select-bordered w-full bg-white dark:bg-slate-900">
                        @foreach ($providers as $key => $meta)
                            <option value="{{ $key }}">{{ $meta['label'] }} ({{ $key }})</option>
                        @endforeach
                    </select>
                </label>

                <label class="space-y-1.5">
                    <span class="block text-xs font-semibold text-slate-600 dark:text-slate-300">{{ __('Default Model') }}</span>
                    <input type="text" name="ai_model" x-model="model" dir="ltr" required class="input input-bordered w-full bg-white font-mono text-sm dark:bg-slate-900" placeholder="gpt-4.1-mini">
                </label>

                <label class="space-y-1.5">
                    <span class="block text-xs font-semibold text-slate-600 dark:text-slate-300">{{ __('Proxy / Base URL (Optional)') }}</span>
                    <input type="url" name="ai_base_url" x-model="baseUrl" dir="ltr" class="input input-bordered w-full bg-white font-mono text-sm dark:bg-slate-900" :placeholder="defaultUrlPlaceholder()">
                    <span class="block text-[11px] text-slate-400" x-show="supportsUrl">{{ __('Leave blank to use the provider default URL.') }}</span>
                    <span class="block text-[11px] text-amber-500" x-show="!supportsUrl">{{ __('This provider uses its built-in endpoint in laravel/ai.') }}</span>
                </label>

                <div class="space-y-1.5 md:col-span-2">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">{{ __('API Token') }}</span>
                        @if ($settings['has_token'])
                            <span class="font-mono text-xs text-emerald-600 dark:text-emerald-400" dir="ltr">{{ __('Saved:') }} {{ $settings['masked_token'] }}</span>
                        @else
                            <span class="text-xs text-slate-400">{{ __('No token saved yet') }}</span>
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        <input :type="showToken ? 'text' : 'password'" name="ai_api_token" x-model="apiToken" dir="ltr" autocomplete="new-password"
                            class="input input-bordered w-full bg-white font-mono text-sm dark:bg-slate-900"
                            placeholder="{{ $settings['has_token'] ? __('Leave empty to keep the current encrypted token') : __('Paste provider API token') }}">
                        <button type="button" @click="showToken = !showToken" class="btn btn-outline btn-sm shrink-0">
                            <span x-text="showToken ? '{{ __('Hide') }}' : '{{ __('Show') }}'"></span>
                        </button>
                    </div>
                </div>

                <div class="flex items-end gap-2">
                    <button type="button" @click="runConnectionTest()" :disabled="testing" class="btn btn-outline btn-info flex-1">
                        <span x-show="!testing">{{ __('Test Connection') }}</span>
                        <span x-show="testing">{{ __('Testing...') }}</span>
                    </button>
                </div>
            </div>

            <div x-show="testResult !== null" x-cloak class="mx-5 mb-5 rounded-xl border px-4 py-3 text-xs"
                :class="testResult?.ok ? 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300' : 'border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-300'">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span x-text="testResult?.message"></span>
                    <span class="font-mono" x-show="testResult?.latency_ms !== undefined">
                        <span x-text="Number(testResult?.latency_ms ?? 0).toLocaleString(document.documentElement.lang)"></span>
                        {{ __('Milliseconds') }}
                    </span>
                </div>
            </div>

            <header class="border-y border-slate-200/80 px-5 py-4 dark:border-slate-800">
                <h2 class="font-bold">{{ __('Default Token Rate Limits') }}</h2>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Applied to any user or company without a custom override below.') }}</p>
            </header>

            <div class="grid gap-4 p-5 md:grid-cols-3">
                <label class="space-y-1.5">
                    <span class="block text-xs font-semibold text-slate-600 dark:text-slate-300">{{ __('Default User Daily Token Limit') }}</span>
                    <input type="number" name="ai_default_user_daily_tokens" min="1" required dir="ltr"
                        value="{{ old('ai_default_user_daily_tokens', $settings['default_user_daily_tokens']) }}"
                        class="input input-bordered w-full bg-white font-mono text-sm dark:bg-slate-900">
                </label>

                <label class="space-y-1.5">
                    <span class="block text-xs font-semibold text-slate-600 dark:text-slate-300">{{ __('Default Company Daily Token Limit') }}</span>
                    <input type="number" name="ai_default_company_daily_tokens" min="1" required dir="ltr"
                        value="{{ old('ai_default_company_daily_tokens', $settings['default_company_daily_tokens']) }}"
                        class="input input-bordered w-full bg-white font-mono text-sm dark:bg-slate-900">
                </label>

                <label class="space-y-1.5">
                    <span class="block text-xs font-semibold text-slate-600 dark:text-slate-300">{{ __('Default Requests Per Minute') }}</span>
                    <input type="number" name="ai_default_rpm" min="1" max="1000" required dir="ltr"
                        value="{{ old('ai_default_rpm', $settings['default_rpm']) }}"
                        class="input input-bordered w-full bg-white font-mono text-sm dark:bg-slate-900">
                </label>
            </div>

            <div class="border-t border-slate-200/80 px-5 py-4 dark:border-slate-800">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="font-bold">{{ __('Built-in AI Memory') }}</h2>
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Store persistent per-user, per-fiscal-year memory items in FreeAmir. Disable this if you do not want built-in memory or use an external memory server.') }}</p>
                    </div>
                    <div class="flex items-center gap-3">
                        <a href="{{ route('management.ai-memory.index') }}" class="btn btn-outline btn-primary btn-sm">{{ __('AI Memory') }}</a>
                        <label class="flex cursor-pointer items-center gap-2 text-sm font-medium">
                            <input type="hidden" name="ai_memory_enabled" value="0">
                            <input type="checkbox" name="ai_memory_enabled" value="1" class="toggle toggle-primary toggle-sm" @checked(old('ai_memory_enabled', $settings['memory_enabled']))>
                            <span>{{ __('Enable Built-in AI Memory') }}</span>
                        </label>
                    </div>
                </div>
            </div>

            <div class="flex flex-col justify-between gap-3 border-t border-slate-200/80 bg-slate-50/60 px-5 py-4 sm:flex-row sm:items-center dark:border-slate-800 dark:bg-slate-950/20">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('API tokens are stored encrypted in the database.') }}</p>
                <button type="submit" class="btn btn-primary min-w-40">{{ __('Save AI Settings') }}</button>
            </div>
        </section>
    </form>

    <section class="mt-6 overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <header class="border-b border-slate-200/80 px-5 py-4 dark:border-slate-800">
            <h2 class="font-bold">{{ __('Per-User & Per-Company Token Limits') }}</h2>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Override daily token quotas or requests per minute for a specific company, user, or user within a company.') }}</p>
        </header>

        <form method="POST" action="{{ route('management.ai-settings.rate-limits.store') }}" class="grid gap-3 border-b border-slate-200/80 bg-slate-50/40 p-5 md:grid-cols-6 dark:border-slate-800 dark:bg-slate-950/20">
            @csrf
            <label class="space-y-1">
                <span class="block text-xs font-medium text-slate-600 dark:text-slate-300">{{ __('Company') }}</span>
                <select name="company_id" class="select select-bordered select-sm w-full bg-white dark:bg-slate-900">
                    <option value="">{{ __('All companies') }}</option>
                    @foreach ($companies as $company)
                        <option value="{{ $company->id }}">{{ $company->name }}</option>
                    @endforeach
                </select>
            </label>

            <label class="space-y-1">
                <span class="block text-xs font-medium text-slate-600 dark:text-slate-300">{{ __('User') }}</span>
                <select name="user_id" class="select select-bordered select-sm w-full bg-white dark:bg-slate-900">
                    <option value="">{{ __('All users in company') }}</option>
                    @foreach ($users as $user)
                        <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->email }})</option>
                    @endforeach
                </select>
            </label>

            <label class="space-y-1">
                <span class="block text-xs font-medium text-slate-600 dark:text-slate-300">{{ __('Daily Token Limit') }}</span>
                <input type="number" name="daily_token_limit" min="1" required dir="ltr" value="100000" class="input input-bordered input-sm w-full bg-white font-mono dark:bg-slate-900">
            </label>

            <label class="space-y-1">
                <span class="block text-xs font-medium text-slate-600 dark:text-slate-300">{{ __('Requests / Minute') }}</span>
                <input type="number" name="requests_per_minute" min="1" max="1000" dir="ltr" placeholder="{{ $settings['default_rpm'] }}" class="input input-bordered input-sm w-full bg-white font-mono dark:bg-slate-900">
            </label>

            <label class="flex items-end pb-1">
                <span class="flex cursor-pointer items-center gap-2 text-xs font-medium">
                    <input type="hidden" name="is_enabled" value="0">
                    <input type="checkbox" name="is_enabled" value="1" checked class="checkbox checkbox-primary checkbox-sm">
                    <span>{{ __('Enabled') }}</span>
                </span>
            </label>

            <div class="flex items-end">
                <button type="submit" class="btn btn-primary btn-sm w-full">{{ __('Save Quota') }}</button>
            </div>
        </form>

        <div class="overflow-x-auto">
            <table class="table table-sm w-full">
                <thead>
                    <tr class="text-xs text-slate-500">
                        <th>{{ __('Scope') }}</th>
                        <th>{{ __('Company') }}</th>
                        <th>{{ __('User') }}</th>
                        <th>{{ __('Daily Token Limit') }}</th>
                        <th>{{ __('Requests / Minute') }}</th>
                        <th>{{ __('Used Today') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th class="text-end">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rateLimits as $limit)
                        @php
                            $usedToday = $limit->user_id
                                ? ($todayUsage['by_user'][$limit->user_id] ?? 0)
                                : ($todayUsage['by_company'][$limit->company_id] ?? 0);
                            $scopeLabel = match (true) {
                                $limit->company_id !== null && $limit->user_id !== null => __('User in Company'),
                                $limit->company_id !== null => __('Company'),
                                default => __('User'),
                            };
                        @endphp
                        <tr>
                            <td><span class="badge badge-ghost badge-sm">{{ $scopeLabel }}</span></td>
                            <td>{{ $limit->company?->name ?? __('All') }}</td>
                            <td>{{ $limit->user?->name ?? __('All') }}</td>
                            <td class="font-mono">{{ localizeNumber(number_format($limit->daily_token_limit)) }}</td>
                            <td class="font-mono">{{ $limit->requests_per_minute ? localizeNumber($limit->requests_per_minute) : __('Default') }}</td>
                            <td class="font-mono">{{ localizeNumber(number_format($usedToday)) }}</td>
                            <td>
                                <span @class(['badge badge-sm', 'badge-success' => $limit->is_enabled, 'badge-error' => ! $limit->is_enabled])>
                                    {{ $limit->is_enabled ? __('Active') : __('Disabled') }}
                                </span>
                            </td>
                            <td class="text-end">
                                <form method="POST" action="{{ route('management.ai-settings.rate-limits.destroy', $limit) }}" class="inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-ghost btn-xs text-error">{{ __('Delete') }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-6 text-center text-xs text-slate-400">{{ __('No custom rate limits configured yet.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @push('scripts')
        <script>
            window.aiSettingsForm = function (config) {
                return {
                    providers: config.providers,
                    provider: config.provider,
                    model: config.model,
                    baseUrl: config.baseUrl,
                    apiToken: '',
                    showToken: false,
                    testing: false,
                    testResult: null,

                    get supportsUrl() {
                        return Boolean(this.providers[this.provider]?.supports_url);
                    },

                    defaultUrlPlaceholder() {
                        return this.providers[this.provider]?.default_url || 'https://api.example.com/v1';
                    },

                    onProviderChange() {
                        const meta = this.providers[this.provider];
                        if (meta?.default_model) {
                            this.model = meta.default_model;
                        }
                        if (!meta?.supports_url) {
                            this.baseUrl = '';
                        }
                    },

                    async runConnectionTest() {
                        this.testing = true;
                        this.testResult = null;
                        try {
                            const csrfToken = document.querySelector('meta[name="csrf_token"]')?.content || '';
                            const response = await fetch(config.testUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': csrfToken,
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                                body: JSON.stringify({
                                    ai_provider: this.provider,
                                    ai_model: this.model,
                                    ai_base_url: this.baseUrl || null,
                                    ai_api_token: this.apiToken || null,
                                }),
                            });

                            const data = await response.json();
                            this.testResult = data;
                        } catch (error) {
                            this.testResult = {
                                ok: false,
                                message: '{{ __('Failed to test connection.') }}',
                            };
                        } finally {
                            this.testing = false;
                        }
                    },
                };
            };
        </script>
    @endpush
</x-super-admin-layout>
