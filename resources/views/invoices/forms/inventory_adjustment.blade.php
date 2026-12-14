<section class="rounded-xl border border-base-300" aria-labelledby="adjustment-items">
    <div class="border-b border-base-300 bg-base-200/50 px-4 py-3">
        <h2 id="adjustment-items" class="font-semibold">{{ __('Products') }}</h2>
    </div>

    <div class="divide-y divide-base-300" x-data="{ searchSelect: inventoryAdjustmentProductSelect }"
        @product-prices-selected="prices[$event.detail.id] = $event.detail.prices">
        <template x-for="(row, index) in rows" :key="row.key">
            <div class="grid items-end gap-3 p-4 sm:grid-cols-2 xl:grid-cols-[minmax(12rem,2fr)_minmax(10rem,2fr)_1fr_1fr_1fr_auto]">
                <div class="min-w-0">
                    <label class="label text-sm">{{ __('Product') }}</label>
                    <x-select-box url="{{ route($adjustment ? 'invoices.inventory-adjustments.edit-search-products' : 'invoices.inventory-adjustments.search-products') }}"
                        :options="[['headerGroup' => 'product', 'options' => $products]]"
                        x-init="selectedValue = row.product_id ? 'product-' + row.product_id : ''"
                        @selected="row.product_id = $event.detail.id" :placeholder="__('Select Product')" />
                    <input type="hidden" :name="'transactions[' + index + '][product_id]'" :value="row.product_id">
                </div>
                <label class="form-control">
                    <span class="label text-sm">{{ __('description') }}</span>
                    <input class="input input-bordered w-full" x-model="row.desc" maxlength="2000"
                        :name="'transactions[' + index + '][desc]'">
                </label>
                <label class="form-control">
                    <span class="label text-sm">{{ __('Quantity') }}</span>
                    <input class="input input-bordered w-full" x-model="row.quantity" inputmode="decimal" required
                        :name="'transactions[' + index + '][quantity]'">
                </label>
                <div>
                    <span class="label text-sm">{{ __('Unit Cost') }}</span>
                    <output class="flex min-h-12 items-center rounded-lg bg-base-200 px-3 tabular-nums"
                        x-text="row.product_id ? format(unitCost(row)) : '—'"></output>
                </div>
                <div>
                    <span class="label text-sm">{{ __('Total') }}</span>
                    <output class="flex min-h-12 items-center rounded-lg bg-base-200 px-3 font-semibold tabular-nums"
                        x-text="row.product_id ? format(amount(row)) : '—'"></output>
                </div>
                <button class="btn btn-ghost text-error" type="button" @click="rows.splice(index, 1)" :disabled="rows.length === 1">
                    {{ __('Remove') }}
                </button>
            </div>
        </template>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-base-300 bg-base-200/50 px-4 py-3">
        <button class="btn btn-sm btn-outline" type="button" @click="addRow()" :disabled="rows.length >= 100">
            + {{ __('Add Product') }}
        </button>
        <div class="flex items-center gap-3">
            <span class="text-sm">{{ __('Total Sum') }}</span>
            <output class="font-semibold tabular-nums text-primary" x-text="format(rows.reduce((total, row) => total + amount(row), 0))"></output>
            <span class="text-sm">{{ config('amir.currency') ?? __('Rial') }}</span>
        </div>
    </div>
</section>

{{-- Capture the product picker factory before the subject picker registers the same name. --}}
@php($__env->incrementRender())
@push('scripts')
    <script>
        const inventoryAdjustmentProductFactory = window.searchSelect;
    </script>
@endpush
@php($__env->decrementRender())
