@php($detailActions = $returnToShow ?? false)
<div @class(['flex flex-wrap justify-end gap-1' => $detailActions, 'inline whitespace-nowrap' => ! $detailActions])>
    <form @class(['inline-block' => ! $detailActions]) method="POST" action="{{ route('management.external-mcp.sync', $server) }}">
        @csrf
        <button type="submit" @class([
            'btn btn-sm rounded-lg gap-1.5 whitespace-nowrap',
            'btn-ghost text-emerald-600 dark:text-emerald-400' => ! $detailActions,
            'btn-primary' => $detailActions,
        ])>
            @if ($detailActions)
                <svg class="h-4 w-4" viewBox="0 0 24 24" stroke="currentColor" fill="none" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7v5h-5M4 17v-5h5m-4.4-2a7.5 7.5 0 0 1 12.8-4L20 9M4 15l2.6 3a7.5 7.5 0 0 0 12.8-4" /></svg>
            @endif
            {{ __('Sync tools') }}
        </button>
    </form>
    <a href="{{ route('management.external-mcp.edit', ['server' => $server] + ($detailActions ? ['return_to' => 'show'] : [])) }}"
        @class(['btn btn-sm rounded-lg', 'btn-ghost' => ! $detailActions, 'border border-slate-200 bg-slate-100 text-slate-800 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100' => $detailActions])>{{ __('Edit') }}</a>
    <form @class(['inline-block' => ! $detailActions]) method="POST" action="{{ route('management.external-mcp.destroy', $server) }}" onsubmit="return confirm(@js(__('Are you sure?')))">
        @csrf
        @method('DELETE')
        <button type="submit" @class(['btn btn-sm rounded-lg', 'btn-ghost text-error' => ! $detailActions, 'btn-error btn-outline' => $detailActions])>{{ __('Delete') }}</button>
    </form>
</div>
