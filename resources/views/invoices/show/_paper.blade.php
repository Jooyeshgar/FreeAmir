@php
    $company = $invoice->fiscalYear?->company;
    $customer = $invoice->customer;
    $currency = __(config('amir.currency') ?? 'Rial');
    $localize = fn ($value) => filled($value) ? localizeNumber($value) : '—';

    $companyParty = [
        'name' => $company?->name,
        'address' => $company?->address,
        'details' => [
            __('Economic code') => $localize($company?->economical_code),
            __('National ID number') => $localize($company?->national_code),
            __('Postal code') => $localize($company?->postal_code),
            __('Phone') => $localize($company?->phone_number),
        ],
    ];
    $customerParty = [
        'name' => $customer?->name,
        'address' => $customer?->address,
        'url' => $customer && auth()->user()->can('customers.show') ? route('customers.show', $customer) : null,
        'details' => [
            __('Economic code') => $localize($customer?->ecnmcs_code),
            __('National ID number') => $localize($customer?->personal_code),
            __('Postal code') => $localize($customer?->postal_code),
            __('Phone') => $localize($customer?->phone),
            __('Mobile') => $localize($customer?->mobile),
        ],
    ];
    $companyIsBuyer = in_array($invoice->invoice_type, [App\Enums\InvoiceType::BUY, App\Enums\InvoiceType::RETURN_BUY], true);
    $parties = [
        __('Seller details') => $companyIsBuyer ? $customerParty : $companyParty,
        __('Buyer details') => $companyIsBuyer ? $companyParty : $customerParty,
    ];

    $subtotal = $invoice->items->sum(fn ($item) => ($item->quantity ?? 0) * ($item->unit_price ?? 0));
    $discountTotal = $invoice->items->sum(fn ($item) => $item->discount ?? 0);
    $vatTotal = $invoice->items->sum(fn ($item) => $item->vat ?? 0);
@endphp

