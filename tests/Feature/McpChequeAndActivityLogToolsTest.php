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
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\ApiTokenAbilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class McpChequeAndActivityLogToolsTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private const ALL = ['api.access', 'cheques.index', 'cheques.show', 'activity-logs.index', 'activity-logs.details', 'documents.index', 'documents.show', 'documents.store', 'documents.create'];

    private User $user;

    private FiscalYear $year;

    private FiscalYear $otherYear;

    private Customer $customer;

    private Customer $vendor;

    private BankAccount $account;

    private Chequebook $chequebook;

    private int $sayad = 1000000000000000;

    private int $number = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->year = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Toman']))->create(['year' => 1405]);
        $this->otherYear = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Rial']))->create(['year' => 1405]);
        $this->user = User::factory()->create(['name' => 'Accountant']);
        $this->user->fiscalYears()->sync([$this->year->id]);

        config(['active-fiscal-year-id' => $this->year->id]);
        $this->importSubjects($this->year->id);
        $this->importConfigs($this->year->id);

        $bank = Bank::create(['name' => 'Melli', 'fiscal_year_id' => $this->year->id]);
        $this->account = BankAccount::factory()->withBank($bank)->create(['name' => 'Main account', 'number' => '123456', 'fiscal_year_id' => $this->year->id]);
        $this->chequebook = Chequebook::create(['fiscal_year_id' => $this->year->id, 'bank_account_id' => $this->account->id, 'serial_prefix' => 'CB-', 'first_leaf' => 1, 'last_leaf' => 25, 'next_leaf' => 3]);
        $this->customer = $this->customer('Customer Alpha', $this->year);
        $this->vendor = $this->customer('Vendor Beta', $this->year);

        config(['active-fiscal-year-id' => null]);
    }

    private function customer(string $name, FiscalYear $year): Customer
    {
        return Customer::withoutGlobalScopes()->create(['fiscal_year_id' => $year->id, 'name' => $name, 'type' => CustomerType::INDIVIDUAL]);
    }

    private function cheque(array $overrides = [], ?FiscalYear $year = null): Cheque
    {
        $sayad = (string) $this->sayad++;

        return Cheque::withoutGlobalScopes()->create($overrides + [
            'fiscal_year_id' => ($year ?? $this->year)->id,
            'title' => 'Cheque '.$sayad,
            'amount' => 1000,
            'write_date' => '2026-04-01',
            'due_date' => '2026-06-01',
            'serial' => 'S-'.$sayad,
            'cheque_number' => 'N-'.$sayad,
            'sayad_number' => $sayad,
            'direction' => ChequeType::RECEIVABLE,
            'purpose' => ChequeType::SETTLEMENT,
            'status' => ChequeType::REGISTERED,
            'customer_id' => $this->customer->id,
        ]);
    }

    private function document(string $title, ?FiscalYear $year = null): Document
    {
        return Document::withoutGlobalScopes()->create([
            'number' => $this->number++, 'date' => '2026-04-25', 'title' => $title,
            'creator_id' => $this->user->id, 'fiscal_year_id' => ($year ?? $this->year)->id,
        ]);
    }

    private function tokenFor(array $permissions, ?array $abilities = null): string
    {
        $user = User::factory()->create();
        $user->fiscalYears()->sync([$this->year->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->createToken('Audit', $abilities ?? array_values(array_diff($permissions, ['api.access'])))->plainTextToken;
    }

    private function rpc(string $tool, array $arguments, ?string $token = null): array
    {
        // A user set by actingAs() would take precedence over the bearer token in the sanctum guard.
        app('auth')->forgetGuards();
        $token ??= $this->tokenFor(self::ALL);

        return $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertOk()->json('result');
    }

    private function callTool(string $tool, array $arguments, ?string $token = null): array
    {
        $result = $this->rpc($tool, $arguments, $token);
        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return json_decode($result['content'][0]['text'], true);
    }

    private function callError(string $tool, array $arguments, ?string $token = null): string
    {
        $result = $this->rpc($tool, $arguments, $token);
        self::assertTrue($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result['content'][0]['text'];
    }

    private function assertDenied(string $tool, array $arguments, string $token): void
    {
        // A tool the caller may not use is hidden, so calling it fails as an unknown tool.
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertStatus(400);
    }

    private function toolNames(string $token): array
    {
        app('auth')->forgetGuards();

        return collect($this->withToken($token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->pluck('name')->all();
    }

    /** Run model changes as the given user, then drop the session user so bearer tokens authenticate again. */
    private function actingAsUser(User $user, callable $callback): mixed
    {
        config(['active-fiscal-year-id' => $this->year->id]);
        $this->actingAs($user);

        try {
            return $callback();
        } finally {
            app('auth')->forgetGuards();
            config(['active-fiscal-year-id' => null]);
        }
    }

    // ---------------------------------------------------------------- cheques

    private function seedCheques(): array
    {
        $received = $this->cheque(['title' => 'Alpha received', 'amount' => 5000, 'due_date' => '2026-05-10', 'cheque_number' => '700100']);
        $issued = $this->cheque(['title' => 'Beta issued', 'direction' => ChequeType::PAYABLE, 'status' => ChequeType::ISSUED, 'amount' => 2500.5, 'due_date' => '2026-07-01', 'customer_id' => $this->vendor->id, 'bank_account_id' => $this->account->id, 'chequebook_id' => $this->chequebook->id, 'cheque_number' => '700200']);
        $cleared = $this->cheque(['title' => 'Alpha cleared', 'status' => ChequeType::CLEARED, 'amount' => 900, 'due_date' => '2026-03-01', 'cheque_number' => '700300']);

        return [$received, $issued, $cleared];
    }

    public function test_list_cheques_returns_the_fiscal_year_cheques_with_details(): void
    {
        [$received, $issued, $cleared] = $this->seedCheques();

        $data = $this->callTool('list_cheques', []);

        $this->assertSame('Toman', $data['currency']);
        $this->assertSame($this->year->id, $data['fiscal_year_id']);
        $this->assertSame(3, $data['pagination']['total']);
        $this->assertSame([$issued->id, $received->id, $cleared->id], array_column($data['cheques'], 'id'), 'latest due date first');

        $row = collect($data['cheques'])->firstWhere('id', $issued->id);
        $this->assertSame('issued', $row['direction']);
        $this->assertSame('issued', $row['status']);
        $this->assertSame('settlement', $row['purpose']);
        $this->assertSame('700200', $row['cheque_number']);
        $this->assertEquals(2500.5, $row['amount']);
        $this->assertSame('2026-07-01', $row['due_date']);
        $this->assertSame('1405/04/10', $row['jalali_due_date']);
        $this->assertSame(['id' => $this->vendor->id, 'name' => 'Vendor Beta'], $row['counterparty']);
        $this->assertSame('Melli', $row['bank_account']['bank_name']);
        $this->assertSame($this->chequebook->id, $row['chequebook_id']);

        $receivedRow = collect($data['cheques'])->firstWhere('id', $received->id);
        $this->assertSame('received', $receivedRow['direction']);
        $this->assertSame('registered', $receivedRow['status']);
        $this->assertNull($receivedRow['bank_account']);
        // 2026-05-10 is in the past in this test run and the cheque is still open; the cleared one is not overdue.
        $this->assertTrue($receivedRow['is_overdue']);
        $this->assertFalse(collect($data['cheques'])->firstWhere('id', $cleared->id)['is_overdue']);
    }

    public function test_list_cheques_filters(): void
    {
        [$received, $issued, $cleared] = $this->seedCheques();
        $ids = fn (array $arguments): array => collect($this->callTool('list_cheques', $arguments)['cheques'])->pluck('id')->sort()->values()->all();

        $this->assertSame([$issued->id], $ids(['direction' => 'issued']));
        $this->assertSame([$received->id, $cleared->id], $ids(['direction' => 'received']));
        $this->assertSame([$cleared->id], $ids(['status' => 'cleared']));
        $this->assertSame([$received->id, $issued->id], $ids(['due_from' => '2026-05-10']));
        $this->assertSame([$received->id, $cleared->id], $ids(['due_to' => '2026-05-10']));
        $this->assertSame([$received->id], $ids(['due_from' => '2026-05-10', 'due_to' => '2026-05-31']));
        $this->assertSame([$issued->id], $ids(['customer_id' => $this->vendor->id]));
        $this->assertSame([$received->id, $cleared->id], $ids(['customer_id' => $this->customer->id]));
        $this->assertSame([$issued->id], $ids(['cheque_number' => '7002']));
        $this->assertSame([], $ids(['cheque_number' => '9999']));
        $this->assertSame([$received->id, $issued->id], $ids(['min_amount' => 2000]));
        $this->assertSame([$cleared->id], $ids(['max_amount' => 1000]));
        $this->assertSame([$issued->id], $ids(['min_amount' => 2000, 'max_amount' => 3000]));
        $this->assertSame([$received->id], $ids(['direction' => 'received', 'min_amount' => 2000, 'status' => 'registered']));
    }

    public function test_list_cheques_paginates_and_validates_input(): void
    {
        foreach (range(1, 5) as $i) {
            $this->cheque(['due_date' => '2026-06-0'.$i]);
        }

        $second = $this->callTool('list_cheques', ['limit' => 2, 'page' => 2]);
        $this->assertSame(['current_page' => 2, 'per_page' => 2, 'total' => 5, 'last_page' => 3], $second['pagination']);
        $this->assertSame(['2026-06-03', '2026-06-02'], array_column($second['cheques'], 'due_date'));
        $this->assertSame([], $this->callTool('list_cheques', ['limit' => 2, 'page' => 9])['cheques']);

        $this->callError('list_cheques', ['status' => 'nonsense']);
        $this->callError('list_cheques', ['direction' => 'sideways']);
        $this->callError('list_cheques', ['due_from' => '2026-06-05', 'due_to' => '2026-06-01']);
        $this->callError('list_cheques', ['min_amount' => 10, 'max_amount' => 5]);
        $this->callError('list_cheques', ['due_from' => '1405/01/01']);
    }

    public function test_cheque_tools_never_leak_another_company_or_fiscal_year(): void
    {
        $this->seedCheques();
        $foreignCustomer = $this->customer('Foreign customer', $this->otherYear);
        $foreign = $this->cheque(['title' => 'Foreign cheque', 'customer_id' => $foreignCustomer->id], $this->otherYear);

        $data = $this->callTool('list_cheques', []);
        $this->assertSame(3, $data['pagination']['total']);
        $this->assertNotContains($foreign->id, array_column($data['cheques'], 'id'));
        $this->assertSame([], $this->callTool('list_cheques', ['customer_id' => $foreignCustomer->id])['cheques']);

        $this->callError('list_cheques', ['fiscal_year_id' => $this->otherYear->id]);
        $this->callError('get_cheque', ['cheque_id' => $foreign->id]);
        $this->callError('get_cheque', ['cheque_id' => $foreign->id, 'fiscal_year_id' => $this->otherYear->id]);
    }

    public function test_get_cheque_returns_chequebook_linked_documents_and_history(): void
    {
        $issued = $this->cheque(['direction' => ChequeType::PAYABLE, 'status' => ChequeType::CLEARED, 'amount' => 2500, 'customer_id' => $this->vendor->id, 'bank_account_id' => $this->account->id, 'chequebook_id' => $this->chequebook->id, 'desc' => 'VAT summer']);
        $this->document('filler');
        $issueDocument = $this->document('Issue');
        $clearDocument = $this->document('Clear');
        $paymentDocument = $this->document('Payment');
        $linkedDocument = $this->document('Linked only');
        $linkedDocument->update(['documentable_type' => Cheque::class, 'documentable_id' => $issued->id]);
        $foreignDocument = $this->document('Foreign document', $this->otherYear);

        $expense = Subject::where('code', '040013')->firstOrFail();
        $bank = Subject::where('code', '050001')->firstOrFail();
        Transaction::create(['subject_id' => $expense->id, 'document_id' => $issueDocument->id, 'user_id' => $this->user->id, 'desc' => 'd', 'value' => -2500]);
        Transaction::create(['subject_id' => $bank->id, 'document_id' => $issueDocument->id, 'user_id' => $this->user->id, 'desc' => 'c', 'value' => 2500]);

        $payment = Payment::create(['amount' => 2500, 'date' => '2026-06-01', 'document_id' => $paymentDocument->id, 'cheque_id' => $issued->id, 'creator_id' => $this->user->id]);
        ChequeHistory::create(['cheque_id' => $issued->id, 'from_status' => null, 'to_status' => ChequeType::ISSUED, 'user_id' => $this->user->id, 'document_id' => $issueDocument->id, 'desc' => 'Registered']);
        ChequeHistory::create(['cheque_id' => $issued->id, 'from_status' => ChequeType::ISSUED, 'to_status' => ChequeType::CLEARED, 'user_id' => $this->user->id, 'document_id' => $clearDocument->id, 'payment_id' => $payment->id, 'bank_service_fee' => 12.5]);
        // A history pointing at another company's document must not expose it.
        ChequeHistory::create(['cheque_id' => $issued->id, 'from_status' => ChequeType::CLEARED, 'to_status' => ChequeType::CANCELLED, 'document_id' => $foreignDocument->id]);

        $data = $this->callTool('get_cheque', ['cheque_id' => $issued->id]);
        $cheque = $data['cheque'];

        $this->assertSame('Toman', $data['currency']);
        $this->assertSame($issued->id, $cheque['id']);
        $this->assertSame('cleared', $cheque['status']);
        $this->assertSame('VAT summer', $cheque['description']);
        $this->assertSame(['id' => $this->chequebook->id, 'serial_prefix' => 'CB-', 'first_leaf' => 1, 'last_leaf' => 25, 'next_leaf' => 3, 'description' => null, 'bank_account' => ['id' => $this->account->id, 'name' => 'Main account', 'account_number' => '123456', 'bank_name' => 'Melli']], $cheque['chequebook']);

        $linked = collect($cheque['linked_documents'])->keyBy('id');
        $this->assertEqualsCanonicalizing([$issueDocument->id, $clearDocument->id, $paymentDocument->id, $linkedDocument->id], $linked->keys()->all());
        $this->assertSame($issueDocument->fresh()->number, $linked[$issueDocument->id]['number']);
        $this->assertSame(['history'], $linked[$issueDocument->id]['linked_via']);
        $this->assertSame(['history'], $linked[$clearDocument->id]['linked_via']);
        $this->assertSame(['payment'], $linked[$paymentDocument->id]['linked_via']);
        $this->assertSame(['linked_record'], $linked[$linkedDocument->id]['linked_via']);
        $this->assertEquals(2500, $linked[$issueDocument->id]['total_debit']);
        $this->assertEquals(2500, $linked[$issueDocument->id]['total_credit']);
        $this->assertNotContains($foreignDocument->id, $linked->keys()->all());

        // Same identifiers as get_document.
        $document = $this->callTool('get_document', ['document_id' => $issueDocument->id])['document'];
        $this->assertSame($document['id'], $linked[$issueDocument->id]['id']);
        $this->assertSame($document['number'], $linked[$issueDocument->id]['number']);
        $this->assertSame($document['title'], $linked[$issueDocument->id]['title']);

        $history = $cheque['history'];
        $this->assertCount(3, $history);
        $this->assertNull($history[0]['from_status']);
        $this->assertSame('issued', $history[0]['to_status']);
        $this->assertSame(['id' => $this->user->id, 'name' => 'Accountant'], $history[0]['user']);
        $this->assertSame($issueDocument->id, $history[0]['document_id']);
        $this->assertSame($issueDocument->fresh()->number, $history[0]['document_number']);
        $this->assertSame('issued', $history[1]['from_status']);
        $this->assertSame('cleared', $history[1]['to_status']);
        $this->assertSame($payment->id, $history[1]['payment_id']);
        $this->assertEquals(12.5, $history[1]['bank_service_fee']);
        $this->assertSame($foreignDocument->id, $history[2]['document_id']);
        $this->assertNull($history[2]['document_number']);
    }

    public function test_get_cheque_without_chequebook_and_unknown_id(): void
    {
        $cheque = $this->cheque();

        $data = $this->callTool('get_cheque', ['cheque_id' => $cheque->id])['cheque'];
        $this->assertNull($data['chequebook']);
        $this->assertSame([], $data['linked_documents']);
        $this->assertSame([], $data['history']);

        $this->callError('get_cheque', ['cheque_id' => 999999]);
        $this->callError('get_cheque', []);
    }

    public static function chequePermissionCases(): array
    {
        return [
            'list: index' => ['list_cheques', ['cheques.index'], true],
            'list: show only' => ['list_cheques', ['cheques.show'], false],
            'list: wildcard' => ['list_cheques', ['cheques.*'], true],
            'list: other page' => ['list_cheques', ['documents.index'], false],
            'get: show' => ['get_cheque', ['cheques.show'], true],
            'get: index only' => ['get_cheque', ['cheques.index'], false],
            'get: wildcard' => ['get_cheque', ['cheques.*'], true],
            'activity: index+details' => ['list_activity_logs', ['activity-logs.index', 'activity-logs.details'], true],
            'activity: index only' => ['list_activity_logs', ['activity-logs.index'], false],
            'activity: details only' => ['list_activity_logs', ['activity-logs.details'], false],
            'activity: cheques only' => ['list_activity_logs', ['cheques.index', 'cheques.show'], false],
        ];
    }

    private function permissionArguments(string $tool): array
    {
        return $tool === 'get_cheque' ? ['cheque_id' => $this->cheque()->id] : [];
    }

    #[DataProvider('chequePermissionCases')]
    public function test_tool_requires_the_same_user_permissions_as_the_app(string $tool, array $held, bool $allowed): void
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

    #[DataProvider('chequePermissionCases')]
    public function test_tool_requires_the_matching_token_abilities_even_when_the_user_may(string $tool, array $held, bool $allowed): void
    {
        $arguments = $this->permissionArguments($tool);
        // The user holds everything; only the token is narrowed.
        $token = $this->tokenFor(self::ALL, $held);

        $this->assertSame($allowed, in_array($tool, $this->toolNames($token), true));
        if ($allowed) {
            $this->callTool($tool, $arguments, $token);
        } else {
            $this->assertDenied($tool, $arguments, $token);
        }

        $this->assertDenied($tool, $arguments, $this->tokenFor(self::ALL, ['invoices.index']));
    }

    public function test_full_access_token_never_exceeds_the_owners_permissions(): void
    {
        $token = $this->tokenFor(['api.access', 'documents.index'], ['*']);

        $this->assertSame([], array_values(array_intersect(['list_cheques', 'get_cheque', 'list_activity_logs'], $this->toolNames($token))));
    }

    public function test_new_abilities_are_grantable(): void
    {
        $abilities = app(ApiTokenAbilityService::class)->abilities();
        foreach (['cheques.index', 'cheques.show', 'activity-logs.index', 'activity-logs.details'] as $permission) {
            $this->assertTrue($abilities->contains($permission), $permission);
        }
    }

    // ----------------------------------------------------------- activity log

    /** Create, edit, approve and delete one document as the user, as the app would record it. */
    private function documentLifecycle(string $title = 'Lifecycle'): array
    {
        return $this->actingAsUser($this->user, function () use ($title): array {
            $document = Document::create(['number' => $this->number++, 'date' => '2026-04-25', 'title' => $title, 'creator_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]);
            $document->update(['title' => $title.' edited']);
            $document->update(['approved_at' => '2026-04-26 10:00:00', 'approver_id' => $this->user->id]);
            $snapshot = ['id' => $document->id, 'number' => $document->number];
            $document->delete();

            return $snapshot;
        });
    }

    public function test_list_activity_logs_returns_changes_of_a_deleted_document(): void
    {
        $document = $this->documentLifecycle();

        $data = $this->callTool('list_activity_logs', ['model_type' => 'Document', 'model_id' => $document['id']]);

        $this->assertSame($this->year->id, $data['fiscal_year_id']);
        $this->assertSame(4, $data['pagination']['total']);
        $this->assertSame(['deleted', 'updated', 'updated', 'created'], array_column($data['activity_logs'], 'action'), 'newest first');

        $deleted = $data['activity_logs'][0];
        $this->assertSame('Document', $deleted['model_type']);
        $this->assertSame($document['id'], $deleted['model_id']);
        $this->assertEquals($document['number'], $deleted['model_number']);
        $this->assertSame('Lifecycle edited', $deleted['model_label']);
        $this->assertSame(['id' => $this->user->id, 'name' => 'Accountant'], $deleted['user']);
        $this->assertSame($this->year->id, $deleted['fiscal_year_id']);
        $this->assertSame('app', $deleted['source']);
        $this->assertNotEmpty($deleted['time']);
        $old = collect($deleted['changes'])->firstWhere('field', 'title');
        $this->assertSame(['field' => 'title', 'old' => 'Lifecycle edited', 'new' => null], $old);

        $edit = $data['activity_logs'][2];
        $this->assertSame([['field' => 'title', 'old' => 'Lifecycle', 'new' => 'Lifecycle edited']], $edit['changes']);

        $created = $data['activity_logs'][3];
        $this->assertSame(['field' => 'title', 'old' => null, 'new' => 'Lifecycle'], collect($created['changes'])->firstWhere('field', 'title'));
    }

    public function test_deleted_documents_of_the_fiscal_year_can_be_found_by_date_and_number(): void
    {
        $document = $this->documentLifecycle();
        $other = $this->documentLifecycle('Other');
        $survivor = $this->actingAsUser($this->user, fn () => Document::create(['number' => $this->number++, 'date' => '2026-04-25', 'title' => 'Alive', 'creator_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]));

        $deleted = $this->callTool('list_activity_logs', ['action' => 'deleted', 'model_type' => 'document', 'date_from' => now()->subWeek()->toDateString(), 'date_to' => now()->toDateString()]);
        $this->assertSame(2, $deleted['pagination']['total']);
        $this->assertEqualsCanonicalizing([$document['id'], $other['id']], array_column($deleted['activity_logs'], 'model_id'));
        $this->assertNotContains($survivor->id, array_column($deleted['activity_logs'], 'model_id'));

        // The numbers differ, and a number finds every change of that document, also after its deletion.
        $byNumber = $this->callTool('list_activity_logs', ['document_number' => $document['number']]);
        $this->assertSame(4, $byNumber['pagination']['total']);
        $this->assertSame([$document['id']], array_values(array_unique(array_column($byNumber['activity_logs'], 'model_id'))));
        $this->assertSame(1, $this->callTool('list_activity_logs', ['document_number' => $survivor->number])['pagination']['total']);
        $this->assertSame(0, $this->callTool('list_activity_logs', ['document_number' => 9999])['pagination']['total']);

        $this->assertSame(0, $this->callTool('list_activity_logs', ['action' => 'deleted', 'date_to' => now()->subDays(2)->toDateString()])['pagination']['total']);
        $this->assertSame(0, $this->callTool('list_activity_logs', ['action' => 'deleted', 'date_from' => now()->addDay()->toDateString()])['pagination']['total']);
    }

    public function test_action_and_user_filters(): void
    {
        $this->documentLifecycle();
        $otherUser = User::factory()->create(['name' => 'Second user']);
        $this->actingAsUser($otherUser, fn () => Document::create(['number' => $this->number++, 'date' => '2026-04-25', 'title' => 'By second', 'creator_id' => $otherUser->id, 'fiscal_year_id' => $this->year->id]));

        $count = fn (array $arguments): int => $this->callTool('list_activity_logs', $arguments + ['model_type' => 'Document'])['pagination']['total'];
        $this->assertSame(2, $count(['action' => 'created']));
        $this->assertSame(2, $count(['action' => 'updated']));
        $this->assertSame(1, $count(['action' => 'deleted']));
        $this->assertSame(1, $count(['action' => 'approved']));
        $this->assertSame(4, $count(['user_id' => $this->user->id]));
        $this->assertSame(1, $count(['user_id' => $otherUser->id]));
        $this->assertSame(1, $count(['user_id' => $otherUser->id, 'action' => 'created']));
        $this->assertSame(0, $count(['user_id' => $otherUser->id, 'action' => 'deleted']));

        $approved = $this->callTool('list_activity_logs', ['model_type' => 'Document', 'action' => 'approved'])['activity_logs'][0];
        $this->assertSame('approved_at', collect($approved['changes'])->firstWhere('field', 'approved_at')['field']);
        $this->assertSame('2026-04-26 10:00:00', collect($approved['changes'])->firstWhere('field', 'approved_at')['new']);
    }

    public function test_model_type_filters_cover_rows_cheques_and_subjects(): void
    {
        $this->actingAsUser($this->user, function (): void {
            $document = Document::create(['number' => $this->number++, 'date' => '2026-04-25', 'title' => 'With rows', 'creator_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]);
            $expense = Subject::where('code', '040013')->firstOrFail();
            Transaction::create(['subject_id' => $expense->id, 'document_id' => $document->id, 'user_id' => $this->user->id, 'desc' => 'row', 'value' => -10]);
            Cheque::create(['fiscal_year_id' => $this->year->id, 'amount' => 10, 'write_date' => '2026-04-01', 'due_date' => '2026-05-01', 'sayad_number' => '1234567890123456', 'direction' => ChequeType::RECEIVABLE, 'purpose' => ChequeType::SETTLEMENT, 'status' => ChequeType::REGISTERED, 'customer_id' => $this->customer->id]);
            Subject::create(['name' => 'Audit subject', 'code' => '040099', 'parent_id' => $expense->parent_id, 'type' => 1, 'fiscal_year_id' => $this->year->id]);
        });

        $types = fn (string $type): array => array_values(array_unique(array_column($this->callTool('list_activity_logs', ['model_type' => $type])['activity_logs'], 'model_type')));
        $this->assertSame(['Transaction'], $types('document_row'));
        $this->assertSame(['Transaction'], $types('Transaction'));
        $this->assertSame(['Cheque'], $types('cheque'));
        $this->assertSame(['Subject'], $types('Subject'));
        $this->assertSame(['Document'], $types('Document'));

        $this->callError('list_activity_logs', ['model_type' => 'NotAModel']);
        $this->callError('list_activity_logs', ['model_type' => '../User']);
        $this->callError('list_activity_logs', ['model_type' => 'Invoice', 'document_number' => 1]);
    }

    public function test_activity_logs_are_scoped_to_the_selected_fiscal_year_and_never_leak_other_companies(): void
    {
        $this->documentLifecycle();
        $foreignUser = User::factory()->create(['name' => 'Foreign accountant']);
        $foreignDocument = null;
        $this->actingAsUser($foreignUser, function () use (&$foreignDocument): void {
            $foreignDocument = Document::withoutGlobalScopes()->create(['number' => 77, 'date' => '2026-04-25', 'title' => 'Foreign', 'creator_id' => $this->user->id, 'fiscal_year_id' => $this->otherYear->id]);
            $foreignDocument->delete();
        });
        $this->assertSame(2, Activity::query()->where('model_id', $foreignDocument->id)->count(), 'the foreign changes were recorded');

        $data = $this->callTool('list_activity_logs', []);
        $this->assertNotContains($foreignDocument->id, array_column($data['activity_logs'], 'model_id'));
        $this->assertNotContains('Foreign accountant', array_filter(array_column(array_column($data['activity_logs'], 'user'), 'name')));
        $this->assertSame([$this->year->id], array_values(array_unique(array_column($data['activity_logs'], 'fiscal_year_id'))));

        $this->assertSame(0, $this->callTool('list_activity_logs', ['model_id' => $foreignDocument->id])['pagination']['total']);
        $this->assertSame(0, $this->callTool('list_activity_logs', ['document_number' => 77])['pagination']['total']);
        $this->callError('list_activity_logs', ['fiscal_year_id' => $this->otherYear->id]);
    }

    public function test_list_activity_logs_paginates_and_validates_input(): void
    {
        $this->documentLifecycle();

        $first = $this->callTool('list_activity_logs', ['model_type' => 'Document', 'limit' => 3]);
        $this->assertSame(['current_page' => 1, 'per_page' => 3, 'total' => 4, 'last_page' => 2], $first['pagination']);
        $this->assertCount(3, $first['activity_logs']);
        $second = $this->callTool('list_activity_logs', ['model_type' => 'Document', 'limit' => 3, 'page' => 2]);
        $this->assertSame(['created'], array_column($second['activity_logs'], 'action'));
        $this->assertSame([], $this->callTool('list_activity_logs', ['model_type' => 'Document', 'limit' => 3, 'page' => 3])['activity_logs']);

        $this->callError('list_activity_logs', ['date_from' => '2026-05-02', 'date_to' => '2026-05-01']);
        $this->callError('list_activity_logs', ['date_from' => '1405/01/01']);
        $this->callError('list_activity_logs', ['action' => 'exploded']);
        $this->callError('list_activity_logs', ['limit' => 1000]);
    }

    public function test_request_log_rows_are_expanded_into_one_entry_per_changed_record(): void
    {
        $user = $this->user;
        Activity::query()->create([
            'source' => 'request', 'description' => 'PUT documents.update', 'action' => 'put', 'user_id' => $user->id,
            'details' => [
                'route' => 'documents.update', 'method' => 'PUT', 'fiscal_year_id' => $this->year->id,
                'request_input' => ['secret' => 'not exposed'],
                'model_types' => [Document::class, Transaction::class], 'model_ids' => [11, 12],
                'models' => [
                    ['model_type' => Document::class, 'model_id' => 11, 'event' => 'updated', 'model_label' => 'Seven', 'model_number' => 7, 'fiscal_year_id' => $this->year->id, 'old' => ['title' => 'A'], 'attributes' => ['title' => 'B']],
                    ['model_type' => Transaction::class, 'model_id' => 12, 'event' => 'deleted', 'model_label' => 'Transaction #12', 'fiscal_year_id' => null, 'old' => ['value' => -5], 'attributes' => []],
                ],
            ],
        ]);

        $all = $this->callTool('list_activity_logs', [])['activity_logs'];
        $this->assertSame(['updated', 'deleted'], array_column($all, 'action'));
        $this->assertSame(['Document', 'Transaction'], array_column($all, 'model_type'));
        $this->assertSame('documents.update', $all[0]['route']);
        $this->assertSame('app', $all[0]['source']);
        $this->assertSame($this->year->id, $all[1]['fiscal_year_id'], 'records without a fiscal year use the request one');
        $this->assertStringNotContainsString('not exposed', json_encode($all));

        $documents = $this->callTool('list_activity_logs', ['model_type' => 'Document']);
        $this->assertSame(1, $documents['pagination']['total']);
        $this->assertSame([['field' => 'title', 'old' => 'A', 'new' => 'B']], $documents['activity_logs'][0]['changes']);
        $this->assertSame(1, $this->callTool('list_activity_logs', ['model_id' => 12])['pagination']['total']);
        $this->assertSame(1, $this->callTool('list_activity_logs', ['document_number' => 7])['pagination']['total']);
        $this->assertSame(1, $this->callTool('list_activity_logs', ['action' => 'deleted'])['pagination']['total']);
    }

    public function test_changes_made_through_mcp_are_recorded_with_the_mcp_source(): void
    {
        $this->documentLifecycle('Made in the app');
        $expense = Subject::where('code', '040013')->firstOrFail();
        $bank = Subject::where('code', '050001')->firstOrFail();

        $created = $this->callTool('create_document', ['date' => '2026-04-25', 'title' => 'Made by the agent', 'rows' => [
            ['subject_id' => $expense->id, 'description' => 'd', 'debit' => 100],
            ['subject_id' => $bank->id, 'description' => 'c', 'credit' => 100],
        ]]);

        $mcpRows = Activity::query()->where('details->channel', 'mcp')->count();
        $this->assertGreaterThan(0, $mcpRows, 'model changes made through MCP carry the mcp channel');

        $entries = $this->callTool('list_activity_logs', ['model_type' => 'Document', 'model_id' => $created['id']])['activity_logs'];
        $this->assertCount(1, $entries);
        $this->assertSame('created', $entries[0]['action']);
        $this->assertSame('mcp', $entries[0]['source']);
        $this->assertSame($created['number'], (int) $entries[0]['model_number']);

        $rowSources = array_unique(array_column($this->callTool('list_activity_logs', ['model_type' => 'document_row'])['activity_logs'], 'source'));
        $this->assertSame(['mcp'], $rowSources);

        $appEntries = collect($this->callTool('list_activity_logs', ['model_type' => 'Document'])['activity_logs'])->where('model_id', '!=', $created['id']);
        $this->assertSame(['app'], $appEntries->pluck('source')->unique()->values()->all());
    }

    public function test_older_mcp_rows_are_recognised_by_their_route(): void
    {
        Activity::query()->create([
            'source' => 'model', 'description' => 'created', 'action' => 'created', 'user_id' => $this->user->id,
            'model_type' => Document::class, 'model_id' => 5,
            'details' => ['route' => 'mcp.handle', 'method' => 'POST', 'fiscal_year_id' => $this->year->id, 'model_number' => 3, 'attributes' => ['title' => 'Old MCP row']],
        ]);

        $entry = $this->callTool('list_activity_logs', [])['activity_logs'][0];
        $this->assertSame('mcp', $entry['source']);
    }

    public function test_the_activity_channel_is_restored_after_the_callback(): void
    {
        $service = app(ActivityLogService::class);

        try {
            $service->withChannel('mcp', function (): void {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }

        $this->actingAsUser($this->user, fn () => Document::create(['number' => 500, 'date' => '2026-04-25', 'title' => 'Web', 'creator_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]));

        $this->assertSame(0, Activity::query()->where('details->channel', 'mcp')->count());
    }

    public function test_disabled_activity_recording_yields_an_empty_list_not_an_error(): void
    {
        config(['activitylog.enabled' => false]);
        $this->documentLifecycle();
        config(['activitylog.enabled' => true]);

        $this->assertSame(0, DB::table('activity_log')->count());
        $this->assertSame([], $this->callTool('list_activity_logs', [])['activity_logs']);
    }
}
