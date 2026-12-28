<section class="rounded-xl border border-base-300 p-4 lg:p-5">
    <h3 class="mb-3 text-base font-bold">{{ __('Invoice') }} {{ __('Return from') }}{{ $invoice->invoice_type->label() }}</h3>
    <div class="min-w-0 overflow-x-auto">
        <table class="table table-xs md:table-sm lg:table-md w-full">
            <thead>
                <tr>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">#</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Invoice Number') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Date') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($returnInvoices as $index => $returnedInvoice)
                    <tr class="hover:bg-base-300">
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ localizeNumber($index + 1) }}</td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                            <a href="{{ route('invoices.show', [$returnedInvoice->invoice_type->valueName(), $returnedInvoice]) }}"
                                class="link link-hover link-primary">
                                {{ formatDocumentNumber($returnedInvoice->number) }}
                            </a>
                        </td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ formatDate($returnedInvoice->date) }}
                        </td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">
                            {{ formatNumber($returnedInvoice->amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
