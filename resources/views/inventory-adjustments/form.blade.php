@php
    $title = $adjustment ? __('Edit') . ' ' . __('Inventory Adjustment') . ' #' . formatDocumentNumber($invoice->number) : __('New inventory adjustment');
@endphp

<x-app-layout :title="$title">
    <div>
        <form method="POST" action="{{ $adjustment ? route('inventory_adjustment.update', $adjustment) : route('inventory_adjustment.store') }}" enctype="multipart/form-data"
            class="card-body min-w-0 gap-4 p-4 sm:p-6 lg:p-8" x-data="inventoryAdjustmentForm(@js($rows), @js($prices), {
                date: @js(old('date') ?? convertToJalali($invoice->date ?? $date, true)),
                warehouse: @js((string) old('warehouse_id', $invoice?->warehouse_id ?? request('warehouse_id', $warehouses->first()?->id))),
                destination: @js((int) old('destination', $adjustment?->destination->value ?? \App\Enums\InventoryAdjustmentReason::LOSS->value)),
                lossDestination: @js(\App\Enums\InventoryAdjustmentReason::LOSS->value),
                transferDestination: @js(\App\Enums\InventoryAdjustmentReason::TRANSFER->value),
                targetWarehouse: @js((string) old('destination_warehouse_id', $adjustment?->destination_warehouse_id ?? ''))
            })" @change="if ($event.target.id === 'warehouse_id') changeWarehouse($event.target.value); if ($event.target.name === 'date') date = $event.target.value">
            @csrf
            @if ($adjustment)
                @method('PUT')
            @endif
            <div class="flex flex-wrap items-center">
                <h1 class="card-title">{{ $title }}</h1>
                <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
            </div>
            <x-show-message-bags />
            <x-card class_body="p-4">
                <div class="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    @if (in_array(app()->getLocale(), ['fa', 'fa_IR'], true))
                        <x-text-input data-jdp title="{{ __('date') }}" input_name="date" placeholder="{{ __('date') }}" readonly
                            input_value="{{ old('date') ?? convertToJalali($invoice->date ?? $date, true) }}"
                            label_text_class="text-gray-500 text-nowrap" input_class="datePicker"></x-text-input>
                    @else
                        <fieldset class="w-full">
                            <label class="label" for="date">{{ __('date') }}</label>
                            <input type="date" name="date" id="date"
                                class="input border-slate-400 w-full max-w-full max-h-10"
                                value="{{ old('date') ?? convertToJalali($invoice->date ?? $date, true) }}" required>
                        </fieldset>
                    @endif
                    <div class="min-w-0">
                        @include('invoices.forms.warehouse-select', [
                            'warehouseClass' => 'w-full',
                            'selectedWarehouseIdOverride' => $invoice?->warehouse_id ?? request('warehouse_id'),
                        ])
                    </div>
                    <div>
                        <label class="label" for="adjustment-reason">{{ __('Adjustment reason') }}</label>
                        <select class="select select-bordered w-full" id="adjustment-reason" name="reason" required
                            @change="if (Number($event.target.value) === transferDestination && destination === lossDestination) destination = transferDestination">
                            @foreach (\App\Enums\InventoryAdjustmentReason::reasons() as $reason)
                                <option value="{{ $reason->value }}" @selected((int) old('reason', $adjustment?->reason->value) === $reason->value)>{{ $reason->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="label" for="adjustment-destination">{{ __('Destination') }}</label>
                        <select class="select select-bordered w-full" id="adjustment-destination" name="destination"
                            x-model.number="destination">
                            @foreach (\App\Enums\InventoryAdjustmentReason::destinations() as $destination)
                                <option value="{{ $destination->value }}" @selected((int) old('destination', $adjustment?->destination->value ?? \App\Enums\InventoryAdjustmentReason::LOSS->value) === $destination->value)>
                                    {{ $destination->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div x-cloak x-show="destination === transferDestination">
                        <label class="label" for="destination-warehouse">{{ __('Destination Warehouse') }}</label>
                        <select class="select select-bordered w-full" id="destination-warehouse" name="destination_warehouse_id"
                            x-model="targetWarehouse" :required="destination === transferDestination" :disabled="destination !== transferDestination">
                            <option value="">{{ __('Select Warehouse') }}</option>
                            @foreach ($warehouses as $warehouse)
                                <option value="{{ $warehouse->id }}" :disabled="String(warehouse) === @js((string) $warehouse->id)">{{ $warehouse->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </x-card>

            @include('invoices.forms.inventory_adjustment')

            <x-card class="w-full rounded-2xl" class_body="p-4">
                <div class="w-1/3">
                    <label class="label" for="adjustment-attachment">{{ __('Attachment') }}</label>
                    <input class="file-input file-input-bordered w-full" id="adjustment-attachment" name="attachment"
                        type="file" accept=".jpg,.jpeg,.png,.pdf" aria-describedby="adjustment-file-types">
                    @if ($adjustment?->attachment_name)
                        <p class="mt-1 text-sm">{{ $adjustment->attachment_name }}</p>
                    @endif
                    <p class="mt-1 text-sm" id="adjustment-file-types">{{ __('JPG, PNG or PDF up to 10 MB') }}</p>
                </div>

                <x-textarea name="description" id="description" title="{{ __('description') }}"
                    :value="old('description', $invoice?->description)" />
            </x-card>

            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <a class="btn btn-sm lg:btn-md btn-default" href="{{ $adjustment ? route('inventory_adjustment.show', $adjustment) : route('inventory_adjustment.index') }}">{{ __('Cancel') }}</a>
                <button class="btn btn-sm lg:btn-md btn-primary" type="submit">{{ __('Save draft') }}</button>
            </div>
        </form>
    </div>

    @push('scripts')
        @if (in_array(app()->getLocale(), ['fa', 'fa_IR'], true))
            <script type="module">
                jalaliDatepicker.startWatch({ persianDigits: false });
            </script>
        @endif
        <script>
            function inventoryAdjustmentForm(rows, prices, settings) {
                let nextKey = 0;
                const makeRow = (row = {}) => ({
                    product_id: '',
                    quantity: '1',
                    unit_cost: null,
                    desc: '',
                    ...row,
                    key: nextKey++
                });

                return {
                    ...settings,
                    rows: rows.length ? rows.map(makeRow) : [makeRow()],
                    prices,
                    addRow() {
                        this.rows.push(makeRow());
                    },
                    updateNumber(row, field, input) {
                        row[field] = this.$store.utils.cleanupNumber(input.value.replaceAll('٫', '.'));
                        const localized = this.$store.utils.localizeNumber(row[field]);
                        if (input.value !== localized) {
                            const digitsToRight = input.value.length - input.selectionEnd;
                            input.value = localized;
                            const caret = Math.max(0, localized.length - digitsToRight);
                            input.setSelectionRange(caret, caret);
                        }
                    },
                    changeWarehouse(id) {
                        if (this.warehouse !== id) {
                            this.warehouse = id;
                            if (this.targetWarehouse === id) this.targetWarehouse = '';
                        }
                    },
                    unitCost(row) {
                        if (row.unit_cost !== null && row.unit_cost !== undefined) return Number(row.unit_cost) || 0;
                        const price = this.prices[row.product_id];
                        if (!price) return 0;

                        const dates = Object.keys(price.history).sort().reverse();
                        const date = this.$store.utils.convertToEnglish(this.date).split(/[-/]/)
                            .map((part, index) => index === 0 ? part : part.padStart(2, '0')).join('/');
                        const matching = dates.find(day => day.replaceAll('-', '/') <= date);
                        return matching ? price.history[matching] : (dates.length ? 0 : price.average);
                    },
                    amount(row) {
                        const quantity = Number(this.$store.utils.convertToEnglish(String(row.quantity ?? ''))) || 0;
                        return Math.round(quantity * this.unitCost(row) * 100) / 100;
                    },
                    format(value) {
                        return this.$store.utils.localizeNumber(value.toLocaleString('en-US', {
                            maximumFractionDigits: 2
                        }));
                    },
                };
            }

            function configureInventoryAdjustmentProductSelect(picker, row, root, refs, watch, nextTick, dispatch) {
                const trigger = root.querySelector('button');
                const dropdown = refs.optionsList.parentElement;
                const selectOption = picker.selectOption;

                row.positionDropdown = () => {
                    if (!picker.open) return;

                    const rect = trigger.getBoundingClientRect();
                    const gap = 4;
                    const width = Math.min(Math.max(rect.width, 224), window.innerWidth - 2 * gap);
                    const rtl = getComputedStyle(trigger).direction === 'rtl';
                    const left = Math.max(gap, Math.min(rtl ? rect.right - width : rect.left, window.innerWidth - width - gap));
                    const roomBelow = window.innerHeight - rect.bottom - 2 * gap;
                    const roomAbove = rect.top - 2 * gap;
                    const opensAbove = roomBelow < 240 && roomAbove > roomBelow;
                    const availableHeight = Math.max(0, opensAbove ? roomAbove : roomBelow);

                    Object.assign(dropdown.style, {
                        position: 'fixed',
                        margin: '0',
                        right: 'auto',
                        width: width + 'px',
                        left: left + 'px',
                        top: opensAbove ? 'auto' : rect.bottom + gap + 'px',
                        bottom: opensAbove ? window.innerHeight - rect.top + gap + 'px' : 'auto',
                        maxHeight: Math.min(240, availableHeight) + 'px',
                    });
                };

                trigger.setAttribute('aria-expanded', 'false');
                watch('open', open => {
                    trigger.setAttribute('aria-expanded', String(open));
                    if (open) {
                        dropdown.setAttribute('popover', 'manual');
                        row.positionDropdown();
                        dropdown.showPopover();
                        nextTick(() => refs.searchInput.focus({ preventScroll: true }));
                    } else {
                        dropdown.hidePopover();
                    }
                });

                picker.selectOption = function(option) {
                    if (option.prices) {
                        dispatch('product-prices-selected', {
                            id: option.id,
                            prices: option.prices
                        });
                    }
                    selectOption.call(this, option);
                };
            }
        </script>
    @endpush
</x-app-layout>
