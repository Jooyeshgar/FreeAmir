<x-card class="rounded-2xl w-full" class_body="p-4">
    <div class="grid grid-cols-1 gap-2 md:grid-cols-2 lg:flex lg:items-end">
        <x-text-input input_name="title" title="{{ __('document name') }}"
            input_value="{{ old('title') ?? $document->title }}" placeholder="{{ __('document name') }}"
            label_text_class="text-gray-500" label_class="w-full lg:flex-1" input_class="w-full lg:max-w-96"></x-text-input>
        <x-text-input input_value="{{ $document->id ?? '' }}" input_name="document_id" label_text_class="text-gray-500"
            label_class="w-full hidden"></x-text-input>
        <div class="hidden flex-1 lg:block"></div>
        <x-text-input disabled="true" input_value="{{ formatDocumentNumber($previousDocumentNumber) }}" input_name=""
            title="{{ __('previous document number') }}" placeholder="{{ __('previous document number') }}"
            label_text_class="text-gray-500 text-nowrap" label_class="w-full lg:flex-1"></x-text-input>
        <x-text-input x-data="{ number: '{{ old('number') ?? ($document->number !== null ? formatDocumentNumber($document->number) : null) }}' }"
            title="{{ __('current document number') }}" x-bind:name="'number'"
            x-bind:value="$store.utils.localizeNumber($store.utils.formatNumber(number))"
            placeholder="{{ __('current document number') }}" label_text_class="text-gray-500 text-nowrap"
            label_class="w-full lg:flex-1"
            x-on:input="number = $store.utils.cleanupNumber($event.target.value); $event.target.value = $store.utils.localizeNumber($store.utils.formatNumber(number));">
        </x-text-input>
        <x-text-input data-jdp title="{{ __('date') }}" input_name="date" placeholder="{{ __('date') }}"
            input_value="{{ old('date') ?? convertToJalali($document->date ?? now(), true) }}"
            label_text_class="text-gray-500 text-nowrap" label_class="w-full lg:flex-1"
            input_class="datePicker w-full"></x-text-input>
    </div>
