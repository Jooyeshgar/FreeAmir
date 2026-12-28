@php
    $isSellWorkflow = $invoice->invoice_type === App\Enums\InvoiceType::SELL;
    $isApproved = $invoice->status->isApproved();
    $isVoided = $isSellWorkflow && $invoice->voidInvoice?->status->isApproved();
    $isSentToMoadian = $invoice->isSentToMoadian();
    $canEditMoadianInvoice = \App\Services\InvoiceService::canEditSentToMoadian($invoice, auth()->user());

    $editDisabledReason = match (true) {
        $fiscalYearClosed => $fiscalYearClosedMessage,
        $isSentToMoadian && ! $canEditMoadianInvoice => __('Editing is not allowed for invoices sent to Moadian.'),
        ! $invoice->invoice_type->isVoid() && $isApproved && ! $canEditMoadianInvoice => __('Editing is not allowed for approved invoices.'),
        default => null,
    };

    $canApprove = ($isSentToMoadian && ! $isApproved)
        || (! $isSellWorkflow && $invoice->status->isPending())
        || $invoice->status->isReadyToApprove()
        || $invoice->status->isUnapproved();
    $canUnapprove = ! $isSentToMoadian && $isApproved;
    $canActivate = ! $isSentToMoadian && $invoice->status->isApprovedInactive();
    $canDeactivate = $canUnapprove && $paidAmount <= 0;
    $awaitsReview = ! $fiscalYearClosed && ! $isSentToMoadian && $isSellWorkflow;

    $hasStatusConflicts = $changeStatusValidation->hasErrors();
    $hasStatusWarning = $changeStatusValidation->hasWarning();
    $statusFormClass = $hasStatusWarning ? 'change-status-form' : '';
    $confirmQuery = $hasStatusWarning ? '?confirm=1' : '';
    $statusUrl = fn (string $status) => route('invoices.change-status', [$invoice, $status]) . $confirmQuery;

    $originalHasMoadianSuccess = ! $invoice->invoice_type->isVoid()
        || ($invoice->voidedInvoice?->moadianHistories->contains(fn ($history) => strtoupper($history->data['status'] ?? '') === 'SUCCESS') ?? false);
    $moadianDisabledReason = match (true) {
        $isSentToMoadian => __('This invoice has already been sent to Moadian and cannot be sent again.'),
        ! $isApproved => __('Approve the invoice first to send to moadian'),
        ! $originalHasMoadianSuccess => __('The original invoice must be sent successfully to Moadian before sending its void invoice.'),
        $fiscalYearClosed => $fiscalYearClosedMessage,
        default => null,
    };

    $voidDisabledReason = match (true) {
        $fiscalYearClosed => $fiscalYearClosedMessage,
        $invoice->voidInvoice !== null => __('Invoice has voided already.'),
        $returnInvoices->isNotEmpty() => __('Only approved sell invoices without return invoices can be voided.'),
        ! $isApproved => __('Invoice must be approved before voiding.'),
        default => null,
    };

    $returnType = match ($invoice->invoice_type) {
        App\Enums\InvoiceType::BUY => App\Enums\InvoiceType::RETURN_BUY,
        App\Enums\InvoiceType::SELL => $invoice->voidInvoice ? null : App\Enums\InvoiceType::RETURN_SELL,
        default => null,
    };
    $returnDisabledReason = match (true) {
        ! $isApproved => __('Only approved invoices can be returned.'),
        $fiscalYearClosed => $fiscalYearClosedMessage,
        default => null,
    };
@endphp

