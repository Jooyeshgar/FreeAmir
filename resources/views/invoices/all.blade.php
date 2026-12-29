<x-app-layout :title="__('All invoices')">
    <x-show-message-bags />
    <div class="card bg-base-100 shadow-xl">
        <div class="card-body">
            <div class="flex w-full min-w-0 flex-col items-stretch gap-2 mb-2">
                <form action="{{ route('invoices.all') }}" method="GET" class="min-w-0 flex-1">
                    <div class="grid grid-cols-2 gap-2 md:grid-cols-3 lg:flex lg:flex-wrap">
                        <div class="min-w-0">
                            <select name="invoice_type" class="select select-sm w-full lg:w-40">
                                <option value="">{{ __('All invoice types') }}</option>
                                @foreach (\App\Enums\InvoiceType::cases() as $type)
                                    <option value="{{ $type->valueName() }}" @selected($type->valueName() === request('invoice_type'))>
                                        {{ $type->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="min-w-0 [&_.input]:input-sm lg:w-30">
                            <x-input name="number" value="{{ request('number') }}"
                                placeholder="{{ __('Invoice Number') }}" />
                        </div>
                        <div class="col-span-2 min-w-0 [&_.input]:input-sm md:col-span-1 lg:w-70">
                            <x-input name="text" value="{{ request('text') }}"
                                placeholder="{{ __('Search by customer name or transaction description') }}" />
                        </div>
                        <div class="min-w-0 [&_.input]:input-sm lg:w-30">
                            <x-date-picker name="start_date" class="w-full" placeholder="{{ __('Start date') }}"
                                value="{{ request('start_date') }}"></x-date-picker>
                        </div>
                        <div class="min-w-0 [&_.input]:input-sm lg:w-30">
                            <x-date-picker name="end_date" class="w-full" placeholder="{{ __('End date') }}"
                                value="{{ request('end_date') }}"></x-date-picker>
                        </div>
                        <div class="min-w-0">
                            <select name="direction" class="select select-sm w-full lg:w-40">
                                <option value="desc" @selected(request('direction') !== 'asc')>{{ __('Newest order') }}</option>
                                <option value="asc" @selected(request('direction') === 'asc')>{{ __('Oldest order') }}</option>
                            </select>
                        </div>
                        <x-checkbox name="bookmarked" id="bookmarked" :title="__('Bookmarked invoices')" value="1"
                            :checked="request()->boolean('bookmarked')" />
                        <x-checkbox name="without_warehouse" id="without_warehouse" :title="__('Invoices without a warehouse')" value="1"
                            :checked="request()->boolean('without_warehouse')" />
                        <div>
                            <button type="submit" class="btn btn-sm btn-neutral">{{ __('Search') }}</button>
                        </div>
                    </div>
                </form>
            </div>

            @canany(['inventory_adjustment.create', 'inventory_adjustment.*'])
                @if (request('invoice_type') === \App\Enums\InvoiceType::INVENTORY_ADJUSTMENT->valueName())
                    <x-closed-year-action-link :fiscal-year-closed="\App\Models\FiscalYear::findOrFail(getActiveFiscalYear())->isClosed()"
                        :href="route('inventory_adjustment.create')" class="btn btn-primary">{{ __('New inventory adjustment') }}</x-closed-year-action-link>
                @endif
            @endcanany
            <div class="overflow-x-auto lg:overflow-x-hidden">
                <table class="table w-full">
                    <thead>
                        <tr>
                            <th class="px-4 py-2">{{ __('Bookmark') }}</th>
                            <th class="px-4 py-2">{{ __('Invoice Number') }}</th>
                            <th class="px-4 py-2">{{ __('Invoice Type') }}</th>
                            <th class="px-4 py-2">{{ __('Customer') }}</th>
                            <th class="px-4 py-2">{{ __('Document') }}</th>
                            <th class="px-4 py-2">{{ __('Date') }}</th>
                            <th class="px-4 py-2">{{ __('Price') }} ({{ config('amir.currency') ?? __('Rial') }})
                            </th>
                            <th class="px-4 py-2">{{ __('Status') }}</th>
                            <th class="px-4 py-2">{{ __('Payment') }}</th>
                            <th class="px-4 py-2">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($invoices as $invoice)
                            <tr>
                                <td class="px-4 py-2"><x-invoice-bookmark :invoice="$invoice" /></td>
                                <td class="px-4 py-2">
                                    <a href="{{ route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]) }}"
                                        class="link link-hover">{{ formatDocumentNumber($invoice->number) }}</a>
                                </td>
                                <td class="px-4 py-2">
                                    <a href="{{ route('invoices.index', ['invoice_type' => $invoice->invoice_type->valueName()]) }}"
                                        class="link link-hover">{{ $invoice->invoice_type->label() }}</a>
                                </td>
                                <td class="px-4 py-2">
                                    @if ($invoice->customer)
                                        <a
                                            href="{{ route('customers.show', $invoice->customer) }}">{{ $invoice->customer->name }}</a>
                                    @endif
                                    <br>
                                    <span
                                        class="text-xs hidden lg:inline text-gray-500">{{ $invoice->title ?? '' }}</span>
                                </td>
                                <td class="px-4 py-2">
                                    @if ($invoice->document_id && $invoice->document)
                                        @can('documents.show')
                                            <a
                                                href="{{ route('documents.show', $invoice->document_id) }}">{{ formatDocumentNumber($invoice->document->number) }}</a>
                                        @else
                                            <span
                                                class="text-gray-500">{{ formatDocumentNumber($invoice->document->number) }}</span>
                                        @endcan
                                    @endif
                                </td>
                                <td class="px-4 py-2">{{ isset($invoice->date) ? formatDate($invoice->date) : '' }}
                                </td>
                                <td class="px-4 py-2">
                                    {{ isset($invoice->amount) ? formatNumber($invoice->amount - $invoice->subtraction) : '' }}
                                </td>
                                <td class="px-4 py-2"><x-invoice-list-status :invoice="$invoice" /></td>
                                <td class="px-4 py-2"><x-invoice-list-payment-status :invoice="$invoice" /></td>
                                <td class="px-4 py-2 whitespace-nowrap">
                                    <a href="{{ route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]) }}" target="_blank" rel="noopener"
                                        class="btn btn-sm btn-info">{{ __('Show') }}</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-4 py-6 text-center text-gray-500">
                                    {{ __('No invoices found.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $invoices->withQueryString()->links() }}
        </div>
    </div>
</x-app-layout>
