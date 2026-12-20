<x-card class="rounded-2xl w-full" class_body="p-4">
    <div class="invoice-transactions-scroll max-w-full"
        @product-prices-selected="prices[$event.detail.id] = $event.detail.prices">
        <div class="min-h-96 w-full min-w-[57rem]">
            <div role="table" aria-label="{{ __('Items') }}"
                class="[--adjustment-columns:2rem_minmax(6rem,16rem)_minmax(12rem,1fr)_repeat(4,8rem)]">
                <div role="row"
                    class="grid grid-cols-[var(--adjustment-columns)] items-center gap-2 px-4 pt-3 text-center text-sm text-gray-500">
                    <div role="columnheader"><span aria-hidden="true">*</span><span class="sr-only">#</span></div>
                    <div role="columnheader" class="flex items-center justify-center gap-3">
                        {{ __('Product') }}
                        <a href="{{ route('products.create') }}" target="_blank" rel="noopener"
                            class="flex items-center gap-1 btn btn-xs btn-ghost text-blue-500 hover:text-blue-700 dark:text-sky-300 dark:hover:text-sky-200 dark:hover:bg-sky-500/10"
                            title="{{ __('Create Product') }}" aria-label="{{ __('Create Product') }}">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24"
                                stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                    d="M21 7.5l-9-4.5-9 4.5m18 0l-9 4.5m9-4.5v9l-9 4.5m0-9L3 7.5m9 4.5v9m-9-13.5v9l9 4.5" />
                            </svg>
                        </a>
                    </div>
                    <div role="columnheader">{{ __('description') }}</div>
                    <div role="columnheader">{{ __('Quantity') }}</div>
                    <div role="columnheader">{{ __('Unit Cost') }}</div>
                    <div role="columnheader">{{ __('Recovery cost') }}</div>
                    <div role="columnheader">{{ __('Total') }}</div>
                </div>
                <div role="rowgroup">
                    <template x-for="(row, index) in rows" :key="row.key">
                        <div role="row"
                            class="transaction relative grid grid-cols-[var(--adjustment-columns)] items-center gap-2 px-4 pb-3 focus-within:z-[110]">
                            <div role="cell" class="relative text-center py-2 transaction-count-container">
                                <span class="transaction-count block"
                                    x-text="$store.utils.localizeNumber(index + 1)"></span>
                                <button x-cloak x-show="rows.length > 1" class="absolute left-0 top-0 removeButton"
                                    type="button" aria-label="{{ __('Remove') }}" @click.stop="rows.splice(index, 1)">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"
                                        stroke-width="1.5" stroke="currentColor"
                                        aria-hidden="true" class="px-2 size-8 rounded-md h-10 flex justify-center items-center text-center bg-red-500 hover:bg-red-700 dark:bg-red-500/80 dark:hover:bg-red-500 text-white font-bold removeTransaction">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                    </svg>
                                </button>
                            </div>
                            <div role="cell" class="min-w-0">
                                <x-select-box url="{{ route($adjustment ? 'inventory_adjustment.edit-search-products' : 'inventory_adjustment.search-products') }}"
                                    :options="[['headerGroup' => 'product', 'options' => $products]]"
                                    x-init="selectedValue = row.product_id ? 'product-' + row.product_id : ''; $nextTick(() => configureInventoryAdjustmentProductSelect($data, row, $root, $refs, $watch, $nextTick, $dispatch))"
                                    @resize.window="row.positionDropdown?.()" @scroll.window.capture="row.positionDropdown?.()"
                                    @keydown.escape.stop="close(); $root.querySelector('button').focus({ preventScroll: true })"
                                    @selected="if (String(row.product_id) !== String($event.detail.id)) row.unit_cost = null; row.product_id = $event.detail.id" :placeholder="__('Select Product')" />
                                <input type="hidden" :name="'transactions[' + index + '][product_id]'" :value="row.product_id">
                            </div>
                            <div role="cell">
                                <x-text-input x-model="row.desc" maxlength="2000" :placeholder="__('description')"
                                    aria-label="{{ __('description') }}" x-bind:name="'transactions[' + index + '][desc]'"
                                    x-bind:class="{ 'bg-base-200': !row.product_id }"
                                    label_class="w-full" input_class="border-white" />
                            </div>
                            <div role="cell">
                                <x-text-input inputmode="decimal" dir="ltr" :placeholder="localizeNumber('0')"
                                    aria-label="{{ __('Quantity') }}" required
                                    x-bind:name="'transactions[' + index + '][quantity]'"
                                    x-bind:value="$store.utils.localizeNumber(row.quantity)"
                                    x-bind:class="{ 'bg-base-200': !row.product_id }"
                                    @input="updateNumber(row, 'quantity', $event.target)" label_class="w-full"
                                    input_class="border-white tabular-nums" />
                            </div>
                            <div role="cell">
                                <x-text-input :aria-label="__('Unit Cost')" inputmode="decimal" dir="ltr"
                                    x-bind:value="row.product_id ? $store.utils.localizeNumber(row.unit_cost ?? unitCost(row)) : ''"
                                    @input="updateNumber(row, 'unit_cost', $event.target)"
                                    @blur="if (row.unit_cost === '') row.unit_cost = null"
                                    x-bind:class="{ 'bg-base-200': !row.product_id }"
                                    label_class="w-full" input_class="border-white tabular-nums" />
                                <input type="hidden" :name="'transactions[' + index + '][unit_cost]'" :value="row.unit_cost ?? ''">
                            </div>
                            <div role="cell">
                                <x-text-input :aria-label="__('Recovery cost')" inputmode="decimal" dir="ltr"
                                    x-bind:name="'transactions[' + index + '][recovery_cost]'"
                                    x-bind:value="$store.utils.localizeNumber(row.recovery_cost ?? 0)"
                                    @input="updateNumber(row, 'recovery_cost', $event.target)"
                                    label_class="w-full" input_class="border-white tabular-nums" />
                            </div>
                            <div role="cell">
                                <x-text-input :aria-label="__('Total')" readonly dir="ltr"
                                    x-bind:value="row.product_id ? format(amount(row)) : '—'"
                                    label_class="w-full" input_class="border-white tabular-nums" />
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            <div class="px-4 pb-3">
                <button class="btn w-full min-h-10 max-h-10 rounded-md border-none bg-gray-200 hover:bg-gray-300 dark:bg-slate-700 dark:text-slate-100 dark:hover:bg-slate-600"
                    type="button" @click="addRow()" :disabled="rows.length >= 100">
                    <span class="text-2xl" aria-hidden="true">+</span> {{ __('Add Product') }}
                </button>
            </div>
        </div>
    </div>

    <div class="flex justify-end border-t border-base-200 px-4 py-3">
        <div class="flex flex-wrap items-center gap-2 rounded-xl border border-base-300 px-4 py-2 shadow-sm">
            <span class="text-sm font-medium text-base-content/70">{{ __('Total Sum') }} ({{ config('amir.currency') ?? __('Rial') }})</span>
            <output class="font-bold tabular-nums text-green-600 dark:text-emerald-300" x-text="format(rows.reduce((total, row) => total + amount(row), 0))"></output>
        </div>
    </div>
</x-card>