</x-card>
<x-card class="mt-4 rounded-2xl w-full" class_body="p-0 pt-0 mt-4" x-data="transactionForm">
    <div class="overflow-x-auto overflow-y-hidden lg:overflow-visible">
        <div class="w-max min-w-full">
    <div class="flex w-max min-w-full gap-2 items-center px-4">
        <div class="text-sm flex-1 max-w-8 text-center text-gray-500 pt-3">
            *
        </div>
        <div class="text-sm flex-1 min-w-24 max-w-32 text-center text-gray-500 pt-3">
            {{ __('chapter code') }}
        </div>
        <div class="text-sm flex-1 min-w-80 max-w-80 text-center text-gray-500 pt-3">
            {{ __('chapter title') }}
        </div>
        <div class="text-sm flex-1 min-w-80 text-center text-gray-500 pt-3">
            {{ __('description') }}
        </div>
        <div class="text-sm flex-1 min-w-24 max-w-24 text-center text-gray-500 pt-3">
            {{ __('debit') }}
        </div>
        <div class="text-sm flex-1 min-w-24 max-w-24 text-center text-gray-500 pt-3">
            {{ __('credit') }}
        </div>
    </div>
    <div class="min-h-96">
        <div id="transactions" x-data="{ activeTab: {{ $total }} }"
            @click.outside="
                activeTab = null;
                $store.account.clear();
            ">
            <template x-for="(transaction, index) in transactions" :key="transaction.id">
                <div :class="{ 'active z-[110]': activeTab === index }" class="transaction relative flex w-max min-w-full gap-2 items-center px-4 pb-3"
                    @click.stop="
                        if (activeTab === index) {
                            activeTab = null;
                            $store.account.clear();
                        } else {
                            activeTab = index;
                            $store.account.fetch(selectedId);
                        }
                    "
                    x-data="{
                        selectedName: transaction.subject,
                        selectedCode: transaction.code,
                        selectedId: transaction.subject_id,
                        applySubject(match) {
                            if (match) {
                                const normalized = this.$store.subjects.normalize(match.code);
                                this.selectedId = match.id;
                                this.selectedName = match.name;
                                this.selectedCode = normalized;
                                $store.account.fetch(this.selectedId);
                            } else {
                                this.selectedId = '';
                                this.selectedName = '';
                            }
                        },
                        syncSubjectByCode() {
                            this.applySubject($store.subjects.findByCode(this.selectedCode));
                        },
                        async syncSubjectByCodeRemote() {
                            const match = await $store.subjects.findByCodeRemote(this.selectedCode);
                            this.applySubject(match);
                        }
                    }">
                    <x-input name="" x-bind:name="'transactions[' + index + '][transaction_id]'" x-bind:value="transaction.transaction_id" hidden />

                    <div class="relative flex-1 text-center max-w-8 pt-2 pb-2 transaction-count-container">
                        <span class="transaction-count block" x-text="index + 1"></span>
                        <button @click.stop="transactions.splice(index, 1)" type="button"
                            class="absolute left-0 top-0 removeButton">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"
                                stroke-width="1.5" stroke="currentColor"
                                class="px-2 size-8 rounded-md h-10 flex justify-center items-center text-center bg-red-500 hover:bg-red-700 dark:bg-red-500/80 dark:hover:bg-red-500 text-white font-bold removeTransaction">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                            </svg>
                        </button>
                    </div>
                    <div class="flex-1 min-w-24 max-w-32">
                        <x-text-input x-bind:value="$store.utils.formatCode(selectedCode)"
                            @input="
                                selectedCode = $store.subjects.normalizeForTyping($event.target.value);
                                $event.target.value = $store.utils.formatCode(selectedCode);
                            "
                            @keydown.enter.prevent="
                                selectedCode = $store.subjects.normalize($event.target.value);
                                $event.target.value = $store.utils.formatCode(selectedCode);
                                syncSubjectByCode();
                                syncSubjectByCodeRemote();
                            "
                            @blur="
                                selectedCode = $store.subjects.normalize($event.target.value);
                                $event.target.value = $store.utils.formatCode(selectedCode);
                                syncSubjectByCode();
                                syncSubjectByCodeRemote();
                            "
                            label_class="w-full" input_class="max-w-42 border-white value codeInput" />
                    </div>
                    <div class="flex-none min-w-80 max-w-80"
                        @click.stop="activeTab = index; $store.account.fetch(selectedId)">
                        <x-subject-select :subjects="$subjects" data-subject-select
                            x-init="
                                const root = $el;
                                const trigger = root.querySelector(':scope > button');
                                const panel = $refs.panel;
                                const keepPanelOpen = event => event.stopPropagation();
                                const releasePanelScope = Alpine.addScopeToNode(panel, {}, root);

                                const positionPanel = () => {
                                    if (!open) return;

                                    $nextTick(() => {
                                        const gap = 4;
                                        const viewportPadding = 8;
                                        const maxPanelHeight = 240;
                                        const rect = trigger.getBoundingClientRect();
                                        const width = Math.min(rect.width, window.innerWidth - (viewportPadding * 2));
                                        const left = Math.min(
                                            Math.max(rect.left, viewportPadding),
                                            window.innerWidth - width - viewportPadding
                                        );
                                        const spaceBelow = window.innerHeight - rect.bottom - gap - viewportPadding;
                                        const spaceAbove = rect.top - gap - viewportPadding;
                                        const panelHeight = Math.min(panel.scrollHeight, maxPanelHeight);
                                        const dropUpPanel = spaceBelow < panelHeight && spaceAbove > spaceBelow;
                                        const availableHeight = Math.max(0, dropUpPanel ? spaceAbove : spaceBelow);
                                        const maxHeight = Math.min(maxPanelHeight, availableHeight);
                                        const renderedHeight = Math.min(panel.scrollHeight, maxHeight);
                                        const top = dropUpPanel ? rect.top - gap - renderedHeight : rect.bottom + gap;

                                        panel.style.inset = 'auto';
                                        panel.style.top = `${Math.max(viewportPadding, top)}px`;
                                        panel.style.left = `${left}px`;
                                        panel.style.width = `${width}px`;
                                        panel.style.maxHeight = `${maxHeight}px`;
                                    });
                                };

                                $nextTick(() => {
                                    panel.classList.remove('absolute', 'left-0', 'right-0', 'z-[100]', 'w-full');
                                    panel.classList.add('fixed', 'z-[1000]');
                                    panel.addEventListener('click', keepPanelOpen);
                                    document.body.append(panel);
                                    positionPanel();
                                });
                                $watch('open', value => value && positionPanel());
                                $watch('flatOptions', () => positionPanel());
                                window.addEventListener('resize', positionPanel);
                                window.addEventListener('scroll', positionPanel, true);

                                $data.destroy = () => {
                                    window.removeEventListener('resize', positionPanel);
                                    window.removeEventListener('scroll', positionPanel, true);
                                    panel.removeEventListener('click', keepPanelOpen);
                                    releasePanelScope();
                                    panel.remove();
                                };
                            "
                            x-bind:selected_id="selectedId" x-bind:selected_name="selectedName"
                            x-bind:selected_code="selectedCode" placeholder="{{ __('Select a subject') }}"
                            @selected="
                                selectedName = $event.detail.name;
                                selectedCode = $store.subjects.normalize($event.detail.code);
                                selectedId = $event.detail.id;
                            "
                            class="w-full" />

                        <x-input name="" x-bind:name="'transactions[' + index + '][code]'" x-bind:value="selectedCode" hidden />
                        <x-input name="" x-bind:name="'transactions[' + index + '][subject_id]'" x-bind:value="selectedId" hidden />
                        <x-input name="" x-bind:name="'transactions[' + index + '][subject]'" x-bind:value="selectedName" hidden />
                    </div>
                    <div class="flex-1 w-[200px]">
                        <x-text-input x-bind:value="transaction.desc"
                            placeholder="{{ __('this document\'s row description') }}"
                            x-bind:name="'transactions[' + index + '][desc]'" label_text_class="text-gray-500"
                            label_class="w-full" input_class="border-white "></x-text-input>
                    </div>
                    <div class="flex-1 min-w-24 max-w-32">
                        <x-text-input placeholder="{{ localizeNumber('0') }}"
                            x-bind:value="$store.utils.localizeNumber($store.utils.formatNumber(transaction.debit))"
                            x-bind:name="'transactions[' + index + '][debit]'"
                            label_class="w-full" input_class="border-white"
                            x-on:input="transaction.debit = $store.utils.cleanupNumber($event.target.value); $event.target.value = $store.utils.localizeNumber($store.utils.formatNumber(transaction.debit))">
                        </x-text-input>
                    </div>
                    <div class="flex-1 min-w-24 max-w-32">
                        <x-text-input placeholder="{{ localizeNumber('0') }}"
                            x-bind:value="$store.utils.localizeNumber($store.utils.formatNumber(transaction.credit))"
                            x-bind:name="'transactions[' + index + '][credit]'"
                            label_class="w-full" input_class="border-white"
                            x-on:input="transaction.credit = $store.utils.cleanupNumber($event.target.value); $event.target.value = $store.utils.localizeNumber($store.utils.formatNumber(transaction.credit))">
                        </x-text-input>
                    </div>
                </div>
            </template>

            <button class="flex justify-content gap-4 align-center w-max min-w-full px-4" id="addTransaction"
                @click="addTransaction; activeTab = transactions.length;" type="button">
                <div class="bg-gray-200 max-h-10 min-h-10 text-sm hover:bg-gray-300 dark:bg-slate-700 dark:text-slate-100 dark:hover:bg-slate-600 border-none btn w-full rounded-md btn-active lg:max-h-10 lg:min-h-10 lg:text-base">
                    <span class="text-xl lg:text-2xl">+</span>
                    {{ __('Add Transaction') }}
                </div>
            </button>
        </div>
    </div>
    </div>
    </div>
    <hr style="">
    <div class="flex justify-end px-4 gap-2" x-data="{
        get debitTotal() {
            return transactions.reduce((sum, transaction) => sum + (Number($store.utils.convertToEnglish(transaction.debit || 0))), 0);
        },
        get creditTotal() {
            return transactions.reduce((sum, transaction) => sum + (Number($store.utils.convertToEnglish(transaction.credit || 0))), 0);
        },
        get balance() {
            return this.creditTotal - this.debitTotal;
        }
    }">
        <template class="ml-auto" x-if="$store.account.selected">
            <div class="text-gray-400 ml-auto">
                {{ __('Account Balance') }}:
                <span :class="Number($store.account.selected.balance) < 0 ? 'text-red-400' : 'text-green-400'"
                        x-text="$store.account.selected.formatted_balance"></span>
            </div>
        </template>
        <div class="flex items-center gap-2">
            <span class="text-gray-500">{{ __('Balance') }}:</span>
            <span class="min-w-24 text-center text-gray-500" id="diffSum" dir="ltr"
                x-text="$store.utils.localizeNumber(balance.toLocaleString())">0</span>
        </div>
        <span class="min-w-24 text-center text-gray-500" id="debitSum" x-text="$store.utils.localizeNumber(debitTotal.toLocaleString())">0</span>
        <span class="min-w-24 text-center text-gray-500" id="creditSum"
            x-text="$store.utils.localizeNumber(creditTotal.toLocaleString())">0</span>
    </div>
