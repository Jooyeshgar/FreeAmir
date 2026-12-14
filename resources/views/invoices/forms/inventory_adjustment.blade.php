<x-card class="mt-4 w-full rounded-2xl" class_body="gap-0 p-0">
    <h2 class="px-4 pt-4 text-sm font-semibold text-base-content/70">{{ __('Items') }}</h2>

    <div class="divide-y divide-base-200" x-data="{ searchSelect: inventoryAdjustmentProductSelect }"
        @product-prices-selected="prices[$event.detail.id] = $event.detail.prices">
        <template x-for="(row, index) in rows" :key="row.key">
            <div class="grid items-end gap-2 px-4 py-3 sm:grid-cols-2 xl:grid-cols-[minmax(10rem,2fr)_minmax(8rem,2fr)_repeat(3,minmax(5rem,1fr))_auto]">
                <div class="min-w-0">
                    <label class="label text-sm text-base-content/70">{{ __('Product') }}</label>
                    <x-select-box url="{{ route($adjustment ? 'inventory-adjustments.edit-search-products' : 'inventory-adjustments.search-products') }}"
                        :options="[['headerGroup' => 'product', 'options' => $products]]"
                        x-init="selectedValue = row.product_id ? 'product-' + row.product_id : ''"
                        @selected="row.product_id = $event.detail.id" :placeholder="__('Select Product')" />
                    <input type="hidden" :name="'transactions[' + index + '][product_id]'" :value="row.product_id">
                </div>
                <label class="form-control">
                    <span class="label text-sm text-base-content/70">{{ __('description') }}</span>
                    <input class="input input-bordered w-full" x-model="row.desc" maxlength="2000"
                        :name="'transactions[' + index + '][desc]'">
                </label>
                <label class="form-control">
                    <span class="label text-sm text-base-content/70">{{ __('Quantity') }}</span>
                    <input class="input input-bordered w-full" x-model="row.quantity" inputmode="decimal" required
                        :name="'transactions[' + index + '][quantity]'">
                </label>
                <div>
                    <span class="label text-sm text-base-content/70">{{ __('Unit Cost') }}</span>
                    <output class="flex min-h-12 items-center rounded-md bg-base-200 px-3 tabular-nums"
                        x-text="row.product_id ? format(unitCost(row)) : '—'"></output>
                </div>
                <div>
                    <span class="label text-sm text-base-content/70">{{ __('Total') }}</span>
                    <output class="flex min-h-12 items-center rounded-md bg-base-200 px-3 font-semibold tabular-nums"
                        x-text="row.product_id ? format(amount(row)) : '—'"></output>
                </div>
                <button class="btn btn-ghost text-error" type="button" @click="rows.splice(index, 1)" :disabled="rows.length === 1">
                    {{ __('Remove') }}
                </button>
            </div>
        </template>
    </div>

    <div class="px-4 pb-3">
        <button class="btn btn-sm w-full rounded-md border-none bg-base-200 hover:bg-base-300" type="button"
            @click="addRow()" :disabled="rows.length >= 100">
            <span class="text-xl" aria-hidden="true">+</span> {{ __('Add Product') }}
        </button>
    </div>
    <div class="flex justify-end border-t border-base-200 px-4 py-3">
        <div class="flex flex-wrap items-center gap-2 rounded-xl border border-base-300 px-4 py-2 shadow-sm">
            <span class="text-sm font-medium text-base-content/70">{{ __('Total Sum') }} ({{ config('amir.currency') ?? __('Rial') }})</span>
            <output class="font-bold tabular-nums text-green-600 dark:text-emerald-300" x-text="format(rows.reduce((total, row) => total + amount(row), 0))"></output>
        </div>
    </div>
</x-card>

{{-- Capture the product picker factory before the subject picker registers the same name. --}}
@php($__env->incrementRender())
@push('scripts')
    <script>
        const inventoryAdjustmentProductFactory = window.searchSelect;
    </script>
@endpush
@php($__env->decrementRender())
