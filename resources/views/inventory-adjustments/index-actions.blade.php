@php
    $posted = $invoice->status->isApprovedOrSettled();
    $statusRoute = $posted ? 'invoices.inventory-adjustments.unapprove' : 'invoices.inventory-adjustments.approve';
@endphp
<div class="flex items-center gap-2">
    @unless ($posted)
        @canany(['invoices.inventory-adjustments.edit', 'invoices.inventory-adjustments.*', 'invoices.*'])
            <a class="btn btn-sm btn-outline" href="{{ route('invoices.inventory-adjustments.edit', $adjustment) }}">{{ __('Edit') }}</a>
        @endcanany
    @endunless

    @canany([$statusRoute, 'invoices.inventory-adjustments.*', 'invoices.*'])
        <form method="post" action="{{ route($statusRoute, $adjustment) }}">
            @csrf
            <button type="submit" class="btn btn-sm {{ $posted ? 'btn-warning' : 'btn-success' }}">
                {{ $posted ? __('Unapprove') : ($invoice->status->isApprovedInactive() ? __('Activate') : __('Approve')) }}
            </button>
        </form>
    @elsecan('invoices.change-status')
        <a class="btn btn-sm btn-outline" href="{{ route('invoices.inventory-adjustments.show', $adjustment) }}#adjustment-actions">{{ __('Change status') }}</a>
    @endcanany

    @unless ($posted)
        @canany(['invoices.inventory-adjustments.destroy', 'invoices.inventory-adjustments.*', 'invoices.*'])
            <form method="post" action="{{ route('invoices.inventory-adjustments.destroy', $adjustment) }}"
                onsubmit="return confirm(@js(__('Are you sure?')))">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-sm btn-error">{{ __('Delete') }}</button>
            </form>
        @endcanany
    @endunless
</div>