</x-card>
<div class="mt-4 mb-2 flex gap-2 justify-start sm:justify-end">
    <a href="{{ route('documents.index') }}" type="submit" class="btn btn-sm lg:btn-md btn-default rounded-md dark:bg-slate-700 dark:text-slate-100 dark:border-slate-600 dark:hover:bg-slate-600"> {{ __('cancel') }}
    </a>
    @if(! $document->exists)
        <button id="submitFormPlus" type="submit" name="submit_action" value="create_new" class="btn btn-sm lg:btn-md btn-default rounded-md dark:bg-slate-700 dark:text-slate-100 dark:border-slate-600 dark:hover:bg-slate-600">
            {{ __('save and create new document') }}
        </button>
    @endif
    <button id="submitForm" type="submit" class="btn btn-sm lg:btn-md text-white btn-primary rounded-md">
        {{ __('save and close form') }} </button>
</div>

<input type="hidden" name="ledger_confirmation" id="ledger-confirmation" value="{{ old('ledger_confirmation') }}">

@pushOnce('scripts')
    @php
        $ledgerConfirmationPrompt = session('ledger_confirmation_prompt');
        session()->forget('ledger_confirmation_prompt');
    @endphp
    @if($ledgerConfirmationPrompt)
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const message = @js($ledgerConfirmationPrompt);
                if (window.confirm(message)) {
                    document.getElementById('ledger-confirmation').value = '1';
                    document.querySelector('form[action*="documents"]').submit();
                }
            });
        </script>
    @endif
    <script type="module">
        jalaliDatepicker.startWatch({'persianDigits': true});
    </script>
    <script>
        document.addEventListener('alpine:init', () => {
            if (!Alpine.store('subjects')) {
                const subjects = @js($subjects ?? []);
                const subjectCodeSearchUrl = @js(route('subjects.search-code'));
                const byCode = {};
                const subjectsTree = Array.isArray(subjects) ? subjects : [];

                const normalize = (code) => {
                    if (!code) return '';

                    const englishCode = Alpine.store('utils').convertToEnglish(code);
                    const cleaned = englishCode.replace(/[^0-9/]/g, '');
                    if (!cleaned) return '';

                    if (!cleaned.includes('/')) {
                        const digits = cleaned.replace(/\D/g, '');
                        if (!digits) return '';

                        if (digits.length < 3) {
                            return digits.padStart(3, '0');
                        }

                        const remainder = digits.length % 3;
                        if (remainder === 0) return digits;

                        const head = digits.slice(0, digits.length - remainder);
                        const tail = digits.slice(-remainder);
                        if (digits.startsWith('0')) {
                            return head + tail;
                        }

                        return head + tail.padStart(3, '0');
                    }

                    const parts = cleaned.split('/').filter(part => part.length);
                    if (!parts.length) return '';

                    const padded = parts.map(part => {
                        const digits = part.replace(/\D/g, '');
                        return digits ? digits.padStart(3, '0') : '';
                    });

                    return padded.join('');
                };

                const walk = (nodes) => {
                    if (!Array.isArray(nodes)) return;
                    nodes.forEach(node => {
                        if (node?.code) {
                            byCode[normalize(node.code)] = {
                                id: node.id,
                                name: node.name,
                                code: node.code
                            };
                        }
                        if (node?.children?.length) walk(node.children);
                    });
                };

                walk(subjectsTree);

                const mergeTrees = (base, incoming) => {
                    const byId = new Map();

                    const cloneNode = (node) => ({
                        id: node.id,
                        name: node.name,
                        code: node.code,
                        parent_id: node.parent_id ?? null,
                        children: Array.isArray(node.children) ? node.children.map(cloneNode) : []
                    });

                    const index = (nodes) => {
                        nodes.forEach(n => {
                            byId.set(n.id, n);
                            if (Array.isArray(n.children) && n.children.length) index(n.children);
                        });
                    };

                    const mergeNode = (target, source) => {
                        target.name = source.name ?? target.name;
                        target.code = source.code ?? target.code;
                        target.parent_id = source.parent_id ?? target.parent_id;
                        const targetChildren = Array.isArray(target.children) ? target.children : [];
                        const targetChildrenById = new Map(targetChildren.map(c => [c.id, c]));
                        (source.children || []).forEach(child => {
                            const existing = targetChildrenById.get(child.id);
                            if (existing) {
                                mergeNode(existing, child);
                            } else {
                                targetChildren.push(cloneNode(child));
                            }
                        });
                        target.children = targetChildren;
                    };

                    index(base);

                    const attachIncoming = (nodes) => {
                        nodes.forEach(n => {
                            const existing = byId.get(n.id);
                            if (existing) {
                                mergeNode(existing, n);
                            } else {
                                base.push(cloneNode(n));
                                byId.set(n.id, base[base.length - 1]);
                            }
                        });
                    };

                    attachIncoming(incoming);
                };

                Alpine.store('subjects', {
                    normalize,
                    normalizeForTyping(code) {
                        if (!code) return '';

                        const englishCode = Alpine.store('utils').convertToEnglish(code);
                        const cleaned = englishCode.replace(/[^0-9/]/g, '');
                        if (!cleaned) return '';

                        if (!cleaned.includes('/')) {
                            return cleaned.replace(/\D/g, '');
                        }

                        const parts = cleaned.split('/').filter(part => part.length);
                        if (!parts.length) return '';

                        return parts.map(part => part.replace(/\D/g, '')).join('');
                    },

                    findByCode(code) {
                        const key = normalize(code);
                        return key ? byCode[key] ?? null : null;
                    },
                    getTree() {
                        return subjectsTree;
                    },
                    async findByCodeRemote(code) {
                        const key = normalize(code);
                        if (!key) return null;
                        if (byCode[key]) return byCode[key];

                        try {
                            const res = await fetch(`${subjectCodeSearchUrl}?q=${encodeURIComponent(key)}`);
                            if (!res.ok) return null;
                            const data = await res.json();
                            if (Array.isArray(data) && data.length) {
                                mergeTrees(subjectsTree, data);
                                walk(data);

                                document.querySelectorAll('[data-subject-select]').forEach(el => {
                                    const component = Alpine.$data(el);
                                    if (!component) return;

                                    const prepared = typeof component.prepareIncoming === 'function' ? component.prepareIncoming(data) : data;

                                    mergeTrees(component.initialTree, prepared);
                                    component.searchIndex = {};
                                    component.nodeMap = {};
                                    component.parentMap = {};
                                    component.buildIndex(component.initialTree, null);

                                    if ((component.search || '').trim().length >= component.minQueryLength) {
                                        component.handleSearch();
                                    } else {
                                        component.filteredTree = component.initialTree;
                                        component.rebuildFlatOptions();
                                    }
                                });

                                window.dispatchEvent(new CustomEvent('subjects:merge', {
                                    detail: data
                                }));
                            }
                            return byCode[key] ?? null;
                        } catch (e) {
                            console.error(e);
                            return null;
                        }
                    }
                });

                Alpine.store('account', {
                    selected: null,
                    async fetch(subjectId) {
                        if (!subjectId) {
                            this.selected = null;
                            return;
                        }

                        try {
                            const res = await fetch(`{{ route('documents.search-account-balance') }}?subject_id=${subjectId}`, {
                                method: 'GET',
                                headers: {
                                    'Accept': 'application/json'
                                }
                            });
                            if (!res.ok) return;

                            const data = await res.json();
                            this.selected = data;
                        } catch (e) {
                            console.error(e);
                            this.selected = null;
                        }
                    },
                    clear() {
                        this.selected = null;
                    }
                });
            }

            Alpine.data('transactionForm', () => ({
                transactions: {!! json_encode($transactions, JSON_UNESCAPED_UNICODE) !!},
                addTransaction() {
                    const newId = this.transactions.length ? this.transactions[this.transactions
                        .length - 1].id + 1 : 1;
                    this.transactions.push({
                        id: newId,
                        name: '',
                        subject: '',
                        code: '',
                        subject_id: '',
                        debit: '',
                        credit: '',
                        desc: ''
                    });
                }
            }));
        });
    </script>
@endPushOnce
