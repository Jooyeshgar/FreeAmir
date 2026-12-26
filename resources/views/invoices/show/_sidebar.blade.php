@php
    $ancillaryPayable = $payableAmount - (float) $invoice->amount;
    $paidPercent = $payableAmount > 0 ? (int) min(100, floor($paidAmount / $payableAmount * 100)) : 100;
    $paymentBlockedReason = $fiscalYearClosed ? $fiscalYearClosedMessage : $paymentDecision->messages->pluck('text')->implode(' ');
    $canRecordPayment = ! $fiscalYearClosed && ! $paymentDecision->hasErrors();
@endphp

<aside class="min-w-0 space-y-4" aria-label="{{ __('Settlement and related information') }}">
    <section class="space-y-3 rounded-xl border border-base-300 p-4 lg:p-5">
        <div class="flex items-center justify-between gap-2">
            <h3 class="text-base font-bold">{{ __('Settlement') }}</h3>
            <x-user-guide-link source="invoices/payments/payments.md" />
        </div>

        @if ($invoice->status->isApproved() || $paidAmount > 0)
            <progress class="progress progress-success h-2 w-full" value="{{ $paidPercent }}" max="100"
                aria-label="{{ __(':percent percent paid', ['percent' => localizeNumber($paidPercent)]) }}"></progress>
            <dl class="space-y-2 [&>div]:flex [&>div]:flex-wrap [&>div]:justify-between [&>div]:gap-x-3 [&_dd]:font-bold [&_dt]:text-base-content/70">
                <div><dt>{{ __('Invoice Total') }}</dt><dd>{{ formatNumber((float) $invoice->amount) }}</dd></div>
                @if ($ancillaryPayable > 0)
                    <div><dt>{{ __('Ancillary Costs') }}</dt><dd>{{ formatNumber($ancillaryPayable) }}</dd></div>
                @endif
                <div><dt>{{ __('Paid Amount') }}</dt><dd class="text-emerald-700 dark:text-emerald-300">{{ formatNumber($paidAmount) }}</dd></div>
                <div><dt>{{ __('Remaining Amount') }}</dt><dd class="{{ $remainingAmount > 0 ? 'text-error' : '' }}">{{ formatNumber($remainingAmount) }}</dd></div>
            </dl>
        @endif

        @can('payments.store')
            @if ($canRecordPayment)
                <button type="button" class="btn btn-outline w-full"
                    onclick="window.dispatchEvent(new CustomEvent('invoice-payment-create')); payment_modal.showModal()">{{ __('Record Payment') }}</button>
                @if ($chequeDirection)
                    @can('payments.store-cheque')
                        <button type="button" class="btn btn-outline w-full"
                            onclick="window.dispatchEvent(new CustomEvent('invoice-cheque-create'))">{{ __('Pay by cheque') }}</button>
                    @endcan
                @endif
            @else
                <p class="leading-relaxed text-base-content/70">{{ $paymentBlockedReason }}</p>
            @endif
        @elseif (! $invoice->status->isApproved())
            <p class="leading-relaxed text-base-content/70">{{ __('The invoice must be approved before recording a payment.') }}</p>
        @endcan
    </section>

    <section class="space-y-3 rounded-xl border border-base-300 p-4 lg:p-5">
        <h3 class="text-base font-bold">{{ __('Related information') }}</h3>
        <dl class="space-y-2 [&>div]:flex [&>div]:flex-wrap [&>div]:gap-x-1.5 [&_dt]:text-base-content/70">
            @can('documents.show')
                <div>
                    <dt>{{ __('Accounting document') }}:</dt>
                    <dd>
                        @if ($invoice->document)
                            <a class="link link-hover link-primary font-medium" href="{{ route('documents.show', $invoice->document) }}">{{ formatDocumentNumber($invoice->document->number) }}</a>
                        @else
                            {{ __('Created after approval') }}
                        @endif
                    </dd>
                </div>
            @endcan
            @if ($invoice->warehouse)
                <div>
                    <dt>{{ __('Warehouse') }}:</dt>
                    <dd><a class="link link-hover link-primary font-medium" href="{{ route('warehouses.show', $invoice->warehouse) }}">{{ $invoice->warehouse->name }}</a></dd>
                </div>
            @endif
            @if ($isMoadianSendable && $invoice->status->isApproved())
                @php
                    $moadianStatus = \App\Enums\MoadianStatus::fromData($invoice->latestMoadianHistory?->data['status'] ?? null);
                @endphp
                <div>
                    <dt>{{ __('Moadian') }}:</dt>
                    <dd>
                        {{-- Moadian may accept an invoice without returning a status we know; that is not "not sent". --}}
                        {{ $invoice->latestMoadianHistory ? ($moadianStatus ?? \App\Enums\MoadianStatus::UNKNOWN)->label() : __('Not sent') }}
                        <a class="link link-hover link-primary ms-1 font-medium" href="{{ route('invoices.moadian-histories.show', $invoice) }}">{{ __('Moadian Histories') }}</a>
                    </dd>
                </div>
                @if ($moadianStatus !== null && ! $moadianStatus->isSuccess() && $invoice->taxID)
                    <div><dt>{{ __('Moadian tax number') }}:</dt><dd class="break-all">{{ $invoice->taxID }}</dd></div>
                @endif
            @endif
        </dl>
    </section>
</aside>
