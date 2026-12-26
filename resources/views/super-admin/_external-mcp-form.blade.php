@php
    $endpoint = old('url', $server?->url ?? '');
    $endpointParts = is_string($endpoint) ? parse_url($endpoint) : false;
    if (
        $endpointParts === false ||
        isset($endpointParts['user']) ||
        isset($endpointParts['pass']) ||
        isset($endpointParts['query']) ||
        isset($endpointParts['fragment'])
    ) {
        $endpoint = $server?->url ?? '';
    }
@endphp
<form method="POST"
    action="{{ $server ? route('management.external-mcp.update', $server) : route('management.external-mcp.store') }}"
    class="space-y-5">
    @csrf
    @if ($server)
        @method('PUT')
        @if ($returnToShow ?? false)
            <input type="hidden" name="return_to" value="show">
        @endif
    @endif

    <div class="grid gap-4 sm:grid-cols-2">
        <x-input name="name" id="name" :title="__('Name')" :value="old('name', $server?->name ?? '')" required />
        <x-input name="url" id="url" type="url" :title="__('URL')" :value="$endpoint"
            placeholder="https://example.com/mcp" class="[&_input]:[direction:ltr] [&_input]:text-left" required />
    </div>

    <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 dark:border-slate-800 dark:bg-slate-950/40">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-sm font-bold">{{ __('Authentication') }}</h4>
            @if ($server?->getRawOriginal('secret_credentials'))
                <span class="badge badge-success badge-outline gap-1">{{ __('Credentials saved') }}</span>
            @endif
        </div>
        <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">
            {{ __('Choose either a bearer token or custom headers.') }}</p>
        <div class="mt-3 grid items-start gap-4 sm:grid-cols-2">
            <div class="form-control w-full">
                <label for="secret_token" class="label">{{ __('Bearer token') }}</label>
                <input type="password" name="secret_token" id="secret_token" dir="ltr" autocomplete="new-password"
                    maxlength="4000" class="input border-slate-400 w-full max-h-10"
                    placeholder="{{ $server?->getRawOriginal('secret_credentials') ? '••••••••' : '' }}">
                @error('secret_token')
                    <p class="label text-xs text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-control w-full">
                <label for="secret_headers" class="label">{{ __('Custom headers (JSON object)') }}</label>
                <textarea name="secret_headers" id="secret_headers" dir="ltr" autocomplete="off" maxlength="16000" rows="3"
                    class="textarea textarea-bordered w-full" placeholder='{"X-API-Key": "…"}'></textarea>
                @error('secret_headers')
                    <p class="label text-xs text-error">{{ $message }}</p>
                @enderror
            </div>
        </div>
        @if ($server)
            <p class="mt-3 text-xs leading-5 text-slate-500 dark:text-slate-400">
                {{ __('Leave credential fields blank to retain saved credentials. Changing the endpoint clears existing tools and grants.') }}
            </p>
            <x-checkbox name="clear_credentials" id="clear_credentials" :title="__('Clear saved credentials')" />
        @endif
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <input type="hidden" name="enabled" value="0">
            <x-checkbox name="enabled" id="enabled" :title="__('Enabled')" :checked="(bool) old('enabled', $server?->enabled ?? true)" />
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <x-button :href="$backUrl" class="btn-ghost">{{ __('Cancel') }}</x-button>
            <button type="submit"
                class="btn btn-primary min-w-32">{{ $server ? __('Save changes') : __('Add MCP server') }}</button>
        </div>
    </div>
</form>
