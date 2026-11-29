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
    public const STEPS = ['banks', 'customers', 'partners', 'inventory', 'opening', 'done'];

    public const OPENING_DOCUMENT_CONFIG_KEY = 'OPENING_DOCUMENT_ID';

    public function __construct(
        private readonly SubjectService $subjectService,
    ) {}

    public function canAccessWizard(User $user): bool
    {
        return $user->can('bank-accounts.create') || $user->can('bank-accounts.*')
            || $user->can('customers.create') || $user->can('customers.*')
            || $user->can('subjects.create') || $user->can('subjects.*')
            || $user->can('products.create') || $user->can('products.*')
            || $user->can('invoices.create') || $user->can('invoices.*')
            || $user->can('documents.create') || $user->can('documents.*');
    }

    /**
     * Normalize requested step key to a valid wizard step.
     */
    public function resolveStep(?string $requestedStep): string
    {
        if (is_string($requestedStep) && in_array($requestedStep, self::STEPS, true)) {
            return $requestedStep;
        }

        return 'banks';
    }

    /**
     * Build the ordered wizard step definitions (single source of truth for dashboard checklist and wizard).
     *
     * @return list<array{key: string, title: string, subtitle: string, completed: bool, permitted: bool, url: string}>
     */
    public function stepDefinitions(User $user): array
    {
        $canViewBanks = $user->can('bank-accounts.index') || $user->can('bank-accounts.create') || $user->can('bank-accounts.*');
        $canViewCustomers = $user->can('customers.index') || $user->can('customers.create') || $user->can('customers.*');
        $canViewSubjects = $user->can('subjects.index') || $user->can('subjects.create') || $user->can('subjects.*');
        $canViewInvoices = $user->can('invoices.index') || $user->can('invoices.create') || $user->can('invoices.*');
        $canViewDocuments = $user->can('documents.index') || $user->can('documents.create') || $user->can('documents.*');

        $banksCount = $canViewBanks ? BankAccount::query()->count() : 0;
        $customersCount = $canViewCustomers ? Customer::query()->count() : 0;

        $partnersRoot = $canViewSubjects ? $this->findPartnersRootSubject() : null;
        $customPartnersCount = $partnersRoot
            ? Subject::query()
                ->where('parent_id', $partnersRoot->id)
                ->where('code', '!=', '068001')
                ->count()
            : 0;

        $beginningInvoicesCount = $canViewInvoices
            ? Invoice::query()->where('invoice_type', InvoiceType::BEGINNING_INVENTORY)->count()
            : 0;

        $openingDocument = $canViewDocuments ? $this->findManualOpeningDocument() : null;

        return [
            [
                'key' => 'banks',
                'title' => __('Bank accounts'),
                'subtitle' => $banksCount > 0
                    ? __(':count registered', ['count' => formatNumber($banksCount)])
                    : __('Business bank accounts'),
                'completed' => $banksCount > 0,
                'permitted' => $user->can('bank-accounts.create') || $user->can('bank-accounts.*'),
                'url' => route('onboarding.wizard', ['step' => 'banks']),
            ],
            [
                'key' => 'customers',
                'title' => __('Customers & suppliers'),
                'subtitle' => $customersCount > 0
                    ? __(':count registered', ['count' => formatNumber($customersCount)])
                    : __('Opening debtors & creditors'),
                'completed' => $customersCount > 0,
                'permitted' => $user->can('customers.create') || $user->can('customers.*'),
                'url' => route('onboarding.wizard', ['step' => 'customers']),
            ],
            [
                'key' => 'partners',
                'title' => __('Partners & shareholders'),
                'subtitle' => $customPartnersCount > 0
                    ? __(':count partners', ['count' => formatNumber($customPartnersCount)])
                    : __('Partner current accounts'),
                'completed' => $customPartnersCount > 0,
                'permitted' => $user->can('subjects.create') || $user->can('subjects.*'),
                'url' => route('onboarding.wizard', ['step' => 'partners']),
            ],
            [
                'key' => 'inventory',
                'title' => __('Products & beginning inventory'),
                'subtitle' => $beginningInvoicesCount > 0
                    ? __(':count opening invoice(s)', ['count' => formatNumber($beginningInvoicesCount)])
                    : __('Warehouse opening stock'),
                'completed' => $beginningInvoicesCount > 0,
                'permitted' => $user->can('products.create') || $user->can('products.*')
                    || $user->can('invoices.create') || $user->can('invoices.*'),
                'url' => route('onboarding.wizard', ['step' => 'inventory']),
            ],
            [
                'key' => 'opening',
                'title' => __('Opening document'),
                'subtitle' => $openingDocument
                    ? __('Document #:number recorded', ['number' => formatNumber($openingDocument->number)])
                    : __('Opening balances'),
                'completed' => $openingDocument !== null,
                'permitted' => $user->can('documents.create') || $user->can('documents.*'),
                'url' => route('onboarding.wizard', ['step' => 'opening']),
            ],
        ];
    }

    /**
     * Build full wizard state, step progress, and step-specific data for the active fiscal year.
     *
     * @return array<string, mixed>
     */
    public function wizardData(User $user, string $activeStep): array
    {
        $fiscalYear = FiscalYear::with('company')->find(getActiveFiscalYear());

        $canViewBanks = $user->can('bank-accounts.index') || $user->can('bank-accounts.create') || $user->can('bank-accounts.*');
        $canViewCustomers = $user->can('customers.index') || $user->can('customers.create') || $user->can('customers.*');
        $canViewSubjects = $user->can('subjects.index') || $user->can('subjects.create') || $user->can('subjects.*');
        $canViewProducts = $user->can('products.index') || $user->can('products.create') || $user->can('products.*');
        $canViewInvoices = $user->can('invoices.index') || $user->can('invoices.create') || $user->can('invoices.*');
        $canViewDocuments = $user->can('documents.index') || $user->can('documents.create') || $user->can('documents.*');

        $bankAccounts = $canViewBanks
            ? BankAccount::with('bank')->latest('id')->get()
            : collect();
        $customers = $canViewCustomers
            ? Customer::with(['group', 'subject'])->latest('id')->get()
            : collect();
        $partnersRoot = $canViewSubjects ? $this->findPartnersRootSubject() : null;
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

        $openingDocument = $canViewDocuments ? $this->findManualOpeningDocument() : null;
        $beginningInventoryTotal = (float) $beginningInvoices->sum('amount');

        $stepDefinitions = [
            [
                'key' => 'banks',
                'title' => __('Bank accounts'),
                'subtitle' => $bankAccounts->isNotEmpty()
                    ? __(':count registered', ['count' => formatNumber($bankAccounts->count())])
                    : __('Business bank accounts'),
                'completed' => $bankAccounts->isNotEmpty(),
            ],
            [
                'key' => 'customers',
                'title' => __('Customers & suppliers'),
                'subtitle' => $customers->isNotEmpty()
                    ? __(':count registered', ['count' => formatNumber($customers->count())])
                    : __('Opening debtors & creditors'),
                'completed' => $customers->isNotEmpty(),
            ],
            [
                'key' => 'partners',
                'title' => __('Partners & shareholders'),
                'subtitle' => $customPartners->isNotEmpty()
                    ? __(':count partners', ['count' => formatNumber($customPartners->count())])
                    : __('Partner current accounts'),
                'completed' => $customPartners->isNotEmpty(),
            ],
            [
                'key' => 'inventory',
                'title' => __('Products & beginning inventory'),
                'subtitle' => $beginningInvoices->isNotEmpty()
                    ? __(':count opening invoice(s)', ['count' => formatNumber($beginningInvoices->count())])
                    : __('Warehouse opening stock'),
                'completed' => $beginningInvoices->isNotEmpty(),
            ],
            [
                'key' => 'opening',
                'title' => __('Opening document'),
                'subtitle' => $openingDocument
                    ? __('Document #:number recorded', ['number' => formatNumber($openingDocument->number)])
                    : __('Opening balances'),
                'completed' => $openingDocument !== null,
            ],
        ];

        $completedCount = collect($stepDefinitions)->where('completed', true)->count();
        $totalCount = count($stepDefinitions);

        return [
            'fiscalYear' => $fiscalYear,
            'activeStep' => $activeStep,
            'steps' => $stepDefinitions,
            'completedCount' => $completedCount,
            'totalCount' => $totalCount,
            'percentage' => (int) round(($completedCount / $totalCount) * 100),
            'bankAccounts' => $bankAccounts,
            'customers' => $customers,
            'partnersRoot' => $partnersRoot,
            'partnerSubjects' => $partnerSubjects,
            'productsCount' => $productsCount,
            'beginningInvoices' => $beginningInvoices,
            'beginningInventoryTotal' => $beginningInventoryTotal,
            'openingDocument' => $openingDocument,
            'openingGroups' => ($activeStep === 'opening' && $canViewDocuments && ! $openingDocument) ? $this->openingBalanceSubjectGroups() : [],
            'permissions' => [
                'bankAccountsCreate' => $user->can('bank-accounts.create') || $user->can('bank-accounts.*'),
                'customersCreate' => $user->can('customers.create') || $user->can('customers.*'),
                'subjectsCreate' => $user->can('subjects.create') || $user->can('subjects.*'),
                'subjectsDestroy' => $user->can('subjects.destroy') || $user->can('subjects.*'),
                'productsCreate' => $user->can('products.create') || $user->can('products.*'),
                'invoicesCreate' => $user->can('invoices.create') || $user->can('invoices.*'),
                'documentsCreate' => $user->can('documents.create') || $user->can('documents.*'),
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
        app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYearId);

        $normalized = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($entries as $entry) {
            $amount = round((float) convertToFloat($entry['amount'] ?? 0), 2);
            if ($amount <= 0) {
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
                'amount' => $amount,
                'desc' => trim((string) ($entry['desc'] ?? '')) ?: __('Opening balance'),
            ];

            if ($side === 'debit') {
                $totalDebit += $amount;
            } else {
                $totalCredit += $amount;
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

        $difference = round($totalDebit - $totalCredit, 2);
        if (abs($difference) >= 0.01) {
            throw ValidationException::withMessages([
                'entries' => [__('Opening document must be balanced. Difference: :diff', ['diff' => formatNumber(abs($difference))])],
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
    private function openingBalanceSubjectGroups(): array
    {
        $allSubjects = Subject::query()
            ->where('is_permanent', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'parent_id', 'type']);

        $parentIds = $allSubjects->pluck('parent_id')->filter()->unique()->flip();
        $leafSubjects = $allSubjects->filter(fn (Subject $s) => ! isset($parentIds[$s->id]))->values();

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

        return array_values(array_filter($groups, fn (array $group) => $group['subjects']->isNotEmpty()));
    }

    private function findPartnersRootSubject(): ?Subject
    {
        return Subject::query()
            ->where('code', '068')
            ->whereNull('parent_id')
            ->first();
    }

    private function findManualOpeningDocument(): ?Document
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

        $openingTitle = __('Opening Document');

        return Document::query()
            ->whereNull('documentable_type')
            ->where(function ($query) use ($openingTitle) {
                $query->where('title', $openingTitle)
                    ->orWhere('title', 'سند افتتاحیه')
                    ->orWhere('title', 'Opening Document')
                    ->orWhere('title', __('Fiscal year opening Document', [], 'en'))
                    ->orWhere('title', __('Fiscal year opening Document', [], 'fa'));
            })
            ->latest('id')
            ->first();
    }
}
