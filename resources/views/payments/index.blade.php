<x-app-layout :title="__('Payments')">
    <div class="space-y-4 card bg-base-100 shadow-xl p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <h1 class="text-xl font-bold text-base-content">{{ __('Payments') }}</h1>
                <x-user-guide-link source="invoices/sells/sell/invoice-payments.md" />
            </div>
            @can('cheques.index')
                <a class="btn btn-sm btn-outline" href="{{ route('cheques.index') }}">{{ __('Cheque Management') }}</a>
            @endcan
        </div>

        <div class="overflow-x-auto bg-base-100">
            <table class="table table-sm w-full">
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
                    @forelse ($entries as $entry)
                        @php
                            $item = $entry['item'];
                            $isPayment = $entry['type'] === 'payment';
                            $customer = $isPayment ? ($item->invoice?->customer ?? $item->payer) : $item->customer;
                            $status = $isPayment ? ($item->cheque?->status ?? $item->status) : $item->status;
                        @endphp
                        <tr class="hover:bg-base-200">
                            @if ($isPayment)
                                <td>{{ $item->date ? formatDate($item->date) : '—' }}</td>
                                <td>
                                    {{ $item->cheque_id ? __('Cheque payment') : __('Invoice payment') }}
                                </td>
                                <td>
                                    @if ($item->invoice && auth()->user()->can('invoices.show'))
                                        <a class="link link-primary" href="{{ route('invoices.show', $item->invoice) }}">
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
                                            <a class="btn btn-xs btn-outline" href="{{ route('cheques.show', $item->cheque) }}">{{ __('Manage in Cheques') }}</a>
                                        @else
                                            {{ __('Manage in Cheques') }}
                                        @endcan
                                    @elseif (auth()->user()->can('payments.change-status'))
                                        <div class="flex flex-wrap gap-1">
                                            @if ($item->status === \App\Enums\PaymentStatus::APPROVED)
                                                <form method="POST" action="{{ route('payments.change-status', [$item, 'unapprove']) }}"
                                                    onsubmit='return confirm(@js(__('Unapprove this payment? Its record will remain without an active accounting document.')))' class="m-0">
                                                    @csrf
                                                    <input type="hidden" name="return_to" value="payments">
                                                    <button class="btn btn-xs btn-warning" @disabled($fiscalYearClosed)>{{ __('Unapprove') }}</button>
                                                </form>
                                            @else
                                                <form method="POST" action="{{ route('payments.change-status', [$item, 'approve']) }}" class="m-0">
                                                    @csrf
                                                    <input type="hidden" name="return_to" value="payments">
                                                    <button class="btn btn-xs btn-success" @disabled($fiscalYearClosed)>{{ __('Approve') }}</button>
                                                </form>
                                                @if ($item->status === \App\Enums\PaymentStatus::PENDING)
                                                    <form method="POST" action="{{ route('payments.change-status', [$item, 'reject']) }}"
                                                        onsubmit='return confirm(@js(__('Reject this payment? Its record will remain and will not count toward the paid amount.')))' class="m-0">
                                                        @csrf
                                                        <input type="hidden" name="return_to" value="payments">
                                                        <button class="btn btn-xs btn-outline btn-error" @disabled($fiscalYearClosed)>{{ __('Reject') }}</button>
                                                    </form>
                                                @endif
                                            @endif
                                        </div>
                                    @endif
                                </td>
                            @else
                                <td>
                                    @can('cheques.show')
                                        <a class="btn btn-xs btn-outline" href="{{ route('cheques.show', $item) }}">{{ __('Manage in Cheques') }}</a>
                                    @else
                                        {{ __('Manage in Cheques') }}
                                    @endcan
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-8 text-center text-base-content/60">{{ __('No payments found.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $entries->links() }}
    </div>
</x-app-layout>
