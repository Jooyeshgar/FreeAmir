<x-platform-layout :title="__('External MCP Servers')" :management-only="true">
    <x-show-message-bags />

    <div class="mb-6 px-2 flex flex-col justify-between gap-4 sm:flex-row sm:items-end mt-2">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-600 dark:text-emerald-400">{{ __('AI Assistant') }}</p>
            <div class="flex items-center gap-1">
                <h1 class="mt-1 text-2xl font-bold tracking-tight">{{ __('External MCP Servers') }}</h1>
                <x-user-guide-link source="management/system/external-mcp/external-mcp.md" />
            </div>
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ __('Connect external tools to the assistant and manage their access by user and fiscal year.') }}</p>
        </div>
        <a href="{{ route('management.external-mcp.create') }}" class="btn btn-primary gap-2 rounded-xl shadow-lg shadow-primary/15">
            <span class="text-lg leading-none">+</span>{{ __('Add MCP server') }}
        </a>
    </div>

    <section class="mb-6 grid min-w-0 grid-cols-2 gap-3 lg:grid-cols-4" data-mcp-totals>
        <x-kpi-card :title="__('Configured servers')" :value="$servers->count()" icon="M4 5h16v6H4V5Zm0 8h16v6H4v-6Zm3-5h.01M7 16h.01M11 8h6m-6 8h6" />
        <x-kpi-card :title="__('Enabled servers')" :value="$servers->where('enabled', true)->count()" icon="M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" icon-class="bg-emerald-50 text-emerald-600 dark:bg-emerald-950 dark:text-emerald-300" />
        <x-kpi-card :title="__('Discovered tools')" :value="$servers->sum('tools_count')" :unit="__(':count enabled tools', ['count' => localizeNumber($servers->sum('enabled_tools_count'))])" icon="M4 13h6V4H4v9Zm0 7h6v-4H4v4Zm10 0h6v-9h-6v9Zm0-16v4h6V4h-6Z" icon-class="bg-sky-50 text-sky-600 dark:bg-sky-950 dark:text-sky-300" />
        <x-kpi-card :title="__('Access grants')" :value="$servers->sum('grants_count')" icon="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8 2 2 2 4-4" icon-class="bg-indigo-50 text-indigo-600 dark:bg-indigo-950 dark:text-indigo-300" />
    </section>

    <section class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200/80 p-3 dark:border-slate-800">
            <h2 class="font-bold">{{ __('Configured servers') }}</h2>
            <span class="whitespace-nowrap text-xs font-medium text-slate-500 dark:text-slate-400">{{ trans_choice(':count record|:count records', $servers->count(), ['count' => localizeNumber(number_format($servers->count()))]) }}</span>
        </div>
        <div class="overflow-x-auto">
            <table class="table table-lg">
                <thead class="bg-slate-50/80 dark:bg-slate-950/30">
                    <tr>
                        <th>{{ __('Server') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th>{{ __('Discovered tools') }}</th>
                        <th>{{ __('Access grants') }}</th>
                        <th>{{ __('Last synchronized') }}</th>
                        <th class="text-center">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($servers as $server)
                        <tr class="border-slate-100 transition-colors hover:bg-slate-50/70 dark:border-slate-800 dark:hover:bg-slate-800/30" data-mcp-server-row="{{ $server->id }}">
                            <td>
                                <div class="flex min-w-48 items-center gap-3">
                                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-emerald-100 to-teal-100 font-bold text-emerald-700 dark:from-emerald-950 dark:to-teal-950 dark:text-emerald-300">
                                        {{ mb_strtoupper(mb_substr($server->name, 0, 1)) }}
                                    </span>
                                    <div class="min-w-0">
                                        <a href="{{ route('management.external-mcp.show', $server) }}" class="font-semibold text-slate-900 transition hover:text-emerald-700 hover:underline dark:text-white dark:hover:text-emerald-300">{{ $server->name }}</a>
                                        <p class="mt-0.5 max-w-56 truncate text-xs text-slate-500 dark:text-slate-400" dir="ltr" title="{{ $server->url }}">{{ $server->url }}</p>
                                    </div>
                                </div>
                            </td>
                            <td class="whitespace-nowrap">
                                <span @class(['badge gap-1.5', 'badge-success badge-outline' => $server->enabled, 'badge-ghost' => ! $server->enabled])>
                                    <span @class(['h-1.5 w-1.5 rounded-full', 'bg-success' => $server->enabled, 'bg-slate-400' => ! $server->enabled])></span>
                                    {{ $server->enabled ? __('Enabled') : __('Disabled') }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap">
                                <span class="badge badge-info badge-outline">{{ localizeNumber(number_format($server->tools_count)) }}</span>
                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ __(':count enabled tools', ['count' => localizeNumber(number_format($server->enabled_tools_count))]) }}</p>
                            </td>
                            <td><span class="badge badge-ghost">{{ localizeNumber(number_format($server->grants_count)) }}</span></td>
                            <td class="whitespace-nowrap text-xs text-slate-500 dark:text-slate-300">{{ $server->synced_at ? formatDateTime($server->synced_at) : '—' }}</td>
                            <td class="text-center">
                                <div class="whitespace-nowrap">
                                    <a href="{{ route('management.external-mcp.show', $server) }}" class="btn btn-ghost btn-sm rounded-lg">{{ __('Details') }}</a>
                                    @include('super-admin._external-mcp-actions', ['server' => $server])
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-20 text-center"><p class="font-semibold text-slate-600 dark:text-slate-300">{{ __('No MCP servers configured.') }}</p></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</x-platform-layout>
