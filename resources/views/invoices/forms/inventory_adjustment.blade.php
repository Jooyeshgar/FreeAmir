<x-card class="mt-4 min-w-0 w-full rounded-2xl" class_body="gap-0 p-0">
    <h2 id="adjustment-form-items" class="px-4 pt-4 text-sm font-semibold text-base-content/70">{{ __('Items') }}</h2>

    <div class="invoice-transactions-scroll min-h-80 max-w-full" x-data="{ selectBoxFactory: inventoryAdjustmentProductSelect }"
        @product-prices-selected="prices[$event.detail.id] = $event.detail.prices">
        <table class="table min-w-[48rem] w-full" aria-labelledby="adjustment-form-items">
            <thead>
                <tr>
                    <th scope="col" class="w-12 text-center">#</th>
                    <th scope="col" class="w-[28%]">{{ __('Product') }}</th>
                    <th scope="col" class="w-[25%]">{{ __('description') }}</th>
                    <th scope="col" class="w-28">{{ __('Quantity') }}</th>
                    <th scope="col" class="w-28 text-end">{{ __('Unit Cost') }}</th>
                    <th scope="col" class="w-28 text-end">{{ __('Total') }}</th>
                    <th scope="col" class="w-20"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody>
                <template x-for="(row, index) in rows" :key="row.key">
                    <tr>
                        <th scope="row" class="text-center font-normal tabular-nums"
                            x-text="$store.utils.localizeNumber(index + 1)"></th>
                        <td>
                            <x-select-box url="{{ route($adjustment ? 'inventory-adjustments.edit-search-products' : 'inventory-adjustments.search-products') }}"
                                :options="[['headerGroup' => 'product', 'options' => $products]]"
                                x-init="selectedValue = row.product_id ? 'product-' + row.product_id : ''"
                                @selected="row.product_id = $event.detail.id" :placeholder="__('Select Product')" />
                            <input type="hidden" :name="'transactions[' + index + '][product_id]'" :value="row.product_id">
                        </td>
                        <td>
                            <input class="input input-bordered h-10 w-full" x-model="row.desc" maxlength="2000"
                                aria-label="{{ __('description') }}" :name="'transactions[' + index + '][desc]'">
                        </td>
                        <td>
                            <input class="input input-bordered h-10 w-full tabular-nums" inputmode="decimal" dir="ltr"
                                aria-label="{{ __('Quantity') }}" required
                                :name="'transactions[' + index + '][quantity]'"
                                :value="$store.utils.localizeNumber(row.quantity)"
                                @input="updateQuantity(row, $event.target)">
                        </td>
                        <td class="text-end">
                            <output class="tabular-nums" x-text="row.product_id ? format(unitCost(row)) : '—'"></output>
                        </td>
                        <td class="text-end">
                            <output class="font-semibold tabular-nums" x-text="row.product_id ? format(amount(row)) : '—'"></output>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-ghost text-error" type="button" @click="rows.splice(index, 1)" :disabled="rows.length === 1">
                                {{ __('Remove') }}
                            </button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <div class="min-w-[48rem] px-4 pb-3">
            <button class="btn btn-sm w-full rounded-md border-none bg-base-200 hover:bg-base-300" type="button"
                @click="addRow()" :disabled="rows.length >= 100">
                <span class="text-xl" aria-hidden="true">+</span> {{ __('Add Product') }}
            </button>
        </div>
    </div>

    <div class="flex justify-end border-t border-base-200 px-4 py-3">
        <div class="flex flex-wrap items-center gap-2 rounded-xl border border-base-300 px-4 py-2 shadow-sm">
            <span class="text-sm font-medium text-base-content/70">{{ __('Total Sum') }} ({{ config('amir.currency') ?? __('Rial') }})</span>
            <output class="font-bold tabular-nums text-green-600 dark:text-emerald-300" x-text="format(rows.reduce((total, row) => total + amount(row), 0))"></output>
        </div>
    </div>
</x-card>
