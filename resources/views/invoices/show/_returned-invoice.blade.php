@php($returnedInvoice = $invoice->getReturnedInvoice()?->load('items.itemable'))

<section class="space-y-4 rounded-xl border border-base-300 p-4 lg:p-5">
    <h3 class="text-base font-bold">{{ __('Invoice') }}
        {{ $returnedInvoice?->invoice_type->label() }}</h3>
    @if ($returnedInvoice)
        <div class="grid [&>*]:min-w-0 grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-3 lg:gap-4">
            <div class="card bg-base-200">
                <div class="card-body p-4">
                    <h3 class="card-title text-sm font-medium text-gray-500 dark:text-slate-300">
                        {{ __('Title') }}
                        {{ __('Invoice') }}</h3>
                    <p class="text-sm md:text-base lg:text-lg break-words font-semibold text-gray-800 dark:text-slate-100">
                        <a href="{{ route('invoices.show', [$returnedInvoice->invoice_type->valueName(), $returnedInvoice]) }}"
                            class="link link-hover link-primary">
                            {{ $returnedInvoice?->title }}
                            ({{ $returnedInvoice?->invoice_type->label() }}
                            #{{ formatDocumentNumber($returnedInvoice?->number ?? $returnedInvoice?->id) }})
                        </a>
                    </p>
                </div>
            </div>

            <div
                class="stats shadow bg-gradient-to-br from-blue-50 to-blue-100 border border-blue-200/60 dark:from-slate-800 dark:to-sky-950/40 dark:border-sky-500/20 dark:shadow-none dark:ring-1 dark:ring-white/5">
                <div class="stat min-w-0 px-4 py-3 lg:px-6 lg:py-4">
                    <div class="stat-title whitespace-normal text-xs md:text-sm text-blue-500 dark:text-sky-300">{{ __('Subtotal') }}
                        ({{ config('amir.currency') ?? __('Rial') }})</div>
                    <div class="stat-value whitespace-normal text-blue-600 dark:text-sky-200 text-xl md:text-2xl lg:text-3xl break-all tabular-nums">
                        {{ formatNumber($returnedInvoice?->items->reduce(fn($carry, $item) => $carry + ($item->quantity ?? 0) * ($item->unit_price ?? 0), 0)) }}
                    </div>
                    <div class="stat-desc whitespace-normal text-blue-400 dark:text-sky-400/80">
                        {{ __('Before discounts and tax') }}</div>
                </div>
            </div>

            <div
                class="stats shadow bg-gradient-to-br from-amber-50 to-amber-100 border border-amber-200/60 dark:from-slate-800 dark:to-amber-950/40 dark:border-amber-500/20 dark:shadow-none dark:ring-1 dark:ring-white/5">
                <div class="stat min-w-0 px-4 py-3 lg:px-6 lg:py-4">
                    <div class="stat-title whitespace-normal text-xs md:text-sm text-amber-500 dark:text-amber-300">{{ __('Discounts') }}
                        ({{ config('amir.currency') ?? __('Rial') }})</div>
                    <div class="stat-value whitespace-normal text-amber-600 dark:text-amber-200 text-xl md:text-2xl lg:text-3xl break-all tabular-nums">
                        {{ formatNumber($returnedInvoice?->items->reduce(fn($carry, $item) => $carry + ($item->discount ?? 0), 0)) }}
                    </div>
                    <div class="stat-desc whitespace-normal text-amber-400 dark:text-amber-400/80">
                        {{ __('Total deductions') }}</div>
                </div>
            </div>

            <div
                class="stats shadow bg-gradient-to-br from-emerald-50 to-emerald-100 border border-emerald-200/60 dark:from-slate-800 dark:to-emerald-950/40 dark:border-emerald-500/20 dark:shadow-none dark:ring-1 dark:ring-white/5">
                <div class="stat min-w-0 px-4 py-3 lg:px-6 lg:py-4">
                    <div class="stat-title whitespace-normal text-xs md:text-sm text-emerald-500 dark:text-emerald-300">{{ __('VAT') }}
                        ({{ config('amir.currency') ?? __('Rial') }})</div>
                    <div class="stat-value whitespace-normal text-emerald-600 dark:text-emerald-200 text-xl md:text-2xl lg:text-3xl break-all tabular-nums">
                        {{ formatNumber($returnedInvoice?->items->reduce(fn($carry, $item) => $carry + ($item->vat ?? 0), 0)) }}
                    </div>
                    <div class="stat-desc whitespace-normal text-emerald-400 dark:text-emerald-400/80">
                        {{ __('Collected tax') }}</div>
                </div>
            </div>

            <div
                class="stats shadow bg-gradient-to-br from-indigo-50 to-indigo-100 border border-indigo-200/60 dark:from-slate-800 dark:to-indigo-950/40 dark:border-indigo-500/20 dark:shadow-none dark:ring-1 dark:ring-white/5">
                <div class="stat min-w-0 px-4 py-3 lg:px-6 lg:py-4">
                    <div class="stat-title whitespace-normal text-xs md:text-sm text-indigo-500 dark:text-indigo-300">{{ __('Grand total') }}
                        ({{ config('amir.currency') ?? __('Rial') }})</div>
                    <div class="stat-value whitespace-normal text-indigo-600 dark:text-indigo-200 text-xl md:text-2xl lg:text-3xl break-all tabular-nums">
                        {{ formatNumber($returnedInvoice?->amount ?? 0) }}
                    </div>
                    <div class="stat-desc whitespace-normal text-indigo-400 dark:text-indigo-400/80">
                        {{ __('Payable amount') }}</div>
                </div>
            </div>
        </div>
        <div class="min-w-0 overflow-x-auto">
            <table class="table table-xs md:table-sm lg:table-md w-full">
                <thead>
                    <tr>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">#</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">
                            {{ $invoice->invoice_type == App\Enums\InvoiceType::BUY ? __('Product') : __('Product/Service') }}
                        </th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Description') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Quantity') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Unit price') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Discount') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('VAT') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($returnedInvoice->items as $index => $item)
                        <tr class="hover:bg-base-300">
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ localizeNumber($index + 1) }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                                @if ($item->itemable)
                                    <a href="{{ route($item->itemable instanceof App\Models\Product ? 'products.show' : 'services.show', $item->itemable) }}"
                                        class="link link-hover link-primary">
                                        {{ $item->itemable->name }}
                                    </a>
                                @else
                                    <span
                                        class="text-gray-500 dark:text-slate-400">{{ __('Removed product/service') }}</span>
                                @endif
                            </td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ $item->description }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ formatNumber($item->quantity ?? 0) }}
                            </td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ formatNumber($item->unit_price ?? 0) }}
                            </td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">
                                {{ formatNumber($item->discount ?? 0) }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ formatNumber($item->vat ?? 0) }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">
                                {{ formatNumber(($item->quantity ?? 0) * ($item->unit_price ?? 0) - ($item->discount ?? 0) + ($item->vat ?? 0)) }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8"
                                class="px-4 py-6 text-center text-gray-500 dark:text-slate-400">
                                {{ __('There are no items on this return invoice yet.') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="8"
                            class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right text-sm text-gray-600 dark:text-slate-300">
                            {{ __('Total items: :count', ['count' => localizeNumber($returnedInvoice?->items->count() ?? 0)]) }}
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @else
        <div class="alert bg-base-200">
            <span>{{ __('This invoice has not any returned invoices.') }}</span>
        </div>
    @endif
</section>
