<x-app-layout :title="__('Transfer deletion conflicts')">
    <x-card class_body="min-w-0 gap-4 p-4 sm:p-6 lg:p-8">
        <h1 class="card-title flex-wrap">{{ __('Transfer deletion conflicts') }} <bdi dir="ltr">#{{ localizeNumber($transfer->id) }}</bdi></h1>
        <x-show-message-bags />

        @include('warehouses.partials.transfer-conflicts-header', ['transfer' => $transfer])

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
            @endif
        </section>

        <div>
            <a href="{{ route('warehouses.transfer-conflicts', $transfer) }}" class="btn btn-sm btn-primary">
                ← {{ __('Back to All Conflicts') }}
            </a>
        </div>

        @if ($entries->hasPages())
            <div>{{ $entries->links() }}</div>
        @endif
    </x-card>
</x-app-layout>
