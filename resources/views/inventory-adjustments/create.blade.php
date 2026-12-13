<x-app-layout :title="__('Inventory Adjustment')">
    <div class="card bg-base-100 shadow">
        <form method="POST" action="{{ route('warehouses.adjustments-store') }}" enctype="multipart/form-data"
            class="card-body gap-5 p-4 sm:p-6" x-data="{ productId: @js((string) $selectedProduct?->id), destination: @js((int) old('destination', \App\Enums\InventoryAdjustment::LOSS->value)), lossDestination: @js(\App\Enums\InventoryAdjustment::LOSS->value) }">
            @csrf
            <h1 class="card-title">{{ __('Inventory Adjustment') }}</h1>
            <x-show-message-bags />
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="label">{{ __('Product') }}</label>
                    <x-select-box url="{{ route('warehouses.search-products') }}" :options="[['headerGroup' => 'product', 'options' => $products]]"
                        x-init="selectedValue = productId ? 'product-' + productId : ''" x-on:selected="productId = $event.detail.id" :placeholder="__('Select Product')" />
                    <input type="hidden" name="product_id" x-bind:value="productId">
                </div>
                <div>
                    <label class="label" for="adjustment-warehouse">{{ __('Source Warehouse') }}</label>
                    <select class="select select-bordered w-full" id="adjustment-warehouse" name="warehouse_id"
                        required>
                        <option value="">{{ __('Source Warehouse') }}</option>
                        @foreach ($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}" @selected((string) old('warehouse_id', request('warehouse_id')) === (string) $warehouse->id)>{{ $warehouse->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <x-input name="quantity" :title="__('Quantity')" />
                <div>
                    <label class="label" for="adjustment-reason">{{ __('Adjustment reason') }}</label>
                    <select class="select select-bordered w-full" id="adjustment-reason" name="reason" required>
                        @foreach (\App\Enums\InventoryAdjustment::reasons() as $reason)
                            <option value="{{ $reason->value }}" @selected((int) old('reason') === $reason->value)>{{ $reason->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label" for="adjustment-destination">{{ __('Destination') }}</label>
                    <select class="select select-bordered w-full" id="adjustment-destination" name="destination"
                        x-model.number="destination">
                        @foreach (\App\Enums\InventoryAdjustment::destinations() as $destination)
                            <option value="{{ $destination->value }}" @selected((int) old('destination', \App\Enums\InventoryAdjustment::LOSS->value) === $destination->value)>
                                {{ $destination->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div x-show="destination === lossDestination">
                    <label class="label" for="adjustment-expense">{{ __('Expense account') }}</label>
                    <select class="select select-bordered w-full" id="adjustment-expense" name="expense_subject_id"
                        x-bind:required="destination === lossDestination">
                        <option value="">{{ __('Expense account') }}</option>
                        @foreach ($subjects as $subject)
                            <option value="{{ $subject->id }}" @selected((string) old('expense_subject_id') === (string) $subject->id)>{{ $subject->code }} ·
                                {{ $subject->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label" for="adjustment-attachment">{{ __('Attachment') }}</label>
                    <input class="file-input file-input-bordered w-full" id="adjustment-attachment" name="attachment"
                        type="file" accept=".jpg,.jpeg,.png,.pdf" aria-describedby="adjustment-file-types">
                    <p class="mt-1 text-sm" id="adjustment-file-types">{{ __('JPG, PNG or PDF up to 10 MB') }}</p>
                </div>
            </div>
            <div class="card-actions justify-end">
                <a class="btn btn-ghost" href="{{ route('warehouses.adjustments-index') }}">{{ __('Cancel') }}</a>
                <button class="btn btn-primary" type="submit">{{ __('Save draft') }}</button>
            </div>
        </form>
    </div>
</x-app-layout>
