<x-app-layout :title="__('Transfer Product')">
    @php
        $initialProductId = old('product_id', $selectedProduct?->id);
        $productValue = $initialProductId ? 'product-' . $initialProductId : '';
        $productLocked = $selectedProduct !== null;
    @endphp
    <div class="card bg-base-100 shadow" x-data="{ selectedProduct: @js($productValue), productId: @js($initialProductId ? (string) $initialProductId : '') }">
        <form method="POST" action="{{ route('warehouses.transfer.store') }}">@csrf<div class="card-body gap-5 p-4 sm:p-6">
                <div class="flex flex-wrap items-center">
                    <h1 class="card-title text-xl">{{ __('Transfer Product') }}</h1>
                    <x-user-guide-link source="warehouse/warehouses/warehouses.md" />
                </div>
                <x-show-message-bags />
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label class="label">{{ __('Product') }}</label>
                        <x-select-box url="{{ route('warehouses.search-products') }}"
                            :options="[['headerGroup' => 'product', 'options' => $products]]"
                            x-model="selectedProduct" x-init="selectedValue = selectedProduct"
                            x-on:selected="productId = $event.detail.id" placeholder="{{ __('Select Product') }}" :disabled="$productLocked" />
                        <input type="hidden" name="product_id" x-bind:value="productId">
                    </div>
                    <div>
                        <x-input name="quantity" title="{{ __('Quantity') }}" />
                    </div>
                    <div>
                        @if (in_array(app()->getLocale(), ['fa', 'fa_IR'], true))
                            <x-date-picker name="date" :title="__('Transfer date')" :value="old('date', convertToJalali($date, true))" required />
                        @else
                            <x-input name="date" type="date" :title="__('Transfer date')" :value="old('date', $date->toDateString())" required />
                        @endif
                    </div>
                    <div>
                        <label class="label">{{ __('From warehouse') }}</label>
                        <select class="select select-bordered w-full" name="from_warehouse_id" @disabled($selectedWarehouse)>
                            <option value="">{{ __('Source Warehouse') }}</option>
                            @foreach ($warehouses as $warehouse)
                                <option value="{{ $warehouse->id }}" @selected((string) old('from_warehouse_id', $selectedWarehouse?->id) === (string) $warehouse->id)>{{ $warehouse->name }}</option>
                            @endforeach
                        </select>
                        @if ($selectedWarehouse)
                            <input type="hidden" name="from_warehouse_id" value="{{ $selectedWarehouse->id }}">
                        @endif
                    </div>
                    <div>
                        <label class="label">{{ __('To warehouse') }}</label>
                        <select class="select select-bordered w-full" name="to_warehouse_id">
                            <option value="">{{ __('Target Warehouse') }}</option>
                            @foreach ($warehouses as $warehouse)
                                <option value="{{ $warehouse->id }}" @selected((string) old('to_warehouse_id') === (string) $warehouse->id)>{{ $warehouse->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="sm:col-span-3">
                        <x-textarea name="description" title="{{ __('Description') }}" />
                    </div>
                </div>
                <div class="card-actions grid grid-cols-2 gap-2 sm:flex sm:justify-end">
                    <a href="{{ route('warehouses.index') }}" class="btn btn-ghost w-full sm:w-auto">{{ __('Cancel') }}</a>
                    <button type="submit" name="submit_action" value="create_new" class="btn btn-default w-full rounded-md sm:w-auto">
                        {{ __('save and create new transfer') }}
                    </button>
                    <button type="submit" class="btn btn-primary w-full sm:w-auto">{{ __('Transfer') }}</button>
                </div>
            </div>
        </form>
    </div>
</x-app-layout>
