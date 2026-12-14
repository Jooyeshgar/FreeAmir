<x-app-layout :title="__('Inventory Adjustment'). ' #' . formatDocumentNumber($invoice->number)">
    <div class="invoice-show card w-full bg-base-100 text-sm shadow-xl lg:text-base">
        <header class="card-header rounded-t-2xl border-b-2 border-primary/20 bg-gradient-to-r from-blue-50 to-indigo-50 px-4 py-3 dark:from-gray-800 dark:to-gray-700 dark:text-white sm:px-5 lg:px-6 lg:py-4">
            <div class="flex flex-wrap items-center gap-1">
                <h1 class="break-words text-lg font-bold text-gray-800 dark:text-white sm:text-xl lg:text-2xl">
                    {{ __('Inventory Adjustment') }} #{{ formatDocumentNumber($invoice->number) }}
                </h1>
                <x-user-guide-link source="warehouse/inventory-adjustments/inventory-adjustments.md" />
            </div>
            <p class="mt-1 text-xs sm:text-end sm:text-sm lg:text-base">
                {{ __('Issued on :date', ['date' => formatDate($invoice->date)]) }}
            </p>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <span @class([
                    'badge badge-sm md:badge-md lg:badge-lg h-auto max-w-full whitespace-normal break-words py-1',
                    'badge-primary' => $invoice->status->isApprovedOrSettled(),
                    'badge-warning' => !$invoice->status->isApprovedOrSettled(),
                ])>{{ $invoice->status->isPending() ? __('Draft') : $invoice->status->label() }}</span>
            </div>
        </header>

        <div class="card-body min-w-0 gap-3 space-y-5 p-4 sm:p-5 lg:space-y-8 lg:p-8">
            <x-show-message-bags />
            @if ($fiscalYearClosed)
                <div class="alert alert-warning shadow-sm">{{ __('This fiscal year is already closed.') }}</div>
            @endif
            @if ($changeStatusValidation->hasErrors() || $changeStatusValidation->hasWarning())
                <x-show-messages :message="$changeStatusValidation->toDetailText()" type="alert" />
            @endif

            <div class="stats w-full border border-indigo-200/60 bg-gradient-to-br from-indigo-50 to-indigo-100 shadow dark:border-indigo-500/20 dark:from-slate-800 dark:to-indigo-950/40 sm:w-fit">
                <div class="stat min-w-0 px-4 py-3 lg:px-6 lg:py-4">
                    <div class="stat-title whitespace-normal text-xs text-indigo-500 dark:text-indigo-300 md:text-sm">
                        {{ __('Grand total') }} ({{ config('amir.currency') ?? __('Rial') }})
                    </div>
                    <div class="stat-value whitespace-normal break-all text-xl tabular-nums text-indigo-600 dark:text-indigo-200 md:text-2xl lg:text-3xl">
                        {{ formatNumber($invoice->amount) }}
                    </div>
                </div>
            </div>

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
                                    <td class="text-end">{{ formatNumber($item->amount) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-base-content/50">{{ __('There are no items on this invoice yet.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="6">
                                    {{ __('Total items: :count', ['count' => localizeNumber($invoice->items->count())]) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            @php
                $posted = $invoice->status->isApprovedOrSettled();
                $ability = $posted ? 'inventory-adjustments.unapprove' : 'inventory-adjustments.approve';
            @endphp
            <div id="adjustment-actions" class="card-actions flex flex-wrap items-center justify-between gap-2">
                <a class="btn btn-sm lg:btn-md btn-ghost" href="{{ route('inventory-adjustments.index') }}">{{ __('Back') }}</a>
                <div class="flex flex-wrap items-center gap-2">
                    @if (!$fiscalYearClosed)
                        @if (!$posted)
                            @canany(['inventory-adjustments.edit', 'inventory-adjustments.*', 'invoices.*'])
                                <a class="btn btn-sm lg:btn-md btn-primary" href="{{ route('inventory-adjustments.edit', $adjustment) }}">{{ __('Edit') }}</a>
                            @endcanany
                        @endif
                        @canany([$ability, 'inventory-adjustments.*', 'invoices.*', 'invoices.change-status'])
                            @if ($changeStatusValidation->hasErrors())
                                @canany(['invoices.conflicts', 'invoices.*'])
                                    <a class="btn btn-sm lg:btn-md btn-accent" href="{{ route('invoices.conflicts', $invoice) }}">{{ __('Fix Conflict') }}</a>
                                @endcanany
                            @elseif (auth()->user()->canAny([$ability, 'inventory-adjustments.*', 'invoices.*']))
                                <form method="post" action="{{ route($ability, $adjustment) }}"
                                    @if ($changeStatusValidation->hasWarning() && !$posted)
                                        onsubmit="return confirm(@js($changeStatusValidation->toText()))"
                                    @endif>
                                    @csrf
                                    <input type="hidden" name="confirm" value="1">
                                    <button @class(['btn btn-sm lg:btn-md', 'btn-warning' => $posted, 'btn-success' => !$posted]) type="submit">
                                        {{ $posted ? __('Unapprove') : ($invoice->status->isApprovedInactive() ? __('Activate') : __('Approve')) }}
                                    </button>
                                </form>
                            @else
                                <form method="post" action="{{ route('invoices.change-status', [$invoice, $posted ? 'unapproved' : 'approved']) }}">
                                    @csrf
                                    <button class="btn btn-sm lg:btn-md btn-outline" type="submit">{{ $posted ? __('Unapprove') : __('Approve') }}</button>
                                </form>
                            @endif
                        @endcanany
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
