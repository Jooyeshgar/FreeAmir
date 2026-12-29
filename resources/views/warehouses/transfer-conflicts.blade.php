<x-app-layout :title="__('Transfer deletion conflicts')">
    <x-card class_body="min-w-0 gap-4 p-4 sm:p-6 lg:p-8">
        <h1 class="card-title flex-wrap">{{ __('Transfer deletion conflicts') }} <bdi dir="ltr">#{{ localizeNumber($transfer->id) }}</bdi></h1>
        <x-show-message-bags />

        @include('warehouses.partials.transfer-conflicts-header', ['transfer' => $transfer])

        @if ($sent->isNotEmpty())
            <x-show-messages type="warning" message="{{ __('Dependent invoices sent to Moadian: :numbers. Their submissions remain registered in Moadian after resolving conflicts in Amir.', ['numbers' => $sent->pluck('number')->implode(', ')]) }}" />
        @endif

        @php
            $sections = [
                'transfers' => ['Warehouse transfers', 'Show All Warehouse Transfers', $transfers],
                'invoices' => ['Invoices', 'Show All Invoices', $invoices],
                'adjustments' => ['Inventory adjustments', 'Show All Inventory Adjustments', $adjustments],
                'costs' => ['Ancillary costs', 'Show All Ancillary Costs', $costs],
            ];
        @endphp

        @foreach ($sections as $type => [$title, $showAllLabel, $entries])
            <section class="overflow-hidden rounded-box border border-base-200">
                <div class="flex flex-wrap items-center gap-2 bg-base-200/50 px-4 py-3">
                    <h2 class="font-bold">{{ __($title) }}</h2>
                    <span class="badge badge-ghost">{{ localizeNumber($entries->total()) }}</span>
                    @if ($entries->isEmpty())
                        <span class="text-sm text-base-content/60">{{ __('No records found.') }}</span>
                    @endif
                </div>
                @if ($entries->isNotEmpty())
                    @include('warehouses.partials.transfer-conflicts-table', [
                        'entries' => $entries,
                        'type' => $type,
                    ])

                    @if ($entries->hasPages())
                        <div class="border-t border-base-200 px-4 py-3 text-center">
                            <a href="{{ route('warehouses.transfer-conflicts.more', ['transfer' => $transfer, 'type' => $type]) }}" class="btn btn-sm btn-primary">
                                {{ __($showAllLabel) }} ({{ localizeNumber($entries->total()) }})
                            </a>
                        </div>
                    @endif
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
