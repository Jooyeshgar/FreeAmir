<x-app-layout :title="__('Inventory Adjustment')">
    <div class="card bg-base-100 shadow">
        <div class="card-body gap-5 p-4 sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="card-title">{{ __('Inventory Adjustment') }}</h1>
                @canany(['warehouses.adjustments-create', 'warehouses.*'])
                    <x-closed-year-action-link :fiscal-year-closed="$fiscalYearClosed" class="btn btn-primary"
                        :href="route('warehouses.adjustments-create')">{{ __('New inventory adjustment') }}</x-closed-year-action-link>
                @endcanany
            </div>
            <div class="overflow-x-auto">
                <table class="table">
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
                        @forelse ($adjustments as $adjustment)
                            <tr>
                                <td><a class="link"
                                        href="{{ route('warehouses.adjustments-show', $adjustment) }}">{{ localizeNumber($adjustment->id) }}</a>
                                </td>
                                <td>{{ $adjustment->product->name }}</td>
                                <td>{{ $adjustment->warehouse->name }}</td>
                                <td>{{ localizeNumber($adjustment->quantity) }}</td>
                                <td>{{ $adjustment->reason->label() }}</td>
                                <td>{{ $adjustment->approved_at ? __('Approved') : __('Draft') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6">{{ __('No inventory adjustments found.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $adjustments->links() }}
        </div>
    </div>
</x-app-layout>
