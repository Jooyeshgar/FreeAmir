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
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class McpBankAndLedgerToolsTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private const ALL = ['api.access', 'bank-accounts.index', 'bank-accounts.show', 'subjects.index', 'reports.trial-balance', 'reports.ledger', 'reports.result', 'transactions.index'];

    private User $user;

    private FiscalYear $year;

    private FiscalYear $otherYear;

    private BankAccount $bankAccount;

    private Subject $bankSubject;

    private Subject $cashBox;

    private Subject $expense;

    private int $cashParentId;

    private int $bankParentId;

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
        $this->cashParentId = (int) config('amir.cash_book');
        $this->bankParentId = (int) config('amir.bank');
        $this->cashBox = Subject::factory()->withParent(Subject::findOrFail($this->cashParentId))->create(['name' => 'Front desk cash', 'fiscal_year_id' => $this->year->id]);
        $this->expense = Subject::where('code', '040013')->firstOrFail();

        // Foreign company data. The foreign subjects deliberately hang under THIS year's cash/bank parents,
        // so only fiscal-year scoping keeps them out of the results.
        config(['active-fiscal-year-id' => $this->otherYear->id]);
        $foreignBank = Bank::create(['name' => 'Foreign bank', 'fiscal_year_id' => $this->otherYear->id]);
        $foreignSubject = Subject::withoutGlobalScopes()->create(['name' => 'Foreign cash', 'code' => '011900', 'parent_id' => $this->cashParentId, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
        Subject::withoutGlobalScopes()->create(['name' => 'Foreign bank subject', 'code' => '010900', 'parent_id' => $this->bankParentId, 'type' => 3, 'fiscal_year_id' => $this->otherYear->id]);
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

    public function test_get_bank_account_and_bank_lookup_stay_inside_the_fiscal_year(): void
    {
        $this->seedLedger();

        $account = $this->callTool('get_bank_account', ['id' => $this->bankAccount->id]);
        $this->assertSame('Main account', $account['name']);
        $this->assertSame('Melli', $account['bank_name']);
        $this->assertSame($this->bankSubject->id, $account['subject_id']);
        $this->assertEquals(1200, $account['balance']);

        $banks = $this->callTool('list_bank_accounts', ['include_banks' => true, 'query' => 'Melli'])['banks'];
        $this->assertSame(['Melli'], array_column($banks, 'name'));
        $this->assertNull($this->callTool('list_bank_accounts', [])['banks']);

        $this->callTool('get_bank_account', ['id' => 999999], expectError: true);
    }

    public function test_list_bank_accounts_never_leaks_another_company(): void
    {
        $data = $this->callTool('list_bank_accounts', []);
        $names = collect($data['accounts'])->pluck('name')->all();
        $this->assertNotContains('Foreign account', $names);
        $this->assertNotContains('Foreign cash', $names);
        $this->assertNotContains('Foreign bank subject', $names);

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
        $this->assertSame(Subject::findOrFail($this->cashParentId)->code, $byName['subjects'][0]['parent_code']);

        $byCode = $this->callTool('list_subjects', ['query' => '040013']);
        $this->assertSame('040013', $byCode['subjects'][0]['code']);

        $children = $this->callTool('list_subjects', ['parent_id' => Subject::where('code', '040')->firstOrFail()->id]);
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

        $parent = $this->callTool('get_subject_ledger', ['subject_id' => $this->cashParentId]);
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

    public static function permissionCases(): array
    {
        return [
            'banks: index+show' => ['list_bank_accounts', ['bank-accounts.index', 'bank-accounts.show'], true],
            'banks: index only' => ['list_bank_accounts', ['bank-accounts.index'], false],
            'banks: show only' => ['list_bank_accounts', ['bank-accounts.show'], false],
            'banks: old subjects.index mapping' => ['list_bank_accounts', ['bank-accounts.index', 'subjects.index'], false],
            'subjects: index+trial balance' => ['list_subjects', ['subjects.index', 'reports.trial-balance'], true],
            'subjects: index only' => ['list_subjects', ['subjects.index'], false],
            'subjects: trial balance only' => ['list_subjects', ['reports.trial-balance'], false],
            'ledger: transactions.index alone' => ['get_subject_ledger', ['transactions.index'], true],
            'ledger: reports ledger+result' => ['get_subject_ledger', ['reports.ledger', 'reports.result'], true],
            'ledger: reports.ledger only' => ['get_subject_ledger', ['reports.ledger'], false],
            'ledger: reports.result only' => ['get_subject_ledger', ['reports.result'], false],
            'ledger: reports.ledger+subjects.index' => ['get_subject_ledger', ['reports.ledger', 'subjects.index'], false],
        ];
    }

    #[DataProvider('permissionCases')]
    public function test_tool_requires_the_same_user_permissions_as_the_app_pages(string $tool, array $held, bool $allowed): void
    {
        $arguments = $tool === 'get_subject_ledger' ? ['subject_id' => $this->bankSubject->id] : [];
        $token = $this->tokenFor(array_merge(['api.access'], $held));

        $this->assertSame($allowed, in_array($tool, $this->toolNames($token), true));
        if ($allowed) {
            $this->callTool($tool, $arguments, $token);
        } else {
            $this->assertDenied($tool, $arguments, $token);
        }
    }

    #[DataProvider('permissionCases')]
    public function test_tool_requires_the_matching_token_abilities_even_when_the_user_may(string $tool, array $held, bool $allowed): void
    {
        $arguments = $tool === 'get_subject_ledger' ? ['subject_id' => $this->bankSubject->id] : [];
        $token = $this->tokenFor(self::ALL, $held);

        $this->assertSame($allowed, in_array($tool, $this->toolNames($token), true));
        if ($allowed) {
            $this->callTool($tool, $arguments, $token);
        } else {
            $this->assertDenied($tool, $arguments, $token);
        }

        $unrelated = $this->tokenFor(self::ALL, ['invoices.index']);
        $this->assertDenied($tool, $arguments, $unrelated);
    }

    public function test_full_access_token_never_exceeds_the_owners_permissions(): void
    {
        $token = $this->tokenFor(['api.access', 'subjects.index'], ['*']);
        $this->assertSame([], array_values(array_intersect(['list_subjects', 'list_bank_accounts', 'get_subject_ledger'], $this->toolNames($token))));
    }

    public function test_current_context_is_available_to_tokens_scoped_to_the_new_tools(): void
    {
        foreach ([['bank-accounts.index', 'bank-accounts.show'], ['transactions.index']] as $held) {
            $token = $this->tokenFor(array_merge(['api.access'], $held));
            $this->assertContains('get_current_context', $this->toolNames($token), implode(',', $held));
            $this->callTool('get_current_context', [], $token);
        }
    }

    public function test_new_abilities_are_grantable(): void
    {
        $abilities = app(ApiTokenAbilityService::class)->abilities();
        foreach (['bank-accounts.index', 'bank-accounts.show', 'subjects.index', 'transactions.index', 'reports.trial-balance', 'reports.ledger', 'reports.result'] as $permission) {
            $this->assertTrue($abilities->contains($permission), $permission);
        }
    }

    public function test_closing_document_is_excluded_consistently_by_all_three_tools(): void
    {
        $this->seedLedger();
        // The closing document moves every bank balance to a closing subject at the end of the year.
        $closing = $this->document('2027-03-19', 'Closing');
        Transaction::create(['subject_id' => $this->bankSubject->id, 'document_id' => $closing->id, 'user_id' => $this->user->id, 'desc' => 'closing', 'value' => 1200]);
        Transaction::create(['subject_id' => $this->expense->id, 'document_id' => $closing->id, 'user_id' => $this->user->id, 'desc' => 'closing', 'value' => -1200]);
        DB::table('fiscal_years')->where('id', $this->year->id)->update(['closing_document_id' => $closing->id]);

        $bank = collect($this->callTool('list_bank_accounts', ['type' => 'bank'])['accounts'])->first();
        $subject = collect($this->callTool('list_subjects', ['query' => $this->bankSubject->code, 'limit' => 50])['subjects'])->firstWhere('id', $this->bankSubject->id);
        $ledger = $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id]);

        foreach ([$bank['balance'], $subject['balance'], $ledger['closing_balance']['balance']] as $balance) {
            $this->assertEquals(1200, $balance);
        }
        $this->assertSame(3, $ledger['pagination']['total']);
        $this->assertEquals(1500, $ledger['total_debit']);
        $this->assertEquals(300, $ledger['total_credit']);

        // Opening balance of a range that starts after the closing document also ignores it: the closing document
        // is dated before start_date, so only the closing_document_id exclusion keeps it out.
        $late = $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id, 'start_date' => '2027-03-20', 'end_date' => '2027-03-20']);
        $this->assertSame(0, $late['pagination']['total']);
        $this->assertEquals(1200, $late['opening_balance']['balance']);
    }

    public function test_bank_subjects_without_account_are_listed_and_accounts_without_subject_have_null_balance(): void
    {
        $this->seedLedger();
        $orphanSubject = Subject::factory()->withParent(Subject::findOrFail($this->bankParentId))->create(['name' => 'Legacy bank subject', 'fiscal_year_id' => $this->year->id]);
        $document = $this->document('2026-04-02', 'Legacy');
        Transaction::create(['subject_id' => $orphanSubject->id, 'document_id' => $document->id, 'user_id' => $this->user->id, 'desc' => 'legacy', 'value' => 40]);

        config(['active-fiscal-year-id' => $this->year->id]);
        $bank = Bank::firstOrFail();
        $noSubject = BankAccount::factory()->withBank($bank)->create(['name' => 'No subject account', 'number' => '555', 'fiscal_year_id' => $this->year->id]);
        config(['active-fiscal-year-id' => null]);

        $accounts = collect($this->callTool('list_bank_accounts', ['type' => 'bank'])['accounts'])->keyBy('name');

        $this->assertSame('bank_subject', $accounts['Legacy bank subject']['kind']);
        $this->assertEquals(40, $accounts['Legacy bank subject']['balance']);
        $this->assertSame('creditor', $accounts['Legacy bank subject']['balance_status_code']);
        $this->assertNull($accounts['No subject account']['subject_id']);
        $this->assertNull($accounts['No subject account']['balance']);
        $this->assertNull($accounts['No subject account']['balance_status_code']);
        $this->assertSame($noSubject->id, $accounts['No subject account']['id']);
        $this->assertEquals(1200, $accounts['Main account']['balance']);
        $this->assertNotContains('Foreign bank subject', $accounts->keys()->all());
    }

    public function test_ledger_rejects_both_subject_and_bank_account_ids(): void
    {
        $error = $this->callTool('get_subject_ledger', ['subject_id' => $this->bankSubject->id, 'bank_account_id' => $this->bankAccount->id], expectError: true)['error'];
        $this->assertStringContainsString('subject_id', $error);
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
