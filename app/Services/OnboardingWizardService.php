<?php

namespace App\Services;

use App\Enums\InvoiceType;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OnboardingWizardService
{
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
            $partnersRoot ? Subject::query()->where('parent_id', $partnersRoot->id)->count() : 0,
            $permissions['productsCreate'] && ! $permissions['invoicesCreate'] ? Product::query()->count() : 0,
            $permissions['invoicesCreate'] ? Invoice::query()->where('invoice_type', InvoiceType::BEGINNING_INVENTORY)->count() : 0,
            $permissions['documentsCreate'] ? $this->findOpeningDocument() : null,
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
     * Whether every setup step available to the user is done.
     */
    public function isComplete(User $user): bool
    {
        $steps = $this->stepDefinitions($user);

        return $steps !== [] && ! in_array(false, array_column($steps, 'completed'), true);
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

        $productsCount = $canViewProducts ? Product::query()->count() : 0;
        $beginningInvoices = $canViewInvoices
            ? Invoice::query()
                ->where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
                ->with('warehouse')
                ->latest('id')
                ->get()
            : collect();

        $openingDocument = $permissions['documentsCreate'] ? $this->findOpeningDocument() : null;
        $steps = $this->applySkips($user, $this->buildStepDefinitions(
            $permissions,
            $bankAccounts->count(),
            $customers->count(),
            $partnerSubjects->count(),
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
            'openingDocumentDifference' => $openingDocument ? round((float) $openingDocument->transactions()->sum('value'), 2) : 0.0,
            'openingDocumentTotal' => $openingDocument ? abs((float) $openingDocument->transactions()->where('value', '<', 0)->sum('value')) : 0,
            'permissions' => $permissions + [
                'subjectsDestroy' => $user->can('subjects.destroy') || $user->can('subjects.*'),
                'productsView' => $canViewProducts,
                'invoicesView' => $canViewInvoices,
            ],
        ];
    }

    /**
     * Create a partner/shareholder sub-subject under the configured partners current account subject (partners_current).
     */
    public function createPartner(string $name): Subject
    {
        $root = $this->findPartnersRootSubject();
        if (! $root) {
            throw ValidationException::withMessages([
                'name' => [__('Partners current account subject is not configured or was not found in the active fiscal year.')],
            ]);
        }

        return $this->subjectService->createSubject([
            'name' => trim($name),
            'parent_id' => $root->id,
        ]);
    }

    /**
     * Delete a partner sub-subject under the partners root if it has no transactions.
     */
    public function deletePartner(Subject $subject): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        $root = $this->findPartnersRootSubject();
        if (! $root || (int) $subject->parent_id !== (int) $root->id) {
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

    private function findPartnersRootSubject(): ?Subject
    {
        return $this->configuredSubject('partners_current');
    }

    /**
     * Resolve a subject selected in management configs (config('amir.<key>') holds its id).
     */
    private function configuredSubject(string $configKey): ?Subject
    {
        $subjectId = (int) config('amir.'.$configKey);

        return $subjectId > 0 ? Subject::query()->find($subjectId) : null;
    }

    /**
     * By convention the opening document is the fiscal year's document number 1.
     */
    private function findOpeningDocument(): ?Document
    {
        return Document::query()->where('number', 1)->first();
    }
}
