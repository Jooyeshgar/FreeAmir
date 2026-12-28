<x-app-layout :title="__('Void') . ' ' . __('Invoice')">
    <form action="{{ route('invoices.void', $invoice) }}" method="POST" onsubmit="return confirm('{{ __('Are you sure?') }}')">
        @csrf
        <div class="card-body">
            <h2 class="card-title">{{ __('Void') . ' ' . __('Invoice') . ' ' . $invoice->invoice_type->label() }} 
                <a href="{{ route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]) }}" class="link">{{ ' #' . formatDocumentNumber($invoice->number ?? $invoice->id) }}</a>
            </h2>

            <x-show-message-bags />

            <x-card class="rounded-2xl w-full" class_body="p-4">
                <div class="mt-2 grid grid-cols-1 gap-2 md:grid-cols-2">
                    <x-text-input data-jdp title="{{ __('Void date') }}" input_name="date" placeholder="{{ __('Void date') }}" readonly
                        input_value="{{ old('date') ?? convertToJalali($invoice->date && $invoice->date->isAfter(now()) ? $invoice->date->addDay() : now(), true) }}"
                        label_text_class="text-gray-500 text-nowrap" input_class="datePicker"></x-text-input>

                    <x-text-input x-data="{ invoice_number: '{{ formatDocumentNumber($previousInvoiceNumber + 1) }}' }"
                        title="{{ __('Void Invoice Number') }}" x-model.number="invoice_number" x-bind:name="'invoice_number'"
                        placeholder="{{ __('Void Invoice Number') }}" label_text_class="text-gray-500 text-nowrap"
                        x-on:input="invoice_number = $store.utils.convertToEnglish($event.target.value);"
                        x-effect="$el.value = $store.utils.localizeNumber($store.utils.formatNumber(invoice_number));">
                    </x-text-input>

                    @include('invoices.forms.warehouse-select', [
                        'warehouseClass' => 'w-full',
                        'selectedWarehouseIdOverride' => old('warehouse_id', $invoice->warehouse_id),
                    ])
                </div>

                <div class="card-actions justify-start sm:justify-end">
                    <a href="{{ route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]) }}"
                        class="btn btn-sm lg:btn-md btn-ghost">{{ __('Back') }}</a>
                    <button type="submit" class="btn btn-sm lg:btn-md btn-primary">{{ __('Void') }}</button>
                </div>
            </x-card>
        </div>
    </form>
    <script type="module">
        jalaliDatepicker.startWatch();
    </script>
</x-app-layout>
