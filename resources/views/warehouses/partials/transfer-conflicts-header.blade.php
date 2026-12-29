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
