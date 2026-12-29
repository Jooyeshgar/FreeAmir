<div class="overflow-x-auto">
    <table class="table table-sm w-full">
        <thead>
            <tr>
                <th>{{ __('Document Number') }}</th>
                @if ($type === 'transfers')
                    <th>{{ __('Product') }}</th>
                    <th>{{ __('From warehouse') }}</th>
                    <th>{{ __('To warehouse') }}</th>
                    <th>{{ __('Quantity') }}</th>
                @elseif ($type === 'costs')
                    <th>{{ __('Amount') }}</th>
                @else
                    <th>{{ __('Invoice Type') }}</th>
                    <th>{{ __('Warehouse') }}</th>
                @endif
                <th>{{ __('Date') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($entries as $entry)
                <tr class="hover">
                    @if ($type === 'transfers')
                        <td><a class="font-semibold text-primary hover:underline"
                                href="{{ route('warehouses.transfer-history', ['transfer_id' => $entry->id]) }}">{{ localizeNumber($entry->id) }}</a>
                        </td>
                        <td>{{ $entry->product->name }}</td>
                        <td>{{ $entry->fromWarehouse->name }}</td>
                        <td>{{ $entry->toWarehouse->name }}</td>
                        <td>{{ formatNumber($entry->quantity) }}</td>
                        <td class="whitespace-nowrap">{{ formatDate($entry->transferred_at) }}</td>
                    @elseif ($type === 'costs')
                        <td><a class="font-semibold text-primary hover:underline"
                                href="{{ route('invoices.ancillary-costs.show', [$entry->invoice_id, $entry]) }}">{{ formatDocumentNumber($entry->number ?? $entry->id) }}</a>
                        </td>
                        <td>{{ formatNumber($entry->amount) }}</td>
                        <td class="whitespace-nowrap">{{ formatDate($entry->date) }}</td>
                    @else
                        <td><a class="font-semibold text-primary hover:underline"
                                href="{{ $type === 'adjustments' ? route('inventory_adjustment.show', $entry->inventoryAdjustment) : route('invoices.show', [$entry->invoice_type->valueName(), $entry]) }}">{{ formatDocumentNumber($entry->number) }}</a>
                        </td>
                        <td>{{ $entry->invoice_type->label() }}</td>
                        <td>{{ $entry->warehouse?->name ?? '—' }}</td>
                        <td class="whitespace-nowrap">{{ formatDate($entry->date) }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
