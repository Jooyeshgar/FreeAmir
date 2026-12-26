@php
    $invoiceTitle = $invoice->invoice_type->formTitle(! $invoice->status->isApproved(), 'fa');
    $moadianStatus = \App\Enums\MoadianStatus::fromData($invoice->latestMoadianHistory?->data['status'] ?? null);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $invoiceTitle }}</title>
    @vite('resources/css/invoice.css')
</head>

<body class="printable" dir="{{ app()->getLocale() == 'fa' ? 'rtl' : 'ltr' }}">

    <main class="mx-auto">
        @include('invoices._official-form', ['taxId' => $moadianStatus !== null && ! $moadianStatus->isSuccess() ? $invoice->taxID : null])
    </main>
    <script>
        window.addEventListener('load', async () => {
            await document.fonts.ready;
            window.print();
        });
    </script>
</body>

</html>
