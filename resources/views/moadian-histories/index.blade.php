<x-app-layout :title="__('Moadian Histories')">
    <div class="card bg-base-100">
        <div class="card-body">
            <h2 class="card-title flex-wrap">
                @if(isset($invoice))
                    {{ __('Moadian Histories') }}
                    <a href="{{ route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]) }}" class="link-hover">
                        {{ __('Invoice') . ' ' . $invoice->invoice_type->label() . ' #' . formatDocumentNumber($invoice->number ?? $invoice->id) }}
                    </a>
                @else
                    {{ __('Moadian Histories') }}
                @endif
                <x-user-guide-link source="invoices/sells/moadian-histories/how-to-use-moadian.md" />
            </h2>

            <x-show-message-bags />
            <div>
                <form method="GET" action="{{ route('invoices.moadian-histories.index') }}" class="flex flex-wrap items-end gap-4">
                    <div>
                        <label for="status" class="label text-sm">{{ __('Status') }}</label>
                        <select name="status" id="status" class="select select-sm w-full">
                            <option value="">{{ __('All') }}</option>
                            <option value="SUCCESS" {{ request('status') == 'SUCCESS' ? 'selected' : '' }}>{{ __('SUCCESS') }}</option>
                            <option value="FAILED" {{ request('status') == 'FAILED' ? 'selected' : '' }}>{{ __('FAILED') }}</option>
                        </select>
                    </div>

                    <x-text-input input_name="invoice_number" id_input="invoice_number" title="{{ __('Invoice Number') }}" input_class="input-sm" input_value="{{ request('invoice_number') }}" placeholder="{{ __('Invoice Number') }}" label_text_class="text-gray-500 text-nowrap" />

                    <div class="[&_.input]:input-sm">
                        <label for="date" class="label text-sm">{{ __('Date') }}</label>
                        <x-date-picker name="date" id="date" value="{{ request('date') }}" class="mt-1 block w-full" placeholder="{{ __('Date') }}" />
                    </div>

                    <div class="flex flex-nowrap gap-2">
                        <button type="submit" class="btn btn-sm btn-primary">{{ __('Filter') }}</button>
                        <a href="{{ route('invoices.moadian-histories.index') }}" class="btn btn-sm">{{ __('Clear') }}</a>
                    </div>
                </form>
            </div>

            <div class="overflow-x-auto">
                <table class="table min-w-[48rem] w-full">
                    <thead>
                        <tr>
                            @if(!isset($invoice))
                                <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('Invoice Number') }}</th>
                            @endif
                            <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('Status') }}</th>
                            <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('Reference Number') }}</th>
                            <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('UID') }}</th>
                            <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('Tax ID') }}</th>
                            <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('Date') }}</th>
                            <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('Details') }}</th>
                            <th scope="col" class="px-2 py-2 text-xs text-gray-500">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="text-center">
                        @forelse ($moadianHistories as $history)
                            @php
                                $status = isset($history->data['status']) ? Str::upper($history->data['status']) : 'UNKNOWN';
                                $fiscalYearClosed = $history->invoice?->fiscalYear?->isClosed() ?? false;
                                $isLatest = in_array($history->id, $latestHistoryIds, true);
                            @endphp
                            <tr>
                                @if(!isset($invoice))
                                <td class="text-gray-500">
                                    @if ($history->invoice)
                                        <a class="link" href="{{ route('invoices.show', [$history->invoice->invoice_type->valueName(), $history->invoice]) }}">{{ formatDocumentNumber($history->invoice->number) }}</a>
                                    @endif
                                </td>
                                @endif
                                <td>
                                    <span class="whitespace-nowrap
                                        {{ $status === 'SUCCESS' ? 'bg-green-100 text-green-500' : ($status === 'FAILED' ? 'bg-red-100 text-red-500' : 'bg-yellow-100 text-yellow-500') }}">
                                        {{ __($status) }}
                                    </span>
                                </td>
                                <td class="text-gray-500">{{ $history->data['referenceNumber'] ?? '-' }}</td>
                                <td class="text-gray-500">{{ $history->data['uid'] ?? '-' }}</td>
                                <td class="text-gray-500">{{ $status === 'SUCCESS' ? $history->invoice?->taxID : '-' }}</td>
                                <td class="text-gray-500">{{ localizeNumber($history->created_at->format('Y/m/d H:i')) }}</td>
                                <td>@include('moadian-histories._details', ['history' => $history])</td>
                                <td>
                                    <div class="flex items-center justify-center gap-2 py-2">
                                        @if($isLatest)
                                            @if($history->invoice?->moadianReferenceNumber() || ($history->data['submissionPending'] ?? false))
                                                @can('invoices.moadian-check-status')
                                                    <form method="POST" action="{{ route('invoices.moadian-check-status', $history->invoice_id) }}">
                                                        @csrf
                                                        <button type="submit" class="btn btn-xs btn-info {{ $fiscalYearClosed ? 'btn-disabled' : '' }}" @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : '' }}">{{ __('Check Status') }}</button>
                                                    </form>
                                                @endcan
                                            @endif
                                            @if($status === 'FAILED')
                                                @can('invoices.send-moadian')
                                                    <form method="POST" action="{{ route('invoices.send-moadian', $history->invoice_id) }}">
                                                        @csrf
                                                        <button type="submit" class="btn btn-xs btn-info {{ $fiscalYearClosed ? 'btn-disabled' : '' }}" @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : '' }}">{{ __('Send Again') }}</button>
                                                    </form>
                                                @endcan
                                            @elseif($status === 'SUCCESS')
                                                <button class="btn btn-xs btn-disabled">{{ __('Sent') }}</button>
                                            @endif
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ isset($invoice) ? 7 : 8 }}" class="text-center text-gray-500 p-3">{{ __('No moadian histories found.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(isset($invoice))
                <div class="card-actions justify-end">
                    <a href="{{ route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]) }}" class="btn btn-ghost gap-2">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                        </svg>
                        {{ __('Back') }}
                    </a>
                </div>
            @endif

            <div class="border-gray-200">
                {{ $moadianHistories->links() }}
            </div>
        </div>
    </div>
</x-app-layout>
