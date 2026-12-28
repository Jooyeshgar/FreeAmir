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
                        <div class="mt-2 flex items-center gap-1">
                            <h2 class="text-xl font-bold text-base-content">{{ __('Bank accounts') }}</h2>
                            <x-user-guide-link source="management/finance/bank-accounts/bank-accounts.md" />
                        </div>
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
                        <div class="mt-2 flex items-center gap-1">
                            <h2 class="text-xl font-bold text-base-content">{{ __('Customers & suppliers') }}</h2>
                            <x-user-guide-link source="customers/customers/customers.md" />
                        </div>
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
                        <div class="mt-2 flex items-center gap-1">
                            <h2 class="text-xl font-bold text-base-content">{{ __('Partners & shareholders') }}</h2>
                            <x-user-guide-link source="management/finance/subjects/subjects.md" />
                        </div>
                        <p class="mt-1.5 text-sm leading-6 text-base-content/65">
                            {{ __('Add each partner or shareholder so a dedicated sub-account is created under Partners Current Account (:code) for tracking their opening balances and drawings.', ['code' => $partnersRoot ? formatCode($partnersRoot->code) : '—']) }}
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
                                            </td>
                                            <td class="font-mono text-xs">{{ $partner->formattedCode() }}</td>
                                            <td class="text-center">
                                                @if ($partner->transactions_count === 0 && $permissions['subjectsDestroy'])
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
                        <div class="mt-2 flex items-center gap-1">
                            <h2 class="text-xl font-bold text-base-content">{{ $steps[$currentIndex]['title'] }}</h2>
                            <x-user-guide-link source="invoices/beginning-inventory/beginning-inventory.md" />
                        </div>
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
                                                    <a href="{{ route('invoices.show', [$inv->invoice_type->valueName(), $inv]) }}" class="btn btn-ghost btn-xs text-info">{{ __('View') }}</a>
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
                    @php
                        $currency = config('amir.currency') ?? __('Rial');
                        $openingBalanced = $openingDocument && abs($openingDocumentDifference) < 0.005;
                        $hasBeginningInventory = $beginningInventoryTotal > 0;
                        $checkIcons = [
                            'done' => ['text-success', 'M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z'],
                            'warning' => ['text-warning', 'M12 9v3.75m0 3.75h.008M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z'],
                            'pending' => ['text-base-content/35', 'M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z'],
                        ];
                        $checks = [
                            [
                                'key' => 'recorded',
                                'state' => $openingDocument ? 'done' : 'pending',
                                'title' => $openingDocument
                                    ? __('Opening document is recorded with number 1')
                                    : __('Opening document is not recorded with number 1'),
                                'detail' => $openingDocument
                                    ? __('Title') . ': ' . $openingDocument->title . ' · ' . __('Date') . ': ' . formatDate($openingDocument->date)
                                    : __('Use the first day of the fiscal year as the date and record the balances of bank, cash, customers, suppliers, partners and capital accounts.'),
                            ],
                            [
                                'key' => 'balanced',
                                'state' => ! $openingDocument ? 'pending' : ($openingBalanced ? 'done' : 'warning'),
                                'title' => ! $openingDocument || $openingBalanced
                                    ? __('Opening document is balanced')
                                    : __('Opening document is not balanced'),
                                'detail' => ! $openingDocument
                                    ? __('Total debits and total credits must be equal.')
                                    : ($openingBalanced
                                        ? __('Total') . ': ' . formatNumber($openingDocumentTotal) . ' ' . $currency
                                        : __('Difference') . ': ' . formatNumber(abs($openingDocumentDifference)) . ' ' . $currency),
                            ],
                            [
                                'key' => 'inventory',
                                'state' => $hasBeginningInventory ? 'done' : 'pending',
                                'title' => $hasBeginningInventory
                                    ? __('Beginning inventory invoice is recorded')
                                    : __('Beginning inventory invoice is not recorded'),
                                'detail' => $hasBeginningInventory
                                    ? __('Total') . ': ' . formatNumber($beginningInventoryTotal) . ' ' . $currency
                                    : __('Optional. Do not enter the value of goods in the opening document; record the opening stock of each product in a beginning inventory invoice.'),
                            ],
                        ];
                    @endphp

                    <div class="border-b border-base-200 px-5 py-4 sm:px-6 sm:py-5">
                        <span class="badge badge-info badge-sm font-semibold">{{ __('Step :current of :total', ['current' => formatNumber($currentIndex + 1), 'total' => formatNumber($totalCount)]) }}</span>
                        <div class="mt-2 flex items-center gap-1">
                            <h2 class="text-xl font-bold text-base-content">{{ __('Opening document') }}</h2>
                            <x-user-guide-link source="accounting/opening-document/opening-document.md" />
                        </div>
                        <p class="mt-1.5 text-sm leading-6 text-base-content/65">
                            {{ __('Record the opening balances of your accounts with the regular accounting document form. The opening document is the fiscal year\'s document number 1.') }}
                        </p>
                    </div>

                    <div class="p-5 sm:p-6">
                        <ul class="divide-y divide-base-200 rounded-2xl border border-base-200" data-opening-checklist>
                            @foreach ($checks as $check)
                                <li class="flex items-start gap-3 px-4 py-3.5" data-opening-check="{{ $check['key'] }}" data-state="{{ $check['state'] }}">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="mt-0.5 size-5 shrink-0 {{ $checkIcons[$check['state']][0] }}" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="{{ $checkIcons[$check['state']][1] }}" />
                                    </svg>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm font-semibold text-base-content">{{ $check['title'] }}</p>
                                        <p class="mt-0.5 text-xs leading-5 text-base-content/60">{{ $check['detail'] }}</p>
                                        @if ($check['key'] === 'recorded' && $openingDocument)
                                            <p class="mt-1 text-xs leading-5 text-base-content/60">{{ __('If this document is not your opening document, change its number and register the opening document again.') }}</p>
                                        @endif
                                    </div>
                                    <div class="shrink-0">
                                        @if ($check['key'] !== 'inventory' && $openingDocument)
                                            <a href="{{ route('documents.show', $openingDocument) }}" class="btn btn-ghost btn-xs border border-base-300">{{ __('View document') }}</a>
                                        @elseif ($check['key'] === 'recorded' && $permissions['documentsCreate'])
                                            <a href="{{ route('documents.create', ['opening' => 1]) }}" class="btn btn-primary btn-xs" data-create-opening-document>{{ __('Record Opening Document') }}</a>
                                        @elseif ($check['key'] === 'inventory' && $permissions['invoicesCreate'])
                                            <a href="{{ route('invoices.create', ['invoice_type' => 'beginning_inventory', 'return_to' => $relativeWizardUrlFor('opening')]) }}" class="btn btn-ghost btn-xs border border-base-300">{{ __('Record beginning inventory invoice') }}</a>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                        @if (! $openingDocument && ! $permissions['documentsCreate'])
                            <p class="mt-4 text-xs text-base-content/60">{{ __('You do not have permission to create accounting documents.') }}</p>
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
                            @if ($completedCount === $totalCount)
                                {{ __('All setup steps are complete. Use the steps list to review what you recorded; you can come back here any time from the Accounting menu.') }}
                            @else
                                {{ __('You can complete the remaining setup steps (:count) later from the dashboard or the Accounting menu.', ['count' => formatNumber($totalCount - $completedCount)]) }}
                            @endif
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
