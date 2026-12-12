@props(['status'])

@php
    [$color, $path] = match ($status) {
        \App\Enums\InvoicePaymentStatus::UNPAID => ['text-base-content/60', 'M9 12h6'],
        \App\Enums\InvoicePaymentStatus::PARTIALLY_PAID => ['text-warning', 'M12 7v5h5'],
        \App\Enums\InvoicePaymentStatus::PAID => ['text-success', 'm8 12 3 3 5-6'],
        \App\Enums\InvoicePaymentStatus::OVERPAID => ['text-info', 'M12 8v8m-4-4h8'],
    };
@endphp

<svg xmlns="http://www.w3.org/2000/svg" class="inline-block h-5 w-5 shrink-0 align-middle {{ $color }}"
    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
    stroke-linecap="round" stroke-linejoin="round" role="img"
    aria-label="{{ $status->label() }}" data-payment-status="{{ $status->value }}">
    <title>{{ $status->label() }}</title>
    <circle cx="12" cy="12" r="9" />
    <path d="{{ $path }}" />
</svg>
