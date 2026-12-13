@props(['invoice'])

{{ $lifecycleBadge ?? $invoice->status?->label() ?? '' }}
@unless ($invoice->invoice_type->isBeginningInventory())
    @php
        $payable = (float) $invoice->amount;
        if ($invoice->invoice_type === \App\Enums\InvoiceType::BUY) {
            $payable += (float) $invoice->approved_ancillary_costs_sum_amount;
        }
    @endphp
    <x-invoice-payment-status :status="\App\Enums\InvoicePaymentStatus::fromAmounts(
        (float) $invoice->posted_payments_sum_amount, $payable
    )" />
@endunless
