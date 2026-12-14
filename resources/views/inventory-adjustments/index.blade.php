<x-app-layout :title="__('Inventory Adjustment')">
    <x-show-message-bags />

    <x-card class_body="min-w-0 p-4 sm:p-6 lg:p-8">
        <div class="flex flex-wrap items-center">
            <h1 class="card-title">{{ __('Inventory Adjustment List') }}</h1>
            <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
        </div>

        <div class="card-actions flex flex-col items-stretch gap-3 lg:flex-row lg:items-start">
            <div class="shrink-0">
                <x-closed-year-action-link :fiscal-year-closed="$fiscalYearClosed" class="btn btn-primary"
                    :href="route('inventory-adjustments.create')">{{ __('New inventory adjustment') }}</x-closed-year-action-link>
            </div>

            <form method="get" action="{{ route('inventory-adjustments.index') }}" class="min-w-0 flex-1">
                @php
                    $dateInputType = in_array(app()->getLocale(), ['fa', 'fa_IR'], true) ? 'text' : 'date';
                @endphp
                <div class="grid grid-cols-2 items-end gap-2 sm:grid-cols-4 lg:flex lg:flex-wrap">
                    <div class="min-w-0 [&_.input]:input-sm">
                        <x-date-picker :type="$dateInputType" name="start_date" :title="__('Start date')" :value="request('start_date')" />
                    </div>
                    <div class="min-w-0 [&_.input]:input-sm">
                        <x-date-picker :type="$dateInputType" name="end_date" :title="__('End date')" :value="request('end_date')" />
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

        <div class="overflow-x-auto">
            <table class="table w-full">
                <thead>
                    <tr>
                        <th class="px-4 py-2">{{ __('Invoice Number') }}</th>
                        <th class="px-4 py-2">{{ __('Date') }}</th>
                        <th class="px-4 py-2">{{ __('Products') }}</th>
                        <th class="px-4 py-2">{{ __('Source Warehouse') }}</th>
                        <th class="px-4 py-2">{{ __('Price') }} ({{ config('amir.currency') ?? __('Rial') }})</th>
                        <th class="px-4 py-2">{{ __('Adjustment reason') }}</th>
                        <th class="px-4 py-2">{{ __('Status') }}</th>
                        @unless ($fiscalYearClosed)
                            <th class="px-4 py-2">{{ __('Actions') }}</th>
                        @endunless
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoices as $invoice)
                        <tr class="hover">
                            <td class="px-4 py-2">
                                <a class="link link-hover"
                                    href="{{ route('inventory-adjustments.show', $invoice->inventoryAdjustment) }}">{{ formatDocumentNumber($invoice->number) }}</a>
                            </td>
                            <td class="px-4 py-2">{{ formatDate($invoice->date) }}</td>
                            <td class="px-4 py-2">{{ $invoice->items->pluck('itemable.name')->implode(app()->getLocale() === 'fa' ? '، ' : ', ') }}</td>
                            <td class="px-4 py-2">{{ $invoice->warehouse?->name }}</td>
                            <td class="px-4 py-2">{{ formatNumber($invoice->amount) }}</td>
                            <td class="px-4 py-2">{{ $invoice->inventoryAdjustment->reason->label() }}</td>
                            <td class="px-4 py-2">
                                <span @class([
                                    'badge badge-outline',
                                    'badge-success' => $invoice->status->isApprovedOrSettled(),
                                    'badge-warning' => $invoice->status->isApprovedInactive(),
                                    'badge-info' => $invoice->status->isPending(),
                                ])>{{ $invoice->status->isPending() ? __('Draft') : $invoice->status->label() }}
                                </span>
                            </td>
                            @unless ($fiscalYearClosed)
                                <td class="px-4 py-2">
                                    @php
                                        $adjustment = $invoice->inventoryAdjustment;
                                        $posted = $invoice->status->isApprovedOrSettled();
                                        $statusRoute = $posted ? 'inventory-adjustments.unapprove' : 'inventory-adjustments.approve';
                                    @endphp
                                    <div class="flex items-center gap-2">
                                        @unless ($posted)
                                            <a class="btn btn-sm btn-info" href="{{ route('inventory-adjustments.edit', $adjustment) }}">{{ __('Edit') }}</a>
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
                    @empty
                        <tr>
                            <td colspan="{{ $fiscalYearClosed ? 7 : 8 }}" class="px-4 py-6 text-center text-base-content/50">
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
