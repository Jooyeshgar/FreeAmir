<div class="flex w-full min-w-0 flex-col items-stretch gap-2 mb-2 lg:flex-row lg:items-start">
    <form action="{{ route('invoices.index', ['invoice_type' => $invoiceType]) }}" method="GET" class="min-w-0 flex-1">
        <div class="hidden">
            @if ($showServiceBuy && request()->boolean('service_buy'))
                <x-input name="service_buy" value="1" />
            @endif
        </div>
        <div class="grid grid-cols-2 gap-2 md:grid-cols-3 lg:flex lg:flex-wrap">
            <div class="min-w-0 [&_.input]:input-sm lg:w-30">
                <x-input name="number" value="{{ request('number') }}" placeholder="{{ __('Invoice Number') }}" />
            </div>
            <div class="col-span-2 min-w-0 [&_.input]:input-sm md:col-span-1 lg:w-70">
                <x-input name="text" value="{{ request('text') }}" placeholder="{{ __('Search by customer name or transaction description') }}" />
            </div>
            <div class="min-w-0 [&_.input]:input-sm lg:w-30">
                <x-date-picker name="start_date" class="w-full" placeholder="{{ __('Start date') }}" value="{{ request('start_date') }}"></x-date-picker>
            </div>
            <div class="min-w-0 [&_.input]:input-sm lg:w-30">
                <x-date-picker name="end_date" class="w-full" placeholder="{{ __('End date') }}" value="{{ request('end_date') }}"></x-date-picker>
            </div>
            <div class="min-w-0">
                <select name="status" id="status" class="select select-sm w-full lg:w-30">
                    <option value="all">{{ __('All Invoices') }}</option>
                    @foreach (\App\Enums\InvoiceStatus::cases() as $status)
                        @if ($isSellWorkflow ? $status->isPending() : ($status->isReadyToApprove() || $status->isPreInvoice() || $status->isRejected()))
                            @continue
                        @endif
                        <option value="{{ $status->valueName() }}" @selected($status->valueName() == request('status'))>
                            {{ $status->label() }}
                        </option>
                    @endforeach
                </select>
            </div>
            @if ($showMoadian)
                <div class="min-w-0">
                    <select name="moadian_status" id="moadian_status" class="select select-sm w-full lg:w-30">
                        <option value="">{{ __('Moadian Status') }}</option>
                        @foreach (\App\Enums\MoadianStatus::cases() as $moadianStatusOption)
                            <option value="{{ $moadianStatusOption->value }}" @selected(request('moadian_status') === $moadianStatusOption->value)>
                                {{ $moadianStatusOption->label() }}</option>
                        @endforeach
                        <option value="not_sent" @selected(request('moadian_status') === 'not_sent')>{{ __('Not sent') }}</option>
                    </select>
                </div>
            @endif
            @if ($showVoided)
                <x-checkbox name="voided" id="voided" :title="__('Voided')" value="1" :checked="request('voided') == '1'" />
            @endif
            <x-checkbox name="bookmarked" id="bookmarked" :title="__('Bookmarked invoices')" value="1" :checked="request()->boolean('bookmarked')" />
            <x-extension-slot slot="invoice.index.filters" />
            <div>
                <button type="submit" class="btn btn-sm btn-neutral">{{ __('Search') }}</button>
            </div>
        </div>
    </form>
    <div class="shrink-0 self-end">
        <x-export-delivery-choice id="invoices-export-delivery" export="invoices_csv" :filters="['invoice_type' => $invoiceType] + request()->except('page')" />
    </div>
</div>
