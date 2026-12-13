<x-app-layout :title="__('Inventory Adjustment')">
    <div class="card bg-base-100 shadow">
        <div class="card-body gap-5 p-4 sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="card-title">{{ __('Inventory Adjustment') }} {{ localizeNumber($adjustment->id) }}</h1>
                <span class="badge">{{ $adjustment->approved_at ? __('Approved') : __('Draft') }}</span>
            </div>
            <x-show-message-bags />
            <dl class="grid gap-4 sm:grid-cols-2">
                <div>
                    <dt class="font-semibold">{{ __('Product') }}</dt>
                    <dd>{{ $adjustment->product->name }}</dd>
                </div>
                <div>
                    <dt class="font-semibold">{{ __('Source Warehouse') }}</dt>
                    <dd>{{ $adjustment->warehouse->name }}</dd>
                </div>
                <div>
                    <dt class="font-semibold">{{ __('Quantity') }}</dt>
                    <dd>{{ localizeNumber($adjustment->quantity) }}</dd>
                </div>
                <div>
                    <dt class="font-semibold">{{ __('Adjustment reason') }}</dt>
                    <dd>{{ $adjustment->reason->label() }}</dd>
                </div>
                <div>
                    <dt class="font-semibold">{{ __('Destination') }}</dt>
                    <dd>{{ $adjustment->warehouseTransfer?->toWarehouse?->name ?? $adjustment->destination->label() }}
                    </dd>
                </div>
                @if ($adjustment->expenseSubject)
                    <div>
                        <dt class="font-semibold">{{ __('Expense account') }}</dt>
                        <dd>{{ $adjustment->expenseSubject->name }}</dd>
                    </div>
                @endif
                @if ($adjustment->approved_at)
                    <div>
                        <dt class="font-semibold">{{ __('Approval Date') }}</dt>
                        <dd>{{ formatDate($adjustment->approved_at) }} · {{ $adjustment->approver?->name }}</dd>
                    </div>
                    <div>
                        <dt class="font-semibold">{{ __('Unit Cost') }}</dt>
                        <dd>{{ localizeNumber($adjustment->unit_cost) }}</dd>
                    </div>
                @endif
                @if ($adjustment->document)
                    @canany(['documents.show', 'documents.*'])
                        <div>
                            <dt class="font-semibold">{{ __('Document') }}</dt>
                            <dd><a class="link"
                                    href="{{ route('documents.show', $adjustment->document) }}">{{ localizeNumber($adjustment->document->number) }}</a>
                            </dd>
                        </div>
                    @endcanany
                @endif
                @if ($adjustment->attachment_path)
                    @canany(['warehouses.adjustments-attachment', 'warehouses.*'])
                        <div>
                            <dt class="font-semibold">{{ __('Attachment') }}</dt>
                            <dd><a class="link"
                                    href="{{ route('warehouses.adjustments-attachment', $adjustment) }}">{{ $adjustment->attachment_name }}</a>
                            </dd>
                        </div>
                    @endcanany
                @endif
            </dl>
            <div class="card-actions justify-end">
                <a class="btn btn-ghost" href="{{ route('warehouses.adjustments-index') }}">{{ __('Back') }}</a>
                @if (!$adjustment->approved_at && !$fiscalYearClosed)
                    @canany(['warehouses.adjustments-approve', 'warehouses.*'])
                        <form method="post" action="{{ route('warehouses.adjustments-approve', $adjustment) }}">
                            @csrf
                            <button class="btn btn-primary" type="submit">{{ __('Approve') }}</button>
                        </form>
                    @endcanany
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
