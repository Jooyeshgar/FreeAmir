@php
    $userOptions =
        ['' => __('Select user')] +
        $users->mapWithKeys(fn($user) => [$user->id => $user->name . ' (' . $user->email . ')'])->all();
    $yearOptions =
        ['' => __('Select Fiscal Year')] +
        $years->mapWithKeys(fn($year) => [$year->id => $year->company->name . ' — ' . localizeNumber($year->year)])->all();
@endphp
<x-super-admin-layout :title="$server->name">
    <x-show-message-bags />
    <section class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div class="min-w-0">
            <x-button :href="route('management.external-mcp.index')" class="btn-ghost btn-sm gap-2 mb-2">
                <svg class="size-4 rtl:rotate-180" viewBox="0 0 24 24" stroke="currentColor" fill="none"
                    aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m15 18-6-6 6-6" />
                </svg>
                {{ __('External MCP Servers') }}
            </x-button>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="break-all text-2xl font-bold tracking-tight">{{ $server->name }}</h1>
                <span
                    class="badge {{ $server->enabled ? 'badge-success badge-outline' : 'badge-ghost' }}">{{ $server->enabled ? __('Enabled') : __('Disabled') }}</span>
            </div>
        </div>
        @include('super-admin._external-mcp-actions', ['server' => $server, 'returnToShow' => true])
    </section>

    <x-management.card class="mb-6">
        <h2 class="mb-4 font-bold">{{ __('Server information') }}</h2>
        <dl class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3 text-sm">
            <div class="sm:col-span-2 lg:col-span-2 min-w-0">
                <dt class="text-xs text-slate-500 dark:text-slate-400">{{ __('URL') }}</dt>
                <dd class="mt-1 break-all font-mono" dir="ltr">{{ $server->url }}</dd>
            </div>
            <div>
                <dt class="text-xs text-slate-500 dark:text-slate-400">{{ __('Authentication') }}</dt>
                <dd class="mt-1"><span
                        class="badge {{ $server->getRawOriginal('secret_credentials') ? 'badge-success badge-outline' : 'badge-ghost' }}">{{ $server->getRawOriginal('secret_credentials') ? __('Credentials saved') : __('No credentials saved') }}</span>
                </dd>
            </div>
            <div>
                <dt class="text-xs text-slate-500 dark:text-slate-400">{{ __('Last synchronized') }}</dt>
                <dd class="mt-1">{{ $server->synced_at ? formatDateTime($server->synced_at) : '—' }}</dd>
            </div>
            <div>
                <dt class="text-xs text-slate-500 dark:text-slate-400">{{ __('Created at') }}</dt>
                <dd class="mt-1">{{ $server->created_at ? formatDateTime($server->created_at) : '—' }}</dd>
            </div>
            <div>
                <dt class="text-xs text-slate-500 dark:text-slate-400">{{ __('Updated at') }}</dt>
                <dd class="mt-1">{{ $server->updated_at ? formatDateTime($server->updated_at) : '—' }}</dd>
            </div>
        </dl>
    </x-management.card>

    <div class="grid gap-6 xl:grid-cols-2">
        <x-management.card :padded="false" class="overflow-hidden">
            <header
                class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200/80 p-4 sm:p-5 dark:border-slate-800">
                <h2 class="font-bold">{{ __('Discovered tools') }}</h2>
                <span class="badge badge-ghost">{{ localizeNumber($server->tools->where('enabled', true)->count()) }} /
                    {{ localizeNumber($server->tools->count()) }}</span>
            </header>
            <div class="divide-y divide-slate-200 dark:divide-slate-800">
                @forelse ($server->tools as $tool)
                    <div class="space-y-3 p-4 sm:p-5" data-mcp-tool="{{ $tool->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="break-all font-mono text-sm font-semibold" dir="ltr">{{ $tool->name }}
                                </p>
                                @if ($tool->description)
                                    <p class="mt-1 break-words text-xs leading-5 text-slate-500 dark:text-slate-400">
                                        {{ $tool->description }}</p>
                                @endif
                                <span
                                    class="badge badge-sm mt-2 {{ $tool->enabled ? 'badge-success badge-outline' : 'badge-ghost' }}">{{ $tool->enabled ? __('Enabled') : __('Disabled') }}</span>
                            </div>
                            <form method="POST"
                                action="{{ route('management.external-mcp.tools.update', [$server, $tool]) }}"
                                class="shrink-0">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="enabled" value="{{ $tool->enabled ? 0 : 1 }}">
                                <button type="submit"
                                    class="btn btn-sm {{ $tool->enabled ? 'btn-success btn-outline' : 'btn-outline' }}"
                                    aria-pressed="{{ $tool->enabled ? 'true' : 'false' }}">{{ $tool->enabled ? __('Disable') : __('Enable') }}</button>
                            </form>
                        </div>
                        <details class="rounded-lg border border-slate-200 dark:border-slate-800">
                            <summary
                                class="cursor-pointer px-3 py-2 text-xs font-medium text-slate-600 dark:text-slate-300">
                                {{ __('Input schema') }}</summary>
                            <pre class="overflow-x-auto border-t border-slate-200 bg-slate-50 p-3 text-xs dark:border-slate-800 dark:bg-slate-950/40"
                                dir="ltr">{{ json_encode($tool->input_schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    </div>
                @empty
                    <p class="p-6 text-center text-sm text-slate-500 dark:text-slate-400">
                        {{ __('No tools discovered yet.') }}</p>
                @endforelse
            </div>
        </x-management.card>

        <x-management.card :padded="false" class="overflow-hidden">
            <header
                class="flex items-center justify-between gap-2 border-b border-slate-200/80 p-4 sm:p-5 dark:border-slate-800">
                <h2 class="font-bold">{{ __('User and fiscal year access') }}</h2>
                <span class="badge badge-ghost">{{ localizeNumber($server->grants->count()) }}</span>
            </header>
            <div class="p-4 sm:p-5">
                <form method="POST" action="{{ route('management.external-mcp.grants.store', $server) }}"
                    class="space-y-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3 dark:border-slate-800 dark:bg-slate-950/40">
                    @csrf
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="form-control min-w-0">
                            <label for="mcp-user" class="label">{{ __('User') }}</label>
                            <select name="user_id" id="mcp-user" class="select select-bordered w-full" required>
                                @foreach ($userOptions as $id => $label)
                                    <option value="{{ $id }}" @selected((string) old('user_id', '') === (string) $id)>
                                        {{ $label }}</option>
                                @endforeach
                            </select>
                            @error('user_id')
                                <p class="mt-1 text-xs text-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="form-control min-w-0">
                            <label for="mcp-year" class="label">{{ __('Fiscal Year') }}</label>
                            <select name="fiscal_year_id" id="mcp-year" class="select select-bordered w-full" required>
                                @foreach ($yearOptions as $id => $label)
                                    <option value="{{ $id }}" @selected((string) old('fiscal_year_id', '') === (string) $id)>
                                        {{ $label }}</option>
                                @endforeach
                            </select>
                            @error('fiscal_year_id')
                                <p class="mt-1 text-xs text-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div class="flex justify-end"><button type="submit"
                            class="btn btn-primary btn-sm">{{ __('Grant access') }}</button></div>
                </form>
                <div
                    class="mt-4 divide-y divide-slate-200 rounded-xl border border-slate-200 dark:divide-slate-800 dark:border-slate-800">
                    @forelse ($server->grants as $grant)
                        <div class="flex items-center justify-between gap-3 p-3">
                            <div class="min-w-0">
                                <p class="break-words text-sm font-medium">{{ $grant->user->name }}</p>
                                <p class="mt-1 break-all text-xs text-slate-500 dark:text-slate-400" dir="ltr">
                                    {{ $grant->user->email }}</p>
                                <p class="mt-1 break-words text-xs text-slate-500 dark:text-slate-400">
                                    {{ $grant->fiscalYear->company->name }} /
                                    {{ localizeNumber($grant->fiscalYear->year) }}</p>
                            </div>
                            <form method="POST"
                                action="{{ route('management.external-mcp.grants.destroy', [$server, $grant]) }}"
                                class="shrink-0">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                    class="btn btn-error btn-outline btn-xs">{{ __('Revoke access') }}</button>
                            </form>
                        </div>
                    @empty
                        <p class="p-4 text-center text-sm text-slate-500 dark:text-slate-400">
                            {{ __('No access granted yet.') }}</p>
                    @endforelse
                </div>
            </div>
        </x-management.card>
    </div>
</x-super-admin-layout>
