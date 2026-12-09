<x-app-layout :title="__('Company Setup & Opening Wizard')">
    <div
        data-onboarding-wizard
        class="mx-auto w-full px-2 pb-10 sm:px-4 md:px-5 lg:px-6"
        style="direction: {{ app()->isLocale('en') ? 'ltr' : 'rtl' }};"
    >
        <x-show-message-bags />

        @php
            $stepOrder = [...array_column($steps, 'key'), 'done'];
            $currentIndex = array_search($activeStep, $stepOrder, true);
            $prevStep = $stepOrder[$currentIndex - 1] ?? null;
            $nextStep = $stepOrder[$currentIndex + 1] ?? null;
            $wizardUrlFor = fn (string $step) => route('onboarding.wizard', ['step' => $step]);
            $relativeWizardUrlFor = fn (string $step) => route('onboarding.wizard', ['step' => $step], false);
            $currentStep = collect($steps)->firstWhere('key', $activeStep);
            $usesJalaliDate = in_array(app()->getLocale(), ['fa', 'fa_IR'], true);
        @endphp

        {{-- Mobile compact header --}}
        <div class="mb-4 rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm lg:hidden">
            <div class="flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <h1 class="truncate text-base font-bold text-base-content">{{ __('Company Setup & Opening Wizard') }}</h1>
                    @if ($fiscalYear)
                        <p class="mt-0.5 text-xs text-base-content/60">
                            {{ $fiscalYear->company?->name }} • {{ localizeNumber($fiscalYear->year) }}
                        </p>
                    @endif
                </div>
                <span class="badge badge-info badge-sm font-semibold">
                    {{ formatNumber($completedCount) }} / {{ formatNumber($totalCount) }}
                </span>
            </div>
            <progress class="progress progress-info mt-3 h-2 w-full" value="{{ $percentage }}" max="100"></progress>
            <div class="mt-3 flex gap-1.5 overflow-x-auto pb-1">
                @foreach ($steps as $step)
                    <a
                        href="{{ $wizardUrlFor($step['key']) }}"
                        class="btn btn-xs shrink-0 {{ $activeStep === $step['key'] ? 'btn-info' : ($step['completed'] ? 'btn-success btn-soft' : 'btn-ghost border border-base-300') }}"
                    >
                        {{ formatNumber($loop->iteration) }}. {{ $step['title'] }}
                    </a>
                @endforeach
            </div>
        </div>

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-[18.5rem_minmax(0,1fr)] lg:items-start">
            {{-- Left/Right Sidebar: Vertical Timeline Stepper (Desktop) --}}
            <aside class="hidden rounded-3xl border border-base-300 bg-base-100 p-5 shadow-sm lg:sticky lg:top-20 lg:block">
                <div class="border-b border-base-200 pb-4">
                    <div class="flex items-center gap-2.5">
                        <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-2xl bg-info/15 text-info">
                            <svg xmlns="http://www.w3.org/2000/svg" class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3.75 13.5 14.25 2.25 12 10.5h8.25L9.75 21.75 12 13.5H3.75Z" />
                            </svg>
                        </span>
                        <div class="min-w-0">
                            <h1 class="truncate text-sm font-bold text-base-content">{{ __('Company Setup & Opening Wizard') }}</h1>
                            @if ($fiscalYear)
                                <p class="mt-0.5 truncate text-xs text-base-content/60">
                                    {{ $fiscalYear->company?->name }} • {{ localizeNumber($fiscalYear->year) }}
                                </p>
                            @endif
                        </div>
                    </div>

                    <div class="mt-4">
                        <div class="mb-1.5 flex items-center justify-between text-xs">
                            <span class="font-medium text-base-content/65">{{ __('Setup progress') }}</span>
                            <span class="font-bold text-info">{{ formatNumber($percentage) }}%</span>
                        </div>
                        <progress class="progress progress-info h-2 w-full" value="{{ $percentage }}" max="100"></progress>
                    </div>
                </div>

                <nav aria-label="{{ __('Company Setup & Opening Wizard') }}" class="mt-4">
                    <ol class="space-y-0.5">
                        @foreach ($steps as $step)
                            @php
                                $isActive = $activeStep === $step['key'];
                                $isDone = $step['completed'];
                                $isOn = ! $isDone && $isActive;
                                $isOff = ! $isDone && ! $isActive;

                                $rowClasses = $isDone && $isActive
                                    ? 'bg-emerald-500/11'
                                    : ($isOn ? 'bg-info/9' : '');

                                $dotClasses = $isDone
                                    ? 'bg-emerald-500' . ($isActive ? ' ring-4 ring-emerald-500/22' : '')
                                    : ($isOn ? 'border-[6px] border-info bg-base-100' : 'scale-[0.45] bg-info/45');

                                $lineFillClasses = $isDone
                                    ? 'h-full bg-emerald-500'
                                    : ($isOn ? 'h-full bg-gradient-to-b from-info to-info/20' : 'h-0');

                                $chevClasses = $isDone && $isActive
                                    ? 'text-emerald-600'
                                    : ($isOn ? 'text-info' : 'text-base-content/40');
                            @endphp
                            <li data-wizard-nav-step="{{ $step['key'] }}" data-wizard-step-done="{{ $isDone ? '1' : '0' }}">
                                <a
                                    href="{{ $wizardUrlFor($step['key']) }}"
                                    class="flex min-h-[3.85rem] items-start gap-3 rounded-2xl px-2 py-1.5 transition-colors duration-200 hover:bg-base-content/5 {{ $rowClasses }}"
                                >
                                    <div class="relative flex w-[30px] flex-none justify-center self-stretch">
                                        <div class="relative z-[1] grid size-[30px] place-items-center rounded-full text-white transition-all duration-350 ease-[cubic-bezier(0.2,0.8,0.2,1)] {{ $dotClasses }}">
                                            <svg width="15" height="15" viewBox="0 0 16 16" class="transition-opacity duration-250 ease-in-out {{ $isDone ? 'opacity-100' : 'opacity-0' }}" aria-hidden="true">
                                                <path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
                                            </svg>
                                        </div>
                                        @if (! $loop->last)
                                            <div class="absolute top-[28px] -bottom-[14px] w-[6px] overflow-hidden rounded-[3px] bg-info/20">
                                                <span class="block w-full transition-[height] duration-400 ease-in-out {{ $lineFillClasses }}"></span>
                                            </div>
                                        @endif
                                    </div>

                                    <div class="min-w-0 flex-1 pt-0.5">
                                        <p class="truncate text-sm font-bold {{ $isActive ? ($isDone ? 'text-emerald-700 dark:text-emerald-300' : 'text-info') : 'text-base-content' }} {{ $isOff ? 'opacity-60' : '' }}">
                                            {{ $step['title'] }}
                                        </p>
                                        <p class="mt-0.5 truncate text-xs text-base-content/60">
                                            {{ $step['skipped'] ? __('Skipped') : $step['subtitle'] }}
                                        </p>
                                    </div>

                                    <div class="shrink-0 pt-[0.45rem] transition-[transform,color] duration-200 {{ $chevClasses }}" aria-hidden="true">
                                        <svg width="14" height="14" viewBox="0 0 16 16" class="rtl:rotate-180">
                                            <path d="M6 3.5 10.5 8 6 12.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                                        </svg>
                                    </div>
                                </a>
                            </li>
                        @endforeach
                    </ol>
                </nav>

                <div class="mt-5 border-t border-base-200 pt-4">
                    <a href="{{ route('home') }}" class="btn btn-ghost btn-sm w-full justify-start gap-2 text-xs text-base-content/70">
                        <svg xmlns="http://www.w3.org/2000/svg" class="size-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15m3 0 3-3m0 0-3-3m3 3H9" />
                        </svg>
                        <span>{{ __('Exit and continue later') }}</span>
                    </a>
                </div>
            </aside>

            {{-- Main Step Content Card --}}
            <section class="rounded-3xl border border-base-300 bg-base-100 shadow-sm">
                {{-- STEP 1: BANK ACCOUNTS --}}
                @if ($activeStep === 'banks')
                    <div class="border-b border-base-200 px-5 py-4 sm:px-6 sm:py-5">
                        <span class="badge badge-info badge-sm font-semibold">{{ __('Step :current of :total', ['current' => formatNumber($currentIndex + 1), 'total' => formatNumber($totalCount)]) }}</span>
                        <h2 class="mt-2 text-xl font-bold text-base-content">{{ __('Bank accounts') }}</h2>
                        <p class="mt-1.5 text-sm leading-6 text-base-content/65">
                            {{ __('Define your business bank accounts here so you can enter their opening balances in the opening document. Cash and petty cash accounts are already created by default.') }}
                        </p>
                    </div>

                    <div class="p-5 sm:p-6">
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                            <span class="text-sm font-semibold text-base-content/80">
                                {{ __('Registered bank accounts') }} ({{ formatNumber($bankAccounts->count()) }})
                            </span>
                            @if ($permissions['bankAccountsCreate'])
                                <a href="{{ route('bank-accounts.create', ['return_to' => $relativeWizardUrlFor('banks')]) }}" class="btn btn-primary btn-sm gap-1.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.5v15m7.5-7.5h-15" />
                                    </svg>
                                    <span>{{ __('Add bank account') }}</span>
                                </a>
                            @endif
                        </div>

                        @if ($bankAccounts->isNotEmpty())
                            <div class="overflow-x-auto rounded-2xl border border-base-200">
                                <table class="table table-sm w-full">
                                    <thead>
                                        <tr>
                                            <th>{{ __('Account name') }}</th>
                                            <th>{{ __('Bank name') }}</th>
                                            <th>{{ __('Account number') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($bankAccounts as $account)
                                            <tr>
                                                <td class="font-semibold">{{ $account->name }}</td>
                                                <td>{{ $account->bank?->name ?? '—' }}</td>
                                                <td class="font-mono text-xs">{{ localizeNumber($account->number) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="rounded-2xl border border-dashed border-base-300 bg-base-200/35 px-5 py-8 text-center text-sm text-base-content/60">
                                {{ __('No bank accounts defined yet. You can add one now or skip this step and add it later.') }}
                            </div>
                        @endif
                    </div>

                {{-- STEP 2: CUSTOMERS --}}
                @elseif ($activeStep === 'customers')
                    <div class="border-b border-base-200 px-5 py-4 sm:px-6 sm:py-5">
                        <span class="badge badge-info badge-sm font-semibold">{{ __('Step :current of :total', ['current' => formatNumber($currentIndex + 1), 'total' => formatNumber($totalCount)]) }}</span>
                        <h2 class="mt-2 text-xl font-bold text-base-content">{{ __('Customers & suppliers') }}</h2>
                        <p class="mt-1.5 text-sm leading-6 text-base-content/65">
                            {{ __('Add customers or suppliers who have an opening debit or credit balance at the start of the fiscal year.') }}
                        </p>
                    </div>

                    <div class="p-5 sm:p-6">
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                            <span class="text-sm font-semibold text-base-content/80">
                                {{ __('Registered customers') }} ({{ formatNumber($customers->count()) }})
                            </span>
                            @if ($permissions['customersCreate'])
                                <a href="{{ route('customers.create', ['return_to' => $relativeWizardUrlFor('customers')]) }}" class="btn btn-primary btn-sm gap-1.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.5v15m7.5-7.5h-15" />
                                    </svg>
                                    <span>{{ __('Add customer') }}</span>
                                </a>
                            @endif
                        </div>

                        @if ($customers->isNotEmpty())
                            <div class="overflow-x-auto rounded-2xl border border-base-200">
                                <table class="table table-sm w-full">
                                    <thead>
                                        <tr>
                                            <th>{{ __('Name') }}</th>
                                            <th>{{ __('Group') }}</th>
                                            <th>{{ __('Subject Code') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($customers->take(15) as $customer)
                                            <tr>
                                                <td class="font-semibold">{{ $customer->name }}</td>
                                                <td>{{ $customer->group?->name ?? '—' }}</td>
                                                <td class="font-mono text-xs">{{ $customer->subject?->formattedCode() ?? '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="rounded-2xl border border-dashed border-base-300 bg-base-200/35 px-5 py-8 text-center text-sm text-base-content/60">
                                {{ __('No customers registered yet. You can add them now or skip this step.') }}
                            </div>
                        @endif
                    </div>

                {{-- STEP 3: PARTNERS / SHAREHOLDERS (جاری شرکا) --}}
                @elseif ($activeStep === 'partners')
                    <div class="border-b border-base-200 px-5 py-4 sm:px-6 sm:py-5">
                        <span class="badge badge-info badge-sm font-semibold">{{ __('Step :current of :total', ['current' => formatNumber($currentIndex + 1), 'total' => formatNumber($totalCount)]) }}</span>
                        <h2 class="mt-2 text-xl font-bold text-base-content">{{ __('Partners & shareholders') }}</h2>
                        <p class="mt-1.5 text-sm leading-6 text-base-content/65">
                            {{ __('Add each partner or shareholder so a dedicated sub-account is created under Partners Current Account (068) for tracking their opening balances and drawings.') }}
                        </p>
                    </div>

                    <div class="p-5 sm:p-6">
                        @if ($permissions['subjectsCreate'] && $partnersRoot)
                            <form method="POST" action="{{ route('onboarding.partners.store') }}" class="mb-5 flex flex-col gap-2 sm:flex-row">
                                @csrf
                                <input
                                    type="text"
                                    name="name"
                                    value="{{ old('name') }}"
                                    required
                                    maxlength="100"
                                    placeholder="{{ __('Partner or shareholder full name') }}"
                                    class="input input-bordered input-sm flex-1"
                                >
                                <button type="submit" class="btn btn-primary btn-sm gap-1.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.5v15m7.5-7.5h-15" />
                                    </svg>
                                    <span>{{ __('Add partner') }}</span>
                                </button>
                            </form>
                        @endif

                        <div class="overflow-x-auto rounded-2xl border border-base-200">
                            <table class="table table-sm w-full">
                                <thead>
                                    <tr>
                                        <th>{{ __('Partner account name') }}</th>
                                        <th>{{ __('Subject Code') }}</th>
                                        <th class="w-24 text-center">{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($partnerSubjects as $partner)
                                        <tr>
                                            <td class="font-semibold">
                                                {{ $partner->name }}
                                                @if ($partner->code === '068001')
                                                    <span class="badge badge-ghost badge-xs ms-1">{{ __('Default') }}</span>
                                                @endif
                                            </td>
                                            <td class="font-mono text-xs">{{ $partner->formattedCode() }}</td>
                                            <td class="text-center">
                                                @if ($partner->code !== '068001' && $partner->transactions_count === 0 && $permissions['subjectsDestroy'])
                                                    <form method="POST" action="{{ route('onboarding.partners.destroy', $partner) }}" class="inline">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="btn btn-ghost btn-xs text-error">
                                                            {{ __('Delete') }}
                                                        </button>
                                                    </form>
                                                @else
                                                    <span class="text-xs text-base-content/40">—</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="3" class="py-6 text-center text-sm text-base-content/55">
                                                {{ __('No partner accounts found.') }}
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                {{-- STEP 4: PRODUCTS & BEGINNING INVENTORY --}}
                @elseif ($activeStep === 'inventory')
                    <div class="border-b border-base-200 px-5 py-4 sm:px-6 sm:py-5">
                        <span class="badge badge-info badge-sm font-semibold">{{ __('Step :current of :total', ['current' => formatNumber($currentIndex + 1), 'total' => formatNumber($totalCount)]) }}</span>
                        <h2 class="mt-2 text-xl font-bold text-base-content">{{ $steps[$currentIndex]['title'] }}</h2>
                        @if ($permissions['invoicesView'])
                            <p class="mt-1.5 text-sm leading-6 text-base-content/65">
                                {{ __('If you hold physical inventory at the start of the year, define your products first and then record a Beginning Inventory invoice before issuing any regular purchase or sales invoices.') }}
                            </p>
                        @endif
                    </div>

                    <div class="space-y-5 p-5 sm:p-6">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            @if ($permissions['productsView'])
                                <div class="rounded-2xl border border-base-200 bg-base-200/35 p-4">
                                    <p class="text-xs font-medium text-base-content/60">{{ __('Defined products') }}</p>
                                    <p class="mt-1 text-2xl font-black text-base-content">{{ formatNumber($productsCount) }}</p>
                                    @if ($permissions['productsCreate'])
                                        <div class="mt-3">
                                            <a href="{{ route('products.create', ['return_to' => $relativeWizardUrlFor('inventory')]) }}" class="btn btn-outline btn-sm gap-1.5">
                                                <span>+ {{ __('Add product') }}</span>
                                            </a>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if ($permissions['invoicesView'])
                                <div class="rounded-2xl border border-base-200 bg-base-200/35 p-4">
                                    <p class="text-xs font-medium text-base-content/60">{{ __('Beginning inventory invoices') }}</p>
                                    <p class="mt-1 text-2xl font-black text-base-content">{{ formatNumber($beginningInvoices->count()) }}</p>
                                    @if ($permissions['invoicesCreate'])
                                        <div class="mt-3">
                                            <a href="{{ route('invoices.create', ['invoice_type' => 'beginning_inventory', 'return_to' => $relativeWizardUrlFor('inventory')]) }}" class="btn btn-primary btn-sm gap-1.5">
                                                <span>+ {{ __('Add Beginning Inventory') }}</span>
                                            </a>
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </div>

                        @if ($beginningInvoices->isNotEmpty())
                            <div class="overflow-x-auto rounded-2xl border border-base-200">
                                <table class="table table-sm w-full">
                                    <thead>
                                        <tr>
                                            <th>{{ __('Invoice Number') }}</th>
                                            <th>{{ __('Warehouse') }}</th>
                                            <th>{{ __('Amount') }}</th>
                                            <th>{{ __('Action') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($beginningInvoices as $inv)
                                            <tr>
                                                <td class="font-semibold">{{ formatNumber($inv->number) }}</td>
                                                <td>{{ $inv->warehouse?->name ?? '—' }}</td>
                                                <td>{{ formatNumber($inv->amount) }} {{ config('amir.currency') ?? __('Rial') }}</td>
                                                <td>
                                                    <a href="{{ route('invoices.show', $inv) }}" class="btn btn-ghost btn-xs text-info">{{ __('View') }}</a>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @elseif ($permissions['invoicesView'])
                            <div class="alert alert-info alert-soft text-xs">
                                <span>{{ __('Service-based businesses without physical inventory can safely skip this step.') }}</span>
                            </div>
                        @endif
                    </div>

                {{-- STEP 5: OPENING DOCUMENT --}}
                @elseif ($activeStep === 'opening')
                    <div class="border-b border-base-200 px-5 py-4 sm:px-6 sm:py-5">
                        <span class="badge badge-info badge-sm font-semibold">{{ __('Step :current of :total', ['current' => formatNumber($currentIndex + 1), 'total' => formatNumber($totalCount)]) }}</span>
                        <h2 class="mt-2 text-xl font-bold text-base-content">{{ __('Opening document') }}</h2>
                        <p class="mt-1.5 text-sm leading-6 text-base-content/65">
                            {{ __('Enter opening balances for your accounts below. Total debits and total credits must be equal to record a balanced opening accounting document.') }}
                        </p>
                    </div>

                    <div class="p-5 sm:p-6">
                        @if ($openingDocument)
                            <div class="alert alert-success mb-5 text-sm">
                                <div class="flex flex-wrap items-center justify-between gap-2 w-full">
                                    <span>{{ __('An opening document (#:number) has already been recorded for this fiscal year.', ['number' => formatNumber($openingDocument->number)]) }}</span>
                                    <a href="{{ route('documents.show', $openingDocument) }}" class="btn btn-xs btn-ghost border border-current/25">
                                        {{ __('View document') }}
                                    </a>
                                </div>
                            </div>
                        @endif

                        @if ($beginningInventoryTotal > 0)
                            <div class="alert alert-info alert-soft mb-5 text-xs leading-5">
                                <span>{{ __('Beginning inventory invoices totaling :amount have already been recorded. You do not need to enter inventory balances again here.', ['amount' => formatNumber($beginningInventoryTotal) . ' ' . (config('amir.currency') ?? __('Rial'))]) }}</span>
                            </div>
                        @endif

                        @if (! $openingDocument && $permissions['documentsCreate'])
                            @php
                                $rowIndex = 0;
                            @endphp
                            <form
                                method="POST"
                                action="{{ route('onboarding.opening-document.store') }}"
                                x-data="{
                                    rows: {},
                                    amountPattern: new RegExp(@js(\App\Services\OnboardingWizardService::OPENING_AMOUNT_PATTERN)),
                                    amountCharacters: @js(\App\Services\OnboardingWizardService::OPENING_AMOUNT_CHARACTERS),
                                    updateRow(idx, side, rawVal) {
                                        const amount = rawVal.trim().replace(/[۰-۹٠-٩٬٫]/g, character => this.amountCharacters[character]);
                                        const valid = amount === '' || this.amountPattern.test(amount);
                                        const cents = valid ? Math.round(Number(amount.replaceAll(',', '')) * 100) : 0;
                                        this.rows[idx] = { side, valid, cents };
                                    },
                                    get totalDebit() {
                                        return Object.values(this.rows).reduce((sum, row) => sum + (row.side === 'debit' ? row.cents : 0), 0);
                                    },
                                    get totalCredit() {
                                        return Object.values(this.rows).reduce((sum, row) => sum + (row.side === 'credit' ? row.cents : 0), 0);
                                    },
                                    get diff() {
                                        return this.totalDebit - this.totalCredit;
                                    },
                                    get hasInvalidAmounts() {
                                        return Object.values(this.rows).some(row => !row.valid);
                                    },
                                    get isBalanced() {
                                        return this.totalDebit > 0 && this.diff === 0 && !this.hasInvalidAmounts;
                                    },
                                    formatNum(cents) {
                                        return new Intl.NumberFormat(@js(str_replace('_', '-', app()->getLocale())), { maximumFractionDigits: 2 }).format(cents / 100);
                                    }
                                }"
                                class="space-y-5"
                            >
                                @csrf

                                <div class="max-w-xs">
                                    <label class="label text-sm font-semibold" for="opening-date">{{ __('Opening document date') }}</label>
                                    <x-date-picker
                                        id="opening-date"
                                        name="date"
                                        :type="$usesJalaliDate ? 'text' : 'date'"
                                        :value="old('date', formatDate($fiscalYear?->range()[0], $usesJalaliDate ? 'Y/m/d' : 'Y-m-d'))"
                                        placeholder="{{ __('Date') }}"
                                        class="datePicker input-sm"
                                        required
                                    />
                                </div>

                                <div class="space-y-4">
                                    @foreach ($openingGroups as $group)
                                        <div class="rounded-2xl border border-base-200">
                                            <div class="border-b border-base-200 bg-base-200/40 px-4 py-3">
                                                <h3 class="text-sm font-bold text-base-content">{{ $group['title'] }}</h3>
                                            </div>
                                            <div class="divide-y divide-base-200/70 px-4 py-2">
                                                @foreach ($group['subjects'] as $subject)
                                                    @php
                                                        $idx = $rowIndex++;
                                                        $side = old("entries.{$idx}.side");
                                                        $side = in_array($side, ['debit', 'credit'], true) ? $side : $group['defaultSide'];
                                                        $amount = old("entries.{$idx}.amount", '');
                                                        $amount = is_scalar($amount) ? (string) $amount : '';
                                                    @endphp
                                                    <div
                                                        class="grid grid-cols-1 items-center gap-2.5 py-2.5 sm:grid-cols-[minmax(0,1fr)_7rem_12rem]"
                                                        x-data="{ side: @js($side), amount: @js($amount) }"
                                                        x-effect="updateRow({{ $idx }}, side, amount)"
                                                    >
                                                        <input type="hidden" name="entries[{{ $idx }}][subject_id]" value="{{ $subject->id }}">
                                                        <div class="min-w-0">
                                                            <p class="truncate text-sm font-semibold text-base-content">{{ $subject->name }}</p>
                                                            <p class="font-mono text-xs text-base-content/55">{{ $subject->formattedCode() }}</p>
                                                        </div>

                                                        <div class="sm:text-center">
                                                            <select name="entries[{{ $idx }}][side]" x-model="side" class="select select-bordered select-sm w-full" aria-label="{{ $subject->name }}">
                                                                <option value="debit" @selected($side === 'debit')>{{ __('Debit') }}</option>
                                                                <option value="credit" @selected($side === 'credit')>{{ __('Credit') }}</option>
                                                            </select>
                                                        </div>

                                                        <input
                                                            type="text"
                                                            inputmode="decimal"
                                                            name="entries[{{ $idx }}][amount]"
                                                            value="{{ $amount }}"
                                                            placeholder="0"
                                                            dir="ltr"
                                                            class="input input-bordered input-sm w-full font-mono text-sm"
                                                            x-model="amount"
                                                            x-on:blur="if (rows[{{ $idx }}]?.valid && amount.trim() !== '') amount = formatNum(rows[{{ $idx }}].cents)"
                                                            :aria-invalid="rows[{{ $idx }}]?.valid === false"
                                                        >
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                {{-- Balance Summary Bar (inline, non-sticky) --}}
                                <div class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-xs">
                                    <p x-cloak x-show="hasInvalidAmounts" role="status" class="mb-3 text-sm text-error">
                                        {{ __('Enter a valid opening balance amount.') }}
                                    </p>
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                        <div class="rounded-xl bg-base-200/60 px-3.5 py-2.5">
                                            <span class="block text-xs text-base-content/65">{{ __('Total Debit') }}</span>
                                            <strong class="font-mono text-base font-bold text-base-content" x-text="formatNum(totalDebit)">0</strong>
                                        </div>
                                        <div class="rounded-xl bg-base-200/60 px-3.5 py-2.5">
                                            <span class="block text-xs text-base-content/65">{{ __('Total Credit') }}</span>
                                            <strong class="font-mono text-base font-bold text-base-content" x-text="formatNum(totalCredit)">0</strong>
                                        </div>
                                        <div class="rounded-xl px-3.5 py-2.5" :class="isBalanced ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : 'bg-amber-500/15 text-amber-800 dark:text-amber-200'">
                                            <span class="block text-xs opacity-80">{{ __('Difference') }}</span>
                                            <strong class="font-mono text-base font-bold" x-text="formatNum(Math.abs(diff))">0</strong>
                                        </div>
                                    </div>

                                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                                        @if (auth()->user()?->can('documents.approve') || auth()->user()?->can('documents.*'))
                                            <label class="label cursor-pointer gap-2 p-0">
                                                <input type="checkbox" name="approve" value="1" class="checkbox checkbox-sm checkbox-primary" @checked(old('approve', false))>
                                                <span class="text-sm text-base-content/80">{{ __('Approve opening document immediately') }}</span>
                                            </label>
                                        @else
                                            <span></span>
                                        @endif

                                        <button type="submit" class="btn btn-primary btn-sm sm:btn-md" data-submit-opening-document>
                                            {{ __('Record Opening Document') }}
                                        </button>
                                    </div>
                                </div>
                            </form>
                        @else
                            <div class="alert alert-warning text-xs">
                                <span>{{ __('You do not have permission to create accounting documents.') }}</span>
                            </div>
                        @endif
                    </div>

                {{-- STEP 6: DONE --}}
                @elseif ($activeStep === 'done')
                    <div class="px-6 py-12 text-center">
                        <span class="mx-auto mb-4 inline-flex size-16 items-center justify-center rounded-3xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                            <svg xmlns="http://www.w3.org/2000/svg" class="size-8" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                            </svg>
                        </span>
                        <h2 class="text-xl font-bold text-base-content">{{ __('You can start working now') }}</h2>
                        <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-base-content/65">
                            {{ __('You can complete the remaining setup steps (:count) later from the dashboard.', ['count' => formatNumber($totalCount - $completedCount)]) }}
                        </p>

                        <div class="mt-6 flex flex-wrap items-center justify-center gap-2">
                            <a href="{{ route('home') }}" class="btn btn-primary btn-sm">
                                {{ __('Go to dashboard') }}
                            </a>
                            @if ($permissions['invoicesCreate'])
                                <a href="{{ route('invoices.create', ['invoice_type' => 'sell']) }}" class="btn btn-outline btn-sm">
                                    {{ __('Create sell invoice') }}
                                </a>
                            @endif
                        </div>
                    </div>
                @endif

                {{-- Wizard Footer Navigation --}}
                @if ($activeStep !== 'done')
                    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-base-200 px-5 py-4 sm:px-6">
                        <div>
                            @if ($prevStep)
                                <a href="{{ $wizardUrlFor($prevStep) }}" class="btn btn-ghost btn-sm border border-base-300">
                                    {{ __('Previous step') }}
                                </a>
                            @else
                                <a href="{{ route('home') }}" class="btn btn-ghost btn-sm text-base-content/60">
                                    {{ __('Back to dashboard') }}
                                </a>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            @if ($currentStep && ! $currentStep['completed'])
                                <form method="POST" action="{{ route('onboarding.steps.update') }}">
                                    @csrf
                                    <input type="hidden" name="step" value="{{ $activeStep }}">
                                    <input type="hidden" name="skipped" value="{{ $currentStep['skipped'] ? '0' : '1' }}">
                                    <button type="submit" class="btn btn-ghost btn-sm">
                                        {{ $currentStep['skipped'] ? __('Resume this step') : __('Skip this step') }}
                                    </button>
                                </form>
                            @endif
                            @if ($nextStep)
                                <a href="{{ $wizardUrlFor($nextStep) }}" class="btn btn-info btn-sm" data-wizard-next>
                                    {{ __('Next step') }}
                                </a>
                            @endif
                        </div>
                    </div>
                @endif
            </section>
        </div>
    </div>

    @if ($usesJalaliDate)
        @pushOnce('scripts')
            <script type="module">
                jalaliDatepicker.startWatch({'persianDigits': true});
            </script>
        @endPushOnce
    @endif
</x-app-layout>
