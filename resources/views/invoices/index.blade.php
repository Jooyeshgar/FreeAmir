<x-app-layout :title="__('Invoices')">
    <x-show-message-bags />
    <div class="card bg-base-100 shadow-xl">
        <div class="card-body">
            @switch(request()->route('invoice_type'))
                @case('sell')
                    @include('invoices.index.sell')
                @break

                @case('buy')
                    @include('invoices.index.buy')
                @break

                @case('beginning_inventory')
                    @include('invoices.index.beginning_inventory')
                @break

                @case('return_sell')
                    @include('invoices.index.return_sell')
                @break

                @case('return_buy')
                    @include('invoices.index.return_buy')
                @break

                @case('void')
                    @include('invoices.index.void')
                @break

                @default
                    <x-show-messages message="{{ __('Please select invoice type to show invoices') }}" type="info" />
            @endswitch
        </div>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.change-status-form').forEach(form => {
                form.addEventListener('submit', function(e) {
                    e.preventDefault();
                    if (confirm(this.dataset.confirmMessage)) {
                        this.submit();
                    }
                });
            });
            document.querySelectorAll('.delete-invoice-with-payments').forEach(form => {
                form.addEventListener('submit', function(e) {
                    if (!confirm('{{ __('Deleting this invoice also deletes its payments and accounting documents. Confirm to proceed.') }}')) {
                        e.preventDefault();
                        return;
                    }

                    const confirmation = document.createElement('input');
                    confirmation.type = 'hidden';
                    confirmation.name = 'confirm';
                    confirmation.value = '1';
                    this.appendChild(confirmation);
                });
            });
        });
    </script>
</x-app-layout>