<article class="overflow-hidden rounded border border-base-content/60 bg-base-100 text-sm" data-invoice-paper>
    <div class="grid items-center gap-4 border-b border-base-content/60 p-4 sm:grid-cols-[minmax(9rem,1fr)_auto_minmax(9rem,1fr)] lg:py-5">
        <div class="hidden sm:block">
            @if ($company?->logo && Illuminate\Support\Facades\Storage::disk('public')->exists($company->logo))
                <img src="{{ Illuminate\Support\Facades\Storage::disk('public')->url($company->logo) }}" alt="{{ $company->name }}" class="size-16 object-contain">
            @endif
        </div>
        <h3 class="text-center text-lg font-bold text-gray-800 dark:text-white lg:text-xl">{{ $invoice->invoice_type->formTitle(! $invoice->status->isApproved()) }}</h3>
        <dl class="space-y-1 sm:justify-self-end">
            <div class="flex gap-1.5">
                <dt class="text-base-content/70">{{ __('Invoice Number') }}:</dt>
                <dd class="font-medium">{{ formatDocumentNumber($invoice->number ?? $invoice->id) }}</dd>
            </div>
            <div class="flex gap-1.5">
                <dt class="text-base-content/70">{{ __('Date') }}:</dt>
                <dd class="font-medium">{{ $invoice->date ? formatDate($invoice->date) : __('Unknown') }}</dd>
            </div>
        </dl>
    </div>

    @foreach ($parties as $heading => $party)
        <section class="border-b border-base-content/60">
            <h4 class="border-b border-base-300 bg-base-200 px-4 py-1.5 text-center text-sm font-bold dark:text-slate-200">{{ $heading }}</h4>
            @if ($party['name'])
                <div class="grid gap-x-8 gap-y-2 px-4 py-3.5 leading-relaxed md:grid-cols-[2fr_3fr]">
                    <div class="min-w-0 break-words">
                        <p class="text-base font-bold text-gray-800 dark:text-white">
                            @if ($party['url'] ?? null)
                                <a class="link link-hover text-blue-700 dark:text-sky-300" href="{{ $party['url'] }}">{{ $party['name'] }}</a>
                            @else
                                {{ $party['name'] }}
                            @endif
                        </p>
                        <p class="text-gray-700 dark:text-slate-100">{{ $party['address'] ?: '—' }}</p>
                    </div>
                    <dl class="grid min-w-0 gap-x-6 sm:grid-cols-2">
                        @foreach ($party['details'] as $term => $value)
                            <div class="flex min-w-0 flex-wrap gap-x-1.5">
                                <dt class="text-base-content/70">{{ $term }}:</dt>
                                <dd class="font-medium"><bdi>{{ $value }}</bdi></dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @else
                <p class="px-4 py-3.5 text-base-content/70">{{ $party === $customerParty ? __('No customer is attached to this invoice.') : '—' }}</p>
            @endif
        </section>
    @endforeach

    <p class="px-4 py-2 text-end text-xs text-base-content/70">{{ __('All amounts are in :currency', ['currency' => $currency]) }}</p>
    <div class="overflow-x-auto">
        <table class="table table-sm w-full min-w-3xl [&_:is(th,td)]:border-base-300 [&_:is(th,td):not(:last-child)]:border-e">
            <thead class="border-y border-base-content/60 bg-base-200 text-base-content">
                <tr>
                    <th class="w-12 text-center">{{ __('Row') }}</th>
                    <th class="text-center">{{ __('Product code') }}</th>
                    <th>{{ $invoice->invoice_type === App\Enums\InvoiceType::BUY ? __('Product') : __('Product/Service') }}</th>
                    <th class="text-center">{{ __('Quantity') }}</th>
                    <th class="text-center">{{ __('Unit price') }}</th>
                    <th class="text-center">{{ __('Discount') }}</th>
                    <th class="text-center">{{ __('VAT') }}</th>
                    <th class="text-center">{{ __('Total') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($invoice->items as $item)
                    <tr class="border-b border-base-300">
                        <td class="text-center">{{ localizeNumber($loop->iteration) }}</td>
                        <td class="text-center">{{ $localize($item->itemable?->code) }}</td>
                        <td>
                            @if ($item->itemable)
                                <a href="{{ route($item->itemable instanceof App\Models\Product ? 'products.show' : 'services.show', $item->itemable) }}"
                                    class="link link-hover link-primary font-medium">{{ $item->itemable->name }}</a>
                            @else
                                <span class="text-base-content/70">{{ __('Removed product/service') }}</span>
                            @endif
                            @if ($item->description)
                                <p class="mt-0.5 text-xs text-base-content/70">{{ $item->description }}</p>
                            @endif
                        </td>
                        <td class="text-end">{{ formatNumber($item->quantity ?? 0) }}</td>
                        <td class="text-end">{{ formatNumber($item->unit_price ?? 0) }}</td>
                        <td class="text-end">{{ formatNumber($item->discount ?? 0) }}</td>
                        <td class="text-end">{{ formatNumber($item->vat ?? 0) }}</td>
                        <td class="text-end font-bold">{{ formatNumber(($item->quantity ?? 0) * ($item->unit_price ?? 0) - ($item->discount ?? 0) + ($item->vat ?? 0)) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="py-6 text-center text-base-content/70">{{ __('There are no items on this invoice yet.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="grid gap-6 p-4 md:grid-cols-2 lg:py-5">
        <div class="min-w-0 space-y-4 leading-relaxed">
            <div>
                <h4 class="text-base-content/70">{{ __('Amount in words') }}</h4>
                <p class="text-base font-bold">{{ App\Helpers\NumberToWordHelper::convert($invoice->amount ?? 0) }} {{ $currency }}</p>
            </div>
            @if ($invoice->description)
                <div>
                    <h4 class="text-base-content/70">{{ __('Notes') }}</h4>
                    <p class="whitespace-pre-line break-words">{{ $invoice->description }}</p>
                </div>
            @endif
        </div>
        <dl class="min-w-0 divide-y divide-base-300 [&>div]:flex [&>div]:justify-between [&>div]:gap-4 [&>div]:py-2">
            <div><dt class="text-base-content/70">{{ __('Subtotal') }}</dt><dd>{{ formatNumber($subtotal) }}</dd></div>
            <div><dt class="text-base-content/70">{{ __('Discount') }}</dt><dd>{{ formatNumber($discountTotal) }}</dd></div>
            <div><dt class="text-base-content/70">{{ __('Amount after discount') }}</dt><dd>{{ formatNumber($subtotal - $discountTotal) }}</dd></div>
            <div><dt class="text-base-content/70">{{ __('VAT') }}</dt><dd>{{ formatNumber($vatTotal) }}</dd></div>
            <div class="flex-wrap items-baseline font-bold">
                <dt>{{ __('Payable amount') }}</dt>
                <dd class="text-xl lg:text-2xl">{{ formatNumber($invoice->amount ?? 0) }}</dd>
            </div>
        </dl>
    </div>
</article>
