@php
    $title = $adjustment ? __('Edit') . ' ' . __('Inventory Adjustment') . ' #' . formatDocumentNumber($invoice->number) : __('New inventory adjustment');
@endphp

<x-app-layout :title="$title">
    <div>
        <form method="POST" action="{{ $adjustment ? route('inventory-adjustments.update', $adjustment) : route('inventory-adjustments.store') }}" enctype="multipart/form-data"
            class="card-body min-w-0 gap-4 p-4 sm:p-6 lg:p-8" x-data="inventoryAdjustmentForm(@js($rows), @js($prices), {
                warehouse: @js((string) old('warehouse_id', $invoice?->warehouse_id ?? request('warehouse_id', $warehouses->first()?->id))),
                destination: @js((int) old('destination', $adjustment?->destination->value ?? \App\Enums\InventoryAdjustment::LOSS->value)),
                lossDestination: @js(\App\Enums\InventoryAdjustment::LOSS->value)
            })" @change="if ($event.target.id === 'warehouse_id') warehouse = $event.target.value">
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
                <div class="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-5">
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
                    <div x-show="destination === lossDestination"
                        x-data="{
                            selectedId: @js($selectedExpenseSubject?->id),
                            selectedName: @js($selectedExpenseSubject?->name),
                            selectedCode: @js($selectedExpenseSubject?->code)
                        }">
                        <x-subject-select factory="inventoryAdjustmentExpenseSelect" :subjects="$expenseSubjectTree" :url="route($adjustment ? 'inventory-adjustments.edit-search-expense-subjects' : 'inventory-adjustments.search-expense-subjects')"
                            :title="__('Expense account')" placeholder="Expense account" />
                        <input type="hidden" name="expense_subject_id" x-bind:value="selectedId"
                            x-bind:disabled="destination !== lossDestination">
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
                <a class="btn btn-sm lg:btn-md btn-default" href="{{ $adjustment ? route('inventory-adjustments.show', $adjustment) : route('inventory-adjustments.index') }}">{{ __('Cancel') }}</a>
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
                    updateQuantity(row, input) {
                        row.quantity = this.$store.utils.cleanupNumber(input.value.replaceAll('٫', '.'));
                        const localized = this.$store.utils.localizeNumber(row.quantity);
                        if (input.value !== localized) {
                            const digitsToRight = input.value.length - input.selectionEnd;
                            input.value = localized;
                            const caret = Math.max(0, localized.length - digitsToRight);
                            input.setSelectionRange(caret, caret);
                        }
                    },
                    unitCost(row) {
                        const price = this.prices[row.product_id];
                        if (!price) return 0;

                        return price.warehouses[this.warehouse] ?? price.average;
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

            function hideInitialEmptyPickerMessage(picker, minQueryLength) {
                const {
                    get: isEmpty
                } = Object.getOwnPropertyDescriptor(picker, 'isEmpty');

                return Object.defineProperty(picker, 'isEmpty', {
                    get() {
                        return this.search.trim().length >= minQueryLength && isEmpty.call(this);
                    }
                });
            }

            function inventoryAdjustmentProductSelect(options) {
                const picker = hideInitialEmptyPickerMessage(makeSelectBox(options), 1);
                const {
                    init,
                    selectOption
                } = picker;

                return Object.assign(picker, {
                    trigger() {
                        return this.$root.querySelector('button');
                    },
                    dropdown() {
                        return this.$refs.optionsList.parentElement;
                    },
                    init() {
                        init.call(this);
                        this.trigger().setAttribute('aria-expanded', 'false');
                        this.$watch('open', open => {
                            const dropdown = this.dropdown();
                            this.trigger().setAttribute('aria-expanded', String(open));
                            if (open) {
                                dropdown.setAttribute('popover', 'manual');
                                this.positionDropdown();
                                dropdown.showPopover();
                                this.$nextTick(() => this.$refs.searchInput.focus({ preventScroll: true }));
                            } else {
                                dropdown.hidePopover();
                            }
                        });
                    },
                    toggle() {
                        this.open = !this.open;
                    },
                    positionDropdown() {
                        if (!this.open) return;

                        const trigger = this.trigger();
                        const rect = trigger.getBoundingClientRect();
                        const gap = 4;
                        const width = Math.min(Math.max(rect.width, 224), window.innerWidth - 2 * gap);
                        const rtl = getComputedStyle(trigger).direction === 'rtl';
                        const left = Math.max(gap, Math.min(rtl ? rect.right - width : rect.left, window.innerWidth - width - gap));
                        const roomBelow = window.innerHeight - rect.bottom - 2 * gap;
                        const roomAbove = rect.top - 2 * gap;
                        const opensAbove = roomBelow < 240 && roomAbove > roomBelow;
                        const availableHeight = Math.max(0, opensAbove ? roomAbove : roomBelow);

                        Object.assign(this.dropdown().style, {
                            position: 'fixed',
                            margin: '0',
                            right: 'auto',
                            width: width + 'px',
                            left: left + 'px',
                            top: opensAbove ? 'auto' : rect.bottom + gap + 'px',
                            bottom: opensAbove ? window.innerHeight - rect.top + gap + 'px' : 'auto',
                            maxHeight: Math.min(240, availableHeight) + 'px',
                        });
                    },
                    selectOption(option) {
                        if (option.prices) {
                            this.$dispatch('product-prices-selected', {
                                id: option.id,
                                prices: option.prices
                            });
                        }
                        selectOption.call(this, option);
                    }
                });
            }

            function inventoryAdjustmentExpenseSelect(options) {
                const picker = hideInitialEmptyPickerMessage(makeSubjectSelect(options), 2);
                const {
                    handleSearch,
                    rebuildFlatOptions,
                    selectOption
                } = picker;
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
                            return {
                                ...option,
                                highlightedName: escapeLabel.innerHTML
                            };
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
