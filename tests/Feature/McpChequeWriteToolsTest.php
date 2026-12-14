<?php

namespace Tests\Feature;

use App\Enums\ChequeType;
use App\Enums\CustomerType;
use App\Models\Activity;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Cheque;
use App\Models\Chequebook;
use App\Models\ChequeHistory;
use App\Models\Company;
use App\Models\Config;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ApiTokenAbilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class McpChequeWriteToolsTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private const ALL = [
        'api.access',
        'cheques.store',
        'cheques.transition',
        'cheques.index',
        'cheques.show',
        'chequebooks.index',
        'activity-logs.index',
        'activity-logs.details',
        'documents.show',
    ];

    private FiscalYear $year;

    private FiscalYear $otherYear;

    private Customer $customer;

    private Customer $vendor;

    private Customer $foreignCustomer;

    private BankAccount $account;

    private BankAccount $otherAccount;

    private BankAccount $foreignAccount;

    private Chequebook $chequebook;

    private Chequebook $foreignChequebook;

    private Subject $receivableSubject;

    private Subject $inCollectionSubject;

    private Subject $payableSubject;

    private Subject $feeSubject;

    private Subject $nonCustomerSubject;

    private Subject $foreignSubject;

    private int $sayad = 2000000000000000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->year = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Toman']))->create(['year' => 1405]);
        $this->otherYear = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Rial']))->create(['year' => 1405]);

        config(['active-fiscal-year-id' => $this->year->id]);
        $this->importSubjects($this->year->id);
        $this->importConfigs($this->year->id);

        $receivableParent = Subject::withoutGlobalScopes()->create([
            'code' => '013',
            'name' => 'Documents receivable',
            'parent_id' => null,
            'type' => 3,
            'fiscal_year_id' => $this->year->id,
        ]);
        $this->receivableSubject = Subject::withoutGlobalScopes()->create([
            'code' => '013001',
            'name' => 'Documents receivable detail',
            'parent_id' => $receivableParent->id,
            'type' => 3,
            'fiscal_year_id' => $this->year->id,
        ]);

        $inCollectionParent = Subject::withoutGlobalScopes()->create([
            'code' => '014',
            'name' => 'Documents in collection',
            'parent_id' => null,
            'type' => 3,
            'fiscal_year_id' => $this->year->id,
        ]);
        $this->inCollectionSubject = Subject::withoutGlobalScopes()->create([
            'code' => '014001',
            'name' => 'Documents in collection detail',
            'parent_id' => $inCollectionParent->id,
            'type' => 3,
            'fiscal_year_id' => $this->year->id,
        ]);

        $payableParent = Subject::withoutGlobalScopes()->create([
            'code' => '020',
            'name' => 'Documents payable',
            'parent_id' => null,
            'type' => 3,
            'fiscal_year_id' => $this->year->id,
        ]);
        $this->payableSubject = Subject::withoutGlobalScopes()->create([
            'code' => '020001',
            'name' => 'Documents payable detail',
            'parent_id' => $payableParent->id,
            'type' => 3,
            'fiscal_year_id' => $this->year->id,
        ]);

        $this->feeSubject = Subject::withoutGlobalScopes()->where('fiscal_year_id', $this->year->id)->where('code', '040013')->firstOrFail();
        $expenseParent = Subject::withoutGlobalScopes()->where('fiscal_year_id', $this->year->id)->where('code', '040')->firstOrFail();
        $this->nonCustomerSubject = Subject::withoutGlobalScopes()->create([
            'code' => '040099',
            'name' => 'Vendor non-customer expense',
            'parent_id' => $expenseParent->id,
            'type' => 1,
            'fiscal_year_id' => $this->year->id,
        ]);

        foreach ([
            'cheque_documents_receivable' => $this->receivableSubject->id,
            'cheque_documents_in_collection' => $this->inCollectionSubject->id,
            'cheque_documents_payable' => $this->payableSubject->id,
            'bank_service_fee' => $this->feeSubject->id,
        ] as $key => $subjectId) {
            Config::create([
                'key' => $key,
                'value' => (string) $subjectId,
                'desc' => $key,
                'type' => 3,
                'category' => 1,
                'fiscal_year_id' => $this->year->id,
            ]);
            config(['amir.'.$key => (string) $subjectId]);
        }

        $bank = Bank::create(['name' => 'Melli', 'fiscal_year_id' => $this->year->id]);
        $this->account = BankAccount::factory()->withBank($bank)->withSubject()->create([
            'name' => 'Main account',
            'number' => '123456',
            'fiscal_year_id' => $this->year->id,
        ]);
        $this->otherAccount = BankAccount::factory()->withBank($bank)->withSubject()->create([
            'name' => 'Secondary account',
            'number' => '654321',
            'fiscal_year_id' => $this->year->id,
        ]);
        $this->chequebook = Chequebook::create([
            'fiscal_year_id' => $this->year->id,
            'bank_account_id' => $this->account->id,
            'serial_prefix' => 'CB-',
            'first_leaf' => 100,
            'last_leaf' => 105,
            'next_leaf' => 100,
            'desc' => 'Primary book',
        ]);

        $customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->year->id]);
        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create([
            'name' => 'Customer Alpha',
            'type' => CustomerType::INDIVIDUAL,
            'fiscal_year_id' => $this->year->id,
        ]);
        $this->vendor = Customer::factory()->withGroup($customerGroup)->withSubject()->create([
            'name' => 'Vendor Beta',
            'type' => CustomerType::INDIVIDUAL,
            'fiscal_year_id' => $this->year->id,
        ]);

        $this->seedOtherYearInfrastructure();
        config(['active-fiscal-year-id' => null]);
    }

    private function seedOtherYearInfrastructure(): void
    {
        config(['active-fiscal-year-id' => $this->otherYear->id]);

        $bankRoot = Subject::withoutGlobalScopes()->create(['code' => '010', 'name' => 'Banks', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $custRoot = Subject::withoutGlobalScopes()->create(['code' => '012', 'name' => 'Customers', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $recRoot = Subject::withoutGlobalScopes()->create(['code' => '013', 'name' => 'Receivable', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $recDetail = Subject::withoutGlobalScopes()->create(['code' => '013001', 'name' => 'Receivable detail', 'parent_id' => $recRoot->id, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $collRoot = Subject::withoutGlobalScopes()->create(['code' => '014', 'name' => 'Collection', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $collDetail = Subject::withoutGlobalScopes()->create(['code' => '014001', 'name' => 'Collection detail', 'parent_id' => $collRoot->id, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $payRoot = Subject::withoutGlobalScopes()->create(['code' => '020', 'name' => 'Payable', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $payDetail = Subject::withoutGlobalScopes()->create(['code' => '020001', 'name' => 'Payable detail', 'parent_id' => $payRoot->id, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        $expRoot = Subject::withoutGlobalScopes()->create(['code' => '040', 'name' => 'Expenses', 'parent_id' => null, 'type' => 1, 'fiscal_year_id' => $this->otherYear->id]);
        $this->foreignSubject = Subject::withoutGlobalScopes()->create(['code' => '040013', 'name' => 'Foreign expense', 'parent_id' => $expRoot->id, 'type' => 1, 'fiscal_year_id' => $this->otherYear->id]);
        $foreignCustomerSubject = Subject::withoutGlobalScopes()->create(['code' => '012001', 'name' => 'Foreign customer', 'parent_id' => $custRoot->id, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);

        foreach ([
            'bank' => $bankRoot->id,
            'cust_subject' => $custRoot->id,
            'cheque_documents_receivable' => $recDetail->id,
            'cheque_documents_in_collection' => $collDetail->id,
            'cheque_documents_payable' => $payDetail->id,
            'bank_service_fee' => $this->foreignSubject->id,
        ] as $key => $subjectId) {
            Config::create([
                'key' => $key,
                'value' => (string) $subjectId,
                'desc' => $key,
                'type' => 3,
                'category' => 1,
                'fiscal_year_id' => $this->otherYear->id,
            ]);
            config(['amir.'.$key => (string) $subjectId]);
        }

        $foreignBank = Bank::withoutGlobalScopes()->create(['name' => 'Foreign Bank', 'fiscal_year_id' => $this->otherYear->id]);
        $this->foreignAccount = BankAccount::factory()->withBank($foreignBank)->withSubject()->create([
            'name' => 'Foreign account',
            'number' => '999999',
            'fiscal_year_id' => $this->otherYear->id,
        ]);
        $this->foreignChequebook = Chequebook::withoutGlobalScopes()->create([
            'fiscal_year_id' => $this->otherYear->id,
            'bank_account_id' => $this->foreignAccount->id,
            'serial_prefix' => 'FR-',
            'first_leaf' => 1,
            'last_leaf' => 10,
            'next_leaf' => 1,
        ]);
        $this->foreignCustomer = Customer::withoutGlobalScopes()->create([
            'fiscal_year_id' => $this->otherYear->id,
            'name' => 'Foreign customer',
            'type' => CustomerType::INDIVIDUAL,
            'subject_id' => $foreignCustomerSubject->id,
        ]);
    }

    private function nextSayad(): string
    {
        return (string) $this->sayad++;
    }

    /** @return array{0: string, 1: User} */
    private function tokenWithUser(array $permissions, ?array $abilities = null, ?array $fiscalYearIds = null): array
    {
        $user = User::factory()->create(['name' => 'MCP Tester']);
        $user->fiscalYears()->sync($fiscalYearIds ?? [$this->year->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $token = $user->createToken('Test', $abilities ?? array_values(array_diff($permissions, ['api.access'])))->plainTextToken;

        return [$token, $user];
    }

    private function tokenFor(array $permissions, ?array $abilities = null, ?array $fiscalYearIds = null): string
    {
        return $this->tokenWithUser($permissions, $abilities, $fiscalYearIds)[0];
    }

    private function rpc(string $tool, array $arguments, ?string $token = null, bool $withDefaultYear = true): array
    {
        app('auth')->forgetGuards();
        $token ??= $this->tokenFor(self::ALL);
        if ($withDefaultYear) {
            $arguments += ['fiscal_year_id' => $this->year->id];
        }

        return $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])->assertOk()->json('result');
    }

    private function callTool(string $tool, array $arguments, ?string $token = null, bool $withDefaultYear = true): array
    {
        $result = $this->rpc($tool, $arguments, $token, $withDefaultYear);
        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return json_decode($result['content'][0]['text'], true);
    }

    private function callError(string $tool, array $arguments, ?string $token = null, bool $withDefaultYear = true): string
    {
        $result = $this->rpc($tool, $arguments, $token, $withDefaultYear);
        self::assertTrue($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result['content'][0]['text'];
    }

    private function assertDenied(string $tool, array $arguments, string $token): void
    {
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertStatus(400);
    }

    private function listTools(string $token): array
    {
        app('auth')->forgetGuards();

        return $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ])->assertOk()->json('result.tools');
    }

    private function toolNames(string $token): array
    {
        return collect($this->listTools($token))->pluck('name')->all();
    }

    private function receivedArguments(array $overrides = []): array
    {
        return $overrides + [
            'direction' => 'received',
            'purpose' => 'settlement',
            'customer_id' => $this->customer->id,
            'amount' => 150000,
            'write_date' => '2026-04-01',
            'due_date' => '2026-06-01',
            'sayad_number' => $this->nextSayad(),
            'cheque_number' => 'CHK-101',
            'serial' => 'SER-101',
            'title' => 'Customer cheque',
            'description' => 'Initial settlement cheque',
        ];
    }

    private function issuedArguments(array $overrides = []): array
    {
        return $overrides + [
            'direction' => 'issued',
            'purpose' => 'settlement',
            'customer_id' => $this->vendor->id,
            'bank_account_id' => $this->account->id,
            'amount' => 250000,
            'write_date' => '2026-04-05',
            'due_date' => '2026-07-05',
            'sayad_number' => $this->nextSayad(),
            'cheque_number' => 'CHK-102',
            'title' => 'Vendor payment cheque',
            'description' => 'Issued settlement cheque',
        ];
    }

    private function assertUnapprovedBalancedDocument(int $documentId): Document
    {
        $document = Document::withoutGlobalScopes()->findOrFail($documentId);
        $this->assertNull($document->approved_at, 'MCP cheque documents must never be auto-approved.');
        $this->assertNull($document->approver_id, 'MCP cheque documents must have null approver_id.');
        $this->assertSame($this->year->id, (int) $document->fiscal_year_id);

        $transactions = Transaction::where('document_id', $document->id)->get();
        $this->assertGreaterThanOrEqual(2, $transactions->count());
        $this->assertEquals(0.0, round((float) $transactions->sum('value'), 2), 'Document transactions must balance to zero.');

        return $document;
    }

    // --------------------------------------------------------- create_cheque

    public function test_create_cheque_received_settlement_creates_unapproved_draft_and_is_visible_in_reads(): void
    {
        $token = $this->tokenFor(self::ALL);
        $sayad = $this->nextSayad();

        // Purpose defaults to 'settlement' when omitted.
        $payload = $this->receivedArguments(['sayad_number' => $sayad]);
        unset($payload['purpose']);

        $created = $this->callTool('create_cheque', $payload, $token);

        $this->assertSame($created['id'], $created['cheque_id']);
        $this->assertSame($this->year->id, $created['fiscal_year_id']);
        $this->assertSame('Toman', $created['currency']);
        $this->assertNotNull($created['document_id']);
        $this->assertNotNull($created['document_number']);
        $this->assertFalse($created['document_approved']);
        $this->assertSame('received', $created['cheque']['direction']);
        $this->assertSame('settlement', $created['cheque']['purpose']);
        $this->assertSame('registered', $created['cheque']['status']);
        $this->assertEquals(150000, $created['cheque']['amount']);
        $this->assertSame($sayad, $created['cheque']['sayad_number']);
        $this->assertSame('Initial settlement cheque', $created['cheque']['description']);
        $this->assertEquals(0, $created['cheque']['bank_service_fee']);

        $document = $this->assertUnapprovedBalancedDocument($created['document_id']);
        $this->assertSame((string) $document->number, $created['document_number']);
        $this->assertEquals(-150000, Transaction::where('document_id', $document->id)->where('subject_id', $this->receivableSubject->id)->sum('value'));
        $this->assertEquals(150000, Transaction::where('document_id', $document->id)->where('subject_id', $this->customer->subject_id)->sum('value'));

        $history = ChequeHistory::where('cheque_id', $created['id'])->sole();
        $this->assertNull($history->from_status);
        $this->assertSame(ChequeType::REGISTERED, $history->to_status);
        $this->assertSame($document->id, $history->document_id);

        // Visible via get_cheque and list_cheques.
        $fetched = $this->callTool('get_cheque', ['cheque_id' => $created['id']], $token)['cheque'];
        $this->assertSame($created['id'], $fetched['id']);
        $this->assertSame('registered', $fetched['status']);
        $this->assertCount(1, $fetched['linked_documents']);
        $this->assertFalse($fetched['linked_documents'][0]['approved']);
        $this->assertCount(1, $fetched['history']);
        $this->assertSame($document->id, $fetched['history'][0]['document_id']);

        $listed = $this->callTool('list_cheques', ['cheque_number' => 'CHK-101'], $token);
        $this->assertSame(1, $listed['pagination']['total']);
        $this->assertSame($created['id'], $listed['cheques'][0]['id']);
    }

    public function test_create_cheque_received_guarantee_has_no_document_unless_fee_is_positive(): void
    {
        $token = $this->tokenFor(self::ALL);

        $withoutFee = $this->callTool('create_cheque', $this->receivedArguments([
            'purpose' => 'guarantee',
            'title' => 'Guarantee without fee',
        ]), $token);

        $this->assertSame('guarantee', $withoutFee['cheque']['purpose']);
        $this->assertSame('guarantee_received', $withoutFee['cheque']['status']);
        $this->assertNull($withoutFee['document_id']);
        $this->assertNull($withoutFee['document_number']);
        $this->assertNull($withoutFee['document_approved']);
        $this->assertSame(0, Document::withoutGlobalScopes()->count());

        $withFee = $this->callTool('create_cheque', $this->receivedArguments([
            'purpose' => 'guarantee',
            'bank_service_fee' => 125.5,
            'title' => 'Guarantee with fee',
        ]), $token);

        $this->assertSame('guarantee_received', $withFee['cheque']['status']);
        $this->assertNotNull($withFee['document_id']);
        $this->assertNotNull($withFee['document_number']);
        $this->assertFalse($withFee['document_approved']);
        $this->assertEquals(125.5, $withFee['cheque']['bank_service_fee']);

        $feeDoc = $this->assertUnapprovedBalancedDocument($withFee['document_id']);
        $this->assertEquals(-125.5, Transaction::where('document_id', $feeDoc->id)->where('subject_id', $this->feeSubject->id)->sum('value'));
        $this->assertEquals(125.5, Transaction::where('document_id', $feeDoc->id)->where('subject_id', $this->customer->subject_id)->sum('value'));
    }

    public function test_create_cheque_issued_without_and_with_chequebook_allocates_leaves_and_rejects_exhaustion(): void
    {
        $token = $this->tokenFor(self::ALL);

        // Issued without chequebook_id.
        $unlinked = $this->callTool('create_cheque', $this->issuedArguments(['cheque_number' => 'MANUAL-90']), $token);
        $this->assertSame('issued', $unlinked['cheque']['direction']);
        $this->assertSame('issued', $unlinked['cheque']['status']);
        $this->assertSame('MANUAL-90', $unlinked['cheque']['cheque_number']);
        $this->assertNull($unlinked['cheque']['chequebook_id']);
        $this->assertFalse($unlinked['document_approved']);
        $doc = $this->assertUnapprovedBalancedDocument($unlinked['document_id']);
        $this->assertEquals(-250000, Transaction::where('document_id', $doc->id)->where('subject_id', $this->vendor->subject_id)->sum('value'));
        $this->assertEquals(250000, Transaction::where('document_id', $doc->id)->where('subject_id', $this->payableSubject->id)->sum('value'));

        // Issued with chequebook_id allocates sequential next_leaf.
        $tightBook = Chequebook::create([
            'fiscal_year_id' => $this->year->id,
            'bank_account_id' => $this->account->id,
            'serial_prefix' => 'TIGHT-',
            'first_leaf' => 50,
            'last_leaf' => 51,
            'next_leaf' => 50,
        ]);

        $first = $this->callTool('create_cheque', $this->issuedArguments(['chequebook_id' => $tightBook->id, 'cheque_number' => null]), $token);
        $second = $this->callTool('create_cheque', $this->issuedArguments(['chequebook_id' => $tightBook->id]), $token);

        $this->assertSame('50', $first['cheque']['cheque_number']);
        $this->assertSame('51', $second['cheque']['cheque_number']);
        $this->assertSame($tightBook->id, $first['cheque']['chequebook_id']);
        $this->assertSame(52, $tightBook->fresh()->next_leaf);

        // Exhausted chequebook is rejected without saving cheque or document.
        $chequesBefore = Cheque::withoutGlobalScopes()->count();
        $docsBefore = Document::withoutGlobalScopes()->count();
        $this->callError('create_cheque', $this->issuedArguments(['chequebook_id' => $tightBook->id]), $token);
        $this->assertSame($chequesBefore, Cheque::withoutGlobalScopes()->count());
        $this->assertSame($docsBefore, Document::withoutGlobalScopes()->count());

        // chequebook_id on received cheque, mismatched bank_account_id, and issued without bank_account_id are rejected.
        $this->callError('create_cheque', $this->receivedArguments(['chequebook_id' => $this->chequebook->id]), $token);
        $this->callError('create_cheque', $this->issuedArguments([
            'bank_account_id' => $this->otherAccount->id,
            'chequebook_id' => $this->chequebook->id,
        ]), $token);
        $missingBank = $this->issuedArguments();
        unset($missingBank['bank_account_id']);
        $this->callError('create_cheque', $missingBank, $token);
    }

    public function test_create_cheque_normalizes_digits_whitespace_and_uses_company_currency(): void
    {
        // Primary company uses Toman; foreign company uses Rial.
        $token = $this->tokenFor(self::ALL, fiscalYearIds: [$this->year->id, $this->otherYear->id]);

        $toman = $this->callTool('create_cheque', $this->receivedArguments([
            'sayad_number' => '۱۲۳۴-۵۶۷۸-۹۰۱۲-۳۴۵۶',
            'cheque_number' => '  ۰۰۴۵۶  ',
            'serial' => '  سری-۱۲  ',
            'title' => '  Trimmed Title  ',
            'description' => '  Trimmed note  ',
        ]), $token);

        $this->assertSame('Toman', $toman['currency']);
        $this->assertSame('1234567890123456', $toman['cheque']['sayad_number']);
        $this->assertSame('00456', $toman['cheque']['cheque_number']);
        $this->assertSame('سری-12', $toman['cheque']['serial']);
        $this->assertSame('Trimmed Title', $toman['cheque']['title']);
        $this->assertSame('Trimmed note', $toman['cheque']['description']);

        // Whitespace-only optional strings normalize to null.
        $blankStrings = $this->callTool('create_cheque', $this->receivedArguments([
            'title' => '   ',
            'description' => '',
            'serial' => '  ',
        ]), $token);

        $model = Cheque::withoutGlobalScopes()->findOrFail($blankStrings['id']);
        $this->assertNull($model->serial);
        $this->assertNull($model->desc);
        $this->assertSame(__('Cheque #').$model->cheque_number, $model->title);

        // Literal "0" / "۰" values in cheque_number and serial must be preserved, not coerced to null.
        $zeroStrings = $this->callTool('create_cheque', $this->receivedArguments([
            'cheque_number' => '۰',
            'serial' => '0',
        ]), $token);

        $this->assertSame('0', $zeroStrings['cheque']['cheque_number']);
        $this->assertSame('0', $zeroStrings['cheque']['serial']);
        $zeroModel = Cheque::withoutGlobalScopes()->findOrFail($zeroStrings['id']);
        $this->assertSame('0', $zeroModel->cheque_number);
        $this->assertSame('0', $zeroModel->serial);

        // Single-character title after trimming is rejected.
        $this->callError('create_cheque', $this->receivedArguments(['title' => ' A ']), $token);

        // Another company's fiscal year reports its own currency ('Rial') and allows cross-year dates.
        $rial = $this->callTool('create_cheque', [
            'fiscal_year_id' => $this->otherYear->id,
            'direction' => 'received',
            'customer_id' => $this->foreignCustomer->id,
            'amount' => 550000,
            'write_date' => '2026-03-01',
            'due_date' => '2028-03-01',
            'sayad_number' => $this->nextSayad(),
            'cheque_number' => 'CHK-OTHER',
        ], $token, withDefaultYear: false);

        $this->assertSame('Rial', $rial['currency']);
        $this->assertSame($this->otherYear->id, $rial['fiscal_year_id']);
    }

    public function test_cheques_without_sayad_numbers_can_be_registered_and_cleared(): void
    {
        $token = $this->tokenFor(self::ALL);
        $received = $this->receivedArguments();
        unset($received['sayad_number']);
        $registered = $this->callTool('create_cheque', $received, $token);
        $issued = $this->callTool('create_cheque', $this->issuedArguments(['sayad_number' => null]), $token);

        foreach ([$registered, $issued] as $created) {
            $this->assertNull(Cheque::withoutGlobalScopes()->findOrFail($created['id'])->sayad_number);
            $this->assertNull($created['cheque']['sayad_number']);
            $this->assertUnapprovedBalancedDocument($created['document_id']);
        }

        $cleared = $this->callTool('change_cheque_status', [
            'cheque_id' => $issued['id'],
            'action' => 'clear',
            'date' => '2026-07-05',
        ], $token);

        $this->assertSame('cleared', $cleared['status']);
        $this->assertNull(Payment::findOrFail($cleared['payment_id'])->reference_number);
        $this->assertUnapprovedBalancedDocument($cleared['document_id']);
    }

    public function test_create_cheque_requires_a_number_when_no_chequebook_is_selected(): void
    {
        $token = $this->tokenFor(self::ALL);
        $received = $this->receivedArguments();
        unset($received['cheque_number']);

        $this->assertStringContainsString('arguments.cheque_number', $this->callError('create_cheque', $received, $token));
        $this->assertStringContainsString('arguments.cheque_number', $this->callError('create_cheque', $received + ['cheque_number' => '   '], $token));
        $this->assertSame(0, Cheque::withoutGlobalScopes()->count());
    }

    public function test_create_cheque_validates_amounts_dates_and_sayad_uniqueness(): void
    {
        $token = $this->tokenFor(self::ALL);
        $duplicateSayad = $this->nextSayad();
        $this->callTool('create_cheque', $this->receivedArguments(['sayad_number' => $duplicateSayad]), $token);

        // Duplicate Sayad in same fiscal year, bad Sayad length, bad dates.
        $this->callError('create_cheque', $this->receivedArguments(['sayad_number' => $duplicateSayad]), $token);
        $this->callError('create_cheque', $this->receivedArguments(['sayad_number' => '123456789012345']), $token);
        $this->callError('create_cheque', $this->receivedArguments(['sayad_number' => 'invalid']), $token);
        $this->callError('create_cheque', $this->receivedArguments(['write_date' => '2026-06-01', 'due_date' => '2026-05-01']), $token);

        // Amount & fee decimal:0,2 and < 1e12 (DECIMAL(14, 2)) validation.
        $this->callError('create_cheque', $this->receivedArguments(['amount' => 0]), $token);
        $this->callError('create_cheque', $this->receivedArguments(['amount' => 100.123]), $token);
        $this->callError('create_cheque', $this->receivedArguments(['amount' => 1000000000000]), $token);
        $this->callError('create_cheque', $this->receivedArguments(['bank_service_fee' => 10.999]), $token);
        $this->callError('create_cheque', $this->receivedArguments(['bank_service_fee' => 1000000000000]), $token);

        // Boundary < 1e12 with 2 decimals succeeds.
        $maxValid = $this->callTool('create_cheque', $this->receivedArguments([
            'amount' => 999999999999.99,
            'bank_service_fee' => 12.34,
        ]), $token);
        $this->assertEquals(999999999999.99, $maxValid['cheque']['amount']);
        $this->assertEquals(12.34, $maxValid['cheque']['bank_service_fee']);
    }

    // ------------------------------------------------- change_cheque_status

    public function test_change_cheque_status_deposit_and_clear_with_bank_service_fee_create_unapproved_drafts_and_payment(): void
    {
        $token = $this->tokenFor(self::ALL);
        $created = $this->callTool('create_cheque', $this->receivedArguments(['amount' => 50000]), $token);

        $deposited = $this->callTool('change_cheque_status', [
            'cheque_id' => $created['id'],
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
            'date' => '2026-04-10',
            'bank_service_fee' => 15.25,
            'description' => '  Deposited to Melli  ',
        ], $token);

        $this->assertSame($created['id'], $deposited['cheque_id']);
        $this->assertSame('deposit', $deposited['action']);
        $this->assertSame('registered', $deposited['from_status']);
        $this->assertSame('deposited', $deposited['to_status']);
        $this->assertSame('deposited', $deposited['status']);
        $this->assertSame('Toman', $deposited['currency']);
        $this->assertFalse($deposited['document_approved']);
        $this->assertNull($deposited['payment_id']);
        $this->assertEquals(15.25, $deposited['bank_service_fee']);
        $this->assertSame($this->account->id, $deposited['cheque']['bank_account']['id']);

        $depositDoc = $this->assertUnapprovedBalancedDocument($deposited['document_id']);
        $this->assertSame((string) $depositDoc->number, $deposited['document_number']);
        $depositHistory = ChequeHistory::where('cheque_id', $created['id'])->latest('id')->firstOrFail();
        $this->assertSame($depositDoc->id, $depositHistory->document_id);
        $this->assertEquals(15.25, (float) $depositHistory->bank_service_fee);
        $this->assertSame('Deposited to Melli', $depositHistory->desc);

        $cleared = $this->callTool('change_cheque_status', [
            'cheque_id' => $created['id'],
            'action' => 'clear',
            'date' => '2026-06-01',
            'bank_service_fee' => 10,
            'description' => '   ',
        ], $token);

        $this->assertSame('deposited', $cleared['from_status']);
        $this->assertSame('cleared', $cleared['to_status']);
        $this->assertSame('cleared', $cleared['status']);
        $this->assertFalse($cleared['document_approved']);
        $this->assertNotNull($cleared['payment_id']);
        $this->assertEquals(10, $cleared['bank_service_fee']);

        $clearDoc = $this->assertUnapprovedBalancedDocument($cleared['document_id']);
        $payment = Payment::findOrFail($cleared['payment_id']);
        $this->assertSame($created['id'], $payment->cheque_id);
        $this->assertSame($clearDoc->id, $payment->document_id);

        $clearHistory = ChequeHistory::where('cheque_id', $created['id'])->latest('id')->firstOrFail();
        $this->assertSame($payment->id, $clearHistory->payment_id);
        $this->assertSame($clearDoc->id, $clearHistory->document_id);
        $this->assertNull($clearHistory->desc);
    }

    public function test_change_cheque_status_deposit_bounce_and_return_lifecycle(): void
    {
        $token = $this->tokenFor(self::ALL);
        $created = $this->callTool('create_cheque', $this->receivedArguments(['amount' => 30000]), $token);

        $this->callTool('change_cheque_status', [
            'cheque_id' => $created['id'],
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
        ], $token);

        $bounced = $this->callTool('change_cheque_status', [
            'cheque_id' => $created['id'],
            'action' => 'bounce',
            'date' => '2026-06-02',
        ], $token);

        $this->assertSame('deposited', $bounced['from_status']);
        $this->assertSame('bounced', $bounced['to_status']);
        $this->assertFalse($bounced['document_approved']);
        $this->assertUnapprovedBalancedDocument($bounced['document_id']);

        $returned = $this->callTool('change_cheque_status', [
            'cheque_id' => $created['id'],
            'action' => 'return',
            'date' => '2026-06-03',
        ], $token);

        $this->assertSame('bounced', $returned['from_status']);
        $this->assertSame('returned', $returned['to_status']);
        $this->assertFalse($returned['document_approved']);
        $this->assertUnapprovedBalancedDocument($returned['document_id']);
    }

    public function test_change_cheque_status_endorse_via_subject_and_customer_and_mutual_exclusion(): void
    {
        $token = $this->tokenFor(self::ALL);
        $first = $this->callTool('create_cheque', $this->receivedArguments(['amount' => 40000]), $token);
        $second = $this->callTool('create_cheque', $this->receivedArguments(['amount' => 45000]), $token);

        // Mutual exclusion: both provided -> rejected; neither provided -> rejected.
        $this->callError('change_cheque_status', [
            'cheque_id' => $first['id'],
            'action' => 'endorse',
            'subject_id' => $this->nonCustomerSubject->id,
            'customer_id' => $this->vendor->id,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $first['id'],
            'action' => 'endorse',
        ], $token);

        // Endorse via non-customer subject_id.
        $endorsedBySubject = $this->callTool('change_cheque_status', [
            'cheque_id' => $first['id'],
            'action' => 'endorse',
            'subject_id' => $this->nonCustomerSubject->id,
            'customer_id' => null,
            'date' => '2026-04-12',
        ], $token);

        $this->assertSame('endorsed', $endorsedBySubject['status']);
        $this->assertFalse($endorsedBySubject['document_approved']);
        $this->assertNotNull($endorsedBySubject['payment_id']);
        $this->assertNull($endorsedBySubject['cheque']['endorsed_to']);
        $this->assertUnapprovedBalancedDocument($endorsedBySubject['document_id']);

        $subjectPayment = Payment::findOrFail($endorsedBySubject['payment_id']);
        $this->assertNull($subjectPayment->payer_id);
        $this->assertSame($this->nonCustomerSubject->id, (int) $subjectPayment->settlement_subject_id);

        // Endorse via customer_id while explicitly passing subject_id: null (filled() check).
        $endorsedByCustomer = $this->callTool('change_cheque_status', [
            'cheque_id' => $second['id'],
            'action' => 'endorse',
            'subject_id' => null,
            'customer_id' => $this->vendor->id,
            'date' => '2026-04-15',
        ], $token);

        $this->assertSame('endorsed', $endorsedByCustomer['status']);
        $this->assertFalse($endorsedByCustomer['document_approved']);
        $this->assertSame($this->vendor->id, $endorsedByCustomer['cheque']['endorsed_to']['id']);
        $this->assertUnapprovedBalancedDocument($endorsedByCustomer['document_id']);

        $customerPayment = Payment::findOrFail($endorsedByCustomer['payment_id']);
        $this->assertSame($this->vendor->id, (int) $customerPayment->payer_id);
    }

    public function test_change_cheque_status_issued_cancel_guarantee_execute_and_fee_actions(): void
    {
        $token = $this->tokenFor(self::ALL);

        // Issued settlement -> cancel.
        $issued = $this->callTool('create_cheque', $this->issuedArguments(['amount' => 70000]), $token);
        $cancelled = $this->callTool('change_cheque_status', [
            'cheque_id' => $issued['id'],
            'action' => 'cancel',
            'date' => '2026-04-20',
        ], $token);
        $this->assertSame('issued', $cancelled['from_status']);
        $this->assertSame('cancelled', $cancelled['to_status']);
        $this->assertFalse($cancelled['document_approved']);
        $this->assertUnapprovedBalancedDocument($cancelled['document_id']);

        // Received guarantee -> execute -> fee.
        $guarantee = $this->callTool('create_cheque', $this->receivedArguments([
            'purpose' => 'guarantee',
            'amount' => 90000,
        ]), $token);
        $executed = $this->callTool('change_cheque_status', [
            'cheque_id' => $guarantee['id'],
            'action' => 'execute',
            'date' => '2026-05-01',
        ], $token);
        $this->assertSame('guarantee_received', $executed['from_status']);
        $this->assertSame('registered', $executed['to_status']);
        $this->assertSame('settlement', $executed['cheque']['purpose']);
        $this->assertFalse($executed['document_approved']);
        $this->assertUnapprovedBalancedDocument($executed['document_id']);

        // Standalone fee action keeps status unchanged and creates an unapproved fee document.
        $feeResult = $this->callTool('change_cheque_status', [
            'cheque_id' => $guarantee['id'],
            'action' => 'fee',
            'bank_service_fee' => 35,
            'date' => '2026-05-02',
            'description' => 'Collection fee',
        ], $token);
        $this->assertSame('registered', $feeResult['from_status']);
        $this->assertSame('registered', $feeResult['to_status']);
        $this->assertSame('registered', $feeResult['status']);
        $this->assertFalse($feeResult['document_approved']);
        $this->assertEquals(35, $feeResult['bank_service_fee']);
        $this->assertUnapprovedBalancedDocument($feeResult['document_id']);

        // Fee action with zero fee and invalid transitions are rejected.
        $this->callError('change_cheque_status', [
            'cheque_id' => $guarantee['id'],
            'action' => 'fee',
            'bank_service_fee' => 0,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $guarantee['id'],
            'action' => 'clear',
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $cancelled['cheque_id'],
            'action' => 'cancel',
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $guarantee['id'],
            'action' => 'fee',
            'bank_service_fee' => 1.234,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $guarantee['id'],
            'action' => 'fee',
            'bank_service_fee' => 1000000000000,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $guarantee['id'],
            'action' => 'explode',
        ], $token);
    }

    // ------------------------------------------------------- list_chequebooks

    public function test_list_chequebooks_filters_escapes_like_paginates_and_scopes_to_fiscal_year(): void
    {
        $token = $this->tokenFor(self::ALL);

        $available = $this->chequebook; // CB- on $this->account, remaining 6
        $percentBook = Chequebook::create([
            'fiscal_year_id' => $this->year->id,
            'bank_account_id' => $this->otherAccount->id,
            'serial_prefix' => '100%_VIP',
            'first_leaf' => 1,
            'last_leaf' => 5,
            'next_leaf' => 3,
        ]);
        $exhausted = Chequebook::create([
            'fiscal_year_id' => $this->year->id,
            'bank_account_id' => $this->account->id,
            'serial_prefix' => 'OLD-',
            'first_leaf' => 1,
            'last_leaf' => 10,
            'next_leaf' => 11,
        ]);

        $all = $this->callTool('list_chequebooks', [], $token);
        $this->assertSame($this->year->id, $all['fiscal_year_id']);
        $this->assertSame(3, $all['pagination']['total']);
        $this->assertNotContains($this->foreignChequebook->id, array_column($all['chequebooks'], 'id'));

        $exhaustedRow = collect($all['chequebooks'])->firstWhere('id', $exhausted->id);
        $this->assertSame(0, $exhaustedRow['remaining_leaves']);
        $this->assertTrue($exhaustedRow['is_exhausted']);
        $this->assertSame(0, $exhaustedRow['cheques_count']);
        $this->assertSame('Melli', $exhaustedRow['bank_account']['bank_name']);

        // bank_account_id and availability filters.
        $byAccount = $this->callTool('list_chequebooks', ['bank_account_id' => $this->otherAccount->id], $token);
        $this->assertSame([$percentBook->id], array_column($byAccount['chequebooks'], 'id'));

        $onlyAvailable = $this->callTool('list_chequebooks', ['availability' => 'available'], $token);
        $this->assertEqualsCanonicalizing([$available->id, $percentBook->id], array_column($onlyAvailable['chequebooks'], 'id'));

        $onlyExhausted = $this->callTool('list_chequebooks', ['availability' => 'exhausted'], $token);
        $this->assertSame([$exhausted->id], array_column($onlyExhausted['chequebooks'], 'id'));

        // LIKE wildcard escaping for '%' and '_'.
        $escapedPercent = $this->callTool('list_chequebooks', ['serial_prefix' => '100%_'], $token);
        $this->assertSame([$percentBook->id], array_column($escapedPercent['chequebooks'], 'id'));

        $justUnderscore = $this->callTool('list_chequebooks', ['serial_prefix' => '_'], $token);
        $this->assertSame([$percentBook->id], array_column($justUnderscore['chequebooks'], 'id'));

        $justPercent = $this->callTool('list_chequebooks', ['serial_prefix' => '%'], $token);
        $this->assertSame([$percentBook->id], array_column($justPercent['chequebooks'], 'id'));

        // Pagination.
        $pageTwo = $this->callTool('list_chequebooks', ['limit' => 2, 'page' => 2], $token);
        $this->assertSame(['current_page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2], $pageTwo['pagination']);
        $this->assertCount(1, $pageTwo['chequebooks']);

        // Unauthorized fiscal year rejected.
        $this->callError('list_chequebooks', ['fiscal_year_id' => $this->otherYear->id], $token);
    }

    // --------------------------------------------------- isolation & guards

    public function test_closed_fiscal_year_rejects_create_cheque_and_change_cheque_status(): void
    {
        $token = $this->tokenFor(self::ALL);
        $created = $this->callTool('create_cheque', $this->receivedArguments(), $token);
        $chequesBefore = Cheque::withoutGlobalScopes()->count();
        $docsBefore = Document::withoutGlobalScopes()->count();

        DB::table('fiscal_years')->where('id', $this->year->id)->update(['closed_at' => now()]);

        $createMessage = $this->callError('create_cheque', $this->receivedArguments(), $token);
        $this->assertStringContainsString('"fiscal_year"', $createMessage);
        $this->assertSame($chequesBefore, Cheque::withoutGlobalScopes()->count());
        $this->assertSame($docsBefore, Document::withoutGlobalScopes()->count());

        $transitionMessage = $this->callError('change_cheque_status', [
            'cheque_id' => $created['id'],
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
        ], $token);
        $this->assertStringContainsString('"fiscal_year"', $transitionMessage);
        $this->assertSame(ChequeType::REGISTERED, Cheque::withoutGlobalScopes()->findOrFail($created['id'])->status);

        // Closed-year guard triggers even before cheque lookup for non-existent cheque_id.
        $earlyMessage = $this->callError('change_cheque_status', [
            'cheque_id' => 999999,
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
        ], $token);
        $this->assertStringContainsString('"fiscal_year"', $earlyMessage);
    }

    public function test_foreign_company_and_fiscal_year_ids_are_rejected(): void
    {
        $token = $this->tokenFor(self::ALL);
        $foreignCheque = Cheque::withoutGlobalScopes()->create([
            'fiscal_year_id' => $this->otherYear->id,
            'title' => 'Foreign cheque',
            'amount' => 1000,
            'write_date' => '2026-04-01',
            'due_date' => '2026-06-01',
            'sayad_number' => $this->nextSayad(),
            'direction' => ChequeType::RECEIVABLE,
            'purpose' => ChequeType::SETTLEMENT,
            'status' => ChequeType::REGISTERED,
            'customer_id' => $this->foreignCustomer->id,
        ]);
        $localCheque = $this->callTool('create_cheque', $this->receivedArguments(), $token);
        $chequesBefore = Cheque::withoutGlobalScopes()->count();

        // create_cheque with foreign customer_id, bank_account_id (received & issued), chequebook_id, fiscal_year_id.
        $this->callError('create_cheque', $this->receivedArguments(['customer_id' => $this->foreignCustomer->id]), $token);
        $this->callError('create_cheque', $this->receivedArguments(['bank_account_id' => $this->foreignAccount->id]), $token);
        $this->callError('create_cheque', $this->issuedArguments(['bank_account_id' => $this->foreignAccount->id]), $token);
        $this->callError('create_cheque', $this->issuedArguments(['chequebook_id' => $this->foreignChequebook->id]), $token);
        $this->callError('create_cheque', $this->receivedArguments(['fiscal_year_id' => $this->otherYear->id]), $token);
        $this->assertSame($chequesBefore, Cheque::withoutGlobalScopes()->count());

        // change_cheque_status with foreign cheque_id, bank_account_id, customer_id, subject_id, fiscal_year_id.
        $this->callError('change_cheque_status', [
            'cheque_id' => $foreignCheque->id,
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $localCheque['id'],
            'action' => 'deposit',
            'bank_account_id' => $this->foreignAccount->id,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $localCheque['id'],
            'action' => 'endorse',
            'customer_id' => $this->foreignCustomer->id,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $localCheque['id'],
            'action' => 'endorse',
            'subject_id' => $this->foreignSubject->id,
        ], $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $foreignCheque->id,
            'action' => 'deposit',
            'bank_account_id' => $this->foreignAccount->id,
            'fiscal_year_id' => $this->otherYear->id,
        ], $token);

        $this->assertSame(ChequeType::REGISTERED, Cheque::withoutGlobalScopes()->findOrFail($localCheque['id'])->status);
        $this->assertSame(ChequeType::REGISTERED, Cheque::withoutGlobalScopes()->findOrFail($foreignCheque->id)->status);
    }

    public function test_same_company_cross_fiscal_year_recreation_and_isolation(): void
    {
        $secondYear = FiscalYear::factory()->for($this->year->company)->create(['year' => 1406]);

        config(['active-fiscal-year-id' => $secondYear->id]);
        $custRoot = Subject::withoutGlobalScopes()->create(['code' => '012', 'name' => 'Customers', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);
        $recRoot = Subject::withoutGlobalScopes()->create(['code' => '013', 'name' => 'Receivable', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);
        $recDetail = Subject::withoutGlobalScopes()->create(['code' => '013001', 'name' => 'Receivable detail', 'parent_id' => $recRoot->id, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);
        $collRoot = Subject::withoutGlobalScopes()->create(['code' => '014', 'name' => 'Collection', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);
        $collDetail = Subject::withoutGlobalScopes()->create(['code' => '014001', 'name' => 'Collection detail', 'parent_id' => $collRoot->id, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);
        $payRoot = Subject::withoutGlobalScopes()->create(['code' => '020', 'name' => 'Payable', 'parent_id' => null, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);
        $payDetail = Subject::withoutGlobalScopes()->create(['code' => '020001', 'name' => 'Payable detail', 'parent_id' => $payRoot->id, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);
        $expRoot = Subject::withoutGlobalScopes()->create(['code' => '040', 'name' => 'Expenses', 'parent_id' => null, 'type' => 1, 'fiscal_year_id' => $secondYear->id]);
        $feeDetail = Subject::withoutGlobalScopes()->create(['code' => '040013', 'name' => 'Fee expense', 'parent_id' => $expRoot->id, 'type' => 1, 'fiscal_year_id' => $secondYear->id]);
        $secondCustomerSubject = Subject::withoutGlobalScopes()->create(['code' => '012001', 'name' => 'Tax Org', 'parent_id' => $custRoot->id, 'type' => 3, 'fiscal_year_id' => $secondYear->id]);

        foreach ([
            'cust_subject' => $custRoot->id,
            'cheque_documents_receivable' => $recDetail->id,
            'cheque_documents_in_collection' => $collDetail->id,
            'cheque_documents_payable' => $payDetail->id,
            'bank_service_fee' => $feeDetail->id,
        ] as $key => $subjectId) {
            Config::create([
                'key' => $key,
                'value' => (string) $subjectId,
                'desc' => $key,
                'type' => 3,
                'category' => 1,
                'fiscal_year_id' => $secondYear->id,
            ]);
        }

        $secondCustomer = Customer::withoutGlobalScopes()->create([
            'fiscal_year_id' => $secondYear->id,
            'name' => 'Tax Organization',
            'type' => CustomerType::INDIVIDUAL,
            'subject_id' => $secondCustomerSubject->id,
        ]);
        config(['active-fiscal-year-id' => null]);

        $token = $this->tokenFor(self::ALL, fiscalYearIds: [$this->year->id, $secondYear->id]);
        $sharedSayad = $this->nextSayad();

        // Register cheque in FY1 (e.g. comprehensive ledger).
        $fy1Cheque = $this->callTool('create_cheque', $this->receivedArguments([
            'fiscal_year_id' => $this->year->id,
            'sayad_number' => $sharedSayad,
            'cheque_number' => '7',
            'amount' => 551000000,
        ]), $token, withDefaultYear: false);

        // Recreate the same Sayad cheque in FY2 of the same company (e.g. official ledger).
        $fy2Cheque = $this->callTool('create_cheque', [
            'fiscal_year_id' => $secondYear->id,
            'direction' => 'received',
            'purpose' => 'settlement',
            'customer_id' => $secondCustomer->id,
            'amount' => 551000000,
            'write_date' => '2026-04-01',
            'due_date' => '2026-06-01',
            'sayad_number' => $sharedSayad,
            'cheque_number' => '7',
            'title' => 'VAT summer second installment',
        ], $token, withDefaultYear: false);

        $this->assertNotSame($fy1Cheque['id'], $fy2Cheque['id']);
        $this->assertSame($secondYear->id, $fy2Cheque['fiscal_year_id']);
        $this->assertSame('Toman', $fy2Cheque['currency']);
        $this->assertSame($sharedSayad, $fy2Cheque['cheque']['sayad_number']);
        $this->assertFalse($fy2Cheque['document_approved']);

        $fy2Doc = Document::withoutGlobalScopes()->findOrFail($fy2Cheque['document_id']);
        $this->assertNull($fy2Doc->approved_at);
        $this->assertNull($fy2Doc->approver_id);
        $this->assertSame($secondYear->id, (int) $fy2Doc->fiscal_year_id);
        $this->assertEquals(0.0, round((float) Transaction::where('document_id', $fy2Doc->id)->sum('value'), 2));

        // Transitioning FY1's cheque ID while scoped to FY2 must be rejected without mutating FY1's cheque.
        $this->callError('change_cheque_status', [
            'fiscal_year_id' => $secondYear->id,
            'cheque_id' => $fy1Cheque['id'],
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
        ], $token, withDefaultYear: false);

        $this->assertSame(ChequeType::REGISTERED, Cheque::withoutGlobalScopes()->findOrFail($fy1Cheque['id'])->status);
    }

    public function test_unknown_arguments_are_rejected_and_schemas_forbid_additional_properties(): void
    {
        $token = $this->tokenFor(self::ALL);
        $cheque = $this->callTool('create_cheque', $this->receivedArguments(), $token);

        $this->callError('create_cheque', $this->receivedArguments(['approved' => true]), $token);
        $this->callError('change_cheque_status', [
            'cheque_id' => $cheque['id'],
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
            'approved' => true,
        ], $token);
        $this->callError('list_chequebooks', ['unexpected' => 'nope'], $token);

        $tools = collect($this->listTools($token))->keyBy('name');
        foreach (['create_cheque', 'change_cheque_status', 'list_chequebooks'] as $name) {
            $this->assertFalse($tools[$name]['inputSchema']['additionalProperties'], "$name additionalProperties");
            $this->assertFalse($tools[$name]['annotations']['destructiveHint'], "$name destructiveHint");
            $this->assertFalse($tools[$name]['annotations']['openWorldHint'], "$name openWorldHint");
        }
        $this->assertFalse($tools['create_cheque']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['change_cheque_status']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['list_chequebooks']['annotations']['readOnlyHint']);
    }

    // -------------------------------------------- permissions & token abilities

    public static function chequeWritePermissionCases(): array
    {
        return [
            'create: cheques.store' => ['create_cheque', ['cheques.store'], true],
            'create: cheques.*' => ['create_cheque', ['cheques.*'], true],
            'create: transition only' => ['create_cheque', ['cheques.transition'], false],
            'create: index only' => ['create_cheque', ['cheques.index'], false],
            'create: chequebooks.index only' => ['create_cheque', ['chequebooks.index'], false],
            'transition: cheques.transition' => ['change_cheque_status', ['cheques.transition'], true],
            'transition: cheques.*' => ['change_cheque_status', ['cheques.*'], true],
            'transition: store only' => ['change_cheque_status', ['cheques.store'], false],
            'transition: show only' => ['change_cheque_status', ['cheques.show'], false],
            'chequebooks: chequebooks.index' => ['list_chequebooks', ['chequebooks.index'], true],
            'chequebooks: chequebooks.*' => ['list_chequebooks', ['chequebooks.*'], true],
            'chequebooks: cheques.index only' => ['list_chequebooks', ['cheques.index'], false],
            'chequebooks: cheques.* does not match' => ['list_chequebooks', ['cheques.*'], false],
        ];
    }

    private function permissionArguments(string $tool): array
    {
        return match ($tool) {
            'create_cheque' => $this->receivedArguments(),
            'change_cheque_status' => [
                'cheque_id' => Cheque::withoutGlobalScopes()->create([
                    'fiscal_year_id' => $this->year->id,
                    'title' => 'Permission cheque',
                    'amount' => 1000,
                    'write_date' => '2026-04-01',
                    'due_date' => '2026-06-01',
                    'sayad_number' => $this->nextSayad(),
                    'direction' => ChequeType::RECEIVABLE,
                    'purpose' => ChequeType::SETTLEMENT,
                    'status' => ChequeType::REGISTERED,
                    'customer_id' => $this->customer->id,
                ])->id,
                'action' => 'deposit',
                'bank_account_id' => $this->account->id,
            ],
            default => [],
        };
    }

    #[DataProvider('chequeWritePermissionCases')]
    public function test_write_tools_require_the_same_user_permissions_as_the_app(string $tool, array $held, bool $allowed): void
    {
        $arguments = $this->permissionArguments($tool);
        $token = $this->tokenFor(array_merge(['api.access'], $held));

        $this->assertSame($allowed, in_array($tool, $this->toolNames($token), true));
        if ($allowed) {
            $this->callTool($tool, $arguments, $token);
        } else {
            $this->assertDenied($tool, $arguments, $token);
        }
    }

    #[DataProvider('chequeWritePermissionCases')]
    public function test_write_tools_require_matching_token_abilities_even_when_user_may(string $tool, array $held, bool $allowed): void
    {
        $arguments = $this->permissionArguments($tool);
        $token = $this->tokenFor(self::ALL, $held);

        $this->assertSame($allowed, in_array($tool, $this->toolNames($token), true));
        if ($allowed) {
            $this->callTool($tool, $arguments, $token);
        } else {
            $this->assertDenied($tool, $arguments, $token);
        }

        $this->assertDenied($tool, $arguments, $this->tokenFor(self::ALL, ['invoices.index']));
    }

    public function test_full_access_token_never_exceeds_owners_permissions(): void
    {
        $token = $this->tokenFor(['api.access', 'cheques.index', 'cheques.show'], ['*']);

        $this->assertSame([], array_values(array_intersect(
            ['create_cheque', 'change_cheque_status', 'list_chequebooks'],
            $this->toolNames($token),
        )));
    }

    public function test_new_cheque_permissions_are_grantable_token_abilities(): void
    {
        $abilities = app(ApiTokenAbilityService::class)->abilities();

        foreach (['cheques.store', 'cheques.transition', 'chequebooks.index'] as $permission) {
            $this->assertTrue($abilities->contains($permission), $permission);
        }
    }

    // ----------------------------------------- activity log & descriptions

    public function test_cheque_mutations_are_recorded_under_the_mcp_activity_channel(): void
    {
        $token = $this->tokenFor(self::ALL);

        $created = $this->callTool('create_cheque', $this->receivedArguments(), $token);
        $deposited = $this->callTool('change_cheque_status', [
            'cheque_id' => $created['id'],
            'action' => 'deposit',
            'bank_account_id' => $this->account->id,
        ], $token);

        $chequeActivities = Activity::query()
            ->where('model_type', Cheque::class)
            ->where('model_id', $created['id'])
            ->get();

        $this->assertGreaterThanOrEqual(2, $chequeActivities->count());
        foreach ($chequeActivities as $activity) {
            $this->assertSame('mcp', $activity->details['channel'] ?? null);
        }

        $docActivities = Activity::query()
            ->where('model_type', Document::class)
            ->whereIn('model_id', [$created['document_id'], $deposited['document_id']])
            ->get();
        $this->assertGreaterThanOrEqual(2, $docActivities->count());
        foreach ($docActivities as $activity) {
            $this->assertSame('mcp', $activity->details['channel'] ?? null);
        }

        $logs = $this->callTool('list_activity_logs', ['model_type' => 'cheque', 'model_id' => $created['id']], $token)['activity_logs'];
        $this->assertNotEmpty($logs);
        $this->assertSame(['mcp'], array_values(array_unique(array_column($logs, 'source'))));
    }

    public function test_write_tool_descriptions_warn_against_blind_retries_and_reference_list_cheques(): void
    {
        $token = $this->tokenFor(self::ALL);
        $tools = collect($this->listTools($token))->keyBy('name');

        foreach (['create_cheque', 'change_cheque_status'] as $toolName) {
            $description = (string) $tools[$toolName]['description'];
            $this->assertStringContainsStringIgnoringCase('idempotent', $description, $toolName);
            $this->assertStringContainsString('list_cheques', $description, $toolName);
            $this->assertFalse($tools[$toolName]['annotations']['idempotentHint']);
        }
    }
}
