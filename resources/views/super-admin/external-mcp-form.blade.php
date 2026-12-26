@php($backUrl = $server && ($returnToShow ?? false) ? route('management.external-mcp.show', $server) : route('management.external-mcp.index'))
<x-super-admin-layout :title="$server ? __('Edit MCP server') : __('Add MCP server')">
    <x-show-message-bags />
    <section class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $server ? __('Edit MCP server') : __('Add MCP server') }}
            </h1>
            @if ($server)
                <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $server->name }}</p>
            @endif
        </div>
        <x-button :href="$backUrl" class="btn-ghost gap-2">
            <svg class="size-4 rtl:rotate-180" viewBox="0 0 24 24" stroke="currentColor" fill="none" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m15 18-6-6 6-6" />
            </svg>
            {{ $returnToShow ?? false ? __('Back to server details') : __('External MCP Servers') }}
        </x-button>
    </section>
    <x-management.card>
        @include('super-admin._external-mcp-form', ['server' => $server])
    </x-management.card>
</x-super-admin-layout>
