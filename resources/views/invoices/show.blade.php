<x-app-layout :title="__('Invoice') .
    ' ' .
    $invoice->invoice_type->label() .
    ' #' .
    formatDocumentNumber($invoice->number ?? $invoice->id)">
    @php
        $fiscalYearClosed = $invoice->fiscalYear?->isClosed() ?? false;
        $fiscalYearClosedMessage = __('This fiscal year is already closed.');
        $returnInvoices = $invoice->getReturnInvoice();
        $canRecordPayment = ! $fiscalYearClosed && ! $paymentDecision->hasErrors();
        $statusBadge = match (true) {
            $invoice->status->isApproved() => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200',
            $invoice->status->isRejected() => 'bg-red-100 text-red-800 dark:bg-red-500/20 dark:text-red-200',
            default => 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-200',
        };
        $voidInvoice = $invoice->voidInvoice;
        $voidedInvoice = $invoice->voidedInvoice;
    @endphp

    <div class="invoice-show card w-full bg-base-100 text-sm lg:text-base shadow-xl">
        <div
            class="card-header flex flex-wrap items-center justify-between gap-x-4 gap-y-2 bg-gradient-to-r from-blue-50 to-indigo-50 dark:text-white dark:from-gray-800 dark:to-gray-700 px-4 py-3 sm:px-5 lg:px-6 lg:py-4 rounded-t-2xl border-b-2 border-primary/20">
            <div class="flex min-w-0 flex-wrap items-center gap-2">
                <h2 class="min-w-0 text-lg sm:text-xl lg:text-2xl break-words font-bold text-gray-800 dark:text-white">
                    {{ __('Invoice') }} {{ $invoice->invoice_type->label() }}
                    #{{ formatDocumentNumber($invoice->number ?? $invoice->id) }}{{ $invoice->title ? ' - ' . $invoice->title : '' }}
                </h2>
                <x-user-guide-link source="invoices/inactive/inactive.md" />
                <x-invoice-bookmark :invoice="$invoice" />
                <span class="badge {{ $statusBadge }} h-auto border-0 py-1 font-medium">{{ $invoice->status->label() }}</span>
                <x-invoice-payment-status :status="$paymentStatus" />
                @if ($voidInvoice || $voidedInvoice)
                    <a href="{{ route('invoices.show', [($voidInvoice ?? $voidedInvoice)->invoice_type->valueName(), ($voidInvoice ?? $voidedInvoice)]) }}" class="badge link h-auto whitespace-normal border-0 bg-red-100 py-1 text-red-800 dark:bg-red-500/20 dark:text-red-200">
                        {{ $voidInvoice ? __('This invoice is voided.') : __('The void invoice of sell invoice number #:number', ['number' => formatDocumentNumber($voidedInvoice->number)]) }}
                    </a>
                @endif
            </div>
            <p class="text-xs sm:text-sm lg:text-base">
                {{ __('Issued on :date', ['date' => $invoice->date ? formatDate($invoice->date) : __('Unknown')]) }}
            </p>
        </div>

        <div class="min-w-0 space-y-5 p-4 sm:p-5 lg:space-y-6 lg:p-6">
            <x-show-message-bags />

            @if ($fiscalYearClosed)
                <div class="alert alert-warning shadow-sm">
                    <span>{{ $fiscalYearClosedMessage }} {{ __('Invoice and settlement operations are read-only.') }}</span>
                </div>
            @endif

            @if ($changeStatusValidation->hasErrors() || $changeStatusValidation->hasWarning())
                <x-show-messages :message="$changeStatusValidation->toDetailText()" type="alert" />
            @endif

            <x-invoice-steps :invoice="$invoice" :remaining-amount="$remainingAmount" />

            <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_18.5rem]">
                <div class="min-w-0 space-y-5">
                    @include('invoices.show._paper')

                    @if ($invoice->payments->isNotEmpty())
                        @include('invoices.show._payments')
                    @endif

                    @if ($returnInvoices?->isNotEmpty() && in_array($invoice->invoice_type, [App\Enums\InvoiceType::BUY, App\Enums\InvoiceType::SELL], true))
                        @include('invoices.show._return-invoices')
                    @endif

                    @if ($invoice->invoice_type->isReturn())
                        @include('invoices.show._returned-invoice')
                    @endif

                    @if ($invoice->invoice_type === App\Enums\InvoiceType::BUY && !$isServiceBuy)
                        @include('invoices.show._ancillary-costs')
                    @endif
                </div>

                @include('invoices.show._sidebar')
            </div>
        </div>

        @include('invoices.show._actions')
    </div>

    @if (auth()->user()->can('payments.store') || auth()->user()->can('payments.update'))
        @include('invoices.show._payment-modals')
    @endif

    @can('invoices.transfer')
        @if ($fiscalYears->isNotEmpty())
            <dialog id="inv-transfer-modal" class="modal">
                <div class="modal-box">
                    <h3 class="font-bold text-sm md:text-base lg:text-lg">{{ __('Transfer to another Fiscal Year') }}</h3>
                    <form action="{{ route('invoices.transfer', $invoice) }}" method="POST" class="mt-4">
                        @csrf
                        <div class="form-control w-full">
                            <label class="label">
                                <span class="label-text font-semibold">{{ __('Target Fiscal Year') }}</span>
                            </label>
                            <select name="target_fiscal_year_id" class="select select-bordered w-full" required>
                                <option value="">{{ __('-- Select fiscal year --') }}</option>
                                @foreach ($fiscalYears as $year)
                                    <option value="{{ $year->id }}">{{ $year->company?->name }} - {{ $year->year }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-control mt-4 [&_.fieldset]:m-0 [&_.label]:p-0 [&_.label]:text-sm [&_.checkbox]:checkbox-sm [&_.checkbox]:checkbox-primary">
                            <x-checkbox name="transfer_dependencies" id="transfer_dependencies" value="1"
                                :title="__('Create missing customer, products, services, and their accounting subjects in the target fiscal year')" />
                        </div>
                        <div class="modal-action">
                            <button type="button" onclick="document.getElementById('inv-transfer-modal').close()"
                                class="btn btn-sm md:btn-sm lg:btn-md">{{ __('Cancel') }}</button>
                            <button type="submit" class="btn btn-sm md:btn-sm lg:btn-md btn-primary gap-2">{{ __('Transfer') }}</button>
                        </div>
                    </form>
                </div>
                <form method="dialog" class="modal-backdrop">
                    <button aria-label="{{ __('Close') }}"></button>
                </form>
            </dialog>
        @endif
    @endcan

    <script>
        function invoicePaymentForm(initial, createUrl, updateUrl) {
            return {
                amount: initial.amount,
                availableAmount: initial.availableAmount,
                bankServiceFee: initial.bankServiceFee,
                date: initial.date,
                referenceNumber: initial.referenceNumber,
                description: initial.description,
                paymentId: initial.paymentId,
                editing: initial.editing,
                action: initial.editing ? updateUrl.replace('__PAYMENT__', initial.paymentId) : createUrl,
                restore() {
                    if (initial.closed || !initial.restore) return;
                    this.action = this.editing ? updateUrl.replace('__PAYMENT__', this.paymentId) : createUrl;
                    this.$nextTick(() => {
                        this.setSubject(initial.subjectId, initial.subjectName);
                        document.getElementById('payment_modal').showModal();
                    });
                },
                setSubject(id, name) {
                    const selector = document.querySelector('#payment_modal [x-ref="settlementSearch"]')?.closest('[x-data]');
                    if (selector && window.Alpine) Alpine.$data(selector).setSelection(id, name);
                },
                create() {
                    if (initial.closed) return;
                    this.editing = false;
                    this.paymentId = '';
                    this.action = createUrl;
                    this.amount = @js((string) $remainingAmount);
                    this.availableAmount = @js((string) $remainingAmount);
                    this.bankServiceFee = '0';
                    this.date = @js(convertToJalali(now(), true));
                    this.referenceNumber = '';
                    this.description = '';
                    this.setSubject('', '');
                },
                edit(payment) {
                    if (initial.closed) return;
                    this.editing = true;
                    this.paymentId = payment.id;
                    this.action = updateUrl.replace('__PAYMENT__', payment.id);
                    this.amount = payment.amount;
                    this.availableAmount = payment.availableAmount;
                    this.bankServiceFee = payment.bankServiceFee;
                    this.date = payment.date;
                    this.referenceNumber = payment.referenceNumber;
                    this.description = payment.description;
                    this.setSubject(payment.subjectId, payment.subjectName);
                    document.getElementById('payment_modal').showModal();
                },
            };
        }

        function invoiceChequeForm(initial, createUrl, updateUrl) {
            const defaults = {
                paymentId: '', title: '', amount: @js((string) $remainingAmount),
                availableAmount: @js((string) $remainingAmount), bankServiceFee: '0',
                issueDate: @js(convertToJalali(now(), true)), dueDate: '', sayadNumber: '',
                chequeNumber: '', serial: '', bankId: '', bankAccountId: '', chequebookId: '', description: '',
            };
            return {
                ...defaults,
                ...initial,
                action: initial.editing ? updateUrl.replace('__PAYMENT__', initial.paymentId) : createUrl,
                restore() {
                    if (initial.closed || !initial.restore) return;
                    if (this.editing ? !initial.canEdit : !initial.canCreate) return;
                    this.$nextTick(() => document.getElementById('cheque_payment_modal').showModal());
                },
                create() {
                    if (initial.closed || !initial.canCreate) return;
                    Object.assign(this, defaults);
                    this.editing = false;
                    this.action = createUrl;
                    this.$nextTick(() => document.getElementById('cheque_payment_modal').showModal());
                },
                edit(cheque) {
                    if (initial.closed || !initial.canEdit) return;
                    Object.assign(this, defaults, cheque);
                    this.paymentId = cheque.id;
                    this.editing = true;
                    this.availableAmount = Number(defaults.availableAmount) + Number(cheque.amount);
                    this.action = updateUrl.replace('__PAYMENT__', cheque.id);
                    this.$nextTick(() => document.getElementById('cheque_payment_modal').showModal());
                },
            };
        }

        function settlementSelect(groups, url, selectedId = '', selectedLabel = '') {
            return {
                open: false,
                search: '',
                groups: groups || [],
                initialGroups: groups || [],
                loading: false,
                requestId: 0,
                selectedId: selectedId ? Number(selectedId) : '',
                selectedLabel,
                setSelection(id, name) {
                    this.selectedId = id ? Number(id) : '';
                    this.selectedLabel = name || '';
                },
                toggle() {
                    this.open = !this.open;
                    if (this.open) {
                        this.$nextTick(() => this.$refs.settlementSearch?.focus());
                    }
                },
                get filteredGroups() {
                    return this.groups;
                },
                async searchRemote() {
                    const requestId = ++this.requestId;
                    const q = this.search.trim();
                    if (!q) {
                        this.groups = this.initialGroups;
                        this.loading = false;
                        return;
                    }
                    this.loading = true;
                    this.groups = [];
                    try {
                        const response = await fetch(`${url}?q=${encodeURIComponent(q)}`, {
                            headers: { 'Accept': 'application/json' },
                        });
                        if (!response.ok) throw new Error('Settlement search failed');
                        const results = await response.json();
                        if (requestId === this.requestId) this.groups = results;
                    } catch {
                        if (requestId === this.requestId) this.groups = [];
                    } finally {
                        if (requestId === this.requestId) this.loading = false;
                    }
                },
                select(opt) {
                    this.selectedId = opt.id;
                    this.selectedLabel = opt.name;
                    this.open = false;
                    this.search = '';
                    this.requestId++;
                    this.loading = false;
                    this.groups = this.initialGroups;
                },
            };
        }

        document.addEventListener('DOMContentLoaded', function() {
            const changeStatusForms = document.querySelectorAll('.change-status-form');

            changeStatusForms.forEach(form => {
                form.addEventListener('submit', function(e) {
                    e.preventDefault();

                    if (confirm(
                            '{{ __('This invoice has warnings for change its status, are you sure to change status?') }}'
                        )) {
                        this.submit();
                    }
                });
            });
        });
    </script>

    <x-extension-slot slot="invoice.show.panels" :context="['invoice' => $invoice]" />
</x-app-layout>
