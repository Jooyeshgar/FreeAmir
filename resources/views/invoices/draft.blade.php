<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $invoice->invoice_type->isBeginningInventory() ? __('Beginning Inventory') : __('Pre Invoice') }}</title>
    @vite('resources/css/invoice-draft.css')
</head>

<body class="printable" dir="{{ app()->getLocale() == 'fa' ? 'rtl' : 'ltr' }}">
    <main class="mx-auto">
        <div>
            @include('invoices._simple-form')
        </div>
    </main>
    <script>
        window.addEventListener('load', async () => {
            await document.fonts.ready;
            window.print();
        });
    </script>
</body>

</html>
