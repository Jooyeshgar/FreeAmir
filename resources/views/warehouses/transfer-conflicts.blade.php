<x-app-layout :title="__('Transfer deletion conflicts')">
    <x-show-message-bags />
    <div class="mx-auto max-w-4xl space-y-4 p-4">
        <h1 class="text-xl font-bold">{{ __('Transfer deletion conflicts') }} #{{ localizeNumber($transfer->id) }}</h1>
        <p>{{ $transfer->product->name }} · {{ $transfer->fromWarehouse->name }} ← {{ $transfer->toWarehouse->name }} · {{ formatNumber($transfer->quantity) }}</p>
        @if ($sent->isNotEmpty())
            <x-show-messages type="warning" message="{{ __('Dependent invoices sent to Moadian: :numbers. Their submissions remain registered in Moadian after resolving conflicts in Amir.', ['numbers' => $sent->pluck('number')->implode(', ')]) }}" />
        @endif
        @foreach (['Warehouse transfers' => $transfers, 'Invoices' => $invoices, 'Inventory adjustments' => $adjustments, 'Ancillary costs' => $costs] as $title => $entries)
            <section class="rounded-box bg-base-100 p-4 shadow">
                <h2 class="font-bold">{{ __($title) }} ({{ localizeNumber($entries->count()) }})</h2>
                <ul class="divide-y">
                    @foreach ($entries as $entry)
                        <li class="py-2">
                            @if ($entries === $transfers)
                                <a class="link link-primary" href="{{ route('warehouses.transfer-history', ['transfer_id' => $entry->id]) }}">
                                    #{{ localizeNumber($entry->id) }} · {{ $entry->product->name }} · {{ $entry->fromWarehouse->name }} ← {{ $entry->toWarehouse->name }} · {{ formatNumber($entry->quantity) }}
                                </a>
                            @elseif ($entries === $costs)
                                <a class="link link-primary" href="{{ route('invoices.ancillary-costs.show', [$entry->invoice_id, $entry]) }}">#{{ formatDocumentNumber($entry->number ?? $entry->id) }} · {{ formatDate($entry->date) }}</a>
                            @else
                                <a class="link link-primary" href="{{ $entries === $adjustments ? route('inventory_adjustment.show', $entry->inventoryAdjustment) : route('invoices.show', $entry) }}">{{ $entry->invoice_type->label() }} #{{ formatDocumentNumber($entry->number) }} · {{ formatDate($entry->date) }} · {{ $entry->warehouse?->name }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
        <p>{{ __('Dependent records will be deactivated. Only the original transfer will be deleted.') }}</p>
        <form method="POST" action="{{ route('warehouses.transfer-resolve', $transfer) }}">
            @csrf
            <input type="hidden" name="snapshot" value="{{ $snapshot }}">
            <button class="btn btn-error" @disabled(! $canResolve)>{{ __('Resolve conflicts and delete transfer') }}</button>
            <a class="btn" href="{{ route('warehouses.transfer-history') }}">{{ __('Cancel') }}</a>
        </form>
    </div>
</x-app-layout>
