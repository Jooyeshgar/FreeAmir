@php
    $editingPayment = $invoice->payments->firstWhere('id', old('payment_id'));
    $paymentModalState = [
        'amount' => old('amount', $editingPayment?->amount ?? $remainingAmount),
        'bankServiceFee' => old('bank_service_fee', $editingPayment?->bank_service_fee ?? '0'),
        'subjectId' => old('subject_id', $editingPayment?->settlement_subject_id ?? $editingPayment?->settlementSubject()?->id ?? ''),
        'subjectName' => $paymentModalSubject?->name ?? $editingPayment?->settlementSubject()?->name ?? '',
        'date' => old('date', $editingPayment?->date ? convertToJalali($editingPayment->date, true) : convertToJalali(now(), true)),
        'referenceNumber' => old('reference_number', $editingPayment?->reference_number ?? ''),
        'description' => old('description', $editingPayment?->description ?? ''),
        'paymentId' => old('payment_id', ''),
        'availableAmount' => $editingPayment
            ? $remainingAmount + ($editingPayment->document_id ? (float) $editingPayment->amount : 0)
            : $remainingAmount,
        'editing' => old('payment_mode') === 'edit',
        'restore' => old('payment_mode') !== null,
        'closed' => $fiscalYearClosed,
    ];
@endphp
<dialog id="payment_modal" class="modal" x-data="invoicePaymentForm(@js($paymentModalState), @js(route('payments.store', $invoice)), @js(route('payments.update', [$invoice, '__PAYMENT__'])))" x-on:invoice-payment-edit.window="edit($event.detail)" x-on:invoice-payment-create.window="create()" x-init="restore()">
    <div class="modal-box">
        <h3 class="text-sm md:text-base lg:text-lg break-words font-bold mb-4" x-text="editing ? '{{ __('Edit Payment') }}' : '{{ __('Record Payment') }}'"></h3>
        @php
            $settlementGroups = $settlementSubjects
                ->groupBy(fn($subject) => $subject->parent?->name ?? __('Other'))
                ->map(
                    fn($group, $label) => [
                        'label' => (string) $label,
                        'options' => $group
                            ->map(
                                fn($subject) => [
                                    'id' => $subject->id,
                                    'name' => $subject->name,
                                    'code' => $subject->formattedCode(),
                                ],
                            )
                            ->values(),
                    ],
                )
                ->values();
        @endphp
        <form method="POST" :action="action" class="space-y-4" @submit="if (@js($fiscalYearClosed)) $event.preventDefault()">
            @csrf
            <input type="hidden" name="_method" value="PUT" :disabled="!editing">
            <input type="hidden" name="payment_id" :value="paymentId">
            <input type="hidden" name="payment_mode" :value="editing ? 'edit' : 'create'">
            <div>
                <label class="label"><span
                        class="label-text">{{ __('Settlement Account') }}</span></label>
                <div x-data="settlementSelect(@js($settlementGroups), @js(route('payments.search-subjects', $invoice)), @js($paymentModalState['subjectId']), @js($paymentModalState['subjectName']))" @click.outside="open = false" class="relative">
                    <input type="hidden" name="subject_id" :value="selectedId">
                    <button type="button" @click="toggle()"
                        class="input input-bordered w-full flex items-center justify-between text-left">
                        <span class="block truncate" :class="{ 'text-gray-400': !selectedLabel }"
                            x-text="selectedLabel || '{{ __('Select an account') }}'"></span>
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 transition-transform"
                            :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M19 9l-5 5-5-5" />
                        </svg>
                    </button>
                    <div x-show="open" x-cloak x-transition.opacity
                        class="absolute left-0 right-0 z-[100] mt-1 bg-base-100 border border-base-300 rounded-box shadow-xl max-h-60 flex flex-col overflow-hidden">
                        <div class="p-2 border-b border-base-200">
                            <input x-ref="settlementSearch" x-model="search" type="text"
                                @input.debounce.300ms="searchRemote()"
                                class="input input-sm w-full" placeholder="{{ __('Search') }}"
                                @click.stop>
                        </div>
                        <ul class="overflow-y-auto p-1">
                            <li x-show="loading" class="p-4 text-center text-sm">{{ __('Loading') }}</li>
                            <template x-for="group in filteredGroups" :key="group.label">
                                <li>
                                    <div class="px-3 pt-2 pb-1 text-xs font-semibold uppercase text-gray-500"
                                        x-text="group.label"></div>
                                    <template x-for="opt in group.options" :key="opt.id">
                                        <div @click="select(opt)"
                                            class="px-4 py-2 cursor-pointer hover:bg-base-200 rounded-btn flex justify-between items-center text-sm"
                                            :class="{ 'bg-primary text-primary-content': selectedId === opt
                                                    .id }">
                                            <span class="block truncate" x-text="opt.name"></span>
                                            <span class="text-xs text-gray-500 ms-2"
                                                x-text="opt.code"></span>
                                        </div>
                                    </template>
                                </li>
                            </template>
                            <li x-show="!loading && filteredGroups.length === 0"
                                class="p-4 text-center text-gray-500 italic text-sm">
                                {{ __('No results found') }}
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
            <div>
                <label class="label"><span class="label-text">{{ __('Amount') }}</span></label>
                <x-text-input input_name="amount" input_class="input-bordered locale-number"
                    input_value="{{ $paymentModalState['amount'] }}" required x-model="amount"
                    @input="amount = $store.utils.cleanupNumber($event.target.value)"
                    x-effect="$el.value = $store.utils.convertToFarsi($store.utils.formatNumber(amount))" />
                <span class="text-xs text-gray-500">{{ __('Remaining Amount') }}:
                    <span x-text="$store.utils.convertToFarsi($store.utils.formatNumber(availableAmount))"></span></span>
            </div>
            <div>
                <label class="label" for="invoice_payment_fee"><span class="label-text">{{ __('Bank service fee') }}</span></label>
                <x-text-input input_name="bank_service_fee" id_input="invoice_payment_fee"
                    input_class="input-bordered locale-number" input_value="{{ $paymentModalState['bankServiceFee'] }}"
                    x-model="bankServiceFee" @input="bankServiceFee = $store.utils.cleanupNumber($event.target.value)"
                    x-effect="$el.value = $store.utils.convertToFarsi($store.utils.formatNumber(bankServiceFee))" />
            </div>
            <div>
                <label class="label"><span class="label-text">{{ __('Date') }}</span></label>
                <x-text-input data-jdp input_name="date" id_input="invoice_payment_date"
                    autocomplete="off" readonly x-model="date"
                    input_class="input-bordered" input_value="{{ $paymentModalState['date'] }}" />
            </div>
            <div>
                <label class="label"><span
                        class="label-text">{{ __('Reference Number') }}</span></label>
                <x-text-input input_name="reference_number" input_class="input-bordered"
                    maxlength="20" x-model="referenceNumber" input_value="{{ $paymentModalState['referenceNumber'] }}" />
            </div>
            <div>
                <label class="label"><span
                        class="label-text">{{ __('Description') }}</span></label>
                <textarea name="description" class="textarea textarea-bordered w-full" rows="2" x-model="description">{{ $paymentModalState['description'] }}</textarea>
            </div>
            <div class="modal-action">
                <button type="button" class="btn btn-sm md:btn-sm lg:btn-md"
                    onclick="payment_modal.close()">{{ __('Cancel') }}</button>
                <button type="submit" @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}" class="btn btn-sm md:btn-sm lg:btn-md btn-primary" x-text="editing ? '{{ __('Edit') }}' : '{{ __('Save') }}'"></button>
            </div>
        </form>
    </div>
    <form method="dialog" class="modal-backdrop">
        <button>{{ __('close') }}</button>
    </form>
