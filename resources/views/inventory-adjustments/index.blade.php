<x-app-layout :title="__('Inventory Adjustment')">
    <x-show-message-bags />
    @php
        $fiscalYearClosedMessage = __('This fiscal year is already closed.');
    @endphp

    <x-card class_body="min-w-0 p-4 sm:p-6 lg:p-8">
        <div class="flex flex-wrap justify-between ">
            <div class="flex flex-wrap items-center">
                <h1 class="card-title">{{ __('Inventory Adjustment List') }}</h1>
                <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
            </div>
            <div class="flex flex-wrap gap-2">
                <x-closed-year-action-link :fiscal-year-closed="$fiscalYearClosed" class="btn btn-primary"
                    :href="route('inventory_adjustment.create')">{{ __('New inventory adjustment') }}</x-closed-year-action-link>
                @canany(['invoices.sort-numbers', 'invoices.*'])
                    @if ($fiscalYearClosed)
                        <span class="tooltip" data-tip="{{ $fiscalYearClosedMessage }}" tabindex="0" aria-label="{{ $fiscalYearClosedMessage }}">
                            <button type="button" class="btn btn-secondary btn-disabled cursor-not-allowed" disabled>{{ __('Sort invoice numbers') }}</button>
                        </span>
                    @else
                        <form method="post" action="{{ route('invoices.sort-numbers') }}"
                            onsubmit="return confirm(@js(__('Sort all invoice numbers in the active fiscal year? Existing printed invoice numbers will change.')))">
                            @csrf
                            <button class="btn btn-secondary" type="submit">{{ __('Sort invoice numbers') }}</button>
                        </form>
                    @endif
                @endcanany
            </div>
        </div>
        <div class="card-actions flex flex-col items-stretch gap-3 lg:flex-row lg:items-start">
            <form method="get" action="{{ route('inventory_adjustment.index') }}" class="min-w-0 flex-1">
                @php
                    $isPersianLocale = in_array(app()->getLocale(), ['fa', 'fa_IR'], true);
                @endphp
                <div class="grid grid-cols-2 items-end gap-2 sm:grid-cols-4 lg:flex lg:flex-wrap">
                    <div class="min-w-0 [&_.input]:input-sm">
                        @if ($isPersianLocale)
                            <x-date-picker name="start_date" :title="__('Start date')" :value="request('start_date')" />
                        @else
                            <fieldset class="w-full">
                                <label class="label" for="start_date">{{ __('Start date') }}</label>
                                <input type="date" name="start_date" id="start_date"
                                    class="input input-sm border-slate-400 w-full max-w-full max-h-10" value="{{ request('start_date') }}">
                                @error('start_date')
                                    <span class="label text-xs text-rose-700">{{ $message }}</span>
                                @enderror
                            </fieldset>
                        @endif
                    </div>
                    <div class="min-w-0 [&_.input]:input-sm">
                        @if ($isPersianLocale)
                            <x-date-picker name="end_date" :title="__('End date')" :value="request('end_date')" />
                        @else
                            <fieldset class="w-full">
                                <label class="label" for="end_date">{{ __('End date') }}</label>
                                <input type="date" name="end_date" id="end_date"
                                    class="input input-sm border-slate-400 w-full max-w-full max-h-10" value="{{ request('end_date') }}">
                                @error('end_date')
                                    <span class="label text-xs text-rose-700">{{ $message }}</span>
                                @enderror
                            </fieldset>
                        @endif
                    </div>
                    <div class="min-w-0">
                        <label class="sr-only" for="adjustment-status">{{ __('Status') }}</label>
                        <select class="select select-sm select-bordered w-full" id="adjustment-status" name="status">
                            <option value="">{{ __('All Statuses') }}</option>
                            @foreach ([\App\Enums\InvoiceStatus::PENDING, \App\Enums\InvoiceStatus::APPROVED, \App\Enums\InvoiceStatus::UNAPPROVED, \App\Enums\InvoiceStatus::APPROVED_INACTIVE] as $option)
                                <option value="{{ $option->valueName() }}" @selected($status === $option)>{{ $option->isPending() ? __('Draft') : $option->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <button class="btn btn-sm btn-neutral" type="submit">{{ __('Search') }}</button>
                    </div>
                </div>
            </form>
        </div>

        <div class="overflow-x-auto"
            x-data="{
                tooltipText: '',
                tooltipStyle: {},
                tooltipDirection: 'rtl',
                activeTrigger: null,
                hideTooltip() {
                    this.tooltipText = '';
                    this.activeTrigger = null;
                },
                showTooltip(event) {
                    const trigger = event.target.closest('[data-tip]');
                    if (!trigger || !trigger.dataset.tip.trim() || trigger === this.activeTrigger) return;
                    if (!trigger.classList.contains('tooltip') &amp;&amp; !window.matchMedia('(min-width: 1024px)').matches) return;
                    this.activeTrigger = trigger;
                    this.tooltipText = trigger.dataset.tip;
                    this.tooltipDirection = getComputedStyle(trigger).direction;
                    this.positionTooltip(trigger);
                },
                positionTooltip(trigger) {
                    this.$nextTick(() => {
                        if (this.activeTrigger !== trigger) return;
                        const rect = trigger.getBoundingClientRect();
                        if (rect.bottom <= 0 || rect.top >= window.innerHeight || rect.right <= 0 || rect.left >= window.innerWidth) {
                            this.hideTooltip();
                            return;
                        }
                        const tooltip = this.$refs.floatingTooltip;
                        const gap = 8;
                        const left = Math.max(gap, Math.min(rect.left + (rect.width - tooltip.offsetWidth) / 2, window.innerWidth - tooltip.offsetWidth - gap));
                        const top = rect.top >= tooltip.offsetHeight + gap * 2 ? rect.top - tooltip.offsetHeight - gap : rect.bottom + gap;
                        this.tooltipStyle = {
                            left: left + 'px',
                            top: Math.max(gap, Math.min(top, window.innerHeight - tooltip.offsetHeight - gap)) + 'px',
                        };
                    });
                },
                scrollTooltip() {
                    if (this.activeTrigger?.contains(document.activeElement)) {
                        this.positionTooltip(this.activeTrigger);
                    } else {
                        this.hideTooltip();
                    }
                },
                leaveTooltip(event) {
                    if (this.activeTrigger &amp;&amp; !this.activeTrigger.contains(event.relatedTarget)) this.hideTooltip();
                },
            }"
            :class="'invoice-tooltips-ready [&_[data-tip]::before]:hidden [&_[data-tip]::after]:hidden'"
            @pointerover="showTooltip($event)" @pointerout="leaveTooltip($event)"
            @focusin="showTooltip($event)" @focusout="leaveTooltip($event)"
            @keydown.escape.window="hideTooltip()" @scroll.window.capture="scrollTooltip()" @resize.window="hideTooltip()">
            <template x-teleport="body">
                <div x-ref="floatingTooltip" x-show="tooltipText" x-cloak role="tooltip"
                    x-text="tooltipText" :style="tooltipStyle" :dir="tooltipDirection"
                    class="fixed z-[100] w-max max-w-[min(20rem,calc(100vw-1rem))] rounded-field bg-neutral px-2 py-1 text-center text-sm leading-tight text-neutral-content whitespace-pre-line break-words pointer-events-none"></div>
            </template>
            <table class="table w-full">
                <thead>
                    <tr>
                        <th class="px-4 py-2">{{ __('Bookmark') }}</th>
                        <th class="px-4 py-2">{{ __('Invoice Number') }}</th>
                        <th class="px-4 py-2">{{ __('Date') }}</th>
                        <th class="px-4 py-2">{{ __('Document') }}</th>
                        <th class="px-4 py-2">{{ __('Source Warehouse') }}</th>
                        <th class="px-4 py-2">{{ __('Destination Warehouse') }}</th>
                        <th class="px-4 py-2">{{ __('Price') }} ({{ config('amir.currency') ?? __('Rial') }})</th>
                        <th class="px-4 py-2">{{ __('Adjustment reason') }}</th>
                        <th class="px-4 py-2">{{ __('Status') }}</th>
                        <th class="px-4 py-2">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoices as $invoice)
                        @php
                            $adjustment = $invoice->inventoryAdjustment;
                            $posted = $invoice->status->isApproved();
                        @endphp
                        <tr class="hover">
                            <td class="px-4 py-2"><x-invoice-bookmark :invoice="$invoice" /></td>
                            <td class="px-4 py-2">
                                <a class="link link-hover"
                                    href="{{ route('inventory_adjustment.show', $invoice->inventoryAdjustment) }}">{{ formatDocumentNumber($invoice->number) }}</a>
                            </td>
                            <td class="px-4 py-2">{{ formatDate($invoice->date) }}</td>
                            <td class="px-4 py-2">
                                @if ($invoice->document)
                                    @canany(['documents.show', 'documents.*'])
                                        <a class="link link-primary" href="{{ route('documents.show', $invoice->document) }}" title="{{ __('View Document') }}">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 inline" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                            </svg>
                                            {{ formatDocumentNumber($invoice->document->number) ?? '' }}
                                        </a>
                                    @else
                                        <span class="text-gray-500">{{ formatDocumentNumber($invoice->document->number) ?? '' }}</span>
                                    @endcanany
                                @endif
                            </td>
                            <td class="px-4 py-2">{{ $invoice->warehouse?->name }}</td>
                            <td class="px-4 py-2">{{ $adjustment->destinationWarehouse?->name ?? $adjustment->destination->label() }}</td>
                            <td class="px-4 py-2">{{ formatNumber($invoice->amount) }}</td>
                            <td class="px-4 py-2">{{ $invoice->inventoryAdjustment->reason->label() }}</td>
                            <td class="px-4 py-2">
                                <span @class([
                                    'badge badge-outline whitespace-nowrap',
                                    'badge-success' => $invoice->status->isApproved(),
                                    'badge-warning' => $invoice->status->isApprovedInactive(),
                                    'badge-info' => $invoice->status->isPending(),
                                ])>{{ $invoice->status->isPending() ? __('Draft') : $invoice->status->label() }}
                                </span>
                            </td>
                            <td class="px-4 py-2 whitespace-nowrap">
                                <div class="flex items-center gap-2">
                                    <a class="btn btn-sm btn-info" href="{{ route('inventory_adjustment.show', $adjustment) }}"
                                        target="_blank" rel="noopener">{{ __('Show') }}</a>

                                    @php
                                        $ability = $posted ? 'inventory_adjustment.unapprove' : 'inventory_adjustment.approve';
                                        $canChangeAdjustment = auth()->user()->canAny([$ability, 'inventory_adjustment.*']);
                                        $label = $posted ? __('Unapprove') : ($invoice->status->isApprovedInactive() ? __('Activate') : __('Approve'));
                                        $statusColor = $posted ? 'btn-warning' : 'btn-success';
                                        $statusTip = $invoice->changeStatusValidation?->toText();
                                        $warning = $invoice->changeStatusValidation?->hasWarning();
                                    @endphp

                                    @if ($canChangeAdjustment)
                                        @if ($fiscalYearClosed)
                                            <span class="tooltip" data-tip="{{ $fiscalYearClosedMessage }}" tabindex="0" aria-label="{{ $fiscalYearClosedMessage }}">
                                                <button type="button" class="btn btn-sm btn-warning btn-disabled cursor-not-allowed" disabled>{{ __('Change status') }}</button>
                                            </span>
                                        @elseif ($adjustment->isRecordedWarehouseTransfer())
                                            <span class="tooltip" data-tip="{{ $statusTip }}" tabindex="0" aria-label="{{ $statusTip }}">
                                                <button type="button" class="btn btn-sm {{ $statusColor }} btn-disabled cursor-not-allowed" disabled>{{ $label }}</button>
                                            </span>
                                        @elseif ($invoice->changeStatusValidation->hasErrors())
                                            @canany(['invoices.conflicts', 'invoices.*'])
                                                <a href="{{ route('invoices.conflicts', $invoice) }}" data-tip="{{ $statusTip }}"
                                                    class="btn btn-sm btn-accent tooltip">
                                                    {{ __('Fix Conflict') }}
                                                </a>
                                            @else
                                                <span class="tooltip" data-tip="{{ $statusTip }}" tabindex="0" aria-label="{{ $statusTip }}">
                                                    <button type="button" class="btn btn-sm {{ $statusColor }} btn-disabled cursor-not-allowed" disabled>{{ $label }}</button>
                                                </span>
                                            @endcanany
                                        @else
                                            <form method="post" action="{{ route($ability, $adjustment) }}"
                                                @if ($warning) onsubmit="return confirm(@js($statusTip))" @endif>
                                                @csrf
                                                @if ($warning)
                                                    <input type="hidden" name="confirm" value="1">
                                                @endif
                                                <button type="submit" class="btn btn-sm {{ $statusColor }} {{ $warning ? 'btn-outline tooltip' : '' }}"
                                                    data-tip="{{ $statusTip }}">{{ $label }}</button>
                                            </form>
                                        @endif
                                    @endif

                                    @canany(['inventory_adjustment.edit', 'inventory_adjustment.*'])
                                        @if ($fiscalYearClosed || $posted)
                                            <span class="tooltip" data-tip="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to edit') }}" tabindex="0" aria-label="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to edit') }}">
                                                <button type="button" class="btn btn-sm btn-error btn-disabled cursor-not-allowed" disabled>{{ __('Edit') }}</button>
                                            </span>
                                        @else
                                            <a class="btn btn-sm btn-info" href="{{ route('inventory_adjustment.edit', $adjustment) }}">{{ __('Edit') }}</a>
                                        @endif
                                    @endcanany

                                    @canany(['inventory_adjustment.destroy', 'inventory_adjustment.*'])
                                        @if ($fiscalYearClosed || $posted)
                                            <span class="tooltip" data-tip="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to delete') }}" tabindex="0" aria-label="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to delete') }}">
                                                <button type="button" class="btn btn-sm btn-error btn-disabled cursor-not-allowed" disabled>{{ __('Delete') }}</button>
                                            </span>
                                        @else
                                            <form method="post" action="{{ route('inventory_adjustment.destroy', $adjustment) }}"
                                                onsubmit="return confirm(@js(__('Are you sure?')))">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-error">{{ __('Delete') }}</button>
                                            </form>
                                        @endif
                                    @endcanany
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="px-4 py-6 text-center text-base-content/50">
                                {{ __('No inventory adjustments found.') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $invoices->links() }}
    </x-card>
</x-app-layout>
