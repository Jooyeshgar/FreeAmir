@php($backUrl = $server && ($returnToShow ?? false) ? route('management.external-mcp.show', $server) : route('management.external-mcp.index'))
<x-platform-layout :title="$server ? __('Edit MCP server') : __('Add MCP server')" :management-only="true">
    <x-show-message-bags />

    <div class="mb-6 px-2 flex flex-col justify-between gap-4 sm:flex-row sm:items-end mt-2">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-600 dark:text-emerald-400">{{ __('AI Assistant') }}</p>
            <div class="flex items-center gap-1">
                <h1 class="mt-1 text-2xl font-bold tracking-tight">{{ $server ? __('Edit MCP server') : __('Add MCP server') }}</h1>
                <x-user-guide-link source="management/system/external-mcp/external-mcp.md" />
            </div>
            @if ($server)
                <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $server->name }}</p>
            @endif
        </div>
        <a href="{{ $backUrl }}" class="btn btn-ghost">{{ ($returnToShow ?? false) ? __('Back to server details') : __('External MCP Servers') }}</a>
    </div>

    @include('super-admin._external-mcp-form', ['server' => $server])
</x-platform-layout>