<div class="sticky bottom-0 z-20 flex justify-between gap-2 rounded-b-2xl border-t border-base-300 bg-base-100 px-4 py-3 max-sm:items-start max-sm:[direction:rtl] sm:flex-wrap sm:items-center sm:px-5 lg:px-6" data-invoice-actions>
    <a href="{{ route('invoices.index', ['invoice_type' => $invoice->invoice_type->valueName(), 'service_buy' => ($isServiceBuy || $isReturnServiceBuy) ? 'service_buy' : null]) }}" class="btn btn-sm lg:btn-md btn-ghost gap-2 max-sm:btn-square max-sm:shrink-0">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 ltr:rotate-180 lg:h-5 lg:w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14m0 0-6-6m6 6-6 6" />
        </svg>
        <span class="max-sm:sr-only">{{ __('Back') }}</span>
    </a>

    <div class="gap-2 sm:flex sm:flex-wrap sm:items-center max-sm:grid max-sm:min-w-0 max-sm:flex-1 max-sm:grid-cols-[repeat(2,minmax(0,1fr))] max-sm:[direction:ltr] max-sm:[&>:dir(rtl)]:[direction:rtl] max-sm:[&_.btn:not(dialog_*)]:w-full max-sm:[&_.btn:not(dialog_*)]:whitespace-nowrap max-sm:[&_.btn:not(dialog_*)]:gap-1 max-sm:[&_.btn:not(dialog_*)]:px-1.5">
        {{-- Hidden when the user has no secondary action. --}}
        <div class="relative [&:not(:has(li))]:hidden" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
            <button type="button" class="btn btn-sm lg:btn-md btn-outline gap-2" @click="open = ! open" :aria-expanded="open.toString()" aria-expanded="false">
                {{ __('Other actions') }}
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 transition-transform" :class="open && 'rotate-180'" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m6 15 6-6 6 6" />
                </svg>
            </button>
            <ul x-show="open" x-cloak class="absolute bottom-full max-sm:left-0 sm:start-0 sm:end-auto mb-2 max-h-[70vh] w-72 max-sm:max-w-[calc(100vw-3rem)] sm:max-w-[calc(100vw-2rem)] overflow-y-auto rounded-xl border border-base-300 bg-base-100 p-1.5 shadow-xl">
                @if ($returnType)
                    <x-action-menu-item :disabled-reason="$returnDisabledReason"
                        :href="route('invoices.create', ['invoice_type' => $returnType->valueName(), 'returned_invoice_id' => $invoice->id, 'service_buy' => $isServiceBuy ? '1' : null])">
                        {{ $returnType === App\Enums\InvoiceType::RETURN_BUY ? __('Create return buy invoice') : __('Create return sell invoice') }}
                    </x-action-menu-item>
                @endif

                @can('invoices.send-moadian')
                    @if ($isMoadianSendable && $moadianDisabledReason)
                        <x-action-menu-item :disabled-reason="$moadianDisabledReason">{{ __('Send Moadian') }}</x-action-menu-item>
                    @endif
                @endcan

                @can('invoices.transfer')
                    @if ($fiscalYears->isNotEmpty())
                        <x-action-menu-item :disabled-reason="$fiscalYearClosed ? $fiscalYearClosedMessage : null"
                            onclick="document.getElementById('inv-transfer-modal').showModal()">{{ __('Transfer to another Fiscal Year') }}</x-action-menu-item>
                    @endif
                @endcan

                @can('invoices.approve')
                    @if ($fiscalYearClosed)
                        <x-action-menu-item :disabled-reason="$fiscalYearClosedMessage">{{ __('Change status') }}</x-action-menu-item>
                    @elseif ($canUnapprove && $hasStatusConflicts)
                        <x-action-menu-item :href="route('invoices.conflicts', $invoice)">{{ __('Resolve conflicts and deactivate invoice') }}</x-action-menu-item>
                    @elseif ($canUnapprove && $isVoided)
                        <x-action-menu-item :disabled-reason="__('To change the status, first unapprove the voiding invoice.')">{{ __('Unapprove') }}</x-action-menu-item>
                    @elseif ($canUnapprove)
                        @if ($canDeactivate)
                            <x-action-menu-item :action="route('invoices.approve', $invoice) . $confirmQuery" :form-class="$statusFormClass">{{ __('Approve inactive') }}</x-action-menu-item>
                        @endif
                        <x-action-menu-item :action="$statusUrl('unapproved')" :form-class="$statusFormClass">{{ __('Unapprove') }}</x-action-menu-item>
                    @endif

                    @if ($awaitsReview && $invoice->status->isPreInvoice())
                        <x-action-menu-item danger :action="route('invoices.change-status', [$invoice, 'rejected'])">{{ __('Reject') }}</x-action-menu-item>
                    @endif
                @endcan

                @can('invoices.void')
                    @if ($isSellWorkflow)
                        <x-action-menu-item danger :disabled-reason="$voidDisabledReason" :href="route('invoices.void-form', $invoice)">{{ __('Void') }}</x-action-menu-item>
                    @endif
                @endcan
            </ul>
        </div>

        <x-invoice-delivery :invoice="$invoice" />

        @if ($editDisabledReason)
            <span class="tooltip" data-tip="{{ $editDisabledReason }}">
                <button type="button" disabled class="btn btn-sm lg:btn-md btn-disabled cursor-not-allowed">{{ __('Edit invoice') }}</button>
            </span>
        @else
            <a href="{{ route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]) }}" class="btn btn-sm lg:btn-md btn-outline">{{ __('Edit invoice') }}</a>
        @endif

        {{-- The one primary action that moves the invoice to its next step. --}}
        @can('invoices.approve')
            @if ($awaitsReview && ($invoice->status->isPreInvoice() || $invoice->status->isRejected()))
                <form action="{{ route('invoices.change-status', [$invoice, 'ready_to_approve']) }}" method="POST">
                    @csrf
                    <button type="submit" class="btn btn-sm lg:btn-md btn-primary">{{ __('Ready to approve') }}</button>
                </form>
            @elseif (($canApprove || $canActivate) && ! $fiscalYearClosed)
                @if ($hasStatusConflicts)
                    <a href="{{ route('invoices.conflicts', $invoice) }}" class="btn btn-sm lg:btn-md btn-primary">{{ __('Fix Conflict') }}</a>
                @elseif ($isVoided)
                    <span class="tooltip" data-tip="{{ __('To change the status, first unapprove the voiding invoice.') }}">
                        <button type="button" disabled class="btn btn-sm lg:btn-md btn-disabled cursor-not-allowed">{{ __('Activate') }}</button>
                    </span>
                @else
                    <form action="{{ $statusUrl('approved') }}" method="POST" class="{{ $statusFormClass }}">
                        @csrf
                        <button type="submit" class="btn btn-sm lg:btn-md btn-primary">{{ $canActivate ? __('Activate') : __('Approve') }}</button>
                    </form>
                @endif
            @endif
        @endcan
        @can('invoices.send-moadian')
            @if ($isMoadianSendable && ! $moadianDisabledReason)
                <form method="POST" action="{{ route('invoices.send-moadian', $invoice) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm lg:btn-md btn-primary">{{ __('Send Moadian') }}</button>
                </form>
            @endif
        @endcan
        {{-- Once nothing is left to send, the next step of an approved invoice is its settlement. --}}
        @can('payments.store')
            @if ($isApproved && $canRecordPayment && $remainingAmount > 0 && (! $isMoadianSendable || $moadianDisabledReason || ! auth()->user()->can('invoices.send-moadian')))
                <button type="button" class="btn btn-sm lg:btn-md btn-primary"
                    onclick="window.dispatchEvent(new CustomEvent('invoice-payment-create')); payment_modal.showModal()">{{ __('Record Payment') }}</button>
            @endif
        @endcan
    </div>
</div>
