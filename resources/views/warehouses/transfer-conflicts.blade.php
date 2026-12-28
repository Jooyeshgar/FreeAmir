<x-app-layout :title="__('Transfer deletion conflicts')">
    <x-card class_body="min-w-0 gap-4 p-4 sm:p-6 lg:p-8">
        <h1 class="card-title flex-wrap">{{ __('Transfer deletion conflicts') }} <bdi dir="ltr">#{{ localizeNumber($transfer->id) }}</bdi></h1>
        <x-show-message-bags />

        <dl class="grid gap-3 rounded-box bg-base-200 p-4 sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <dt class="text-sm text-base-content/65">{{ __('Product') }}</dt>
                <dd class="font-semibold">{{ $transfer->product->name }}</dd>
            </div>
            <div>
                <dt class="text-sm text-base-content/65">{{ __('From warehouse') }}</dt>
                <dd class="font-semibold">{{ $transfer->fromWarehouse->name }}</dd>
            </div>
            <div>
                <dt class="text-sm text-base-content/65">{{ __('To warehouse') }}</dt>
                <dd class="font-semibold">{{ $transfer->toWarehouse->name }}</dd>
            </div>
            <div>
                <dt class="text-sm text-base-content/65">{{ __('Quantity') }}</dt>
                <dd class="font-semibold">{{ formatNumber($transfer->quantity) }}</dd>
            </div>
        </dl>

        @if ($sent->isNotEmpty())
            <x-show-messages type="warning" message="{{ __('Dependent invoices sent to Moadian: :numbers. Their submissions remain registered in Moadian after resolving conflicts in Amir.', ['numbers' => $sent->pluck('number')->implode(', ')]) }}" />
        @endif

        @foreach (['Warehouse transfers' => $transfers, 'Invoices' => $invoices, 'Inventory adjustments' => $adjustments, 'Ancillary costs' => $costs] as $title => $entries)
            <section class="overflow-hidden rounded-box border border-base-200">
                <div class="flex flex-wrap items-center gap-2 bg-base-200/50 px-4 py-3">
                    <h2 class="font-bold">{{ __($title) }}</h2>
                    <span class="badge badge-ghost">{{ localizeNumber($entries->count()) }}</span>
                    @if ($entries->isEmpty())
                        <span class="text-sm text-base-content/60">{{ __('No records found.') }}</span>
                    @endif
                </div>
                @if ($entries->isNotEmpty())
                    <div class="overflow-x-auto">
                        <table class="table table-sm w-full">
                            <thead>
                                <tr>
                                    <th>{{ __('Document Number') }}</th>
                                    @if ($entries === $transfers)
                                        <th>{{ __('Product') }}</th>
                                        <th>{{ __('From warehouse') }}</th>
                                        <th>{{ __('To warehouse') }}</th>
                                        <th>{{ __('Quantity') }}</th>
                                    @elseif ($entries === $costs)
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
                                        @if ($entries === $transfers)
                                            <td><a class="font-semibold text-primary hover:underline" href="{{ route('warehouses.transfer-history', ['transfer_id' => $entry->id]) }}">{{ localizeNumber($entry->id) }}</a></td>
                                            <td>{{ $entry->product->name }}</td>
                                            <td>{{ $entry->fromWarehouse->name }}</td>
                                            <td>{{ $entry->toWarehouse->name }}</td>
                                            <td>{{ formatNumber($entry->quantity) }}</td>
                                            <td class="whitespace-nowrap">{{ formatDate($entry->transferred_at) }}</td>
                                        @elseif ($entries === $costs)
                                            <td><a class="font-semibold text-primary hover:underline" href="{{ route('invoices.ancillary-costs.show', [$entry->invoice_id, $entry]) }}">{{ formatDocumentNumber($entry->number ?? $entry->id) }}</a></td>
                                            <td>{{ formatNumber($entry->amount) }}</td>
                                            <td class="whitespace-nowrap">{{ formatDate($entry->date) }}</td>
                                        @else
                                            <td><a class="font-semibold text-primary hover:underline" href="{{ $entries === $adjustments ? route('inventory_adjustment.show', $entry->inventoryAdjustment) : route('invoices.show', [$entry->invoice_type->valueName(), $entry]) }}">{{ formatDocumentNumber($entry->number) }}</a></td>
                                            <td>{{ $entry->invoice_type->label() }}</td>
                                            <td>{{ $entry->warehouse?->name ?? '—' }}</td>
                                            <td class="whitespace-nowrap">{{ formatDate($entry->date) }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endforeach

        <x-show-messages type="warning" :message="__('Dependent records will be deactivated. Only the original transfer will be deleted.')" />
        <form method="POST" action="{{ route('warehouses.transfer-resolve', $transfer) }}" class="flex flex-wrap items-center justify-between gap-2">
            @csrf
            <input type="hidden" name="snapshot" value="{{ $snapshot }}">
            <a class="btn btn-outline" href="{{ route('warehouses.transfer-history') }}">{{ __('Back') }}</a>
            <button class="btn btn-error" @disabled(! $canResolve)>{{ __('Resolve conflicts and delete transfer') }}</button>
        </form>
    </x-card>
</x-app-layout>
