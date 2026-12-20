<x-app-layout :title="__('Edit invoice')">
    @php($moadianEdit = \App\Services\InvoiceService::isEligibleForMoadianEdit($invoice))
    <form action="{{ route('invoices.update', $invoice) }}" method="POST" class="card-body"
        @if ($moadianEdit)
            data-moadian-edit-confirmation="{{ __('Save these changes in FreeAmir only? The submitted Moadian version and its history will remain unchanged.') }}"
            onsubmit="return confirm(this.dataset.moadianEditConfirmation)"
        @endif
    >
        @csrf
        @method('PUT')
        <input type="hidden" name="edit_version" value="{{ session()->hasOldInput() ? old('edit_version', '') : \App\Services\InvoiceService::editVersion($invoice) }}">

        <h2 class="card-title">
            {{ __('Edit invoice') }} {{ $invoice->invoice_type->label() }}
            <a href="{{ route('invoices.show', $invoice) }}" class="link">#{{ formatDocumentNumber($invoice->number) }}</a>
        </h2>

        <x-show-message-bags />
        @if ($moadianEdit)
            <div role="alert" class="alert alert-warning mb-4">
                {{ __('This invoice has already been sent to Moadian. Changes made here will be saved in FreeAmir only. The submitted version and Moadian history will not change.') }}
            </div>
        @endif

        <x-card class="rounded-2xl w-full" class_body="p-4">
            <div class="grid grid-cols-1 gap-2 md:grid-cols-3">
                <x-text-input data-jdp title="{{ __('Void date') }}" input_name="date" required
                    input_value="{{ old('date', convertToJalali($invoice->date, true)) }}" />
                <x-text-input title="{{ __('Void Invoice Number') }}" input_name="invoice_number" required
                    input_value="{{ old('invoice_number', formatDocumentNumber($invoice->number)) }}" />
                <x-text-input title="{{ __('Title') }}" input_name="title" maxlength="255"
                    input_value="{{ old('title', $invoice->title) }}" />
                @include('invoices.forms.warehouse-select', [
                    'warehouseClass' => 'w-full',
                    'selectedWarehouseIdOverride' => old('warehouse_id', $invoice->warehouse_id),
                ])
            </div>

            <div class="card-actions mt-4 justify-start sm:justify-end">
                <a href="{{ route('invoices.show', $invoice) }}" class="btn btn-ghost">{{ __('Back') }}</a>
                <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
                @can('invoices.approve')
                    @if (!$moadianEdit && $invoice->status->isUnapproved())
                        <button type="submit" name="approve" value="1" class="btn btn-success">{{ __('save and approve') }}</button>
                    @endif
                @endcan
            </div>
        </x-card>

        @include('invoices.partials.number-order-modal')
    </form>

    <script type="module">
        jalaliDatepicker.startWatch();
    </script>
</x-app-layout>
