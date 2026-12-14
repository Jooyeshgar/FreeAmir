@props(['invoice'])

{{ $lifecycleBadge ?? $invoice->status?->label() ?? '' }}
