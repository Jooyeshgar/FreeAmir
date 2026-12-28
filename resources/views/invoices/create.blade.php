<x-app-layout :title="$isBeginningInventory
    ? __('Create Beginning Inventory')
    : ($isServiceBuy
        ? __('Create') . ' ' . __('Service Buy Invoice')
        : __('Create Invoice'))">
    <div>
        <form action="{{ route('invoices.store', ['invoice_type' => $invoice_type]) }}" method="POST">
            @csrf
            @if ($returnTo = \App\Services\OnboardingService::safeReturnUrl(old('return_to', request('return_to'))))
                <input type="hidden" name="return_to" value="{{ $returnTo }}">
            @endif
            <div class="card-body">
                <h2 class="card-title">
                    @if ($isBeginningInventory)
                        {{ __('Add Beginning Inventory') }}
                    @elseif ($isReturnServiceBuy)
                        {{ __('Add') . ' ' . __('Return Service Buy Invoice') }}
                    @else
                        {{ __('Add') . ' ' . ($isServiceBuy ? __('Service Buy Invoice') : __($invoice_type)) }}
                    @endif
                </h2>
                <x-show-message-bags />
                @if ($returnTo)
                    <div class="alert alert-info alert-soft mb-2 text-xs">
                        <span>{{ __('After saving, you will be redirected back to the previous page.') }}</span>
                    </div>
                @endif
                @include('invoices.partials.number-order-modal')

                @php($invoice = $invoice ?? new \App\Models\Invoice())
                @php($extensionSlot = 'invoice.create.fields')
                @switch($invoice_type)
                    @case('sell')
                        @include('invoices.forms.sell')
                    @break

                    @case('buy')
                        @if ($isServiceBuy)
                            @include('invoices.forms.buy_service')
                        @else
                            @include('invoices.forms.buy')
                        @endif
                    @break

                    @case('beginning_inventory')
                        @include('invoices.forms.beginning_inventory')
                    @break

                    @case('return_sell')
                        @include('invoices.forms.return_sell')
                    @break

                    @case('return_buy')
                        @if ($isReturnServiceBuy)
                            @php($isServiceBuy = true)
                        @endif
                        @include('invoices.forms.return_buy')
                    @break

                    @default
                        <p>{{ __('Invalid invoice type') }}</p>
                @endswitch
            </div>
        </form>
    </div>

    @pushOnce('scripts')
        <script type="module">
            jalaliDatepicker.startWatch({
                'persianDigits': true
            });
        </script>
    @endPushOnce

</x-app-layout>
