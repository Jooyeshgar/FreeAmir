<?php

namespace App\Services;

use App\Enums\InvoiceType;
use App\Models\BankAccount;
use App\Models\Config;
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OnboardingWizardService
{
    public const OPENING_DOCUMENT_CONFIG_KEY = 'OPENING_DOCUMENT_ID';

    public const OPENING_AMOUNT_PATTERN = '^(?:[0-9]{1,12}|[0-9]{1,3}(?:,[0-9]{3}){1,3})(?:\.[0-9]{1,2})?$';

    public const OPENING_AMOUNT_CHARACTERS = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '٬' => ',', '٫' => '.',
    ];

    public function __construct(
        private readonly SubjectService $subjectService,
    ) {}

    public function canAccessWizard(User $user): bool
    {
        return in_array(true, $this->setupPermissions($user), true);
    }

    private function setupPermissions(User $user): array
    {
        return [
            'bankAccountsCreate' => $user->can('bank-accounts.create') || $user->can('bank-accounts.*'),
            'customersCreate' => $user->can('customers.create') || $user->can('customers.*'),
            'subjectsCreate' => $user->can('subjects.create') || $user->can('subjects.*'),
            'productsCreate' => $user->can('products.create') || $user->can('products.*'),
            'invoicesCreate' => $user->can('invoices.create') || $user->can('invoices.*'),
            'documentsCreate' => $user->can('documents.create') || $user->can('documents.*'),
        ];
    }

    /**
     * Build the available dashboard checklist steps without loading the wizard's record lists.
     */
    public function stepDefinitions(User $user): array
    {
        $permissions = $this->setupPermissions($user);
        $partnersRoot = $permissions['subjectsCreate'] ? $this->findPartnersRootSubject() : null;

        return $this->applySkips($user, $this->buildStepDefinitions(
            $permissions,
            $permissions['bankAccountsCreate'] ? BankAccount::query()->count() : 0,
            $permissions['customersCreate'] ? Customer::query()->count() : 0,
            $partnersRoot ? Subject::query()->where('parent_id', $partnersRoot->id)->where('code', '!=', '068001')->count() : 0,
            $permissions['productsCreate'] && ! $permissions['invoicesCreate'] ? Product::query()->count() : 0,
            $permissions['invoicesCreate'] ? Invoice::query()->where('invoice_type', InvoiceType::BEGINNING_INVENTORY)->count() : 0,
            $permissions['documentsCreate'] ? $this->findManualOpeningDocument() : null,
        ));
    }

    private function applySkips(User $user, array $steps): array
    {
        $skipped = DB::table('onboarding_skipped_steps')
            ->where('fiscal_year_id', getActiveFiscalYear())
            ->where('user_id', $user->id)
            ->pluck('step');

        return array_map(function (array $step) use ($skipped): array {
            $step['skipped'] = ! $step['completed'] && $skipped->contains($step['key']);

            return $step;
        }, $steps);
    }

    public function setStepSkipped(User $user, string $step, bool $skipped): void
    {
        $fiscalYearId = (int) getActiveFiscalYear();
        abort_unless($user->fiscalYears()->whereKey($fiscalYearId)->exists(), 403);
        app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYearId);

        if (! in_array($step, array_column($this->stepDefinitions($user), 'key'), true)) {
            throw ValidationException::withMessages(['step' => __('This setup step is unavailable.')]);
        }

        $key = ['fiscal_year_id' => $fiscalYearId, 'user_id' => $user->id, 'step' => $step];
        if ($skipped) {
            DB::table('onboarding_skipped_steps')->insertOrIgnore($key);
        } else {
            DB::table('onboarding_skipped_steps')->where($key)->delete();
        }
    }

    /**
     * Share the same visible steps and completion rules between the dashboard and wizard.
     *
     * @return list<array{key: string, title: string, subtitle: string, completed: bool, permitted: bool, url: string}>
     */
    private function buildStepDefinitions(
        array $permissions,
        int $banksCount,
        int $customersCount,
        int $customPartnersCount,
        int $productsCount,
        int $beginningInvoicesCount,
        ?Document $openingDocument,
    ): array {
        $inventoryUsesInvoices = $permissions['invoicesCreate'];

        $steps = [
            [
                'key' => 'banks',
                'title' => __('Bank accounts'),
                'subtitle' => $banksCount > 0
                    ? __(':count registered', ['count' => formatNumber($banksCount)])
                    : __('Business bank accounts'),
                'completed' => $banksCount > 0,
                'permitted' => $permissions['bankAccountsCreate'],
                'url' => route('onboarding.wizard', ['step' => 'banks']),
            ],
            [
                'key' => 'customers',
                'title' => __('Customers & suppliers'),
                'subtitle' => $customersCount > 0
                    ? __(':count registered', ['count' => formatNumber($customersCount)])
                    : __('Opening debtors & creditors'),
                'completed' => $customersCount > 0,
                'permitted' => $permissions['customersCreate'],
                'url' => route('onboarding.wizard', ['step' => 'customers']),
            ],
            [
                'key' => 'partners',
                'title' => __('Partners & shareholders'),
                'subtitle' => $customPartnersCount > 0
                    ? __(':count partners', ['count' => formatNumber($customPartnersCount)])
                    : __('Partner current accounts'),
                'completed' => $customPartnersCount > 0,
                'permitted' => $permissions['subjectsCreate'],
                'url' => route('onboarding.wizard', ['step' => 'partners']),
            ],
            [
                'key' => 'inventory',
                'title' => match (true) {
                    ! $inventoryUsesInvoices => __('Products'),
                    ! $permissions['productsCreate'] => __('Beginning Inventory'),
                    default => __('Products & beginning inventory'),
                },
                'subtitle' => $inventoryUsesInvoices
                    ? ($beginningInvoicesCount > 0
                        ? __(':count opening invoice(s)', ['count' => formatNumber($beginningInvoicesCount)])
                        : __('Warehouse opening stock'))
                    : __('Defined products'),
                'completed' => $inventoryUsesInvoices ? $beginningInvoicesCount > 0 : $productsCount > 0,
                'permitted' => $permissions['productsCreate'] || $inventoryUsesInvoices,
                'url' => route('onboarding.wizard', ['step' => 'inventory']),
            ],
            [
                'key' => 'opening',
                'title' => __('Opening document'),
                'subtitle' => $openingDocument
                    ? __('Document #:number recorded', ['number' => formatNumber($openingDocument->number)])
                    : __('Opening balances'),
                'completed' => $openingDocument !== null,
                'permitted' => $permissions['documentsCreate'],
                'url' => route('onboarding.wizard', ['step' => 'opening']),
            ],
        ];

        return collect($steps)->where('permitted', true)->values()->all();
    }

    /**
     * Build full wizard state, step progress, and step-specific data for the active fiscal year.
     *
     * @return array<string, mixed>
     */
    public function wizardData(User $user, mixed $requestedStep): array
    {
        $fiscalYear = FiscalYear::with('company')->find(getActiveFiscalYear());

        $permissions = $this->setupPermissions($user);
        $showInventory = $permissions['productsCreate'] || $permissions['invoicesCreate'];
        $canViewProducts = $showInventory && ($permissions['productsCreate'] || $user->can('products.index'));
        $canViewInvoices = $showInventory && ($permissions['invoicesCreate'] || $user->can('invoices.index'));

        $bankAccounts = $permissions['bankAccountsCreate'] ? BankAccount::with('bank')->latest('id')->get() : collect();
        $customers = $permissions['customersCreate'] ? Customer::with(['group', 'subject'])->latest('id')->get() : collect();
        $partnersRoot = $permissions['subjectsCreate'] ? $this->findPartnersRootSubject() : null;
        $partnerSubjects = $partnersRoot
            ? Subject::query()
                ->where('parent_id', $partnersRoot->id)
                ->withCount('transactions')
                ->orderBy('code')
                ->get()
            : collect();

        $customPartners = $partnerSubjects->where('code', '!=', '068001')->values();

        $productsCount = $canViewProducts ? Product::query()->count() : 0;
        $beginningInvoices = $canViewInvoices
            ? Invoice::query()
                ->where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
                ->with('warehouse')
                ->latest('id')
                ->get()
            : collect();

        $openingDocument = $permissions['documentsCreate'] ? $this->findManualOpeningDocument() : null;
        $steps = $this->applySkips($user, $this->buildStepDefinitions(
            $permissions,
            $bankAccounts->count(),
            $customers->count(),
            $customPartners->count(),
            $productsCount,
            $beginningInvoices->count(),
            $openingDocument,
        ));
        $stepKeys = [...array_column($steps, 'key'), 'done'];
        $firstPendingStep = collect($steps)->first(fn (array $step) => ! $step['completed'] && ! $step['skipped']);
        $activeStep = in_array($requestedStep, $stepKeys, true) ? $requestedStep : ($firstPendingStep['key'] ?? 'done');
        $completedCount = collect($steps)->where('completed', true)->count();
        $totalCount = count($steps);

        return [
            'fiscalYear' => $fiscalYear,
            'activeStep' => $activeStep,
            'steps' => $steps,
            'completedCount' => $completedCount,
            'totalCount' => $totalCount,
            'percentage' => $totalCount > 0 ? (int) round(($completedCount / $totalCount) * 100) : 0,
            'bankAccounts' => $bankAccounts,
            'customers' => $customers,
            'partnersRoot' => $partnersRoot,
            'partnerSubjects' => $partnerSubjects,
            'productsCount' => $productsCount,
            'beginningInvoices' => $beginningInvoices,
            'beginningInventoryTotal' => (float) $beginningInvoices->sum('amount'),
            'openingDocument' => $openingDocument,
            'openingGroups' => ($activeStep === 'opening' && ! $openingDocument) ? $this->openingBalanceSubjectGroups() : [],
            'permissions' => $permissions + [
                'subjectsDestroy' => $user->can('subjects.destroy') || $user->can('subjects.*'),
                'productsView' => $canViewProducts,
                'invoicesView' => $canViewInvoices,
            ],
        ];
    }

    /**
     * Create a partner/shareholder sub-subject under root subject 068 (جاری شرکا).
     */
    public function createPartner(string $name): Subject
    {
        $root = $this->findPartnersRootSubject();
        if (! $root) {
            throw ValidationException::withMessages([
                'name' => [__('Partners parent subject (068) was not found in the active fiscal year.')],
            ]);
        }

        return $this->subjectService->createSubject([
            'name' => trim($name),
            'parent_id' => $root->id,
        ]);
    }

    /**
     * Delete a partner sub-subject under 068 if it has no transactions and is not the default 068001 subject.
     */
    public function deletePartner(Subject $subject): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        $root = $this->findPartnersRootSubject();
        if (! $root || (int) $subject->parent_id !== (int) $root->id || $subject->code === '068001') {
            throw ValidationException::withMessages([
                'partner' => [__('This subject cannot be removed from the partners list.')],
            ]);
        }

        if ($subject->transactions()->exists()) {
            throw ValidationException::withMessages([
                'partner' => [__('Cannot delete a partner account that already has accounting transactions.')],
            ]);
        }

        $subject->delete();
    }

    /**
     * Create a balanced opening accounting document from wizard balance rows.
     *
     * @param  array<int, array{subject_id: int|string, side: string, amount: mixed, desc?: ?string}>  $entries
     */
    public function createOpeningDocument(User $user, string $date, array $entries, bool $approve = false): Document
    {
        $fiscalYearId = (int) getActiveFiscalYear();
        $fiscalYear = app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYearId);
        [$start, $end] = $fiscalYear->range();
        if ($date < $start->toDateString() || $date > $end->toDateString()) {
            throw ValidationException::withMessages([
                'date' => [__('The :attribute must be within the selected fiscal year (:from to :to).', [
                    'attribute' => __('Opening document date'),
                    'from' => formatDate($start),
                    'to' => formatDate($end),
                ])],
            ]);
        }

        $normalized = [];
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($entries as $entry) {
            $rawAmount = $entry['amount'] ?? '';
            $amount = is_scalar($rawAmount) ? trim(strtr((string) $rawAmount, self::OPENING_AMOUNT_CHARACTERS)) : null;
            if ($amount === '') {
                continue;
            }
            if ($amount === null || ! preg_match('/'.self::OPENING_AMOUNT_PATTERN.'/D', $amount)) {
                throw ValidationException::withMessages([
                    'entries' => [__('Enter a valid opening balance amount.')],
                ]);
            }

            $amountInCents = (int) round((float) str_replace(',', '', $amount) * 100);
            if ($amountInCents === 0) {
                continue;
            }

            $subjectId = (int) ($entry['subject_id'] ?? 0);
            $side = ($entry['side'] ?? 'debit') === 'credit' ? 'credit' : 'debit';

            if ($subjectId <= 0) {
                continue;
            }

            $normalized[] = [
                'subject_id' => $subjectId,
                'side' => $side,
                'amount' => $amountInCents / 100,
                'desc' => trim((string) ($entry['desc'] ?? '')) ?: __('Opening balance'),
            ];

            if ($side === 'debit') {
                $totalDebit += $amountInCents;
            } else {
                $totalCredit += $amountInCents;
            }
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'entries' => [__('Please enter at least one opening balance amount.')],
            ]);
        }

        $subjectIds = collect($normalized)->pluck('subject_id')->unique()->values();
        $validSubjectCount = Subject::query()
            ->whereIn('id', $subjectIds)
            ->where('is_permanent', true)
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('subjects as child_subjects')
                    ->whereColumn('child_subjects.parent_id', 'subjects.id');
            })
            ->count();
        if ($validSubjectCount !== $subjectIds->count()) {
            throw ValidationException::withMessages([
                'entries' => [__('One or more selected subjects are invalid for an opening document.')],
            ]);
        }

        $difference = $totalDebit - $totalCredit;
        if ($difference !== 0) {
            throw ValidationException::withMessages([
                'entries' => [__('Opening document must be balanced. Difference: :diff', ['diff' => formatNumber(abs($difference) / 100)])],
            ]);
        }

        $transactions = collect($normalized)->map(fn (array $row): array => [
            'subject_id' => $row['subject_id'],
            'value' => $row['side'] === 'credit' ? $row['amount'] : -$row['amount'],
            'desc' => $row['desc'],
        ])->all();

        $documentData = [
            'title' => __('Opening Document'),
            'date' => $date,
            'fiscal_year_id' => $fiscalYearId,
        ];

        return DB::transaction(function () use ($user, $fiscalYearId, $documentData, $transactions, $approve): Document {
            // Serialize submissions even when there is no opening document to lock.
            $fiscalYear = FiscalYear::query()->whereKey($fiscalYearId)->lockForUpdate()->firstOrFail();
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);

            $existing = $this->findManualOpeningDocument();
            if ($existing) {
                throw ValidationException::withMessages([
                    'entries' => [__('An opening document (#:number) has already been recorded for this fiscal year.', ['number' => formatNumber($existing->number)])],
                ]);
            }

            $document = DocumentService::createDocument($user, $documentData, $transactions);

            if ($approve && ($user->can('documents.approve') || $user->can('documents.*'))) {
                DocumentService::changeDocumentStatus($document, $user, 'approved');
            }

            Config::query()->updateOrCreate(
                [
                    'key' => self::OPENING_DOCUMENT_CONFIG_KEY,
                    'fiscal_year_id' => $fiscalYearId,
                ],
                [
                    'value' => (string) $document->id,
                    'type' => 'integer',
                    'category' => 'accounting',
                    'desc' => 'Opening document ID',
                ],
            );

            return $document->refresh();
        });
    }

    /**
     * Group leaf permanent subjects into clear opening-balance categories.
     *
     * Assumes the default SubjectSeeder chart-of-accounts code prefixes (010, 011, 012, 068, 013-018, 020-023, 030).
     *
     * @return list<array{key: string, title: string, defaultSide: string, subjects: Collection<int, Subject>}>
     */
    public function openingBalanceSubjectGroups(): array
    {
        $leafSubjects = Subject::query()
            ->where('is_permanent', true)
            ->whereDoesntHave('children')
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'parent_id', 'type']);

        $matchPrefixes = fn (array $prefixes): Collection => $leafSubjects
            ->filter(function (Subject $subject) use ($prefixes): bool {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($subject->code, $prefix)) {
                        return true;
                    }
                }

                return false;
            })
            ->values();

        $groups = [
            [
                'key' => 'banks',
                'title' => __('Bank accounts'),
                'defaultSide' => 'debit',
                'subjects' => $matchPrefixes(['010']),
            ],
            [
                'key' => 'cash',
                'title' => __('Cash & petty cash'),
                'defaultSide' => 'debit',
                'subjects' => $matchPrefixes(['011']),
            ],
            [
                'key' => 'customers',
                'title' => __('Customers & suppliers'),
                'defaultSide' => 'debit',
                'subjects' => $matchPrefixes(['012']),
            ],
            [
                'key' => 'partners',
                'title' => __('Partners & shareholders'),
                'defaultSide' => 'credit',
                'subjects' => $matchPrefixes(['068']),
            ],
            [
                'key' => 'assets',
                'title' => __('Other assets'),
                'defaultSide' => 'debit',
                'subjects' => $matchPrefixes(['013', '016', '017', '018']),
            ],
            [
                'key' => 'liabilities',
                'title' => __('Liabilities'),
                'defaultSide' => 'credit',
                'subjects' => $matchPrefixes(['020', '022', '023']),
            ],
            [
                'key' => 'equity',
                'title' => __('Equity & capital'),
                'defaultSide' => 'credit',
                'subjects' => $matchPrefixes(['030']),
            ],
        ];

        $groupedSubjects = collect($groups)->flatMap(fn (array $group) => $group['subjects']);
        $groups[] = [
            'key' => 'other',
            'title' => __('Other accounts'),
            'defaultSide' => 'debit',
            'subjects' => $leafSubjects->diff($groupedSubjects),
        ];

        return array_values(array_filter($groups, fn (array $group) => $group['subjects']->isNotEmpty()));
    }

    private function findPartnersRootSubject(): ?Subject
    {
        return Subject::query()
            ->where('code', '068')
            ->whereNull('parent_id')
            ->first();
    }

    public static function openingDocumentTitles(): array
    {
        return array_unique([
            __('Opening Document'),
            'سند افتتاحیه',
            'Opening Document',
            __('Fiscal year opening Document', [], 'en'),
            __('Fiscal year opening Document', [], 'fa'),
        ]);
    }

    public function findManualOpeningDocument(): ?Document
    {
        $configuredId = Config::query()
            ->where('key', self::OPENING_DOCUMENT_CONFIG_KEY)
            ->value('value');

        if ($configuredId !== null && ctype_digit((string) $configuredId)) {
            $configured = Document::query()->find((int) $configuredId);
            if ($configured) {
                return $configured;
            }
        }

        return Document::query()
            ->whereNull('documentable_type')
            ->whereIn('title', self::openingDocumentTitles())
            ->latest('id')
            ->first();
    }
}
