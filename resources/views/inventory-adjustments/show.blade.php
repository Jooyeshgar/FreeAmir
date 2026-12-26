<x-app-layout :title="__('Inventory Adjustment'). ' #' . formatDocumentNumber($invoice->number)">
    <div class="invoice-show card w-full bg-base-100 text-sm shadow-xl lg:text-base">
        <header class="card-header rounded-t-2xl border-b-2 border-primary/20 bg-gradient-to-r from-blue-50 to-indigo-50 px-4 py-3 dark:from-gray-800 dark:to-gray-700 dark:text-white sm:px-5 lg:px-6 lg:py-4">
            <div class="flex flex-wrap items-center gap-1">
                <h1 class="break-words text-lg font-bold text-gray-800 dark:text-white sm:text-xl lg:text-2xl">
                    {{ __('Inventory Adjustment') }} #{{ formatDocumentNumber($invoice->number) }}
                </h1>
                <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
                <x-invoice-bookmark :invoice="$invoice" />
            </div>
            <p class="mt-1 text-xs sm:text-end sm:text-sm lg:text-base">
                {{ __('Issued on :date', ['date' => formatDate($invoice->date)]) }}
            </p>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <span @class([
                    'badge badge-sm md:badge-md lg:badge-lg h-auto whitespace-nowrap py-1',
                    'badge-primary' => $invoice->status->isApproved(),
                    'badge-warning' => !$invoice->status->isApproved(),
                ])>{{ $invoice->status->isPending() ? __('Draft') : $invoice->status->label() }}</span>
                <span class="badge min-w-0 px-4 py-3 lg:px-6 lg:py-4">
                    {{ __('Grand total') }} ({{ config('amir.currency') ?? __('Rial') }}): {{ formatNumber($invoice->amount) }}
                </span>
            </div>
        </header>

        <div class="card-body min-w-0 gap-3 space-y-5 p-4 sm:p-5 lg:space-y-8 lg:p-8">
            <x-show-message-bags />
            @if ($fiscalYearClosed)
                <div class="alert alert-warning shadow-sm">{{ __('This fiscal year is already closed.') }}</div>
            @endif
            @if ($changeStatusValidation->hasErrors() || $changeStatusValidation->hasWarning())
                <div class="stats bg-base-100 gap-2 shadow col-span-full">
                    <x-show-messages :message="e($changeStatusValidation->toText())" type="alert" />
                </div>
            @endif

            @if (filled($invoice->description))
                <section aria-labelledby="adjustment-notes">
                    <h2 id="adjustment-notes" class="divider whitespace-nowrap text-sm font-semibold md:text-base lg:text-lg">{{ __('Notes') }}</h2>
                    <p class="alert block whitespace-pre-line bg-base-200">{{ $invoice->description }}</p>
                </section>
            @endif

            <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 lg:gap-4 [&>div]:min-w-0 [&>div]:rounded-2xl [&>div]:bg-base-200 [&>div]:p-4 [&>div]:shadow [&_dt]:text-xs [&_dt]:font-semibold [&_dt]:text-base-content/65 [&_dd]:mt-2 [&_dd]:break-words [&_dd]:font-semibold">
                <div>
                    <dt>{{ __('Source Warehouse') }}</dt>
                    <dd>{{ $invoice->warehouse->name }}</dd>
                </div>
                <div>
                    <dt>{{ __('Adjustment reason') }}</dt>
                    <dd>{{ $adjustment->reason->label() }}</dd>
                </div>
                @if ($expenseSubject)
                    <div>
                        <dt>{{ __('Expense account') }}</dt>
                        <dd>{{ $expenseSubject->name }}</dd>
                    </div>
                @endif
                @if ($recoverySubject && $invoice->inventoryAdjustments->contains(fn ($line) => (float) $line->recovery_cost > 0))
                    <div>
                        <dt>{{ __('Scrap inventory') }}</dt>
                        <dd>{{ $recoverySubject->name }}</dd>
                    </div>
                @endif
                @if ($adjustment->approved_at)
                    <div>
                        <dt>{{ __('Approval Date') }}</dt>
                        <dd>{{ formatDate($adjustment->approved_at) }} · {{ $adjustment->approver?->name }}</dd>
                    </div>
                @endif
                @can('inventory_adjustment.*')
                    @if ($adjustment->attachment_path)
                        <div>
                            <dt>{{ __('Attachment') }}</dt>
                            <dd><a class="link link-primary break-all" href="{{ route('inventory_adjustment.attachment', $adjustment) }}">{{ $adjustment->attachment_name }}</a></dd>
                        </div>
                    @endif
                @endcan
            </dl>

            <section aria-labelledby="adjustment-items">
                <h2 id="adjustment-items" class="divider whitespace-nowrap text-sm font-semibold md:text-base lg:text-lg">{{ __('Items') }}</h2>
                <div class="min-w-0 overflow-x-auto">
                    <table class="table table-xs w-full md:table-sm lg:table-md [&_td]:px-2 [&_td]:py-2 [&_th]:px-2 [&_th]:py-2 lg:[&_td]:px-4 lg:[&_td]:py-3 lg:[&_th]:px-4 lg:[&_th]:py-3">
                        <thead>
                            <tr>
                                <th scope="col">#</th>
                                <th scope="col">{{ __('Product') }}</th>
                                <th scope="col">{{ __('description') }}</th>
                                <th scope="col" class="text-end">{{ __('Quantity') }}</th>
                                <th scope="col" class="text-end">{{ __('Unit Cost') }}</th>
                                <th scope="col" class="text-end">{{ __('Recovery cost') }}</th>
                                <th scope="col" class="text-end">{{ __('Total') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($invoice->items as $item)
                                <tr class="hover:bg-base-300">
                                    <td>{{ localizeNumber($loop->iteration) }}</td>
                                    <td>
                                        @canany(['products.show', 'products.*'])
                                            <a class="link link-hover link-primary" href="{{ route('products.show', $item->itemable) }}">{{ $item->itemable->name }}</a>
                                        @else
                                            {{ $item->itemable->name }}
                                        @endcanany
                                    </td>
                                    <td class="whitespace-pre-line">{{ $item->description }}</td>
                                    <td class="text-end">{{ formatNumber($item->quantity) }}</td>
                                    <td class="text-end">{{ formatNumber($item->unit_price) }}</td>
                                    <td class="text-end">{{ formatNumber($invoice->inventoryAdjustments->firstWhere('product_id', $item->itemable_id)?->recovery_cost ?? 0) }}</td>
                                    <td class="text-end">{{ formatNumber($item->amount) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center text-base-content/50">{{ __('There are no items on this invoice yet.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="7">
                                    {{ __('Total items: :count', ['count' => localizeNumber($invoice->items->count())]) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            @php
                $actionClass = 'btn btn-sm w-auto shrink-0 whitespace-nowrap';
                $fiscalYearClosedMessage = __('This fiscal year is already closed.');
            @endphp
            <div id="adjustment-actions" dir="rtl" class="flex w-full min-w-0 flex-nowrap items-center gap-2 overflow-x-auto py-1"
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
                <a class="{{ $actionClass }} btn-ghost" href="{{ route('inventory_adjustment.index') }}">{{ __('Back') }}</a>
                <div class="flex shrink-0 flex-nowrap items-center gap-2 ms-auto">
                    @if ($hasOtherFiscalYears)
                        <span class="tooltip" data-tip="{{ __('Fiscal year transfer is unavailable for inventory adjustments.') }}" tabindex="0" aria-label="{{ __('Fiscal year transfer is unavailable for inventory adjustments.') }}">
                            <button type="button" class="{{ $actionClass }} btn-disabled cursor-not-allowed" disabled>{{ __('Transfer to another Fiscal Year') }}</button>
                        </span>
                    @endif

                    @php
                        $posted = $invoice->status->isApproved();
                        $locked = $fiscalYearClosed || $posted || $invoice->inventoryAdjustments->contains(fn ($line) => $line->approved_at !== null);
                        $ability = $posted ? 'inventory_adjustment.unapprove' : 'inventory_adjustment.approve';
                        $canChangeAdjustment = auth()->user()->canAny([$ability, 'inventory_adjustment.*']);
                        $canDeactivate = $invoice->status->isApproved() && auth()->user()->can('inventory_adjustment.*');
                        $label = $posted ? __('Unapprove') : ($invoice->status->isApprovedInactive() ? __('Activate') : __('Approve'));
                        $statusColor = $posted ? 'btn-warning' : 'btn-success';
                        $statusTip = $changeStatusValidation->toText();
                        $warning = $changeStatusValidation->hasWarning();
                    @endphp

                    @if ($canChangeAdjustment || $canDeactivate)
                        @if ($fiscalYearClosed)
                            <span class="tooltip" data-tip="{{ $fiscalYearClosedMessage }}" tabindex="0" aria-label="{{ $fiscalYearClosedMessage }}">
                                <button type="button" class="{{ $actionClass }} btn-warning btn-disabled cursor-not-allowed" disabled>{{ __('Change status') }}</button>
                            </span>
                        @elseif ($changeStatusValidation->hasErrors())
                            @if ($changeStatusValidation->conflicts->isNotEmpty() && auth()->user()->canAny(['invoices.conflicts', 'invoices.*']))
                                <a href="{{ route('invoices.conflicts', $invoice) }}" data-tip="{{ $statusTip }}"
                                    class="{{ $actionClass }} btn-accent tooltip">
                                    {{ $posted ? __('Resolve conflicts and deactivate invoice') : __('Fix Conflict') }}
                                </a>
                            @else
                                <span class="tooltip" data-tip="{{ $statusTip }}" tabindex="0" aria-label="{{ $statusTip }}">
                                    <button type="button" class="{{ $actionClass }} {{ $statusColor }} btn-disabled cursor-not-allowed" disabled>{{ $label }}</button>
                                </span>
                            @endif
                        @else
                            @if ($canDeactivate)
                                <form method="post" action="{{ route('invoices.approve', $invoice) }}"
                                    @if ($warning)
                                        data-confirm-message="{{ __('This invoice has warnings for change its status, are you sure to change status?') }}"
                                        data-warning="{{ $statusTip }}" onsubmit="return window.confirm(this.dataset.warning + '\n\n' + this.dataset.confirmMessage)"
                                    @endif>
                                    @csrf
                                    @if ($warning)
                                        <input type="hidden" name="confirm" value="1">
                                    @endif
                                    <button type="submit" class="{{ $actionClass }} btn-warning {{ $warning ? 'btn-outline tooltip' : '' }}"
                                        data-tip="{{ $statusTip }}">{{ __('Approve inactive') }}</button>
                                </form>
                            @endif
                            @if ($canChangeAdjustment)
                                <form method="post" action="{{ route($ability, $adjustment) }}"
                                    @if ($warning)
                                        data-confirm-message="{{ __('This invoice has warnings for change its status, are you sure to change status?') }}"
                                        data-warning="{{ $statusTip }}" onsubmit="return window.confirm(this.dataset.warning + '\n\n' + this.dataset.confirmMessage)"
                                    @endif>
                                    @csrf
                                    @if ($warning)
                                        <input type="hidden" name="confirm" value="1">
                                    @endif
                                    <button type="submit" class="{{ $actionClass }} {{ $statusColor }} {{ $warning ? 'btn-outline tooltip' : '' }}"
                                        data-tip="{{ $statusTip }}">{{ $label }}</button>
                                </form>
                            @endif
                        @endif
                    @endif

                    @canany(['inventory_adjustment.edit', 'inventory_adjustment.*'])
                        @if ($locked)
                            <span class="tooltip" data-tip="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to edit') }}" tabindex="0" aria-label="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to edit') }}">
                                <button type="button" class="{{ $actionClass }} btn-primary btn-disabled cursor-not-allowed" disabled>{{ __('Edit') }}</button>
                            </span>
                        @else
                            <a class="{{ $actionClass }} btn-primary" href="{{ route('inventory_adjustment.edit', $adjustment) }}">{{ __('Edit') }}</a>
                        @endif
                    @endcanany

                    @canany(['inventory_adjustment.destroy', 'inventory_adjustment.*'])
                        @if ($locked)
                            <span class="tooltip" data-tip="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to delete') }}" tabindex="0" aria-label="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Unapprove the invoice first to delete') }}">
                                <button type="button" class="{{ $actionClass }} btn-error btn-disabled cursor-not-allowed" disabled>{{ __('Delete') }}</button>
                            </span>
                        @else
                            <form method="post" action="{{ route('inventory_adjustment.destroy', $adjustment) }}"
                                onsubmit="return confirm(@js(__('Are you sure?')))">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="{{ $actionClass }} btn-error">{{ __('Delete') }}</button>
                            </form>
                        @endif
                    @endcanany

                    @canany(['documents.show', 'documents.*'])
                        @if ($invoice->document)
                            <a class="{{ $actionClass }} btn-secondary gap-2" href="{{ route('documents.show', $invoice->document) }}">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 lg:h-5 lg:w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M9 12h6m2 8H7a2 2 0 01-2-2V6a2 2 0 012-2h7l5 5v9a2 2 0 01-2 2z" />
                                </svg>
                                {{ __('View Document') }} {{ formatDocumentNumber($invoice->document->number) }}
                            </a>
                        @endif
                    @endcanany
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
