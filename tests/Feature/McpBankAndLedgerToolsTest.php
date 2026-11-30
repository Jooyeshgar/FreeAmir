<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ApiTokenAbilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class McpBankAndLedgerToolsTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private const ALL = ['api.access', 'bank-accounts.index', 'subjects.index', 'reports.ledger', 'transactions.index'];

    private User $user;

    private FiscalYear $year;

    private FiscalYear $otherYear;

    private BankAccount $bankAccount;

    private Subject $bankSubject;

    private Subject $cashBox;

    private Subject $expense;

    private int $number = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $company = Company::factory()->create(['currency' => 'Toman']);
        $this->year = FiscalYear::factory()->for($company)->create(['year' => 1405]);
        $this->otherYear = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Rial']))->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->sync([$this->year->id]);

        config(['active-fiscal-year-id' => $this->year->id]);
        $this->importSubjects($this->year->id);
        $this->importConfigs($this->year->id);

        $bank = Bank::create(['name' => 'Melli', 'fiscal_year_id' => $this->year->id]);
        $this->bankAccount = BankAccount::factory()->withBank($bank)->withSubject()->create([
            'name' => 'Main account', 'number' => '123456', 'fiscal_year_id' => $this->year->id,
        ]);
        $this->bankSubject = Subject::findOrFail($this->bankAccount->fresh()->subject_id);
        $this->cashBox = Subject::factory()->withParent(Subject::findOrFail(2))->create(['name' => 'Front desk cash', 'fiscal_year_id' => $this->year->id]);
        $this->expense = Subject::findOrFail(7);

        // Foreign company: same kinds of data that must never leak.
        config(['active-fiscal-year-id' => $this->otherYear->id]);
        $foreignBank = Bank::create(['name' => 'Foreign bank', 'fiscal_year_id' => $this->otherYear->id]);
        $foreignSubject = Subject::factory()->create(['name' => 'Foreign cash', 'fiscal_year_id' => $this->otherYear->id]);
        BankAccount::factory()->withBank($foreignBank)->create(['name' => 'Foreign account', 'number' => '999999', 'fiscal_year_id' => $this->otherYear->id]);
        $foreignDocument = $this->document('2026-04-01', 'Foreign doc', $this->otherYear);
        Transaction::create(['subject_id' => $foreignSubject->id, 'document_id' => $foreignDocument->id, 'user_id' => $this->user->id, 'desc' => 'foreign', 'value' => -777]);

        config(['active-fiscal-year-id' => null]);
    }

    private function document(string $date, string $title, ?FiscalYear $year = null): Document
    {
        return Document::withoutGlobalScopes()->create([
            'number' => $this->number++, 'date' => $date, 'title' => $title,
            'creator_id' => $this->user->id, 'fiscal_year_id' => ($year ?? $this->year)->id,
        ]);
    }

    /** Debit (negative value) the bank, credit the expense subject. */
    private function postEntry(string $date, string $title, Subject $debit, Subject $credit, int $amount): Document
    {
        $document = $this->document($date, $title);
        Transaction::create(['subject_id' => $debit->id, 'document_id' => $document->id, 'user_id' => $this->user->id, 'desc' => $title.' debit', 'value' => -$amount]);
        Transaction::create(['subject_id' => $credit->id, 'document_id' => $document->id, 'user_id' => $this->user->id, 'desc' => $title.' credit', 'value' => $amount]);

        return $document;
    }

    private function seedLedger(): void
    {
        // 1405/01/01 = 2026-03-21, 1405/02/01 = 2026-04-21, 1405/03/01 = 2026-05-22.
        $this->postEntry('2026-03-25', 'Deposit', $this->bankSubject, $this->expense, 1000);
        $this->postEntry('2026-04-25', 'Withdrawal', $this->expense, $this->bankSubject, 300);
        $this->postEntry('2026-05-25', 'Second deposit', $this->bankSubject, $this->expense, 500);
        $this->postEntry('2026-05-26', 'Cash in', $this->cashBox, $this->expense, 200);
    }

    private function tokenFor(array $permissions, ?array $abilities = null): string
    {
        $user = User::factory()->create();
        $user->fiscalYears()->sync([$this->year->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->createToken('Bank', $abilities ?? array_values(array_diff($permissions, ['api.access'])))->plainTextToken;
    }

    private function callTool(string $tool, array $arguments, ?string $token = null, bool $expectError = false): array
    {
        $token ??= $this->tokenFor(self::ALL);
        $result = $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertOk()->json('result');
        self::assertSame($expectError, $result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $expectError ? ['error' => $result['content'][0]['text']] : json_decode($result['content'][0]['text'], true);
    }

    private function assertDenied(string $tool, array $arguments, string $token): void
    {
        // A tool the caller may not use is hidden, so calling it fails as an unknown tool.
        $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertStatus(400);
    }

    private function toolNames(string $token): array
    {
        return collect($this->withToken($token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->pluck('name')->all();
    }

    public function test_ability_service_offers_the_new_permissions(): void
    {
        $abilities = app(ApiTokenAbilityService::class)->abilities();
        foreach (['bank-accounts.index', 'subjects.index', 'transactions.index', 'reports.ledger'] as $permission) {
            $this->assertTrue($abilities->contains($permission), $permission);
        }
    }

    public function test_list_bank_accounts_returns_banks_and_cash_boxes_with_balances(): void
    {
        $this->seedLedger();

        $data = $this->callTool('list_bank_accounts', []);

        $this->assertSame('Toman', $data['currency']);
        $this->assertSame(2, $data['pagination']['total']);
        $byKind = collect($data['accounts'])->keyBy('kind');

        $bank = $byKind['bank_account'];
        $this->assertSame('Melli', $bank['bank_name']);
        $this->assertSame('Main account', $bank['name']);
        $this->assertSame('123456', $bank['account_number']);
        $this->assertSame($this->bankSubject->code, $bank['subject_code']);
        $this->assertEquals(1200, $bank['balance']);
        $this->assertSame('debtor', $bank['balance_status_code']);

        $cash = $byKind['cash_box'];
        $this->assertSame('Front desk cash', $cash['name']);
        $this->assertSame($this->cashBox->code, $cash['subject_code']);
        $this->assertEquals(200, $cash['balance']);
        $this->assertSame('debtor', $cash['balance_status_code']);

        $this->assertCount(1, $this->callTool('list_bank_accounts', ['type' => 'bank'])['accounts']);
        $this->assertSame('cash_box', $this->callTool('list_bank_accounts', ['type' => 'cash_box'])['accounts'][0]['kind']);
        $this->assertSame('bank_account', $this->callTool('list_bank_accounts', ['query' => '12345'])['accounts'][0]['kind']);
        $this->assertSame([], $this->callTool('list_bank_accounts', ['query' => 'nothing-matches'])['accounts']);
    }

    public function test_list_bank_accounts_never_leaks_another_company(): void
    {
        $data = $this->callTool('list_bank_accounts', []);
        $names = collect($data['accounts'])->pluck('name')->all();
        $this->assertNotContains('Foreign account', $names);
        $this->assertNotContains('Foreign cash', $names);

        $this->callTool('list_bank_accounts', ['fiscal_year_id' => $this->otherYear->id], expectError: true);
    }

    public function test_list_subjects_returns_chart_with_balances_and_search(): void
    {
        $this->seedLedger();

        $all = $this->callTool('list_subjects', ['limit' => 50]);
        $codes = collect($all['subjects'])->pluck('code')->all();
        $this->assertContains($this->bankSubject->code, $codes);
        $this->assertNotContains('Foreign cash', collect($all['subjects'])->pluck('name')->all());

        // The expense root (040) includes the credit posted to its child 040013.
        $root = collect($all['subjects'])->firstWhere('code', '040');
        $this->assertEquals(1000 + 500 + 200 - 300, $root['balance']);
        $this->assertSame('creditor', $root['balance_status_code']);
        $this->assertTrue($root['has_children']);

        $byName = $this->callTool('list_subjects', ['query' => 'Front desk']);
        $this->assertSame(1, $byName['pagination']['total']);
        $this->assertSame($this->cashBox->code, $byName['subjects'][0]['code']);
        $this->assertSame('011', $byName['subjects'][0]['parent_code']);

        $byCode = $this->callTool('list_subjects', ['query' => '040013']);
        $this->assertSame('040013', $byCode['subjects'][0]['code']);

        $children = $this->callTool('list_subjects', ['parent_id' => 6]);
        $this->assertSame(['040013'], collect($children['subjects'])->pluck('code')->all());

        $page = $this->callTool('list_subjects', ['limit' => 5, 'page' => 2]);
        $this->assertSame(2, $page['pagination']['current_page']);
        $this->assertCount(5, $page['subjects']);
    }

    public function test_subject_ledger_has_running_balance_and_date_filtering(): void
    {
        $this->seedLedger();

        $full = $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id]);

        $this->assertSame('Toman', $full['currency']);
        $this->assertSame(3, $full['pagination']['total']);
        $this->assertEquals(1500, $full['total_debit']);
        $this->assertEquals(300, $full['total_credit']);
        $this->assertEquals(0, $full['opening_balance']['balance']);
        $this->assertEquals(1200, $full['closing_balance']['balance']);
        $this->assertSame('debtor', $full['closing_balance']['balance_status_code']);

        $entries = $full['entries'];
        $this->assertSame(['2026-03-25', '2026-04-25', '2026-05-25'], array_column($entries, 'date'));
        $this->assertSame('1405/01/05', $entries[0]['jalali_date']);
        $this->assertSame('Deposit', $entries[0]['document_title']);
        $this->assertSame('Deposit debit', $entries[0]['description']);
        $this->assertEquals(1000, $entries[0]['debit']);
        $this->assertEquals(0, $entries[0]['credit']);
        $this->assertEquals([1000, 700, 1200], array_map(fn ($e) => $e['running_balance']['balance'], $entries));
        $this->assertEquals(300, $entries[1]['credit']);
        $this->assertSame('debtor', $entries[1]['running_balance']['balance_status_code']);

        // Range starting mid-year: opening balance carries what happened before.
        $ranged = $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id, 'start_date' => '2026-04-21', 'end_date' => '2026-05-31']);
        $this->assertEquals(1000, $ranged['opening_balance']['balance']);
        $this->assertSame(2, $ranged['pagination']['total']);
        $this->assertEquals([700, 1200], array_map(fn ($e) => $e['running_balance']['balance'], $ranged['entries']));
        $this->assertEquals(1200, $ranged['closing_balance']['balance']);

        // End date cuts later entries off.
        $early = $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id, 'end_date' => '2026-04-01']);
        $this->assertSame(1, $early['pagination']['total']);
        $this->assertEquals(1000, $early['closing_balance']['balance']);
    }

    public function test_subject_ledger_paginates_with_continuing_running_balance_and_accepts_bank_account_id(): void
    {
        $this->seedLedger();

        $second = $this->callTool('get_subject_ledger', ['bank_account_id' => $this->bankAccount->id, 'limit' => 2, 'page' => 2]);

        $this->assertSame(2, $second['pagination']['last_page']);
        $this->assertCount(1, $second['entries']);
        $this->assertSame('Second deposit', $second['entries'][0]['document_title']);
        $this->assertEquals(1200, $second['entries'][0]['running_balance']['balance']);
        $this->assertSame($this->bankSubject->id, $second['subject']['id']);
    }

    public function test_subject_ledger_includes_descendants_and_rejects_bad_input(): void
    {
        $this->seedLedger();

        $parent = $this->callTool('get_subject_ledger', ['subject_id' => 2]);
        $this->assertSame(1, $parent['pagination']['total']);
        $this->assertSame('Cash in', $parent['entries'][0]['document_title']);

        $this->callTool('get_subject_ledger', ['subject_id' => 999999], expectError: true);
        $this->callTool('get_subject_ledger', [], expectError: true);
        $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id, 'start_date' => '2020-01-01'], expectError: true);
        $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id, 'start_date' => '2026-05-01', 'end_date' => '2026-04-01'], expectError: true);
    }

    public function test_ledger_never_reads_another_companys_subject_or_transactions(): void
    {
        $foreign = Subject::withoutGlobalScopes()->where('fiscal_year_id', $this->otherYear->id)->where('name', 'Foreign cash')->firstOrFail();

        $this->callTool('get_subject_ledger', ['subject_id' => $foreign->id], expectError: true);
        $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id, 'fiscal_year_id' => $this->otherYear->id], expectError: true);
    }

    #[TestWith(['list_bank_accounts', ['bank-accounts.index', 'subjects.index']])]
    #[TestWith(['list_subjects', ['subjects.index']])]
    #[TestWith(['get_subject_ledger', ['reports.ledger', 'transactions.index']])]
    public function test_each_tool_is_denied_without_every_required_user_permission(string $tool, array $required): void
    {
        $arguments = ['subject_id' => $this->bankSubject->id];

        foreach ($required as $missing) {
            $token = $this->tokenFor(array_merge(['api.access'], array_diff($required, [$missing])));
            $this->assertNotContains($tool, $this->toolNames($token), "$tool listed without $missing");
            $this->assertDenied($tool, $arguments, $token);
        }

        $token = $this->tokenFor(array_merge(['api.access'], $required));
        $this->assertContains($tool, $this->toolNames($token));
    }

    #[TestWith(['list_bank_accounts', ['bank-accounts.index', 'subjects.index']])]
    #[TestWith(['list_subjects', ['subjects.index']])]
    #[TestWith(['get_subject_ledger', ['reports.ledger', 'transactions.index']])]
    public function test_each_tool_is_denied_when_the_token_lacks_an_ability(string $tool, array $required): void
    {
        $arguments = ['subject_id' => $this->bankSubject->id];

        foreach ($required as $missing) {
            $token = $this->tokenFor(array_merge(['api.access'], $required), array_values(array_diff($required, [$missing])));
            $this->assertNotContains($tool, $this->toolNames($token));
            $this->assertDenied($tool, $arguments, $token);
        }

        // A token carrying only unrelated abilities cannot read it either.
        $token = $this->tokenFor(array_merge(['api.access'], $required), ['invoices.index']);
        $this->assertDenied($tool, $arguments, $token);

        // Full access tokens still never exceed the owner's permissions.
        $limited = $this->tokenFor(['api.access', 'subjects.index'], ['*']);
        $this->assertSame($tool === 'list_subjects', in_array($tool, $this->toolNames($limited), true));
    }

    public function test_tools_are_read_only(): void
    {
        $tools = collect($this->withToken($this->tokenFor(self::ALL))->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->keyBy('name');

        foreach (['list_bank_accounts', 'list_subjects', 'get_subject_ledger'] as $name) {
            $this->assertTrue($tools[$name]['annotations']['readOnlyHint']);
            $this->assertFalse($tools[$name]['annotations']['destructiveHint']);
        }

        $before = [Document::withoutGlobalScopes()->count(), Subject::withoutGlobalScopes()->count(), Transaction::count()];
        $this->callTool('list_bank_accounts', []);
        $this->callTool('list_subjects', []);
        $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id]);
        $this->assertSame($before, [Document::withoutGlobalScopes()->count(), Subject::withoutGlobalScopes()->count(), Transaction::count()]);
    }
}