</dialog>
@if($chequeDirection && ($chequePaymentModalState['canCreate'] || $chequePaymentModalState['canEdit']))
    <dialog id="cheque_payment_modal" class="modal"
        x-data="invoiceChequeForm(@js($chequePaymentModalState), @js(route('payments.store-cheque', $invoice)), @js(route('payments.update', [$invoice, '__PAYMENT__'])))"
        x-on:invoice-cheque-create.window="create()" x-on:invoice-cheque-edit.window="edit($event.detail)" x-init="restore()">
        <div class="modal-box max-w-3xl">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <div>
                    <h3 class="text-sm md:text-base lg:text-lg break-words font-bold"><span x-text="editing ? @js(__('Edit cheque')) : @js(__('Pay invoice by cheque'))"></span></h3>
                    <p class="text-sm opacity-70">{{ $chequeDirection->label() }} - {{ $invoice->customer?->name }}</p>
                </div>
                <span class="badge badge-sm md:badge-md lg:badge-lg h-auto max-w-full whitespace-normal py-1 badge-secondary">{{ __('Remaining Amount') }}: <span x-text="$store.utils.convertToFarsi($store.utils.formatNumber(availableAmount))"></span></span>
            </div>
            <form method="POST" :action="action" @submit="if (@js($fiscalYearClosed)) $event.preventDefault()">
                @csrf
                <input type="hidden" name="_method" value="PUT" :disabled="!editing">
                <input type="hidden" name="cheque_payment_mode" :value="editing ? 'edit' : 'create'">
                <input type="hidden" name="cheque_payment_id" :value="paymentId">
                <div class="alert alert-info p-1 mb-2 text-sm">
                    {{ __('If you select a chequebook, it must belong to the selected bank account.') }}
                </div>
                <div class="grid [&>*]:min-w-0 gap-4 md:grid-cols-2">
                    <div>
                        <label class="label"><span class="label-text">{{ __('Cheque Title') }}</span></label>
                        <x-text-input input_name="title" input_class="input-bordered" maxlength="255" x-model="title" />
                    </div>
                    <div x-data="{}">
                        <label class="label"><span class="label-text">{{ __('Amount') }}</span></label>
                        <x-text-input input_name="amount" input_class="input-bordered locale-number"
                            input_value="{{ $chequePaymentModalState['amount'] }}" required x-model="amount"
                            @input="amount = $store.utils.cleanupNumber($event.target.value)"
                            x-effect="$el.value = $store.utils.convertToFarsi($store.utils.formatNumber(amount))" />
                    </div>
                    <div class="md:col-span-1">
                        <x-text-input title="{{ __('Bank service fee') }}" label_text_class="text-sm text-gray-500" input_name="bank_service_fee" id_input="cheque_payment_fee" input_class="locale-number" :input_value="$chequePaymentModalState['bankServiceFee']"
                            inputmode="decimal" x-model="bankServiceFee" @input="bankServiceFee = $store.utils.cleanupNumber($event.target.value)"
                            x-effect="$el.value = $store.utils.convertToFarsi($store.utils.formatNumber(bankServiceFee))" />
                    </div>
                    <div>
                        <label class="label"><span class="label-text">{{ __('16-digit Sayad number') }}</span></label>
                        <x-text-input input_name="sayad_number" input_class="input-bordered"
                            inputmode="numeric" minlength="16" maxlength="16" required x-model="sayadNumber"
                            @input="sayadNumber = $store.utils.convertToEnglish($event.target.value)"
                            x-effect="$el.value = $store.utils.localizeNumber(sayadNumber)" />
                    </div>
                    <div>
                        <label class="label"><span class="label-text">{{ __('Cheque number') }}</span></label>
                        <x-text-input input_name="cheque_number" input_class="input-bordered" maxlength="50" x-model="chequeNumber"
                            @input="chequeNumber = $store.utils.convertToEnglish($event.target.value)"
                            x-effect="$el.value = $store.utils.localizeNumber(chequeNumber)" />
                    </div>
                    <div>
                        <label class="label"><span class="label-text">{{ __('Issue date') }}</span></label>
                        <x-text-input data-jdp input_name="issue_date" id_input="cheque_issue_date" x-model="issueDate"
                            autocomplete="off" readonly
                            input_class="input-bordered" input_value="{{ $chequePaymentModalState['issueDate'] }}" required />
                    </div>
                    <div>
                        <label class="label"><span class="label-text">{{ __('Due date') }}</span></label>
                        <x-text-input data-jdp input_name="due_date" id_input="cheque_due_date" x-model="dueDate"
                            autocomplete="off" readonly
                            input_class="input-bordered" required />
                    </div>
                    @if($chequeDirection !== \App\Enums\ChequeType::PAYABLE)
                        <div x-show="!editing" x-cloak>
                            <label class="label"><span class="label-text">{{ __('Bank') }}</span></label>
                            <select name="bank_id" class="select select-bordered w-full" x-model="bankId" :required="!editing" :disabled="editing">
                                <option value="">{{ __('Select bank') }}</option>
                                @foreach($chequeBanks as $bank)
                                    <option value="{{ $bank->id }}">{{ $bank->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div x-show="editing" x-cloak>
                            <label class="label"><span class="label-text">{{ __('Bank account') }}</span></label>
                            <select name="bank_account_id" class="select select-bordered w-full" x-model="bankAccountId" :disabled="!editing">
                                <option value="">{{ __('Select bank account') }}</option>
                                @foreach($chequeBankAccounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    @if($chequeDirection === \App\Enums\ChequeType::PAYABLE)
                        <div>
                            <label class="label"><span class="label-text">{{ __('Bank account') }}</span></label>
                            <select name="bank_account_id" class="select select-bordered w-full" x-model="bankAccountId" required>
                                <option value="">{{ __('Select bank account') }}</option>
                                @foreach($chequeBankAccounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="label"><span class="label-text">{{ __('Chequebook') }}</span></label>
                            <select name="chequebook_id" class="select select-bordered w-full" x-model="chequebookId">
                                <option value="">{{ __('No chequebook') }}</option>
                                @foreach($chequebooks as $chequebook)
                                    <option value="{{ $chequebook->id }}">{{ $chequebook->bankAccount?->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div>
                        <label class="label"><span class="label-text">{{ __('Cheque serial') }}</span></label>
                        <x-text-input input_name="serial" input_class="input-bordered" maxlength="50" x-model="serial"
                            @input="serial = $store.utils.convertToEnglish($event.target.value)"
                            x-effect="$el.value = $store.utils.localizeNumber(serial)" />
                    </div>
                </div>
                <div>
                    <label class="label"><span class="label-text">{{ __('Description') }}</span></label>
                    <textarea name="description" class="textarea textarea-bordered w-full" rows="2" x-model="description"></textarea>
                </div>
                <div class="modal-action">
                    <button type="button" class="btn btn-sm md:btn-sm lg:btn-md" onclick="cheque_payment_modal.close()">{{ __('Cancel') }}</button>
                    <button type="submit" @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : '' }}" class="btn btn-sm md:btn-sm lg:btn-md btn-secondary" x-text="editing ? @js(__('Save changes')) : @js(__('Register cheque and pay'))"></button>
                </div>
            </form>
        </div>
        <form method="dialog" class="modal-backdrop"><button>{{ __('close') }}</button></form>
    </dialog>
@endif
@pushOnce('scripts')
    <script type="module">
        const invoiceModalDateSelector = [
            '#payment_modal input[data-jdp]',
            '#cheque_payment_modal input[data-jdp]'
        ].join(', ');

        const prepareInvoiceModalDatepicker = (input) => {
            const modal = input.closest('dialog');
            if (!modal) {
                return;
            }

            jalaliDatepicker.updateOptions({
                persianDigits: true,
                selector: invoiceModalDateSelector,
                container: `#${modal.id}`
            });

            for (const elementName of ['jdp-container', 'jdp-overlay']) {
                const element = document.querySelector(elementName);
                if (elementName === 'jdp-overlay' && element) {
                    element.style.position = 'fixed';
                }

                if (element && element.parentElement !== modal) {
                    modal.appendChild(element);
                }
            }
        };

        jalaliDatepicker.startWatch({
            persianDigits: true,
            selector: invoiceModalDateSelector,
            container: '#payment_modal'
        });

        document.querySelectorAll(invoiceModalDateSelector).forEach((input) => {
            input.addEventListener('pointerdown', (event) => {
                event.preventDefault();
                prepareInvoiceModalDatepicker(input);
                input.focus({ preventScroll: true });
                jalaliDatepicker.show(input);
            });

            input.addEventListener('focusin', () => {
                prepareInvoiceModalDatepicker(input);
            });
        });
    </script>
@endPushOnce
