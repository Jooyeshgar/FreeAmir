<section class="rounded-xl border border-base-300 p-4 lg:p-5">
    <h3 class="mb-3 text-base font-bold">{{ __('Payments') }}</h3>
    <div class="overflow-x-auto">
        <table class="table table-xs md:table-sm lg:table-md w-full">
            <thead>
                <tr>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Date') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Settlement Account') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Amount') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Bank service fee') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Doc Number') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Status') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Description') }}</th>
                    <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Action') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invoice->payments as $payment)
                    <tr class="hover:bg-base-300">
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                            {{ $payment->date ? formatDate($payment->date) : '—' }}</td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                            @if($payment->cheque)
                                @can('cheques.show')
                                    <a class="link link-primary" href="{{ route('cheques.show', $payment->cheque) }}">
                                        {{ \Illuminate\Support\Str::limit($payment->cheque->title ? $payment->cheque->title : ($payment->cheque->cheque_number ? __('Cheque #:number', ['number' => localizeNumber($payment->cheque->cheque_number)]) : '—'), 15) }}
                                    </a>
                                @else
                                    {{ \Illuminate\Support\Str::limit($payment->cheque->title ? $payment->cheque->title : ($payment->cheque->cheque_number ? __('Cheque #:number', ['number' => localizeNumber($payment->cheque->cheque_number)]) : '—'), 15) }}
                                @endcan
                                <div class="text-xs opacity-60">
                                    {{ __('Cheque serial') }}: {{ localizeNumber($payment->cheque->serial) ?: '—' }}
                                </div>
                            @else
                                {{ $payment->settlementSubject()?->fullname() ?? '—' }}
                            @endif
                        </td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ formatNumber((float) $payment->amount) }}
                        </td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ formatNumber((float) $payment->bank_service_fee) }}</td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 whitespace-nowrap">
                            @if ($payment->document)
                                @can('documents.show')
                                    <a class="link"
                                        href="{{ route('documents.show', $payment->document) }}">
                                        {{ formatDocumentNumber($payment->document->number) }}
                                    </a>
                                @else
                                    {{ formatDocumentNumber($payment->document->number) }}
                                @endcan
                            @else
                                <span
                                    class="badge badge-sm badge-ghost whitespace-nowrap">{{ __('No accounting document') }}</span>
                            @endif
                        </td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                            @php
                                $status = $payment->cheque?->status ?? $payment->status;
                            @endphp
                            <span class="badge badge-sm badge-soft whitespace-nowrap badge-{{ $status->color() }}">{{ $status->label() }}</span>
                        </td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ $payment->description ?? '—' }}</td>
                        <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                            <div class="flex flex-wrap gap-2 items-center whitespace-nowrap">
                                @if (!$payment->cheque_id && auth()->user()->can('payments.change-status'))
                                    @if ($payment->status === \App\Enums\PaymentStatus::APPROVED)
                                        <form class="m-0" method="POST" action="{{ route('payments.change-status', [$payment, 'unapprove']) }}"
                                            onsubmit="return confirm('{{ __('Unapprove this payment? Its record will remain without an active accounting document.') }}')">
                                            @csrf
                                            <button type="submit" @disabled($fiscalYearClosed)
                                                class="btn btn-xs btn-warning {{ $fiscalYearClosed ? 'btn-disabled cursor-not-allowed' : '' }}"
                                                title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}">{{ __('Unapprove') }}</button>
                                        </form>
                                    @else
                                        <form class="m-0" method="POST" action="{{ route('payments.change-status', [$payment, 'approve']) }}">
                                            @csrf
                                            <button type="submit" @disabled($fiscalYearClosed)
                                                class="btn btn-xs btn-success {{ $fiscalYearClosed ? 'btn-disabled cursor-not-allowed' : '' }}"
                                                title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}">{{ __('Approve') }}</button>
                                        </form>
                                        @if ($payment->status === \App\Enums\PaymentStatus::PENDING)
                                            <form class="m-0" method="POST" action="{{ route('payments.change-status', [$payment, 'reject']) }}"
                                                onsubmit="return confirm('{{ __('Reject this payment? Its record will remain and will not count toward the paid amount.') }}')">
                                                @csrf
                                                <button type="submit" @disabled($fiscalYearClosed)
                                                    class="btn btn-xs btn-outline btn-error {{ $fiscalYearClosed ? 'btn-disabled cursor-not-allowed' : '' }}"
                                                    title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}">{{ __('Reject') }}</button>
                                            </form>
                                        @endif
                                    @endif
                                @endif

                                @if ($payment->cheque)
                                    @can('payments.update')
                                        @php
                                            $initialChequeHistory = $payment->cheque->histories->firstWhere('from_status', null);
                                        @endphp
                                        <button type="button" x-data="{}" class="btn btn-xs btn-outline" data-cheque-payment-id="{{ $payment->id }}"
                                            @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}"
                                            @click="$dispatch('invoice-cheque-edit', {
                                                id: @js($payment->id),
                                                title: @js($payment->cheque->title ?? ''),
                                                amount: @js((string) $payment->cheque->amount),
                                                bankServiceFee: @js((string) ((float) $initialChequeHistory?->bank_service_fee ?: (float) $payment->bank_service_fee)),
                                                issueDate: @js(convertToJalali($payment->cheque->write_date, true)),
                                                dueDate: @js(convertToJalali($payment->cheque->due_date, true)),
                                                sayadNumber: @js($payment->cheque->sayad_number),
                                                chequeNumber: @js($payment->cheque->cheque_number ?? ''),
                                                serial: @js($payment->cheque->serial ?? ''),
                                                bankAccountId: @js((string) ($payment->cheque->bank_account_id ?? '')),
                                                chequebookId: @js((string) ($payment->cheque->chequebook_id ?? '')),
                                                description: @js($payment->cheque->desc ?? '')
                                            })">
                                            {{ __('Edit') }}
                                        </button>
                                    @endcan
                                @else
                                    @can('payments.update')
                                        <button type="button" x-data="{}" class="btn btn-xs btn-outline" data-payment-id="{{ $payment->id }}"
                                            @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}"
                                            @click="$dispatch('invoice-payment-edit', {
                                                id: @js($payment->id),
                                                amount: @js((string) $payment->amount),
                                                bankServiceFee: @js((string) $payment->bank_service_fee),
                                                subjectId: @js($payment->settlement_subject_id ?? $payment->settlementSubject()?->id),
                                                subjectName: @js($payment->settlementSubject()?->name),
                                                availableAmount: @js((string) ($remainingAmount + ($payment->document_id ? (float) $payment->amount : 0))),
                                                date: @js($payment->date ? convertToJalali($payment->date, true) : ''),
                                                referenceNumber: @js($payment->reference_number ?? ''),
                                                description: @js($payment->description ?? '')
                                            })">{{ __('Edit') }}</button>
                                    @endcan
                                @endif
                                @can('payments.destroy')
                                    <form class="m-0" method="POST" action="{{ route('payments.destroy', [$invoice, $payment]) }}"
                                        onsubmit="return confirm('{{ __('Are you sure you want to remove this payment? Its accounting document will be reversed.') }}')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" @disabled($fiscalYearClosed)
                                            class="btn btn-xs btn-error {{ $fiscalYearClosed ? 'btn-disabled cursor-not-allowed' : '' }}"
                                            title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}">{{ __('Delete') }}</button>
                                    </form>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
