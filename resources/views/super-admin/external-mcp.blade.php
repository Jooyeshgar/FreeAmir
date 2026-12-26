<x-super-admin-layout :title="__('External MCP Servers')">
    <x-show-message-bags />
    <section class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ __('External MCP Servers') }}</h1>
            <p class="mt-2 max-w-2xl text-sm text-slate-500 dark:text-slate-400">
                {{ __('Connect external tools to the assistant and manage their access by user and fiscal year.') }}</p>
        </div>
        <x-button :href="route('management.external-mcp.create')" class="btn-primary gap-2">
            <svg class="size-5" viewBox="0 0 24 24" stroke="currentColor" fill="none" aria-hidden="true">
                <path stroke-linecap="round" stroke-width="2" d="M12 5v14M5 12h14" />
            </svg>
            {{ __('Add MCP server') }}
        </x-button>
    </section>

    <section class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4" data-mcp-totals>
        @foreach ([[__('Configured servers'), $servers->count()], [__('Enabled servers'), $servers->where('enabled', true)->count()], [__('Discovered tools'), $servers->sum('tools_count')], [__('Access grants'), $servers->sum('grants_count')]] as [$label, $count])
            <x-management.card class="!p-4">
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ $label }}</p>
                <p class="mt-2 text-2xl font-bold tabular-nums">{{ localizeNumber($count) }}</p>
            </x-management.card>
        @endforeach
    </section>

    @if ($servers->isNotEmpty())
        <x-management.card :padded="false" class="overflow-hidden">
            <div class="overflow-x-auto">
                <table class="table w-full table-sm">
                    <thead class="bg-slate-50 text-slate-600 dark:bg-slate-950/40 dark:text-slate-300">
                        <tr>
                            <th>{{ __('Server') }}</th>
                            <th>{{ __('Status') }}</th>
                            <th>{{ __('Discovered tools') }}</th>
                            <th>{{ __('Access grants') }}</th>
                            <th>{{ __('Last synchronized') }}</th>
                            <th>{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($servers as $server)
                            <tr class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40"
                                data-mcp-server-row="{{ $server->id }}">
                                <td class="min-w-52">
                                    <a href="{{ route('management.external-mcp.show', $server) }}"
                                        class="font-bold text-primary hover:underline">{{ $server->name }}</a>
                                    <p class="mt-1 max-w-xs break-all text-xs text-slate-500 dark:text-slate-400"
                                        dir="ltr">{{ $server->url }}</p>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span
                                        class="badge {{ $server->enabled ? 'badge-success badge-outline' : 'badge-ghost' }}">{{ $server->enabled ? __('Enabled') : __('Disabled') }}</span>
                                </td>
                                <td class="whitespace-nowrap">
                                    <span
                                        class="font-semibold tabular-nums">{{ localizeNumber($server->tools_count) }}</span>
                                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                        {{ __(':count enabled tools', ['count' => localizeNumber($server->enabled_tools_count)]) }}
                                    </p>
                                </td>
                                <td class="font-semibold tabular-nums">{{ localizeNumber($server->grants_count) }}</td>
                                <td class="whitespace-nowrap text-xs">
                                    {{ $server->synced_at ? formatDateTime($server->synced_at) : '—' }}</td>
                                <td class="min-w-48">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <x-button :href="route('management.external-mcp.show', $server)"
                                            class="btn-ghost btn-sm">{{ __('Details') }}</x-button>
                                        @include('super-admin._external-mcp-actions', [
                                            'server' => $server,
                                        ])
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-management.card>
    @else
        <x-empty-state :title="__('No MCP servers configured.')" compact />
    @endif
</x-super-admin-layout>
