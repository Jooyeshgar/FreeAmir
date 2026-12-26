@php
    $invoiceTitle = $invoice->invoice_type->formTitle(! $invoice->status->isApproved(), 'fa');
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>{{ $invoiceTitle }}</title>
    <style>
        {!! preg_replace('/\bsize\s*:\s*A4\s+(portrait|landscape)\s*;/i', 'size: $1;', Illuminate\Support\Facades\File::get(resource_path('css/invoice.css'))) !!}
    </style>
</head>

<body>
    @include('invoices._official-form', ['taxId' => $invoice->taxID])
</body>

</html>
