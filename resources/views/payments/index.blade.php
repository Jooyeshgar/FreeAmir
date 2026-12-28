<x-app-layout :title="__('Payments')">
    <x-show-message-bags />

    <div class="flex flex-col items-start justify-between gap-4 px-1 pb-5 md:flex-row md:items-center">
        <div class="flex items-center gap-2">
            <h1 class="text-xl font-bold text-base-content">{{ __('Payments') }}</h1>
            <x-user-guide-link source="invoices/payments/payments.md" />
        </div>

        @can('cheques.index')
            <a class="btn btn-sm btn-outline" href="{{ route('cheques.index') }}">{{ __('Cheque Management') }}</a>
        @endcan
    </div>

    <div class="card bg-base-100 shadow-xl">
        <div class="card-body p-0">
            <div class="flex flex-wrap items-center gap-3 border-b border-base-200 px-4 py-4 md:px-5">
                <span class="badge badge-ghost">
                    {{ localizeNumber($entries->total()) }} {{ __('records') }}
                </span>
            </div>

            @if ($entries->count())
                <div class="overflow-x-auto">
                    <table class="table min-w-[72rem] w-full [&_th]:p-2 [&_td]:p-2">
                        <thead>
                            <tr>
                                <th>{{ __('Date') }}</th>
                                <th>{{ __('Type') }}</th>
                                <th>{{ __('Invoice') }}</th>
                                <th>{{ __('Customer / Supplier') }}</th>
                                <th class="text-right">{{ __('Amount') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th>{{ __('Doc Number') }}</th>
                                <th>{{ __('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($entries as $entry)
                                @php
                                    $item = $entry['item'];
                                    $isPayment = $entry['type'] === 'payment';
                                    $customer = $isPayment ? ($item->invoice?->customer ?? $item->payer) : $item->customer;
                                    $status = $isPayment ? ($item->cheque?->status ?? $item->status) : $item->status;
                                @endphp
                                <tr>
                                    @if ($isPayment)
                                        <td>{{ $item->date ? formatDate($item->date) : '—' }}</td>
                                        <td>
                                            {{ $item->cheque_id ? __('Cheque payment') : __('Invoice payment') }}
                                        </td>
                                        <td>
                                            @if ($item->invoice && auth()->user()->can('invoices.show'))
                                                <a class="link link-primary" href="{{ route('invoices.show', [$item->invoice->invoice_type->valueName(), $item->invoice]) }}">
                                                    {{ $item->invoice->invoice_type->label() }} #{{ localizeNumber($item->invoice->number ?? $item->invoice->id) }}
                                                </a>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    @else
                                        <td>{{ formatDate($item->write_date) }}</td>
                                        <td>{{ __('Independent cheque') }}</td>
                                        <td>—</td>
                                    @endif
                                    <td>
                                        @if ($customer && auth()->user()->can('customers.show'))
                                            <a class="link link-primary" href="{{ route('customers.show', $customer) }}">{{ $customer->name }}</a>
                                        @else
                                            {{ $customer?->name ?? '—' }}
                                        @endif
                                    </td>
                                    <td class="text-right">{{ formatNumber((float) $item->amount) }}</td>
                                    <td>
                                        <span class="badge badge-sm badge-soft whitespace-nowrap badge-{{ $status->color() }}">{{ $status->label() }}</span>
                                    </td>
                                    <td class="whitespace-nowrap">
                                        @if ($isPayment)
                                            @if ($item->document)
                                                @can('documents.show')
                                                    <a class="link" href="{{ route('documents.show', $item->document) }}">{{ formatDocumentNumber($item->document->number) }}</a>
                                                @else
                                                    {{ formatDocumentNumber($item->document->number) }}
                                                @endcan
                                            @else
                                                <span class="badge badge-sm badge-ghost whitespace-nowrap">{{ __('No accounting document') }}</span>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    @if ($isPayment)
                                        <td>
                                            @if ($item->cheque)
                                                @can('cheques.show')
                                                    <a class="btn btn-sm whitespace-nowrap btn-outline" href="{{ route('cheques.show', $item->cheque) }}">{{ __('Manage in Cheques') }}</a>
                                                @else
                                                    {{ __('Manage in Cheques') }}
                                                @endcan
                                            @elseif (auth()->user()->can('payments.change-status'))
                                                <div class="flex flex-nowrap gap-2">
                                                    @if ($item->status === \App\Enums\PaymentStatus::APPROVED)
                                                        <form method="POST" action="{{ route('payments.change-status', [$item, 'unapprove']) }}"
                                                            onsubmit='return confirm(@js(__('Unapprove this payment? Its record will remain without an active accounting document.')))' class="m-0">
                                                            @csrf
                                                            <input type="hidden" name="return_to" value="payments">
                                                            <button class="btn btn-sm whitespace-nowrap btn-warning" @disabled($fiscalYearClosed)>{{ __('Unapprove') }}</button>
                                                        </form>
                                                    @else
                                                        <form method="POST" action="{{ route('payments.change-status', [$item, 'approve']) }}" class="m-0">
                                                            @csrf
                                                            <input type="hidden" name="return_to" value="payments">
                                                            <button class="btn btn-sm whitespace-nowrap btn-success" @disabled($fiscalYearClosed)>{{ __('Approve') }}</button>
                                                        </form>
                                                        @if ($item->status === \App\Enums\PaymentStatus::PENDING)
                                                            <form method="POST" action="{{ route('payments.change-status', [$item, 'reject']) }}"
                                                                onsubmit='return confirm(@js(__('Reject this payment? Its record will remain and will not count toward the paid amount.')))' class="m-0">
                                                                @csrf
                                                                <input type="hidden" name="return_to" value="payments">
                                                                <button class="btn btn-sm whitespace-nowrap btn-outline btn-error" @disabled($fiscalYearClosed)>{{ __('Reject') }}</button>
                                                            </form>
                                                        @endif
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                    @else
                                        <td>
                                            @can('cheques.show')
                                                <a class="btn btn-sm whitespace-nowrap btn-outline" href="{{ route('cheques.show', $item) }}">{{ __('Manage in Cheques') }}</a>
                                            @else
                                                {{ __('Manage in Cheques') }}
                                            @endcan
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="flex flex-col items-center justify-center py-16 text-base-content/35">
                    <p class="text-base font-medium">{{ __('No payments found.') }}</p>
                </div>
            @endif

            @if ($entries->hasPages())
                <div class="overflow-x-auto border-t border-base-200 px-5 py-4">
                    {{ $entries->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
