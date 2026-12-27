<x-platform-layout title="{{ __('Year-End Closing Wizard') }}">
    <div class="card bg-base-100 shadow-xl">

        {{-- Header --}}
        <div class="card-header bg-gradient-to-r from-amber-50 to-orange-50 dark:from-gray-800 dark:to-gray-700 px-4 sm:px-6 py-4 rounded-t-2xl border-b-2 border-warning/30">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <div class="flex flex-wrap items-center gap-1">
                        <h2 class="text-xl sm:text-2xl font-bold text-gray-800 dark:text-white">
                            {{ __('Year-End Closing Wizard') }}  – {{ $fiscalYear->company->name }} {{ $fiscalYear->year }}
                        </h2>
                        <x-user-guide-link source="management/system/companies/getting-started-fiscal-year.md" />
                    </div>
                    <div class="flex flex-wrap gap-2 mt-2">
                        <span class="badge badge-md lg:badge-lg badge-warning gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                            {{ $fiscalYear->year }}
                        </span>
                        <span class="badge badge-md lg:badge-lg badge-neutral gap-2">
                            {{ $fiscalYear->company->name }}
                        </span>
                        @if ($fiscalYear->closed_at)
                            <span class="badge badge-md lg:badge-lg badge-error gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                                </svg>
                                {{ __('Closed') }}
                            </span>
                        @endif
                    </div>
                </div>
                <div class="flex gap-2 shrink-0">
                    <a href="{{ route('companies.index') }}" class="btn btn-ghost btn-md gap-2">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                        </svg>
                        {{ __('Back') }}
                    </a>
                </div>
            </div>
        </div>

        <div class="card-body space-y-8">

            {{-- Flash messages --}}
            @if (session('success'))
                <div class="alert alert-success">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 shrink-0 stroke-current" fill="none" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>{{ session('success') }}</span>
                </div>
            @endif
            @if (session('error'))
                <div class="alert alert-error">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 shrink-0 stroke-current" fill="none" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>{{ session('error') }}</span>
                </div>
            @endif
            @if ($errors->any())
                <div class="alert alert-error">
                    <ul class="list-disc list-inside">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- ═══════════════════════════════════════════════════════ --}}
            {{-- PRE-FLIGHT VALIDATIONS                                  --}}
            {{-- ═══════════════════════════════════════════════════════ --}}
            <div class="min-w-0 [&_button]:max-w-full [&_button]:h-auto [&_button]:whitespace-normal">
                <div class="divider text-lg font-semibold">{{ __('Pre-flight Checks') }}</div>
                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 text-base">
                    @foreach ($validations as $key => $check)
                        <div class="bg-base-200 rounded-lg px-4 py-4 flex flex-wrap items-start gap-3 min-w-0">
                            @if ($check['pass'])
                                <span class="text-success mt-0.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </span>
                            @else
                                <span class="text-error mt-0.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </span>
                            @endif
                            <div class="min-w-0 flex-1 break-words">
                                <div class="font-semibold {{ $check['pass'] ? 'text-success' : 'text-error' }}">
                                    @if (!$check['pass'] && $key === 'gaps_in_numbers')
                                        @can('documents.sort-numbers')
                                            <a href="{{ route('documents.sort-numbers') }}" class="link">{{ $check['label'] }}</a>
                                        @endcan
                                    @elseif (!$check['pass'] && $key === 'draft_docs')
                                        @can('documents.index')
                                            <a href="{{ route('documents.index', ['status' => 'unapproved']) }}" class="link">{{ $check['label'] }}</a>
                                        @endcan
                                    @else
                                        {{ $check['label'] }}
                                    @endif
                                </div>
                                @if ($check['detail'])
                                    <div class="text-sm text-gray-500 mt-1">{{ $check['detail'] }}</div>
                                @endif
                            </div>
                            <div class="w-full sm:w-auto sm:max-w-full">
                                @if (!$check['pass'] && $key === 'gaps_in_numbers')
                                    @can('documents.sort-numbers.start')
                                        <form action="{{ route('documents.sort-numbers.start') }}" method="POST" onsubmit="return confirm('{{ __('Are you sure you want to start sorting document numbers?') }}')">
                                            @csrf
                                            <button type="submit" class="btn btn-sm xl:btn-xs btn-error">{{ __('Sorting Numbers') }}</button>
                                        </form>
                                    @endcan
                                @elseif (!$check['pass'] && $key === 'draft_docs')
                                    @can('documents.approve-all')
                                        <form action="{{ route('documents.approve-all') }}" method="POST" onsubmit="return confirm('{{ __('Are you sure you want to approve all unapproved documents?') }}')">
                                            @csrf
                                            <button type="submit" class="btn btn-sm xl:btn-xs btn-error">{{ __('Approve All') }}</button>
                                        </form>
                                    @endcan
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                @if (!$allPass)
                    <div class="alert alert-warning mt-4 min-w-0">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 shrink-0 stroke-current" fill="none" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                        <span class="min-w-0 break-words">{{ __('Please fix all failing checks before proceeding with year-end closing.') }}</span>
                    </div>
                @endif

                @if ($fiscalYear->closed_at && $fiscalYear->closingDocument)
                    @can('companies.closing-wizard.recalculate')
                        <form action="{{ route('companies.closing-wizard.recalculate', $fiscalYear) }}" method="POST" class="flex justify-center"
                            onsubmit="return confirm('{{ __('Remove all related closing documents? You must repeat all three closing steps, including the manual Income Summary adjustment.') }}')">
                            @csrf
                            <button type="submit" class="btn btn-outline btn-warning mt-4">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                </svg>
                                {{ __('Remove all related closing documents') }}
                            </button>
                        </form>
                    @endcan
                @endif
            </div>

            {{-- ═══════════════════════════════════════════════════════ --}}
            {{-- STEP 1 – CLOSE TEMPORARY ACCOUNTS                      --}}
            {{-- ═══════════════════════════════════════════════════════ --}}
            <div>
                <div class="divider text-base sm:text-lg font-semibold">
                    <span class="hidden md:block badge badge-success badge-sm {{ $plDocument ? 'badge-success' : 'badge-neutral' }} me-2">1</span>
                    {{ __('Step 1: Close Temporary Accounts') }}
                    @if ($plDocument)
                        <span class="hidden md:block badge badge-sm badge-success">{{ __('Completed') }}</span>
                    @endif
                </div>

                <div class="bg-base-200 rounded-lg px-4 py-4 text-base space-y-3">
                    <p class="text-gray-600 dark:text-gray-300">
                        {{ __('This step generates the Income Summary document, closing all revenue and expense (temporary) accounts to the "Current Profit and Loss Summary" subject.') }}
                    </p>

                    @if ($plDocument)
                        <div class="flex items-center gap-3 bg-success/10 border border-success/30 rounded-lg px-4 py-3">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <div>
                                <span class="font-semibold text-success">{{ __('Income Summary document created:') }}</span>
                                <a href="{{ route('documents.show', $plDocument) }}" class="link link-primary ms-2 text-sm md:px-3">
                                    {{ __('Document') }} #{{ $plDocument->number }} – {{ $plDocument->title }}
                                </a>
                            </div>
                        </div>
                        @if ($fiscalYear->closing_recalculation_step === 2)
                            @can('companies.closing-wizard.recalculate')
                                <form action="{{ route('companies.closing-wizard.recalculate', $fiscalYear) }}" method="POST"
                                    onsubmit="return confirm('{{ __('Restart closing recalculation from Step 1?') }}')">
                                    @csrf
                                    <button type="submit" class="btn btn-outline btn-warning gap-2">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                        </svg>
                                        {{ __('Restart from Step 1') }}
                                    </button>
                                </form>
                            @endcan
                        @endif
                    @else
                        <form action="{{ route('companies.closing-wizard.step1', $fiscalYear) }}" method="POST">
                            @csrf
                            <button type="submit" class="btn btn-warning gap-2 {{ !$allPass || $fiscalYear->closed_at ? 'btn-disabled' : '' }}"
                                @disabled(!$allPass || $fiscalYear->closed_at) @if (!$allPass) title="{{ __('Fix all pre-flight checks first.') }}" @endif>
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                {{ __('Close Temporary Accounts') }}
                            </button>
                        </form>
                    @endif
                </div>
            </div>

            {{-- ═══════════════════════════════════════════════════════ --}}
            {{-- STEP 2 – MANUAL ADJUSTMENTS (TAXES / DIVIDENDS)        --}}
            {{-- ═══════════════════════════════════════════════════════ --}}
            <div>
                <div class="divider text-base sm:text-lg font-semibold">
                    <span class="hidden md:block badge badge-success badge-sm {{ $plDocument ? 'badge-warning' : 'badge-neutral' }} me-2">2</span>
                    {{ __('Step 2: Manual Adjustments') }}
                </div>

                <div class="bg-base-200 rounded-lg px-4 py-4 text-base space-y-3">
                    <p class="text-gray-600 dark:text-gray-300">
                        {{ __('Manually zero out the Income Summary account (taxes, dividends, retained earnings, etc.). The balance must reach exactly 0 before Step 3 can proceed.') }}
                    </p>

                    @if ($plDocument)
                        {{-- Income Summary balance indicator --}}
                        <div
                            class="flex items-center gap-3 {{ $incomeSummaryBalance === 0.0 ? 'bg-success/10 border-success/30' : 'bg-warning/10 border-warning/30' }} border rounded-lg px-4 py-3">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 {{ $incomeSummaryBalance === 0.0 ? 'text-success' : 'text-warning' }}"
                                fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
                            </svg>
                            <div>
                                <span class="font-semibold">{{ __('Income Summary balance:') }}</span>
                                <span class="font-mono ms-2 {{ $incomeSummaryBalance === 0.0 ? 'text-success font-bold' : 'text-warning font-bold' }}">
                                    {{ formatNumber($incomeSummaryBalance) }}
                                </span>
                                @if ($incomeSummaryBalance === 0.0)
                                    <span class="badge badge-success badge-sm ms-2">{{ __('Zero ✓') }}</span>
                                @else
                                    <span class="badge badge-warning badge-sm ms-2">{{ __('Not zero') }}</span>
                                @endif
                            </div>
                        </div>
                        @if ($incomeSummaryBalance !== 0.0)
                            <a href="{{ route('documents.create') }}" class="btn btn-outline btn-primary gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                </svg>
                                {{ __('Create Manual Document (Taxes / Dividends)') }}
                            </a>
                        @endif
                    @else
                        <div class="text-gray-400 italic">{{ __('Complete Step 1 first to unlock this step.') }}</div>
                    @endif
                </div>
            </div>

            {{-- ═══════════════════════════════════════════════════════ --}}
            {{-- STEP 3 – CLOSE PERMANENT ACCOUNTS & OPEN NEW YEAR      --}}
            {{-- ═══════════════════════════════════════════════════════ --}}
            <div>
                <div class="divider text-xs md:text-lg font-semibold">
                    <span class="hidden md:block badge badge-success badge-sm {{ $fiscalYear->closed_at ? 'badge-success' : ($step3Enabled ? 'badge-error' : 'badge-neutral') }} me-2">3</span>
                    {{ $fiscalYear->closing_recalculation_step ? __('Step 3: Recalculate Closing Document') : __('Step 3: Close Permanent Accounts & Open New Year') }}
                    @if ($fiscalYear->closed_at)
                        <span class="hidden md:block badge badge-success badge-sm">{{ __('Completed') }}</span>
                    @endif
                </div>

                <div class="bg-base-200 rounded-lg px-4 py-4 text-base space-y-3">
                    @if ($fiscalYear->closing_recalculation_step)
                        <p class="text-gray-600 dark:text-gray-300">
                            {{ __('This step recalculates only the Closing Document for fiscal year :year.', ['year' => $fiscalYear->year]) }}
                        </p>
                        <p class="text-warning">
                            {{ __('The next fiscal year and its Opening Document will not be changed. Recreate the Opening Document after recalculating the Closing Document.') }}
                        </p>
                    @else
                        <p class="text-gray-600 dark:text-gray-300">
                            {{ __('This final step performs three actions in a single transaction:') }}
                        </p>
                        <ol class="list-decimal list-inside space-y-1 text-gray-600 dark:text-gray-300 ms-2">
                            <li>{{ __('Generates the Closing Document (closes all permanent accounts to the Closing Summary).') }}</li>
                            <li>{{ __('Creates the new Fiscal Year entity for year :year.', ['year' => $fiscalYear->year + 1]) }}</li>
                            <li>{{ __('Generates the Opening Document in the new fiscal year.') }}</li>
                        </ol>
                    @endif

                    @if ($fiscalYear->closed_at)
                        <div class="flex items-start gap-3 bg-success/10 border border-success/30 rounded-lg px-4 py-3">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <div class="min-w-0">
                                <div>
                                    <span class="font-semibold text-success">{{ __('Fiscal year closed on') }}</span>
                                    <span class="ms-1">{{ formatDate($fiscalYear->closed_at) }}</span>
                                </div>
                                <div class="mt-2 flex flex-col items-start gap-2 md:flex-row md:items-center md:gap-0 md:divide-x md:divide-base-content/20">
                                    @if ($fiscalYear->closingDocument)
                                        <a href="{{ route('documents.show', $fiscalYear->closingDocument) }}" class="link link-primary text-sm md:px-3">
                                            {{ __('Closing Document') }} #{{ $fiscalYear->closingDocument->number }}
                                        </a>
                                    @endif
                                    @if ($nextFiscalYear && $fiscalYear->closingDocument && $nextFiscalYear->users()->whereKey(auth()->id())->exists())
                                        @if ($openingDocument && auth()->user()->can('change-company') && auth()->user()->can('documents.show'))
                                            <a href="{{ route('change-company', ['company' => $nextFiscalYear, 'document' => $openingDocument->id]) }}" class="link link-primary text-sm md:px-3">
                                                {{ __('Opening Document') }} #{{ $openingDocument->number }}
                                            </a>
                                        @endif
                                        @if ($fiscalYear->closing_recalculation_step === null)
                                            @can('companies.closing-wizard.recreate-opening')
                                                <form action="{{ route('companies.closing-wizard.recreate-opening', $fiscalYear) }}" method="POST" class="md:px-3"
                                                    onsubmit="return confirm('{{ __('Remove and recreate the Opening Document for fiscal year :year from the current Closing Document?', ['year' => $nextFiscalYear->year]) }}')">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline btn-warning h-auto min-h-8 whitespace-normal text-start">
                                                        {{ __('Remove and Recreate Opening Document') }}
                                                    </button>
                                                </form>
                                            @endcan
                                        @endif
                                    @endif
                                </div>
                            </div>
                        </div>
                    @else
                        @if (!$step3Enabled)
                            <div class="text-sm text-gray-500 space-y-1">
                                @if (!$plDocument)
                                    <div class="flex items-center gap-1 text-error">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                        {{ __('Step 1 must be completed first.') }}
                                    </div>
                                @endif
                                @if ($incomeSummaryBalance !== null && $incomeSummaryBalance !== 0.0)
                                    <div class="flex items-center gap-1 text-error">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                        {{ __('Income Summary balance must be zero.') }}
                                    </div>
                                @endif
                            </div>
                        @endif

                        <form action="{{ route('companies.closing-wizard.step3', $fiscalYear) }}" method="POST"
                            onsubmit="return confirm('{{ $fiscalYear->closing_recalculation_step ? __('This will recalculate only the Closing Document for fiscal year :year. The next fiscal year will not be changed. Are you sure?', ['year' => $fiscalYear->year]) : __('This will permanently close fiscal year :year and create year :next. Are you absolutely sure?', ['year' => $fiscalYear->year, 'next' => $fiscalYear->year + 1]) }}')">
                            @csrf
                            @can('copy_mcp_grants')
                                @unless($fiscalYear->closing_recalculation_step)
                                    <label class="flex gap-2 items-center mb-3"><input type="checkbox" name="copy_mcp_grants" value="1" class="checkbox checkbox-sm">{{ __('Copy external MCP access from the source fiscal year') }}</label>
                                @endunless
                            @endcan
                            <button type="submit" class="btn btn-warning gap-2 {{ !$step3Enabled ? 'btn-disabled' : '' }}" @disabled(!$step3Enabled)>
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                                </svg>
                                {{ $fiscalYear->closing_recalculation_step ? __('Recalculate Closing Document') : __('Close Permanent Accounts & Open New Year') }}
                            </button>
                        </form>
                    @endif
                </div>
            </div>

            {{-- Bottom navigation --}}
            <div class="card-actions justify-start mt-4">
                <a href="{{ route('companies.index') }}" class="btn btn-ghost gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                    </svg>
                    {{ __('Back to Companies') }}
                </a>
            </div>

        </div>
    </div>
</x-platform-layout>
