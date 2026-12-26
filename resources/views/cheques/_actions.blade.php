@php
    $closedReason = $fiscalYearClosed ? __('This fiscal year is already closed.') : null;
    // The first available operation is the cheque's usual next step; a settled cheque has none.
    $nextOperation = $cheque->availableActions()[0] ?? null;
@endphp

<x-action-bar :back-url="route('cheques.index')" class="rounded-t-2xl border shadow-sm">
    <x-slot:menu>
        @can('cheques.transition')
            @foreach ($operations as $operation)
                @continue($operation === $nextOperation && ! $closedReason)
                <x-action-menu-item :disabled-reason="$closedReason"
                    onclick="document.getElementById('cheque_{{ $operation }}_modal').showModal()">{{ $actionLabels[$operation] }}</x-action-menu-item>
            @endforeach
        @endcan
        <x-action-menu-item danger :disabled-reason="$closedReason" :action="route('cheques.destroy', $cheque)" method="DELETE"
            :confirm="__('Delete this cheque and all of its accounting entries and payments?')">{{ __('Delete') }}</x-action-menu-item>
    </x-slot:menu>

    @can('cheques.edit')
        <x-closed-year-action-link :fiscal-year-closed="$fiscalYearClosed" class="btn btn-sm lg:btn-md btn-outline" href="{{ route('cheques.edit', $cheque) }}">{{ __('Edit') }}</x-closed-year-action-link>
    @endcan

    @can('cheques.transition')
        @if ($nextOperation && ! $closedReason)
            <button type="button" class="btn btn-sm lg:btn-md btn-primary"
                onclick="document.getElementById('cheque_{{ $nextOperation }}_modal').showModal()">{{ $actionLabels[$nextOperation] }}</button>
        @endif
    @endcan
</x-action-bar>
