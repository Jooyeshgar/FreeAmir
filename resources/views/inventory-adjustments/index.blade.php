<x-app-layout :title="__('Inventory Adjustment')">
    <x-show-message-bags />

    <div class="flex flex-col gap-4 px-1 pb-5 lg:flex-row lg:items-center lg:justify-between">
        <div class="flex flex-wrap items-center">
            <h1 class="text-xl font-bold text-base-content">{{ __('Inventory Adjustment') }}</h1>
            <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
        </div>

        @canany(['invoices.inventory-adjustments.create', 'invoices.inventory-adjustments.*', 'invoices.*'])
            <x-closed-year-action-link :fiscal-year-closed="$fiscalYearClosed" class="btn btn-sm btn-primary shadow-sm"
                :href="route('invoices.inventory-adjustments.create')">{{ __('New inventory adjustment') }}</x-closed-year-action-link>
        @endcanany
    </div>

    <div class="card bg-base-100 shadow-sm border border-base-200 mx-1 mb-6">
        <div class="card-body p-0">
            <div class="flex flex-wrap items-center gap-3 border-b border-base-200 px-4 py-4 lg:px-5">
                <h2 class="text-base font-bold text-base-content">{{ __('Inventory Adjustment List') }}</h2>
                <span class="badge badge-ghost">
                    {{ localizeNumber($adjustments->total()) }} {{ __('records') }}
                </span>
            </div>
            <div class="overflow-x-auto">
                <table class="table min-w-[52rem]">
                    <thead>
                        <tr>
                            <th>{{ __('Number') }}</th>
                            <th>{{ __('Product') }}</th>
                            <th>{{ __('Source Warehouse') }}</th>
                            <th>{{ __('Quantity') }}</th>
                            <th>{{ __('Adjustment reason') }}</th>
                            <th>{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($adjustments as $adjustment)
                            <tr>
                                <td><a class="link"
                                        href="{{ route('invoices.inventory-adjustments.show', $adjustment) }}">{{ formatDocumentNumber($adjustment->invoice->number) }}</a>
                                </td>
                                <td>{{ $adjustment->product->name }}</td>
                                <td>{{ $adjustment->warehouse->name }}</td>
                                <td>{{ localizeNumber($adjustment->quantity) }}</td>
                                <td>{{ $adjustment->reason->label() }}</td>
                                <td>{{ $adjustment->invoice->status->isPending() ? __('Draft') : $adjustment->invoice->status->label() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($adjustments->isEmpty())
                <p class="px-4 py-8 text-center text-base-content/50">{{ __('No inventory adjustments found.') }}</p>
            @endif
            @if ($adjustments->hasPages())
                <div class="border-t border-base-200 px-4 py-4 sm:px-5">{{ $adjustments->links() }}</div>
            @endif
        </div>
    </div>
</x-app-layout>
