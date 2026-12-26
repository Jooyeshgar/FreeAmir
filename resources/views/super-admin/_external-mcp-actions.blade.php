<div class="flex flex-wrap items-center gap-2">
    <form method="POST" action="{{ route('management.external-mcp.sync', $server) }}">
        @csrf
        <button type="submit" class="btn btn-primary btn-sm gap-2">
            <svg class="size-4" viewBox="0 0 24 24" stroke="currentColor" fill="none" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M20 7v5h-5M4 17v-5h5m-4.4-2a7.5 7.5 0 0 1 12.8-4L20 9M4 15l2.6 3a7.5 7.5 0 0 0 12.8-4" />
            </svg>
            {{ __('Sync tools') }}
        </button>
    </form>
    <x-button :href="route(
        'management.external-mcp.edit',
        ['server' => $server] + ($returnToShow ?? false ? ['return_to' => 'show'] : []),
    )" class="btn-outline btn-sm">{{ __('Edit') }}</x-button>
    <form method="POST" action="{{ route('management.external-mcp.destroy', $server) }}"
        onsubmit="return confirm(@js(__('Are you sure?')))">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-error btn-outline btn-sm">{{ __('Delete') }}</button>
    </form>
</div>
