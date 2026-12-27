@php
    $endpoint = old('url', $server?->url ?? '');
    $endpointParts = is_string($endpoint) ? parse_url($endpoint) : false;
    if ($endpointParts === false || isset($endpointParts['user']) || isset($endpointParts['pass']) || isset($endpointParts['query']) || isset($endpointParts['fragment'])) {
        $endpoint = $server?->url ?? '';
    }
@endphp
<form method="POST" action="{{ $server ? route('management.external-mcp.update', $server) : route('management.external-mcp.store') }}" class="space-y-6">
    @csrf
    @if ($server)
        @method('PUT')
        @if ($returnToShow ?? false)
            <input type="hidden" name="return_to" value="show">
        @endif
    @endif

    <section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <h2 class="font-bold">{{ __('Server information') }}</h2>
        <div class="mt-4 grid gap-6 sm:grid-cols-2">
            <x-input name="name" id="name" :title="__('Name')" :value="old('name', $server?->name ?? '')" required />
            <x-input name="url" id="url" type="url" :title="__('URL')" :value="$endpoint" placeholder="https://example.com/mcp" class="[&_input]:[direction:ltr] [&_input]:text-left" required />
        </div>
        <div class="mt-4">
            <input type="hidden" name="enabled" value="0">
            <x-checkbox name="enabled" id="enabled" value="1" :title="__('Enabled')" :checked="(bool) old('enabled', $server?->enabled ?? true)" />
        </div>
    </section>

    <section class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
        x-data="{ scoped: @js((bool) old('scoped_auth', $server?->usesScopedAuthentication() ?? false)) }">
        <header class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200/80 p-5 dark:border-slate-800">
            <div>
                <h2 class="font-bold">{{ __('Authentication') }}</h2>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __('Choose shared credentials or scoped MCP authentication.') }}</p>
            </div>
            @if ($server?->getRawOriginal('secret_credentials'))
                <span class="badge badge-success badge-outline">{{ __('Credentials saved') }}</span>
            @endif
        </header>
        <div class="p-5">
            <div class="mb-4">
                <input type="hidden" name="scoped_auth" value="0">
                <x-checkbox name="scoped_auth" id="scoped_auth" value="1" :title="__('Scoped MCP authentication')" :checked="(bool) old('scoped_auth', $server?->usesScopedAuthentication() ?? false)" x-model="scoped" />
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Send signed, short-lived tokens identifying the active user and fiscal year. The external server must support scoped authentication.') }}</p>
            </div>
            <div x-show="scoped" class="form-control w-full">
                <label for="secret_scope_key" class="label">{{ __('MCP signing key') }}</label>
                <input type="password" name="secret_scope_key" id="secret_scope_key" dir="ltr" autocomplete="new-password" maxlength="64" class="input border-slate-400 w-full max-h-10" :disabled="!scoped" placeholder="{{ $server?->usesScopedAuthentication() ? '••••••••' : '' }}">
                <p class="label text-xs">{{ __('Use a unique 64-digit hexadecimal key shared with the external server.') }}</p>
                @error('secret_scope_key') <p class="label text-xs text-rose-700">{{ $message }}</p> @enderror
            </div>
            <div x-show="!scoped" class="grid items-start gap-6 sm:grid-cols-2">
                <div class="form-control w-full">
                    <label for="secret_token" class="label">{{ __('Bearer token') }}</label>
                    <input type="password" name="secret_token" id="secret_token" :disabled="scoped" dir="ltr" autocomplete="new-password" maxlength="4000" class="input border-slate-400 w-full max-h-10" placeholder="{{ $server?->getRawOriginal('secret_credentials') ? '••••••••' : '' }}">
                    @error('secret_token') <p class="label text-xs text-rose-700">{{ $message }}</p> @enderror
                </div>
                <div class="form-control w-full">
                    <label for="secret_headers" class="label">{{ __('Custom headers (JSON object)') }}</label>
                    <textarea name="secret_headers" id="secret_headers" :disabled="scoped" dir="ltr" autocomplete="off" maxlength="16000" rows="3" class="textarea textarea-bordered w-full" placeholder='{"X-API-Key": "…"}'></textarea>
                    @error('secret_headers') <p class="label text-xs text-rose-700">{{ $message }}</p> @enderror
                </div>
            </div>
            @if ($server)
                <div class="mt-4 rounded-xl border border-slate-200 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-950/30">
                    <p class="text-xs leading-5 text-slate-500 dark:text-slate-400">{{ __('Leave credential fields blank to retain saved credentials. Changing the endpoint clears existing tools and grants.') }}</p>
                    <x-checkbox name="clear_credentials" id="clear_credentials" value="1" :title="__('Clear saved credentials')" />
                </div>
            @endif
        </div>
    </section>

    <div class="flex justify-end gap-2">
        <a href="{{ $backUrl }}" class="btn btn-ghost">{{ __('Cancel') }}</a>
        <button type="submit" class="btn btn-primary min-w-32">{{ $server ? __('Save changes') : __('Add MCP server') }}</button>
    </div>
</form>
