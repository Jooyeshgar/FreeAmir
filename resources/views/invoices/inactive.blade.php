<x-app-layout :title="__('Approve Inactive')">
    <x-show-message-bags />

    @php $fiscalYearClosed = \App\Models\FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false; @endphp
    @if ($fiscalYearClosed)
        <div class="alert alert-warning mb-4">
            <span>{{ __('This fiscal year is already closed.') }} {{ __('Invoice and settlement operations are read-only.') }}</span>
        </div>
    @endif

    <div class="card bg-base-100 shadow-xl">
        <div class="card-body p-4 sm:p-6">
            <form method="POST" action="{{ route('invoices.inactive.approve') }}">
                @csrf
                <div class="overflow-x-auto">
                <table class="table mt-2 min-w-[42rem] w-full">
                    <thead>
                        <tr>
                            <th>{{ __('Type') }}</th>
                            <th>{{ __('Invoice Number') }}</th>
                            <th>{{ __('Customer') }}</th>
                            <th>{{ __('Date') }}</th>
                            <th>{{ __('Price') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invoices as $invoice)
                            <tr>
                                <td>{{ __('Invoice') }} {{ $invoice->invoice_type->label() }}</td>
                                <td>
                                    <a href="{{ route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]) }}" class="text-primary link link-hover">
                                        {{ formatDocumentNumber($invoice->number) }}
                                    </a>
                                </td>
                                <td>
                                    @if ($invoice->customer)
                                        <a href="{{ route('customers.show', $invoice->customer) }}" class="text-primary link link-hover">
                                            {{ $invoice->customer->name }}
                                        </a>
                                    @endif
                                </td>
                                <td>{{ $invoice->date ? formatDate($invoice->date) : '' }}</td>
                                <td>{{ formatNumber($invoice->amount - $invoice->subtraction) }}</td>
                            </tr>
                            @foreach ($invoice->ancillaryCosts as $ancillaryCost)
                                <tr class="bg-gray-50">
                                    <td class="{{ isset($invoice->allowedAncillaryCostsToResolve) && !$invoice->allowedAncillaryCostsToResolve ? 'text-red-600' : '' }}"
                                        title="{{ !empty($invoice->allowedAncillaryCostsToResolveReason) ? $invoice->allowedAncillaryCostsToResolveReason : '' }}">
                                        {{ $ancillaryCost->type->label() }}
                                    </td>
                                    <td>
                                        <a href="{{ route('invoices.show', [$ancillaryCost->invoice->invoice_type->valueName(), $ancillaryCost->invoice]) }}" class="text-primary link link-hover">
                                            {{ formatDocumentNumber($ancillaryCost->invoice->number) }}</a>
                                    </td>
                                    <td>
                                        @if ($ancillaryCost->customer)
                                            <a href="{{ route('customers.show', $ancillaryCost->customer) }}" class="text-primary link link-hover">
                                                {{ $ancillaryCost->customer->name }}
                                            </a>
                                        @endif
                                    </td>
                                    <td>{{ $ancillaryCost->date ? formatDate($ancillaryCost->date) : '' }}</td>
                                    <td>{{ formatNumber($ancillaryCost->amount - $ancillaryCost->subtraction) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
                </div>

                @if ($transfers->isNotEmpty())
                    <input type="hidden" name="transfer_ids" value="{{ $transfers->implode('id', ',') }}">
                    <div class="mt-4 overflow-x-auto">
                        <table class="table">
                            <caption class="text-start font-bold">{{ __('Warehouse transfers') }} ({{ localizeNumber($transfers->count()) }})</caption>
                            <thead>
                                <tr>
                                    <th>{{ __('Product') }}</th>
                                    <th>{{ __('Quantity') }}</th>
                                    <th>{{ __('From warehouse') }}</th>
                                    <th>{{ __('To warehouse') }}</th>
                                    <th>{{ __('Date') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($transfers as $transfer)
                                    <tr>
                                        <td>{{ $transfer->product->name }}</td>
                                        <td>{{ formatNumber($transfer->quantity) }}</td>
                                        <td>{{ $transfer->fromWarehouse->name }}</td>
                                        <td>{{ $transfer->toWarehouse->name }}</td>
                                        <td>{{ formatDate($transfer->transferred_at) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <div class="flex justify-end mt-4 gap-3">
                    <button type="submit" class="btn btn-primary btn-sm gap-2 {{ $fiscalYearClosed ? 'btn-disabled cursor-not-allowed' : '' }}"
                        @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : '' }}">
                        <span id="toggle-text">{{ __('Approve All') }}</span>
                    </button>
                    @if (session('confirm_inventory_adjustments'))
                        <button type="submit" name="confirm_inventory_adjustments" value="1" class="btn btn-warning btn-sm" @disabled($fiscalYearClosed)>
                            {{ __('Confirm and approve all') }}
                        </button>
                    @endif

                </div>

                @if ($invoices->hasPages())
                    <div class="mt-4">
                        {{ $invoices->withQueryString()->links() }}
                    </div>
                @endif
            </form>
        </div>
    </div>

</x-app-layout>
