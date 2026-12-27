@php
    $userOptions = $users->map(fn ($user) => [
        'id' => $user->id,
        'name' => e($user->name . ' (' . $user->email . ')'),
        'group' => (object) ['id' => 0, 'name' => __('Users')],
    ]);
    $yearOptions = $years->map(fn ($year) => [
        'id' => $year->id,
        'name' => e($year->company->name . ' — ' . localizeNumber($year->year)),
        'group' => (object) ['id' => $year->company_id, 'name' => e($year->company->name)],
    ]);
@endphp
<x-platform-layout :title="$server->name" :management-only="true">
    <x-show-message-bags />

    <div class="mb-4">
        <a href="{{ route('management.external-mcp.index') }}" class="group inline-flex items-center gap-2 rounded-lg px-1 py-1 text-sm font-medium text-slate-500 transition hover:text-emerald-700 dark:text-slate-400 dark:hover:text-emerald-300">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 transition-transform group-hover:-translate-x-0.5 rtl:rotate-180 rtl:group-hover:translate-x-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m15 19-7-7 7-7" /></svg>
            {{ __('External MCP Servers') }}
        </a>
    </div>

    <section class="relative overflow-hidden rounded-3xl border border-emerald-200/70 bg-linear-to-br from-emerald-50 via-white to-teal-50 p-5 text-slate-900 sm:p-6 dark:border-slate-700/50 dark:from-slate-900 dark:via-slate-950 dark:to-black dark:text-white">
        <div class="pointer-events-none absolute -end-16 -top-24 h-72 w-72 rounded-full border-[42px] border-emerald-200/20 dark:border-white/5"></div>
        <div class="relative flex flex-col justify-between gap-6 lg:flex-row lg:items-end">
            <div class="flex min-w-0 items-center gap-4 sm:gap-5">
                <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl border border-emerald-200 bg-emerald-100 text-2xl font-bold text-emerald-700 ring-1 ring-emerald-600/10 sm:h-18 sm:w-18 sm:text-3xl dark:border-white/15 dark:bg-white/10 dark:text-white dark:ring-white/5">
                    {{ mb_strtoupper(mb_substr($server->name, 0, 1)) }}
                </div>
                <div class="min-w-0">
                    <div class="mb-2 flex flex-wrap items-center gap-2">
                        <span @class(['badge gap-1.5', 'badge-success badge-outline' => $server->enabled, 'badge-ghost' => ! $server->enabled])>
                            <span @class(['h-1.5 w-1.5 rounded-full', 'bg-success' => $server->enabled, 'bg-slate-400' => ! $server->enabled])></span>
                            {{ $server->enabled ? __('Enabled') : __('Disabled') }}
                        </span>
                    </div>
                    <div class="flex items-center gap-1">
                        <h1 class="break-all text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl dark:text-white">{{ $server->name }}</h1>
                        <x-user-guide-link source="management/system/external-mcp/external-mcp.md" />
                    </div>
                    <p class="mt-1 break-all text-sm font-medium text-slate-600 dark:text-slate-100/80" dir="ltr">{{ $server->url }}</p>
                </div>
            </div>
            @include('super-admin._external-mcp-actions', ['server' => $server, 'returnToShow' => true])
        </div>
    </section>

    <section class="mt-6 grid gap-3 sm:grid-cols-3">
        <x-kpi-card :title="__('Discovered tools')" :value="$server->tools->count()" icon="M4 13h6V4H4v9Zm0 7h6v-4H4v4Zm10 0h6v-9h-6Z" icon-class="bg-sky-50 text-sky-600 dark:bg-sky-950 dark:text-sky-300" />
        <x-kpi-card :title="__('Enabled tools')" :value="$server->tools->where('enabled', true)->count()" icon="M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
        <x-kpi-card :title="__('Access grants')" :value="$server->grants->count()" icon="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8 2 2 2 4-4" icon-class="bg-indigo-50 text-indigo-600 dark:bg-indigo-950 dark:text-indigo-300" />
    </section>

    <section class="mt-6 space-y-6">
        <article class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <header class="border-b border-slate-200/80 px-5 py-4 dark:border-slate-800">
                <h2 class="font-bold">{{ __('Server information') }}</h2>
            </header>
            <dl class="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4 sm:p-5">
                <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-950/50">
                    <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ __('Authentication') }}</dt>
                    <dd class="mt-2"><span class="badge {{ $server->getRawOriginal('secret_credentials') ? 'badge-success badge-outline' : 'badge-ghost' }}">{{ $server->usesScopedAuthentication() ? __('Scoped MCP authentication') : ($server->getRawOriginal('secret_credentials') ? __('Credentials saved') : __('No credentials saved')) }}</span></dd>
                </div>
                @foreach ([[__('Last synchronized'), $server->synced_at], [__('Created at'), $server->created_at], [__('Updated at'), $server->updated_at]] as [$label, $timestamp])
                    <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-950/50">
                        <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ $label }}</dt>
                        <dd class="mt-2 text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $timestamp ? formatDateTime($timestamp) : '—' }}</dd>
                    </div>
                @endforeach
            </dl>
        </article>

        <article class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200/80 px-5 py-4 dark:border-slate-800">
                <h2 class="font-bold">{{ __('Discovered tools') }}</h2>
                <span class="whitespace-nowrap text-xs font-medium text-slate-500 dark:text-slate-400">{{ __(':count enabled tools', ['count' => localizeNumber(number_format($server->tools->where('enabled', true)->count()))]) }}</span>
            </header>
            <div class="overflow-x-auto">
                <table class="table table-lg">
                    <thead class="bg-slate-50/80 dark:bg-slate-950/30">
                        <tr>
                            <th>{{ __('Tool') }}</th>
                            <th>{{ __('Status') }}</th>
                            <th class="text-end">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($server->tools as $tool)
                            <tr class="border-slate-100 align-top transition-colors hover:bg-slate-50/70 dark:border-slate-800 dark:hover:bg-slate-800/30" data-mcp-tool="{{ $tool->id }}">
                                <td class="min-w-52">
                                    <p class="break-all font-mono text-sm font-semibold text-slate-900 dark:text-slate-100" dir="ltr">{{ $tool->name }}</p>
                                    @if ($tool->description)
                                        <p class="mt-1 break-words text-xs leading-5 text-slate-500 dark:text-slate-400">{{ $tool->description }}</p>
                                    @endif
                                    <details class="mt-3 rounded-xl border border-slate-200 bg-slate-50/70 dark:border-slate-800 dark:bg-slate-950/30">
                                        <summary class="cursor-pointer px-3 py-2 text-xs font-medium text-slate-600 dark:text-slate-300">{{ __('Input schema') }}</summary>
                                        <pre class="max-h-64 max-w-xl overflow-auto border-t border-slate-200 p-3 text-xs dark:border-slate-800" dir="ltr">{{ json_encode($tool->input_schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                                    </details>
                                </td>
                                <td>
                                    <span @class(['badge gap-1.5 whitespace-nowrap', 'badge-success badge-outline' => $tool->enabled, 'badge-ghost' => ! $tool->enabled])>
                                        <span @class(['h-1.5 w-1.5 rounded-full', 'bg-success' => $tool->enabled, 'bg-slate-400' => ! $tool->enabled])></span>
                                        {{ $tool->enabled ? __('Enabled') : __('Disabled') }}
                                    </span>
                                </td>
                                <td class="text-end">
                                    <form method="POST" action="{{ route('management.external-mcp.tools.update', [$server, $tool]) }}">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="enabled" value="{{ $tool->enabled ? 0 : 1 }}">
                                        <button type="submit" @class(['btn btn-ghost btn-sm rounded-lg', 'text-error' => $tool->enabled, 'text-success' => ! $tool->enabled]) aria-pressed="{{ $tool->enabled ? 'true' : 'false' }}">{{ $tool->enabled ? __('Disable') : __('Enable') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="py-14 text-center"><p class="font-semibold text-slate-600 dark:text-slate-300">{{ __('No tools discovered yet.') }}</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </article>

        <article class="overflow-visible rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <header class="flex items-center justify-between gap-2 border-b border-slate-200/80 px-5 py-4 dark:border-slate-800">
                <h2 class="font-bold">{{ __('User and fiscal year access') }}</h2>
                <span class="badge badge-ghost">{{ localizeNumber(number_format($server->grants->count())) }}</span>
            </header>
            <form method="POST" action="{{ route('management.external-mcp.grants.store', $server) }}"
                class="grid items-end gap-3 border-b border-slate-200/80 p-5 dark:border-slate-800 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]"
                x-data="{ userId: @js((string) old('user_id', '')), fiscalYearId: @js((string) old('fiscal_year_id', '')) }">
                @csrf
                <div class="form-control min-w-0">
                    <span class="label">{{ __('User') }}</span>
                    <x-select-box :options="[['headerGroup' => 'user', 'options' => $userOptions]]" :header-label="__('Users')"
                        :placeholder="__('Select user')" x-init="selectedValue = userId ? 'user-' + userId : ''"
                        @selected="userId = String($event.detail.id)" />
                    <input type="hidden" name="user_id" x-bind:value="userId">
                </div>
                <div class="form-control min-w-0">
                    <span class="label">{{ __('Fiscal Year') }}</span>
                    <x-select-box :options="[['headerGroup' => 'year', 'options' => $yearOptions]]" :header-label="__('Fiscal Year')"
                        :placeholder="__('Select Fiscal Year')" x-init="selectedValue = fiscalYearId ? 'year-' + fiscalYearId : ''"
                        @selected="fiscalYearId = String($event.detail.id)" />
                    <input type="hidden" name="fiscal_year_id" x-bind:value="fiscalYearId">
                </div>
                <button type="submit" class="btn btn-primary h-10 min-h-10 rounded-xl whitespace-nowrap" :disabled="!userId || !fiscalYearId">{{ __('Grant access') }}</button>
                @error('user_id') <p class="text-xs text-rose-700 sm:col-span-3">{{ $message }}</p> @enderror
                @error('fiscal_year_id') <p class="text-xs text-rose-700 sm:col-span-3">{{ $message }}</p> @enderror
            </form>
            <div class="overflow-x-auto">
                <table class="table table-lg">
                    <thead class="bg-slate-50/80 dark:bg-slate-950/30">
                        <tr>
                            <th>{{ __('User') }}</th>
                            <th>{{ __('Company') }}</th>
                            <th>{{ __('Fiscal year') }}</th>
                            <th class="text-end">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($server->grants as $grant)
                            <tr class="border-slate-100 transition-colors hover:bg-slate-50/70 dark:border-slate-800 dark:hover:bg-slate-800/30">
                                <td>
                                    <div class="flex min-w-48 items-center gap-3">
                                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-violet-100 to-indigo-100 font-bold text-violet-700 dark:from-violet-950 dark:to-indigo-950 dark:text-violet-300">{{ mb_strtoupper(mb_substr($grant->user->name, 0, 1)) }}</span>
                                        <div>
                                            <p class="font-semibold text-slate-900 dark:text-white">{{ $grant->user->name }}</p>
                                            <p class="mt-0.5 break-all text-xs text-slate-500" dir="ltr">{{ $grant->user->email }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="min-w-36 whitespace-nowrap text-sm">{{ $grant->fiscalYear->company->name }}</td>
                                <td class="whitespace-nowrap"><span class="rounded-lg bg-slate-100 px-2.5 py-1 font-mono text-sm dark:bg-slate-800">{{ localizeNumber($grant->fiscalYear->year) }}</span></td>
                                <td class="text-end">
                                    <form method="POST" action="{{ route('management.external-mcp.grants.destroy', [$server, $grant]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-ghost btn-sm rounded-lg text-error whitespace-nowrap">{{ __('Revoke access') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-14 text-center"><p class="font-semibold text-slate-600 dark:text-slate-300">{{ __('No access granted yet.') }}</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </article>
    </section>
</x-platform-layout>
