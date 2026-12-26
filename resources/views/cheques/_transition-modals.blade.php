{{-- One dialog per cheque operation, opened from the action bar. The dialog that failed validation opens again. --}}
@foreach ($operations as $action)
    @php
        $failed = $errors->any() && old('fee_action') === $action;
        $date = toEnglish(formatDate(now()));
        if ($failed && old('date')) {
            // The controller may already have converted the submitted date to Gregorian.
            $date = rescue(fn () => toEnglish(formatDate(\Illuminate\Support\Carbon::parse(jalaliInputToGregorian(old('date'))))), old('date'), false);
        }
    @endphp
    <dialog id="cheque_{{ $action }}_modal" class="modal" aria-labelledby="cheque_{{ $action }}_title" @if ($failed) x-data x-init="$el.showModal()" @endif>
        <div class="modal-box {{ $action === 'endorse' ? 'min-h-[28rem]' : '' }}">
            <form method="POST" action="{{ route('cheques.transition', [$cheque, $action]) }}"
                class="[&_.input]:h-10 [&_.input]:min-h-10 [&_.input]:max-h-10">
                @csrf
                <input type="hidden" name="fee_action" value="{{ $action }}">
                <h3 id="cheque_{{ $action }}_title" tabindex="-1" autofocus class="outline-none mb-4 text-base font-bold lg:text-lg">{{ $actionLabels[$action] }}</h3>
                @if ($failed)
                    <div role="alert" class="alert alert-error mb-4 text-sm">{{ $errors->first() }}</div>
                @endif
                @if ($action === 'deposit')
                    <select name="bank_account_id" class="select select-sm w-full border-slate-400"
                        required>
                        <option value="">{{ __('Destination bank account') }}</option>
                        @foreach ($bankAccounts as $account)
                            <option value="{{ $account->id }}" @selected((string) old('bank_account_id') === (string) $account->id)>{{ $account->name }}</option>
                        @endforeach
                    </select>
                @elseif($action === 'endorse')
                    <div x-data="{
                        selectedId: @js($selectedSubject?->id),
                        selectedName: @js($selectedSubject?->name ?? ''),
                        selectedCode: @js($selectedSubject?->code ?? ''),
                    }">
                        <x-subject-select :subjects="$subjects"
                            placeholder="{{ __('Destination Subject') }}"
                            @selected="
                                selectedId = $event.detail.id;
                                selectedName = $event.detail.name;
                                selectedCode = $event.detail.code;
                            " />
                        <x-input name="subject_id" x-bind:value="selectedId" hidden />
                    </div>
                @endif
                <div class="mt-3 grid gap-2 sm:grid-cols-2" x-data="{ chequeFee: @js((string) old('bank_service_fee', 0)) }">
                    <x-date-picker name="date" :id="'date_' . $action" :value="$date"
                        title="{{ __('date') }}" :placeholder="__('Action date')" />
                    <x-text-input title="{{ __('Bank service fee') }}" input_name="bank_service_fee" :id_input="'cheque_' . $action . '_fee'" input_class="locale-number" :input_value="old('bank_service_fee', 0)"
                        inputmode="decimal" x-model="chequeFee" @input="chequeFee = $store.utils.cleanupNumber($event.target.value)" label_text_class="text-sm text-gray-500"
                        x-effect="$el.value = $store.utils.convertToFarsi($store.utils.formatNumber(chequeFee))" />
                </div>
                <div class="mt-3">
                    <x-text-input input_name="description" :input_value="old('description')" placeholder="{{ __('Note') }}" />
                </div>
                <div class="modal-action">
                    <button type="button" class="btn btn-sm lg:btn-md btn-ghost" onclick="this.closest('dialog').close()">{{ __('Cancel') }}</button>
                    <button class="btn btn-sm lg:btn-md btn-primary"
                        onclick="return confirm('{{ __('Continue with this action?') }}')" @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : '' }}">
                        {{ $actionLabels[$action] }}
                    </button>
                </div>
            </form>
        </div>
        <form method="dialog" class="modal-backdrop"><button aria-label="{{ __('Close') }}"></button></form>
    </dialog>
@endforeach

<x-dialog-date-pickers />
