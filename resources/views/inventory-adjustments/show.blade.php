<x-app-layout :title="__('Inventory Adjustment')">
    <div class="card bg-base-100 shadow">
        <div class="card-body gap-5 p-4 sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="card-title">{{ __('Inventory Adjustment') }} {{ formatDocumentNumber($adjustment->invoice->number) }}</h1>
                <span class="badge">{{ $adjustment->invoice->status->isPending() ? __('Draft') : $adjustment->invoice->status->label() }}</span>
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
                    @canany(['invoices.inventory-adjustments.attachment', 'invoices.inventory-adjustments.*', 'invoices.*'])
                        <div>
                            <dt class="font-semibold">{{ __('Attachment') }}</dt>
                            <dd><a class="link"
                                    href="{{ route('invoices.inventory-adjustments.attachment', $adjustment) }}">{{ $adjustment->attachment_name }}</a>
                            </dd>
                        </div>
                    @endcanany
                @endif
            </dl>
            <div class="card-actions justify-end">
                <a class="btn btn-ghost" href="{{ route('invoices.inventory-adjustments.index') }}">{{ __('Back') }}</a>
                @if (!$adjustment->approved_at && !$fiscalYearClosed)
                    @canany(['invoices.inventory-adjustments.edit', 'invoices.inventory-adjustments.*', 'invoices.*'])
                        <a class="btn btn-outline" href="{{ route('invoices.inventory-adjustments.edit', $adjustment) }}">{{ __('Edit') }}</a>
                    @endcanany
                    @canany(['invoices.inventory-adjustments.approve', 'invoices.inventory-adjustments.*', 'invoices.*'])
                        <form method="post" action="{{ route('invoices.inventory-adjustments.approve', $adjustment) }}">
                            @csrf
                            <button class="btn btn-primary" type="submit">{{ __('Approve') }}</button>
                        </form>
                    @endcanany
                @elseif ($adjustment->approved_at && !$fiscalYearClosed)
                    @canany(['invoices.inventory-adjustments.unapprove', 'invoices.inventory-adjustments.*', 'invoices.*'])
                        <form method="post" action="{{ route('invoices.inventory-adjustments.unapprove', $adjustment) }}">
                            @csrf
                            <button class="btn btn-outline" type="submit">{{ __('Unapprove') }}</button>
                        </form>
                    @endcanany
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
