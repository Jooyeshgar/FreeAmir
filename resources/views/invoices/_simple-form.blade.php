{{-- One-page summary sheet shared by the print page and the PDF. Expects $invoice. --}}
<div class="draft-invoice">
    <div class="invoice-meta">
        <div>{{ __('Invoice Number') }}: {{ formatDocumentNumber($invoice->number ?? $invoice->id) }}</div>
        <div>{{ __('Date') }}: {{ formatDate($invoice->date ?? $invoice->created_at) }}</div>
    </div>

    <div class="invoice-title">
        {{ $invoice->invoice_type->isBeginningInventory() ? __('Beginning Inventory') : __('Pre Invoice') . ' ' . $invoice->invoice_type->label() }}
    </div>

    <table class="customer-details">
        <tr>
            <td class="customer-column">
                <div>
                    <span>{{ __('Name') }} {{ __('Customer') }}:</span>
                    <span>{{ $invoice->customer?->name ?? __('Beginning Inventory') }}</span>
                </div>
                <div>
                    <span>{{ __('Address') }}:</span>
                    <span class="address">{{ $invoice->customer?->address }}</span>
                </div>
            </td>
            <td class="customer-column">
                <div>
                    @if ($invoice->customer?->mobile)
                        <span>{{ __('Mobile') }}:</span>
                        <span>{{ localizeNumber($invoice->customer?->mobile) }}</span>
                    @elseif ($invoice->customer?->phone)
                        <span>{{ __('Phone') }}:</span>
                        <span>{{ localizeNumber($invoice->customer?->phone) }}</span>
                    @else
                        <span>{{ __('Phone') }}:</span>
                        <span>-</span>
                    @endif
                </div>
                <div>
                    <span>{{ __('Postal Code') }}:</span>
                    <span>{{ localizeNumber($invoice->customer?->postal_code) }}</span>
                </div>
            </td>
        </tr>
    </table>

    <table class="invoice-items">
        <thead>
            <tr>
                <th class="index-column">{{ __('Index') }}</th>
                <th>{{ __('Product Name') }}</th>
                <th>{{ __('Quantity') }}</th>
                <th>{{ __('Unit Price') }}</th>
                <th>{{ __('OFF') }}</th>
                <th>{{ __('VAT') }}</th>
                <th>{{ __('Total Price') }}</th>
            </tr>
        </thead>
        <tbody>
            @php
                $index = 1;
            @endphp
            @foreach ($invoice->items as $item)
                <tr>
                    <td>{{ localizeNumber($index++) }}</td>
                    <td class="item-name">{{ $item->itemable?->name ?? __('Removed product/service') }}
                    </td>
                    <td>{{ formatNumber($item->quantity) }}</td>
                    <td>{{ formatNumber($item->unit_price) }}</td>
                    <td>{{ formatNumber($item->discount) }}</td>
                    <td>{{ formatNumber($item->vat) }}</td>
                    <td>{{ formatNumber($item->amount) }}</td>
                </tr>
            @endforeach
            @for (; $index < 6; $index++)
                <tr class="empty-row">
                    <td>{{ localizeNumber($index) }}</td>
                    <td> </td>
                    <td> </td>
                    <td> </td>
                    <td> </td>
                    <td> </td>
                    <td> </td>
                </tr>
            @endfor
            <tr class="total-row">
                <td class="total-label" colspan="6">{{ __('Total Sum') }}:
                    {{ App\Helpers\NumberToWordHelper::convert($invoice->amount) }}
                    {{ __(config('amir.currency') ?? 'Rial') }}
                </td>
                <td>{{ formatNumber($invoice->amount) }}</td>
            </tr>
        </tbody>
    </table>
</div>
