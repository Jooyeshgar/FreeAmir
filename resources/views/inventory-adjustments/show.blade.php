<x-app-layout :title="__('Inventory Adjustment'). ' #' . formatDocumentNumber($invoice->number)">
    <div class="space-y-4">
        <x-card class_body="gap-5 p-4 sm:p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center">
                    <h1 class="card-title">{{ __('Inventory Adjustment') }} {{ formatDocumentNumber($invoice->number) }}</h1>
                    <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
                </div>
                <span @class([
                    'badge badge-outline',
                    'badge-success' => $invoice->status->isApprovedOrSettled(),
                    'badge-warning' => $invoice->status->isApprovedInactive(),
                    'badge-info' => $invoice->status->isPending(),
                ])>{{ $invoice->status->isPending() ? __('Draft') : $invoice->status->label() }}
                </span>
            </div>
            <x-show-message-bags />
            @if ($changeStatusValidation->hasErrors() || $changeStatusValidation->hasWarning())
                <x-show-messages :message="$changeStatusValidation->toDetailText()" type="alert" />
            @endif

            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 [&_dt]:text-sm [&_dt]:text-base-content/65 [&_dd]:mt-1 [&_dd]:font-medium">
                <div>
                    <dt>{{ __('Date') }}</dt>
                    <dd>{{ formatDate($invoice->date) }}</dd>
                </div>
                <div>
                    <dt>{{ __('Source Warehouse') }}</dt>
                    <dd>{{ $invoice->warehouse->name }}</dd>
                </div>
                <div>
                    <dt>{{ __('Adjustment reason') }}</dt>
                    <dd>{{ $adjustment->reason->label() }}</dd>
                </div>
                <div>
                    <dt>{{ __('Destination') }}</dt>
                    <dd>{{ $invoice->inventoryAdjustments->first()?->warehouseTransfer?->toWarehouse?->name ?? $adjustment->destination->label() }}</dd>
                </div>
                @if ($adjustment->expenseSubject)
                    <div>
                        <dt>{{ __('Expense account') }}</dt>
                        <dd>{{ $adjustment->expenseSubject->name }}</dd>
                    </div>
                @endif
                @if ($adjustment->approved_at)
                    <div>
                        <dt>{{ __('Approval Date') }}</dt>
                        <dd>{{ formatDate($adjustment->approved_at) }} · {{ $adjustment->approver?->name }}</dd>
                    </div>
                @endif
                @canany(['documents.show', 'documents.*'])
                    @if ($invoice->document)
                        <div>
                            <dt>{{ __('Document') }}</dt>
                            <dd><a class="link link-primary" href="{{ route('documents.show', $invoice->document) }}">{{ formatDocumentNumber($invoice->document->number) }}</a></dd>
                        </div>
                    @endif
                @endcanany
                @canany(['inventory-adjustments.*', 'invoices.*'])
                    @if ($adjustment->attachment_path)
                        <div>
                            <dt>{{ __('Attachment') }}</dt>
                            <dd><a class="link link-primary break-all" href="{{ route('inventory-adjustments.attachment', $adjustment) }}">{{ $adjustment->attachment_name }}</a></dd>
                        </div>
                    @endif
                @endcanany
            </dl>
        </x-card>

        <x-card class_body="gap-0 p-0">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>{{ __('Product') }}</th>
                            <th>{{ __('description') }}</th>
                            <th class="text-end">{{ __('Quantity') }}</th>
                            <th class="text-end">{{ __('Unit Cost') }}</th>
                            <th class="text-end">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invoice->items as $item)
                            <tr class="hover">
                                <td>
                                    @canany(['products.show', 'products.*'])
                                        <a class="link link-primary" href="{{ route('products.show', $item->itemable) }}">{{ $item->itemable->name }}</a>
                                    @else
                                        {{ $item->itemable->name }}
                                    @endcanany
                                </td>
                                <td class="whitespace-pre-line">{{ $item->description }}</td>
                                <td class="text-end">{{ formatNumber($item->quantity) }}</td>
                                <td class="text-end">{{ formatNumber($item->unit_price) }}</td>
                                <td class="text-end">{{ formatNumber($item->amount) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-base-200/50">
                        <tr>
                            <th colspan="4" class="text-end">{{ __('Total Sum') }}</th>
                            <td class="text-end text-sm font-bold text-primary">
                                {{ formatNumber($invoice->amount) }} {{ config('amir.currency') ?? __('Rial') }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            @if (filled($invoice->description))
                <div class="border-t border-base-300 p-4">
                    <h2 class="text-sm font-semibold">{{ __('description') }}</h2>
                    <p class="mt-1 whitespace-pre-line">{{ $invoice->description }}</p>
                </div>
            @endif
        </x-card>

        @php
            $posted = $invoice->status->isApprovedOrSettled();
            $ability = $posted ? 'inventory-adjustments.unapprove' : 'inventory-adjustments.approve';
        @endphp
        <div id="adjustment-actions" class="flex flex-wrap justify-end gap-2">
            <a class="btn btn-ghost" href="{{ route('inventory-adjustments.index') }}">{{ __('Back') }}</a>
            @if (!$fiscalYearClosed)
                @if (!$posted)
                    @canany(['inventory-adjustments.edit', 'inventory-adjustments.*', 'invoices.*'])
                        <a class="btn btn-outline" href="{{ route('inventory-adjustments.edit', $adjustment) }}">{{ __('Edit') }}</a>
                    @endcanany
                @endif
                @canany([$ability, 'inventory-adjustments.*', 'invoices.*', 'invoices.change-status'])
                    @if ($changeStatusValidation->hasErrors())
                        @canany(['invoices.conflicts', 'invoices.*'])
                            <a class="btn btn-accent" href="{{ route('invoices.conflicts', $invoice) }}">{{ __('Fix Conflict') }}</a>
                        @endcanany
                    @elseif (auth()->user()->canAny([$ability, 'inventory-adjustments.*', 'invoices.*']))
                        <form method="post" action="{{ route($ability, $adjustment) }}"
                            @if ($changeStatusValidation->hasWarning() && !$posted)
                                onsubmit="return confirm(@js($changeStatusValidation->toText()))"
                            @endif>
                            @csrf
                            <input type="hidden" name="confirm" value="1">
                            <button @class(['btn', 'btn-warning' => $posted, 'btn-success' => !$posted]) type="submit">
                                {{ $posted ? __('Unapprove') : ($invoice->status->isApprovedInactive() ? __('Activate') : __('Approve')) }}
                            </button>
                        </form>
                    @else
                        <form method="post" action="{{ route('invoices.change-status', [$invoice, $posted ? 'unapproved' : 'approved']) }}">
                            @csrf
                            <button class="btn btn-outline" type="submit">{{ $posted ? __('Unapprove') : __('Approve') }}</button>
                        </form>
                    @endif
                @endcanany
            @endif
        </div>
    </div>
</x-app-layout>
