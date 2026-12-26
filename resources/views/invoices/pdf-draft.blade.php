<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $invoice->invoice_type->isBeginningInventory() ? __('Beginning Inventory') : __('Pre Invoice') }}</title>
    <style>
        {!! preg_replace('/\bsize\s*:\s*A4\s+(portrait|landscape)\s*;/i', 'size: $1;', Illuminate\Support\Facades\File::get(resource_path('css/invoice-draft.css'))) !!}
    </style>
</head>
<body>
    @include('invoices._simple-form')
</body>
</html>
