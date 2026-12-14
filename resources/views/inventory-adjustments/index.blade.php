<x-app-layout :title="__('Inventory Adjustment')">
    <x-show-message-bags />

    <div class="flex flex-col gap-4 px-1 pb-5 lg:flex-row lg:items-center lg:justify-between">
        <div class="flex flex-wrap items-center">
            <h1 class="text-xl font-bold text-base-content">{{ __('Inventory Adjustment') }}</h1>
            <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
        </div>

        <x-closed-year-action-link :fiscal-year-closed="$fiscalYearClosed" class="btn btn-sm btn-primary shadow-sm"
            :href="route('inventory-adjustments.create')">{{ __('New inventory adjustment') }}</x-closed-year-action-link>
    </div>

    <div class="card bg-base-100 shadow-sm border border-base-200 mx-1 mb-6">
        <div class="card-body p-0">
            <div class="flex flex-wrap items-center gap-3 border-b border-base-200 px-4 py-4 lg:px-5">
                <h2 class="text-base font-bold text-base-content">{{ __('Inventory Adjustment List') }}</h2>
                <span class="badge badge-ghost">
                    {{ localizeNumber($invoices->total()) }} {{ __('records') }}
                </span>
                <form method="get" action="{{ route('inventory-adjustments.index') }}" class="flex flex-wrap items-end gap-2">
                    <label class="sr-only" for="adjustment-status">{{ __('Status') }}</label>
                    <select class="select select-sm select-bordered" id="adjustment-status" name="status">
                        <option value="">{{ __('All Statuses') }}</option>
                        @foreach ([\App\Enums\InvoiceStatus::PENDING, \App\Enums\InvoiceStatus::APPROVED, \App\Enums\InvoiceStatus::UNAPPROVED, \App\Enums\InvoiceStatus::APPROVED_INACTIVE] as $option)
                            <option value="{{ $option->valueName() }}" @selected($status === $option)>{{ $option->isPending() ? __('Draft') : $option->label() }}</option>
                        @endforeach
                    </select>
                    @php
                        $dateInputType = in_array(app()->getLocale(), ['fa', 'fa_IR'], true) ? 'text' : 'date';
                    @endphp
                    <x-date-picker :type="$dateInputType" name="start_date" :title="__('Start date')" :value="request('start_date')" class="sm:w-36" />
                    <x-date-picker :type="$dateInputType" name="end_date" :title="__('End date')" :value="request('end_date')" class="sm:w-36" />
                    <button class="btn btn-sm" type="submit">{{ __('Filter') }}</button>
                </form>
            </div>
            <div class="overflow-x-auto">
                <table class="table min-w-[52rem]">
                    <thead>
                        <tr>
                            <th>{{ __('Invoice Number') }}</th>
                            <th>{{ __('Date') }}</th>
                            <th>{{ __('Products') }}</th>
                            <th>{{ __('Source Warehouse') }}</th>
                            <th>{{ __('Total') }}</th>
                            <th>{{ __('Adjustment reason') }}</th>
                            <th>{{ __('Status') }}</th>
                            @unless ($fiscalYearClosed)
                                <th>{{ __('Actions') }}</th>
                            @endunless
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invoices as $invoice)
                            <tr class="hover">
                                <td>
                                    <a class="link link-primary font-semibold"
                                        href="{{ route('inventory-adjustments.show', $invoice->inventoryAdjustment) }}">{{ formatDocumentNumber($invoice->number) }}</a>
                                </td>
                                <td>{{ formatDate($invoice->date) }}</td>
                                <td>{{ $invoice->items->pluck('itemable.name')->implode(app()->getLocale() === 'fa' ? '، ' : ', ') }}</td>
                                <td>{{ $invoice->warehouse?->name }}</td>
                                <td>{{ formatNumber($invoice->amount) }}</td>
                                <td>{{ $invoice->inventoryAdjustment->reason->label() }}</td>
                                <td>
                                    <span @class([
                                        'badge badge-outline',
                                        'badge-success' => $invoice->status->isApprovedOrSettled(),
                                        'badge-warning' => $invoice->status->isApprovedInactive(),
                                        'badge-info' => $invoice->status->isPending(),
                                    ])>{{ $invoice->status->isPending() ? __('Draft') : $invoice->status->label() }}
                                    </span>
                                </td>
                                @unless ($fiscalYearClosed)
                                    <td>
                                        @php
                                            $adjustment = $invoice->inventoryAdjustment;
                                            $posted = $invoice->status->isApprovedOrSettled();
                                            $statusRoute = $posted ? 'inventory-adjustments.unapprove' : 'inventory-adjustments.approve';
                                        @endphp
                                        <div class="flex items-center gap-2">
                                            @unless ($posted)
                                                <a class="btn btn-sm btn-outline" href="{{ route('inventory-adjustments.edit', $adjustment) }}">{{ __('Edit') }}</a>
                                            @endunless

                                            @can($statusRoute)
                                                <form method="post" action="{{ route($statusRoute, $adjustment) }}">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm {{ $posted ? 'btn-warning' : 'btn-success' }}">
                                                        {{ $posted ? __('Unapprove') : ($invoice->status->isApprovedInactive() ? __('Activate') : __('Approve')) }}
                                                    </button>
                                                </form>
                                            @elsecan('inventory-adjustments.change-status')
                                                <a class="btn btn-sm btn-outline" href="{{ route('inventory-adjustments.show', $adjustment) }}#adjustment-actions">{{ __('Change status') }}</a>
                                            @endcan

                                            @unless ($posted)
                                                <form method="post" action="{{ route('inventory-adjustments.destroy', $adjustment) }}"
                                                    onsubmit="return confirm(@js(__('Are you sure?')))">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm btn-error">{{ __('Delete') }}</button>
                                                </form>
                                            @endunless
                                        </div>
                                    </td>
                                @endunless
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($invoices->isEmpty())
                <p class="px-4 py-8 text-center text-base-content/50">{{ __('No inventory adjustments found.') }}</p>
            @endif
            @if ($invoices->hasPages())
                <div class="border-t border-base-200 px-4 py-4 sm:px-5">{{ $invoices->links() }}</div>
            @endif
        </div>
    </div>
</x-app-layout>
