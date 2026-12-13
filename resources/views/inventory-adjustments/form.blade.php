<x-app-layout :title="__('Inventory Adjustment')">
    <div class="card bg-base-100 shadow">
        <form method="POST" action="{{ $adjustment ? route('invoices.inventory-adjustments.update', $adjustment) : route('invoices.inventory-adjustments.store') }}" enctype="multipart/form-data"
            class="card-body gap-5 p-4 sm:p-6" x-data="{ productId: @js((string) $selectedProduct?->id), destination: @js((int) old('destination', $adjustment?->destination->value ?? \App\Enums\InventoryAdjustment::LOSS->value)), lossDestination: @js(\App\Enums\InventoryAdjustment::LOSS->value) }">
            @csrf
            @if ($adjustment)
                @method('PUT')
            @endif
            <div class="flex flex-wrap items-center">
                <h1 class="card-title">{{ __('Inventory Adjustment') }}</h1>
                <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
            </div>
            <x-show-message-bags />
            <div class="grid gap-4 sm:grid-cols-2">
                <div x-data="{ searchSelect: inventoryAdjustmentProductSelect }">
                    <label class="label">{{ __('Product') }}</label>
                    <x-select-box url="{{ route($adjustment ? 'invoices.inventory-adjustments.edit-search-products' : 'invoices.inventory-adjustments.search-products') }}" :options="[['headerGroup' => 'product', 'options' => $products]]"
                        x-init="selectedValue = productId ? 'product-' + productId : ''" x-on:selected="productId = $event.detail.id" :placeholder="__('Select Product')" />
                    <input type="hidden" name="product_id" x-bind:value="productId">
                </div>
                {{-- Register this script at the same Blade render depth as the two picker components. --}}
                @php($__env->incrementRender())
                @push('scripts')
                    <script>
                        // Capture the product factory before the subject picker registers the same name.
                        const inventoryAdjustmentProductFactory = window.searchSelect;
                    </script>
                @endpush
                @php($__env->decrementRender())
                <div>
                    <label class="label" for="adjustment-warehouse">{{ __('Source Warehouse') }}</label>
                    <select class="select select-bordered w-full" id="adjustment-warehouse" name="warehouse_id"
                        required>
                        <option value="">{{ __('Source Warehouse') }}</option>
                        @foreach ($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}" @selected((string) old('warehouse_id', $adjustment?->warehouse_id ?? request('warehouse_id')) === (string) $warehouse->id)>{{ $warehouse->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <x-input name="quantity" :title="__('Quantity')" :value="old('quantity', $adjustment?->quantity)" />
                <div>
                    <label class="label" for="adjustment-reason">{{ __('Adjustment reason') }}</label>
                    <select class="select select-bordered w-full" id="adjustment-reason" name="reason" required>
                        @foreach (\App\Enums\InventoryAdjustment::reasons() as $reason)
                            <option value="{{ $reason->value }}" @selected((int) old('reason', $adjustment?->reason->value) === $reason->value)>{{ $reason->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label" for="adjustment-destination">{{ __('Destination') }}</label>
                    <select class="select select-bordered w-full" id="adjustment-destination" name="destination"
                        x-model.number="destination">
                        @foreach (\App\Enums\InventoryAdjustment::destinations() as $destination)
                            <option value="{{ $destination->value }}" @selected((int) old('destination', $adjustment?->destination->value ?? \App\Enums\InventoryAdjustment::LOSS->value) === $destination->value)>
                                {{ $destination->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div x-show="destination === lossDestination" x-cloak
                    x-data="{
                        searchSelect: inventoryAdjustmentExpenseSelect,
                        selectedId: @js($selectedExpenseSubject?->id),
                        selectedName: @js($selectedExpenseSubject?->name),
                        selectedCode: @js($selectedExpenseSubject?->code)
                    }">
                    <x-subject-select :subjects="$expenseSubjectTree" :url="route($adjustment ? 'invoices.inventory-adjustments.edit-search-expense-subjects' : 'invoices.inventory-adjustments.search-expense-subjects')"
                        :title="__('Expense account')" placeholder="Expense account" />
                    <input type="hidden" name="expense_subject_id" x-bind:value="selectedId"
                        x-bind:disabled="destination !== lossDestination">
                </div>
                <div>
                    <label class="label" for="adjustment-attachment">{{ __('Attachment') }}</label>
                    <input class="file-input file-input-bordered w-full" id="adjustment-attachment" name="attachment"
                        type="file" accept=".jpg,.jpeg,.png,.pdf" aria-describedby="adjustment-file-types">
                    @if ($adjustment?->attachment_name)
                        <p class="mt-1 text-sm">{{ $adjustment->attachment_name }}</p>
                    @endif
                    <p class="mt-1 text-sm" id="adjustment-file-types">{{ __('JPG, PNG or PDF up to 10 MB') }}</p>
                </div>
            </div>
            <div class="card-actions justify-end">
                <a class="btn btn-ghost" href="{{ $adjustment ? route('invoices.inventory-adjustments.show', $adjustment) : route('invoices.inventory-adjustments.index') }}">{{ __('Cancel') }}</a>
                <button class="btn btn-primary" type="submit">{{ __('Save draft') }}</button>
            </div>
        </form>
    </div>

    @push('scripts')
        <script>
            function hideInitialEmptyPickerMessage(picker, minQueryLength) {
                const { get: isEmpty } = Object.getOwnPropertyDescriptor(picker, 'isEmpty');

                return Object.defineProperty(picker, 'isEmpty', {
                    get() {
                        return this.search.trim().length >= minQueryLength && isEmpty.call(this);
                    }
                });
            }

            function inventoryAdjustmentProductSelect(options) {
                return hideInitialEmptyPickerMessage(inventoryAdjustmentProductFactory(options), 1);
            }

            function inventoryAdjustmentExpenseSelect(options) {
                const picker = hideInitialEmptyPickerMessage(window.searchSelect(options), 2);
                const { handleSearch, rebuildFlatOptions, selectOption } = picker;
                const escapeLabel = document.createElement('span');

                return Object.assign(picker, {
                    handleSearch() {
                        this.abortController?.abort();
                        this.isLoading = false;
                        this.focusedIndex = -1;
                        handleSearch.call(this);
                    },

                    rebuildFlatOptions() {
                        rebuildFlatOptions.call(this);
                        this.flatOptions = this.flatOptions.map(option => {
                            escapeLabel.textContent = option.name;
                            return { ...option, highlightedName: escapeLabel.innerHTML };
                        });
                    },

                    selectOption(option) {
                        if (!option.children?.length) {
                            selectOption.call(this, option);
                        }
                    }
                });
            }
        </script>
    @endpush
</x-app-layout>
