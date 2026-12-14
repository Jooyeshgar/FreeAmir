<?php

namespace App\Ai\Tools;

use App\Enums\BankAccountType;
use App\Enums\InvoiceType;
use App\Http\Requests\StoreBankAccountRequest;
use App\Http\Requests\StoreInvoiceRequest;
use App\Http\Requests\StoreTransactionRequest;
use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\AccountingTool;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Subject;
use App\Services\BankAccountService;
use App\Services\DocumentService;
use App\Services\FiscalYearMutationGuard;
use App\Services\InvoiceNumberService;
use App\Services\InvoiceService;
use App\Services\OnboardingWizardService;
use App\Services\SubjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class CompanySetupTool extends AccountingTool
{
    public const ACTIONS = [
        'get_company_setup' => 'Check company setup progress, available records, and setup instructions.',
        'search_setup_banks' => 'Find banks and existing bank accounts by name in company setup.',
        'create_setup_bank_account' => 'Propose a bank account for the active fiscal year.',
        'create_setup_cash_account' => 'Propose a named cash or petty cash subject in the active fiscal year.',
        'create_setup_partner' => 'Propose a partner current account in the active fiscal year.',
        'create_beginning_inventory' => 'Propose a beginning inventory draft for one warehouse.',
        'create_opening_document' => 'Propose the balanced opening document draft (document number 1) for the active fiscal year.',
        'set_company_setup_step' => 'Propose skipping or resuming a company setup step.',
    ];

    public function __construct(string $action, private readonly OnboardingWizardService $wizard)
    {
        $this->name = $action;
        $this->description = self::ACTIONS[$action];
        $this->readOnlyHint = in_array($action, ['get_company_setup', 'search_setup_banks'], true);
    }

    public function shouldRegister(): bool
    {
        $user = ContextResolver::authContext()?->user;
        if (! $user) {
            return false;
        }

        $permission = match ($this->name) {
            'search_setup_banks', 'create_setup_bank_account' => 'bank-accounts.store',
            'create_setup_cash_account' => 'subjects.store',
            'create_setup_partner' => 'subjects.create',
            'create_beginning_inventory' => 'invoices.store',
            'create_opening_document' => 'documents.create',
            default => null,
        };

        return $permission
            ? ($user->can($permission) || $user->can(str($permission)->beforeLast('.')->append('.*')->toString()))
            : $this->wizard->canAccessWizard($user);
    }

    public function schema(JsonSchema $schema): array
    {
        $subjectId = $schema->integer()->min(1)->required();
        $name = $schema->string()->max(100)->required();
        $date = $schema->string()->description('Gregorian date (YYYY-MM-DD) within the active fiscal year.')->required();

        return match ($this->name) {
            'get_company_setup' => ['step' => $schema->string()->enum(['banks', 'customers', 'partners', 'inventory', 'opening']), 'query' => $schema->string()->max(100)->description('Optional account or record name, number, or code to filter the selected step.')],
            'search_setup_banks' => ['query' => $name],
            'create_setup_bank_account' => [
                'name' => $schema->string()->max(20)->required(),
                'bank_id' => $subjectId,
                'number' => $schema->string()->max(40)->required(),
                'type' => $schema->integer()->enum([1, 2, 3, 4])->description('1 current, 2 savings, 3 interest-free loan, 4 other.')->required(),
                'iban' => $schema->string()->max(34),
                'owner' => $schema->string()->max(100),
            ],
            'create_setup_cash_account' => ['name' => $schema->string()->max(60)->required()],
            'create_setup_partner' => ['name' => $name],
            'create_beginning_inventory' => [
                'date' => $date,
                'warehouse_id' => $subjectId,
                'items' => $schema->array()->min(1)->max(100)->items($schema->object([
                    'product_id' => $subjectId,
                    'quantity' => $schema->number()->min(1)->required(),
                    'unit' => $schema->number()->min(0)->description('Unit cost in the active company currency.')->required(),
                ])->withoutAdditionalProperties())->required(),
            ],
            'create_opening_document' => [
                'date' => $date,
                'entries' => $schema->array()->min(2)->max(100)->items($schema->object([
                    'subject_id' => $subjectId,
                    'side' => $schema->string()->enum(['debit', 'credit'])->required(),
                    'amount' => $schema->string()->description('Positive amount in the active company currency.')->required(),
                    'desc' => $schema->string()->max(255),
                ])->withoutAdditionalProperties())->required(),
            ],
            'set_company_setup_step' => [
                'step' => $schema->string()->enum(['banks', 'customers', 'partners', 'inventory', 'opening'])->required(),
                'skipped' => $schema->boolean()->required(),
            ],
        };
    }

    protected function rules(): array
    {
        $name = ['required', 'string', 'max:100'];
        $date = ['required', 'date_format:Y-m-d'];
        $id = ['required', 'integer', 'min:1'];
        $step = 'in:banks,customers,partners,inventory,opening';

        return ['fiscal_year_id' => $id] + match ($this->name) {
            'get_company_setup' => ['step' => ['sometimes', $step], 'query' => ['sometimes', 'string', 'max:100']],
            'search_setup_banks' => ['query' => $name],
            'create_setup_bank_account' => [
                'name' => ['required', 'string', 'max:20'],
                'bank_id' => $id,
                'number' => ['required', 'string', 'max:40'],
                'type' => ['required', 'integer', 'in:1,2,3,4'],
                'iban' => ['nullable', 'string', 'max:34'],
                'owner' => ['nullable', 'string', 'max:100'],
            ],
            'create_setup_cash_account' => ['name' => ['required', 'string', 'max:60']],
            'create_setup_partner' => ['name' => $name],
            'create_beginning_inventory' => [
                'date' => $date,
                'warehouse_id' => $id,
                'items' => ['required', 'array', 'min:1', 'max:100'],
                'items.*' => ['required', 'array:product_id,quantity,unit'],
                'items.*.product_id' => [...$id, 'distinct'],
                'items.*.quantity' => ['required', 'numeric', 'min:1'],
                'items.*.unit' => ['required', 'numeric', 'min:0'],
            ],
            'create_opening_document' => [
                'date' => $date,
                'entries' => ['required', 'array', 'min:2', 'max:100'],
                'entries.*' => ['required', 'array:subject_id,side,amount,desc'],
                'entries.*.subject_id' => $id,
                'entries.*.side' => ['required', 'in:debit,credit'],
                'entries.*.amount' => ['required', 'string', 'regex:/^\d{1,15}(\.\d{1,2})?$/'],
                'entries.*.desc' => ['nullable', 'string', 'max:255'],
            ],
            'set_company_setup_step' => ['step' => ['required', $step], 'skipped' => ['required', 'boolean']],
        };
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        if (! $this->readOnlyHint) {
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
        }

        return match ($this->name) {
            'get_company_setup' => $this->setupStatus($arguments, $fiscalYear),
            'search_setup_banks' => $this->searchBanks($arguments['query']),
            'create_setup_bank_account' => $this->createBankAccount($arguments),
            'create_setup_cash_account' => $this->createNamedSubject($fiscalYear, $arguments['name'], false),
            'create_setup_partner' => $this->createNamedSubject($fiscalYear, $arguments['name'], true),
            'create_beginning_inventory' => $this->createInventory($arguments, $fiscalYear),
            'create_opening_document' => $this->createOpeningDocument($arguments, $fiscalYear),
            'set_company_setup_step' => $this->updateStep($arguments),
        };
    }

    private function setupStatus(array $arguments, FiscalYear $fiscalYear): Response
    {
        $steps = $this->wizard->stepDefinitions(ContextResolver::authContext()->user);
        $step = $arguments['step'] ?? null;
        $details = in_array($step, array_column($steps, 'key'), true)
            ? $this->stepRecords($step, $arguments['query'] ?? '')
            : [];

        return $this->success([
            'steps' => $steps,
            'closed' => $fiscalYear->isClosed(),
            'wizard_url' => route('onboarding.wizard'),
            'records' => $details,
            'instructions' => self::instructions(),
        ]);
    }

    public static function instructions(): string
    {
        return file_get_contents(resource_path(app()->isLocale('fa') ? 'ai/company-setup.fa.md' : 'ai/company-setup.en.md'));
    }

    private function stepRecords(string $step, string $query): array
    {
        $search = '%'.$query.'%';
        $user = ContextResolver::authContext()->user;

        if ($step === 'inventory' && ! ($user->can('invoices.create') || $user->can('invoices.index') || $user->can('invoices.*'))) {
            return [];
        }

        return match ($step) {
            'banks' => $this->bankAccounts($query)->all(),
            'customers' => Customer::query()->where('name', 'like', $search)->orderBy('id')->limit(30)
                ->get(['id', 'name', 'subject_id'])->all(),
            'partners' => ($partnersRoot = $this->wizard->findPartnersRootSubject())
                ? Subject::query()->where('parent_id', $partnersRoot->id)
                    ->where('name', 'like', $search)->orderBy('code')->limit(30)->get(['id', 'code', 'name'])->all()
                : [],
            'inventory' => Invoice::query()->where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
                ->orderBy('id')->limit(30)->get(['id', 'number', 'warehouse_id', 'status'])->all(),
            'opening' => [
                'document' => $this->wizard->findOpeningDocument()?->only(['id', 'number', 'title', 'date', 'approved_at']),
                'form_url' => route('documents.create', ['opening' => 1]),
                'accounts' => Subject::query()->where('is_permanent', true)->whereDoesntHave('children')
                    ->where(fn ($builder) => $builder->where('code', 'like', $search)->orWhere('name', 'like', $search))
                    ->orderBy('code')->limit(30)->get(['id', 'code', 'name'])->all(),
            ],
        };
    }

    private function bankAccounts(string $query): Collection
    {
        return BankAccount::with('bank:id,name')->where(function ($builder) use ($query) {
            $builder->where('name', 'like', '%'.$query.'%')
                ->orWhere('number', 'like', '%'.$query.'%')
                ->orWhereHas('bank', fn ($bank) => $bank->where('name', 'like', '%'.$query.'%'));
        })->orderBy('id')->limit(30)->get(['id', 'bank_id', 'name', 'number', 'subject_id']);
    }

    private function searchBanks(string $query): Response
    {
        $user = ContextResolver::authContext()->user;

        return $this->success([
            'banks' => Bank::where('name', 'like', '%'.$query.'%')->orderBy('id')->limit(30)->get(['id', 'name']),
            'accounts' => $user->can('bank-accounts.index') || $user->can('bank-accounts.create') || $user->can('bank-accounts.*')
                ? $this->bankAccounts($query)
                : [],
            'account_types' => collect(BankAccountType::cases())->mapWithKeys(fn (BankAccountType $type) => [$type->value => $type->label()]),
        ]);
    }

    private function createBankAccount(array $arguments): Response
    {
        unset($arguments['fiscal_year_id']);
        $request = $this->validateFormRequest(StoreBankAccountRequest::class, $arguments);
        $account = app(BankAccountService::class)->create($request->validated());

        return $this->success($account->only(['id', 'name', 'number', 'subject_id']));
    }

    private function createNamedSubject(FiscalYear $fiscalYear, string $name, bool $partner): Response
    {
        return DB::transaction(function () use ($fiscalYear, $name, $partner): Response {
            $year = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($year);
            $name = trim($name);
            if ($name === '') {
                throw ValidationException::withMessages(['name' => __('The name field is required.')]);
            }

            $parent = $partner ? $this->wizard->findPartnersRootSubject() : $this->wizard->configuredSubject('cash_book');
            if (! $parent) {
                throw ValidationException::withMessages(['name' => __('The parent account is unavailable in this fiscal year.')]);
            }

            $existing = Subject::query()->where('parent_id', $parent->id)->where('name', $name)->first();
            $subject = $existing ?? ($partner
                ? $this->wizard->createPartner($name)
                : app(SubjectService::class)->createSubject(['name' => $name, 'parent_id' => $parent->id]));

            return $this->success($subject->only(['id', 'code', 'name']) + ['created' => $existing === null]);
        });
    }

    private function createInventory(array $arguments, FiscalYear $fiscalYear): Response
    {
        $date = $arguments['date'];
        [$start, $end] = $fiscalYear->range();
        if ($date < $start->toDateString() || $date > $end->toDateString()) {
            throw ValidationException::withMessages(['date' => __('Provide an invoice date within the selected fiscal year.')]);
        }

        $type = InvoiceType::BEGINNING_INVENTORY;
        $request = $this->validateFormRequest(StoreInvoiceRequest::class, [
            'title' => null,
            'description' => null,
            'date' => convertToJalali($date, true),
            'invoice_type' => $type->valueName(),
            'invoice_number' => app(InvoiceNumberService::class)->nextNumber($type, $fiscalYear->id, $date),
            'warehouse_id' => $arguments['warehouse_id'],
            'transactions' => array_map(fn (array $item): array => [
                'item_id' => 'product-'.$item['product_id'],
                'quantity' => sprintf('%.18F', $item['quantity']),
                'unit' => sprintf('%.18F', $item['unit']),
                'discount' => '0',
                'vat' => '0',
                'total' => sprintf('%.18F', $item['quantity'] * $item['unit']),
            ], $arguments['items']),
        ]);

        $data = $request->validated();
        $result = InvoiceService::createInvoice(
            ContextResolver::authContext()->user,
            InvoiceService::extractInvoiceData($data),
            InvoiceService::mapTransactionsToItems($data['transactions']),
        );

        return $this->success($result['invoice']->only(['id', 'number', 'warehouse_id', 'amount']) + ['approved' => false]);
    }

    /**
     * Record the opening balances as the fiscal year's document number 1, the same document the regular form creates.
     */
    private function createOpeningDocument(array $arguments, FiscalYear $fiscalYear): Response
    {
        $date = $arguments['date'];
        [$start, $end] = $fiscalYear->range();
        if ($date < $start->toDateString() || $date > $end->toDateString()) {
            throw ValidationException::withMessages(['date' => __('Provide a document date within the selected fiscal year.')]);
        }

        $totalDebit = 0;
        $totalCredit = 0;
        $rows = [];
        foreach ($arguments['entries'] as $entry) {
            $cents = (int) round((float) $entry['amount'] * 100);
            if ($cents <= 0) {
                throw ValidationException::withMessages(['entries' => [__('Enter a valid opening balance amount.')]]);
            }
            $entry['side'] === 'debit' ? $totalDebit += $cents : $totalCredit += $cents;
            $rows[] = [
                'subject_id' => $entry['subject_id'],
                'debit' => $entry['side'] === 'debit' ? $entry['amount'] : null,
                'credit' => $entry['side'] === 'credit' ? $entry['amount'] : null,
                'desc' => trim((string) ($entry['desc'] ?? '')) ?: __('Opening balance'),
                'transaction_id' => 0,
            ];
        }

        if ($totalDebit !== $totalCredit) {
            throw ValidationException::withMessages(['entries' => [__('Total debits and total credits must be equal.')]]);
        }

        $leafCount = Subject::query()->whereKey(collect($rows)->pluck('subject_id')->unique())->whereDoesntHave('children')->count();
        if ($leafCount !== collect($rows)->pluck('subject_id')->unique()->count()) {
            throw ValidationException::withMessages(['entries' => [__('One or more selected subjects are invalid for an opening document.')]]);
        }

        return DB::transaction(function () use ($fiscalYear, $date, $rows): Response {
            // Serialize opening document submissions for the fiscal year.
            $year = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($year);

            if ($existing = $this->wizard->findOpeningDocument()) {
                throw ValidationException::withMessages(['entries' => [__('An opening document (#:number) has already been recorded for this fiscal year.', ['number' => formatNumber($existing->number)])]]);
            }

            $request = $this->validateFormRequest(StoreTransactionRequest::class, [
                'title' => __('Opening Document'),
                'number' => '1',
                'date' => convertToJalali($date, true),
                'transactions' => $rows,
            ]);

            $document = DocumentService::createDocument(ContextResolver::authContext()->user, [
                'title' => $request->validated('title'),
                'number' => 1,
                'date' => $request->validated('date'),
                'fiscal_year_id' => $year->id,
            ], collect($request->validated('transactions'))->map(fn (array $row): array => [
                'subject_id' => $row['subject_id'],
                'value' => $row['credit'] - $row['debit'],
                'desc' => $row['desc'],
            ])->all());

            return $this->success($document->only(['id', 'number']) + ['approved' => false]);
        });
    }

    private function updateStep(array $arguments): Response
    {
        $skipped = (bool) $arguments['skipped'];
        $this->wizard->setStepSkipped(ContextResolver::authContext()->user, $arguments['step'], $skipped);

        return $this->success(['step' => $arguments['step'], 'skipped' => $skipped]);
    }
}
