<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Http\Middleware\CheckPermission;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Chequebook;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Services\CostIncomeService;
use App\Services\DocumentService;
use App\Services\FiscalYearOverviewService;
use App\Services\FiscalYearService;
use App\Services\SubjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class AccountingRegressionTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private function fixture(bool $approved): array
    {
        app()->setLocale('en');
        $year = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $year->id]);
        $user = User::factory()->create(['name' => 'مریم احمدی']);
        $year->users()->attach($user);
        $user->givePermissionTo(Permission::findOrCreate('documents.*'));
        $this->actingAs($user)->withCookies(['active-fiscal-year-id' => (string) $year->id]);
        $expense = Subject::create(['parent_id' => null, 'code' => '040', 'name' => 'هزینه پست', 'type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $cash = Subject::create(['parent_id' => null, 'code' => '011', 'name' => 'صندوق', 'type' => SubjectType::BOTH, 'is_permanent' => true]);
        $document = Document::factory()->create(['date' => '2026-04-10', 'approved_at' => $approved ? '2026-04-11' : null, 'approver_id' => $approved ? $user->id : null]);
        $debit = Transaction::factory()->create(['document_id' => $document->id, 'subject_id' => $expense->id, 'value' => -100]);
        $credit = Transaction::factory()->create(['document_id' => $document->id, 'subject_id' => $cash->id, 'value' => 100]);

        return [$document, [
            'document_id' => $document->id, 'number' => $document->number, 'date' => '2026/04/12', 'title' => 'هزینه پست ویرایش‌شده',
            'transactions' => [
                ['subject_id' => $expense->id, 'transaction_id' => $debit->id, 'debit' => 200, 'credit' => 0, 'desc' => 'هزینه پست'],
                ['subject_id' => $cash->id, 'transaction_id' => $credit->id, 'debit' => 0, 'credit' => 200, 'desc' => 'پرداخت صندوق'],
            ],
        ]];
    }

    public function test_unbalanced_edit_of_an_approved_document_rolls_back_header_and_rows(): void
    {
        [$document, $payload] = $this->fixture(true);
        $beforeHeader = $document->fresh()->getAttributes();
        $beforeRows = $document->transactions()->orderBy('id')->get()->map->getAttributes()->all();
        $payload['transactions'][1]['credit'] = 190;
        $this->putJson(route('documents.update', $document), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('transactions');
        $this->assertSame($beforeHeader, $document->fresh()->getAttributes());
        $this->assertSame($beforeRows, $document->transactions()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertEquals(0.00, $document->transactions()->sum('value'));
    }

    public function test_balanced_edit_keeps_the_existing_approval_metadata(): void
    {
        [$document, $payload] = $this->fixture(true);
        $beforeApproval = $document->fresh()->getAttributes()['approved_at'];
        $this->putJson(route('documents.update', $document), $payload)->assertRedirect(route('documents.index'));
        $this->assertSame($beforeApproval, $document->fresh()->getAttributes()['approved_at']);
        $this->assertEquals(0.00, $document->transactions()->sum('value'));
        $this->assertDatabaseHas('transactions', ['id' => $payload['transactions'][0]['transaction_id'], 'value' => '-200.00']);
        $this->assertDatabaseHas('transactions', ['id' => $payload['transactions'][1]['transaction_id'], 'value' => '200.00']);
    }

    public function test_unbalanced_draft_edit_keeps_the_existing_draft_behavior(): void
    {
        [$document, $payload] = $this->fixture(false);
        $payload['transactions'][1]['credit'] = 190;
        $this->putJson(route('documents.update', $document), $payload)->assertRedirect(route('documents.index'));
        $this->assertNull($document->fresh()->approved_at);
        $this->assertEquals(-10.00, $document->transactions()->sum('value'));
        $this->postJson(route('documents.change-status', $document))->assertUnprocessable()->assertJsonValidationErrors('transactions');
        $this->assertNull($document->fresh()->approved_at);
    }

    public static function copyFormats(): array
    {
        return [['serialized_json'], ['direct_copy'], ['plain_local_dates']];
    }

    #[DataProvider('copyFormats')]
    public function test_copy_preserves_business_dates_approval_dates_and_transaction_instants(string $format): void
    {
        config(['app.timezone' => 'Asia/Tehran']);
        $year = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $year->id]);
        $this->actingAs(User::factory()->create(['name' => 'مریم احمدی']));
        $cash = Subject::factory()->create(['parent_id' => null, 'fiscal_year_id' => $year->id]);
        $document = Document::factory()->create(['date' => '2026-11-23', 'approved_at' => '2026-11-24', 'approver_id' => auth()->id()]);
        $row = Transaction::factory()->create(['subject_id' => $cash->id, 'document_id' => $document->id, 'value' => 125.25, 'created_at' => '2026-11-23 00:15:00', 'updated_at' => '2026-11-24 01:20:00']);
        Transaction::factory()->create(['subject_id' => $cash->id, 'document_id' => $document->id, 'value' => -125.25]);
        $data = FiscalYearService::exportData($year->id, ['subjects', 'documents']);
        if ($format === 'serialized_json') {
            $data = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } elseif ($format === 'plain_local_dates') {
            $data['documents'][0]['date'] = '2026-11-23';
            $data['documents'][0]['approved_at'] = '2026-11-24';
            $data['transactions'][0]['created_at'] = '2026-11-23 00:15:00';
            $data['transactions'][0]['updated_at'] = '2026-11-24 01:20:00';
        }
        $restored = FiscalYearService::importData($data, ['name' => 'شرکت فرضی بازگردانی تاریخ', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $restored->id]);
        $actual = Document::where('number', $document->number)->firstOrFail();
        $this->assertSame('2026-11-23', $actual->date->toDateString());
        $this->assertSame('2026-11-24', $actual->approved_at->toDateString());
        $actualRow = $actual->transactions()->where('value', 125.25)->firstOrFail();
        $this->assertSame($row->fresh()->created_at->timestamp, $actualRow->created_at->timestamp);
        $this->assertSame($row->fresh()->updated_at->timestamp, $actualRow->updated_at->timestamp);
        $this->assertSame(0.0, (float) $actual->transactions()->sum('value'));
    }

    private User $costUser;

    private FiscalYear $costYear;

    private Subject $costCash;

    private Subject $costBank;

    private Subject $costPayable;

    private Subject $costExpense;

    private Subject $costPartners;

    private Subject $costMemorandum;

    private Subject $costContra;

    private function prepareCostFixtures(): void
    {
        Http::preventStrayRequests();
        $this->costYear = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $this->costYear->id, 'active-company-fiscal-year' => 1405]);
        $this->costUser = User::factory()->create(['name' => 'مریم احمدی']);
        $this->actingAs($this->costUser);
        $this->costCash = $this->subject('010', 'صندوق', true);
        $this->costBank = $this->subject('011', 'بانک ملت', true);
        $this->costPayable = $this->subject('020', 'بدهی به نرگس امینی', true);
        $this->costExpense = $this->subject('040', 'هزینه اجاره', false);
        $this->costPartners = $this->subject('068', 'جاری شرکا', true);
        $this->costMemorandum = $this->subject('064', 'حساب‌های انتظامی', true);
        $this->costContra = $this->subject('065', 'طرف حساب‌های انتظامی', true);
    }

    private function subject(string $code, string $name, bool $permanent, ?Subject $parent = null): Subject
    {
        return Subject::create(['name' => $name, 'code' => $code, 'parent_id' => $parent?->id, 'type' => SubjectType::BOTH, 'is_permanent' => $permanent]);
    }

    private function postEntries(array $values, bool $approved = true): Document
    {
        $data = ['date' => '2026-04-10', 'title' => 'سناریوی محلی مستقل'];
        if ($approved) {
            $data += ['approved_at' => now(), 'approver_id' => $this->costUser->id];
        }
        $entries = [];
        foreach ($values as $id => $value) {
            $entries[] = ['subject_id' => $id, 'value' => $value, 'desc' => 'داده فرضی آزمون'];
        }

        return DocumentService::createDocument($this->costUser, $data, $entries);
    }

    public static function expenseMethods(): array
    {
        return [['cash'], ['bank'], ['payable']];
    }

    #[DataProvider('expenseMethods')]
    public function test_expense_by_cash_bank_or_credit_and_settlement(string $method): void
    {
        $this->prepareCostFixtures();

        $fund = match ($method) {
            'cash' => $this->costCash,
            'bank' => $this->costBank,
            'payable' => $this->costPayable,
        };
        $document = $this->postEntries([$this->costExpense->id => -1250000, $fund->id => 1250000]);
        if ($method === 'payable') {
            $this->postEntries([$fund->id => -1250000, $this->costBank->id => 1250000]);
            $this->assertEquals(0, SubjectService::sumSubject($fund));
        }
        $this->assertEquals(0, $document->transactions()->sum('value'));
        $summary = app(CostIncomeService::class)->summary();
        $this->assertEquals(1250000, $summary['totalCost']);
        $this->assertEquals(-1250000, $summary['profit']);
    }

    public function test_two_partners_deposits_and_withdrawals_do_not_become_operating_income_or_cost(): void
    {
        $this->prepareCostFixtures();

        $reza = $this->subject('068001', 'رضا محمدی', true, $this->costPartners);
        $sara = $this->subject('068002', 'سارا کاظمی', true, $this->costPartners);
        $this->postEntries([$this->costBank->id => -2000000, $reza->id => 2000000]);
        $this->postEntries([$this->costCash->id => -3000000, $sara->id => 3000000]);
        $this->postEntries([$reza->id => -500000, $this->costBank->id => 500000]);
        $this->assertEquals(1500000, SubjectService::sumSubject($reza));
        $this->assertEquals(3000000, SubjectService::sumSubject($sara));
        $summary = app(CostIncomeService::class)->summary();
        $this->assertEquals(0, $summary['totalIncome']);
        $this->assertEquals(0, $summary['totalCost']);
    }

    public function test_expense_paid_by_a_partner_is_cost_and_partner_debt(): void
    {
        $this->prepareCostFixtures();

        $partner = $this->subject('068001', 'بهزاد کریمی', true, $this->costPartners);
        $this->postEntries([$this->costExpense->id => -750000, $partner->id => 750000]);
        $this->assertEquals(750000, SubjectService::sumSubject($partner));
        $this->assertEquals(750000, app(CostIncomeService::class)->summary()['totalCost']);
    }

    public function test_guarantee_registration_and_release_are_balanced_without_affecting_profit(): void
    {
        $this->prepareCostFixtures();

        $guarantee = $this->subject('064001', 'تضمین حسن انجام کار', true, $this->costMemorandum);
        $counterparty = $this->subject('065001', 'تضمین نزد مریم احمدی', true, $this->costContra);
        $first = $this->postEntries([$guarantee->id => -9000000, $counterparty->id => 9000000]);
        $this->assertEquals(-9000000, SubjectService::sumSubject($guarantee));
        $release = $this->postEntries([$guarantee->id => 9000000, $counterparty->id => -9000000]);
        $this->assertEquals(0, $first->transactions()->sum('value'));
        $this->assertEquals(0, $release->transactions()->sum('value'));
        $this->assertEquals(0, SubjectService::sumSubject($guarantee->fresh()));
        $this->assertEquals(0, SubjectService::sumSubject($counterparty->fresh()));
        $this->assertEquals(0, app(CostIncomeService::class)->summary()['profit']);
    }

    public function test_draft_expense_is_excluded_until_it_is_approved(): void
    {
        $this->prepareCostFixtures();

        $document = $this->postEntries([$this->costExpense->id => -100000, $this->costCash->id => 100000], false);
        $this->assertEquals(0, app(CostIncomeService::class)->summary()['totalCost']);
        DocumentService::changeDocumentStatus($document, $this->costUser, 'approved');
        $this->assertEquals(100000, app(CostIncomeService::class)->summary()['totalCost']);
    }

    public function test_unbalanced_document_cannot_be_created_as_approved_and_is_rolled_back(): void
    {
        $this->prepareCostFixtures();

        try {
            $this->postEntries([$this->costExpense->id => -100000, $this->costCash->id => 90000]);
            $this->fail('Unbalanced document was approved before its transactions were checked.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('transactions', $e->errors());
        }
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public static function malformedRows(): array
    {
        return [
            'rows must be an array' => ['invalid', 'transactions'],
            'row must be an array' => [['invalid'], 'transactions.0'],
            'missing description' => [[['debit' => 100, 'credit' => 0]], 'transactions.0.desc'],
        ];
    }

    #[DataProvider('malformedRows')]
    public function test_malformed_manual_document_returns_validation_errors_without_writing($rows, string $field): void
    {
        $this->authorizeLocalYear();
        $this->postJson(route('documents.store'), [
            'date' => '2026/04/10', 'title' => 'آزمون ورودی ناقص', 'transactions' => $rows,
        ])->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_web_create_accepts_grouped_persian_debit_and_credit_without_row_ids(): void
    {
        $this->authorizeLocalYear();
        $expense = Subject::create(['parent_id' => null, 'code' => '040', 'name' => 'هزینه پست', 'type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $cash = Subject::create(['parent_id' => null, 'code' => '011', 'name' => 'صندوق', 'type' => SubjectType::BOTH, 'is_permanent' => true]);
        $this->post(route('documents.store'), [
            'date' => '2026/04/10', 'title' => 'هزینه پست فرضی',
            'transactions' => [
                ['subject_id' => $expense->id, 'debit' => '۱,۲۳۴.۲۵', 'credit' => '', 'desc' => 'هزینه پست'],
                ['subject_id' => $cash->id, 'debit' => '', 'credit' => '۱,۲۳۴.۲۵', 'desc' => 'پرداخت صندوق'],
            ],
        ])->assertRedirect(route('documents.index'));
        $this->assertDatabaseCount('documents', 1);
        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseHas('transactions', ['subject_id' => $expense->id, 'value' => '-1234.25']);
        $this->assertDatabaseHas('transactions', ['subject_id' => $cash->id, 'value' => '1234.25']);
    }

    public function test_empty_draft_keeps_the_existing_unapproved_behavior(): void
    {
        $this->authorizeLocalYear();
        $this->postJson(route('documents.store'), [
            'date' => '2026/04/10', 'title' => 'پیش‌نویس خالی',
        ])->assertRedirect(route('documents.index'));
        $this->assertDatabaseHas('documents', ['title' => 'پیش‌نویس خالی', 'approved_at' => null]);
        $this->assertDatabaseCount('transactions', 0);
    }

    private function authorizeLocalYear(): void
    {
        app()->setLocale('en');
        $year = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $year->id]);
        $user = User::factory()->create(['name' => 'رضا محمدی']);
        $year->users()->attach($user);
        $user->givePermissionTo(Permission::findOrCreate('documents.*'));
        $this->actingAs($user)->withCookies(['active-fiscal-year-id' => (string) $year->id]);
    }

    private function editableDocument(): array
    {
        $expense = Subject::create(['parent_id' => null, 'code' => '040', 'name' => 'هزینه پست', 'type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $cash = Subject::create(['parent_id' => null, 'code' => '011', 'name' => 'صندوق', 'type' => SubjectType::BOTH, 'is_permanent' => true]);
        $document = Document::factory()->create(['date' => '2026-04-10']);
        $debit = Transaction::factory()->create(['document_id' => $document->id, 'subject_id' => $expense->id, 'value' => -100]);
        $credit = Transaction::factory()->create(['document_id' => $document->id, 'subject_id' => $cash->id, 'value' => 100]);

        return [$document, [
            'document_id' => $document->id, 'number' => $document->number, 'date' => '2026/04/10', 'title' => 'ویرایش هزینه فرضی',
            'transactions' => [
                ['subject_id' => $expense->id, 'transaction_id' => $debit->id, 'debit' => 100, 'credit' => 0, 'desc' => 'هزینه پست'],
                ['subject_id' => $cash->id, 'transaction_id' => $credit->id, 'debit' => 0, 'credit' => 100, 'desc' => 'پرداخت صندوق'],
            ],
        ]];
    }

    public function test_web_edit_accepts_grouped_persian_debit_and_credit_for_existing_rows(): void
    {
        $this->authorizeLocalYear();
        [$document, $payload] = $this->editableDocument();
        $payload['transactions'][0]['debit'] = '۱,۲۳۴.۲۵';
        $payload['transactions'][0]['credit'] = '';
        $payload['transactions'][1]['debit'] = '';
        $payload['transactions'][1]['credit'] = '۱,۲۳۴.۲۵';

        $this->post(route('documents.update', $document), ['_method' => 'PUT', ...$payload])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('transactions', ['id' => $payload['transactions'][0]['transaction_id'], 'value' => '-1234.25']);
        $this->assertDatabaseHas('transactions', ['id' => $payload['transactions'][1]['transaction_id'], 'value' => '1234.25']);
    }

    public function test_manual_update_cannot_take_a_row_from_another_document(): void
    {
        $this->authorizeLocalYear();
        [$document, $payload] = $this->editableDocument();
        $other = Document::factory()->create();
        $foreignRow = Transaction::factory()->create(['document_id' => $other->id, 'subject_id' => $payload['transactions'][0]['subject_id'], 'value' => -500]);
        $before = $foreignRow->fresh()->getAttributes();
        $payload['transactions'][0]['transaction_id'] = $foreignRow->id;
        $this->putJson(route('documents.update', $document), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('transactions.0.transaction_id');
        $this->assertSame($before, $foreignRow->fresh()->getAttributes());
        $this->assertSame(2, $document->transactions()->count());
    }

    public function test_manual_update_only_changes_editable_header_fields(): void
    {
        $this->authorizeLocalYear();
        [$document, $payload] = $this->editableDocument();
        $before = $document->fresh()->getAttributes();
        $payload['fiscal_year_id'] = FiscalYear::factory()->create()->id;
        $payload['approved_at'] = '2026-04-10';
        $payload['approver_id'] = auth()->id();
        $payload['creator_id'] = User::factory()->create()->id;
        $payload['documentable_type'] = 'App\\Models\\Invoice';
        $payload['documentable_id'] = 999;
        $this->putJson(route('documents.update', $document), $payload)->assertRedirect(route('documents.index'));
        $actual = Document::withoutGlobalScopes()->findOrFail($document->id);
        foreach (['fiscal_year_id', 'creator_id', 'approved_at', 'approver_id', 'documentable_type', 'documentable_id'] as $field) {
            $this->assertSame($before[$field], $actual->getAttributes()[$field], $field);
        }
        $this->assertSame($payload['title'], $actual->title);
        $this->assertSame(2, $actual->transactions()->count());
    }

    public function test_editor_with_update_permission_can_save_without_create_permission(): void
    {
        $this->authorizeLocalYear();
        [$document, $payload] = $this->editableDocument();
        auth()->user()->syncPermissions(Permission::findOrCreate('documents.update'));
        $this->putJson(route('documents.update', $document), $payload)->assertRedirect(route('documents.index'));
        $this->assertDatabaseHas('documents', ['id' => $document->id, 'title' => $payload['title']]);
    }

    public function test_update_cannot_bypass_number_uniqueness_with_a_forged_hidden_document_id(): void
    {
        $this->authorizeLocalYear();
        [$document, $payload] = $this->editableDocument();
        $other = Document::factory()->create();
        $payload['document_id'] = $other->id;
        $payload['number'] = $other->number;
        $this->putJson(route('documents.update', $document), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('number');
        $this->assertNotSame((float) $other->number, (float) $document->fresh()->number);
    }

    public function test_manual_update_cannot_change_an_automatically_linked_document(): void
    {
        $this->authorizeLocalYear();
        [$document, $payload] = $this->editableDocument();
        $document->update(['documentable_type' => 'App\\Models\\Invoice', 'documentable_id' => 999]);
        $before = $document->fresh()->getAttributes();
        $this->putJson(route('documents.update', $document), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('document');
        $this->assertSame($before, $document->fresh()->getAttributes());
        $this->assertEquals(-100.00, $document->transactions()->orderBy('id')->first()->value);
    }

    public static function invalidAmounts(): array
    {
        return [['not-money'], [['invalid']], ['-1'], ['۱۰۰.۱۲۳']];
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_amount_is_rejected_instead_of_being_silently_changed($amount): void
    {
        $this->authorizeLocalYear();
        [$document, $payload] = $this->editableDocument();
        $payload['transactions'][0]['debit'] = $amount;
        $this->putJson(route('documents.update', $document), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('transactions.0.debit');
        $this->assertEquals(-100.00, $document->transactions()->orderBy('id')->first()->value);
    }

    public static function invalidDates(): array
    {
        return [['2026/13/01'], [['2026/04/10']]];
    }

    #[DataProvider('invalidDates')]
    public function test_invalid_date_returns_validation_error($date): void
    {
        $this->authorizeLocalYear();
        $this->postJson(route('documents.store'), ['date' => $date, 'transactions' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_manual_document_rejects_a_subject_outside_the_active_company_year(): void
    {
        app()->setLocale('en');
        $year = FiscalYear::factory()->create(['year' => 1405]);
        $otherYear = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $year->id]);
        $user = User::factory()->create(['name' => 'رضا محمدی']);
        $year->users()->attach($user);
        $user->givePermissionTo(Permission::findOrCreate('documents.*'));
        $this->actingAs($user)->withCookies(['active-fiscal-year-id' => (string) $year->id]);
        $cash = Subject::create(['code' => '011', 'name' => 'صندوق', 'parent_id' => null, 'type' => SubjectType::BOTH, 'is_permanent' => true]);
        $foreign = Subject::create(['fiscal_year_id' => $otherYear->id, 'code' => '040', 'name' => 'هزینه شرکت دیگر', 'parent_id' => null, 'type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $this->postJson(route('documents.store'), [
            'number' => 1, 'date' => '2026/04/10', 'title' => 'آزمون جداسازی داده',
            'transactions' => [
                ['subject_id' => $foreign->id, 'debit' => 100, 'credit' => 0, 'desc' => 'هزینه', 'transaction_id' => null],
                ['subject_id' => $cash->id, 'debit' => 0, 'credit' => 100, 'desc' => 'صندوق', 'transaction_id' => null],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('transactions.0.subject_id');
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public static function names(): array
    {
        return [['مریم احمدی'], ['رضا محمدی'], ['علی‌رضا نیک‌نام']];
    }

    #[DataProvider('names')]
    public function test_persian_customer_can_be_created_found_renamed_and_deleted(string $name): void
    {
        Http::preventStrayRequests();
        $year = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $year->id]);
        $user = User::factory()->create(['name' => 'نرگس امینی']);
        $year->users()->attach($user);
        $user->givePermissionTo(Permission::findOrCreate('customers.*'));
        $this->actingAs($user)->withCookies(['active-fiscal-year-id' => (string) $year->id]);
        $group = CustomerGroup::factory()->withSubject()->create(['name' => 'اشخاص فرضی', 'fiscal_year_id' => $year->id]);
        $payload = ['name' => $name, 'type' => 'individual', 'group_id' => $group->id, 'acc_bank_1' => 'بانک تجارت'];
        $this->post(route('customers.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $customer = Customer::where('name', $name)->sole();
        $this->assertSame($name, $customer->subject->name);
        $this->get(route('customers.index', ['name' => $name]))->assertOk()->assertSee($name);
        $this->get(route('customers.show', $customer))->assertOk()->assertSee($name);
        $this->put(route('customers.update', $customer), array_replace($payload, ['name' => 'سارا کاظمی']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('سارا کاظمی', $customer->fresh()->subject->name);
        $this->delete(route('customers.destroy', $customer))->assertRedirect();
        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
    }

    private FiscalYear $overviewYear;

    private User $overviewUser;

    private Subject $overviewIncome;

    private Subject $overviewExpense;

    private Subject $overviewCash;

    private function prepareOverviewFixtures(): void
    {
        Http::preventStrayRequests();
        app()->setLocale('en');
        $this->overviewYear = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $this->overviewYear->id, 'active-company-fiscal-year' => 1405]);
        $this->overviewUser = User::factory()->create(['name' => 'مریم احمدی']);
        $this->overviewYear->users()->attach($this->overviewUser);
        foreach (['api.access', 'reports.trial-balance', 'reports.cost-income'] as $permission) {
            $this->overviewUser->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($this->overviewUser);
        $this->overviewIncome = Subject::create(['code' => '050', 'name' => 'درآمد خدمات', 'parent_id' => null, 'type' => SubjectType::CREDITOR, 'is_permanent' => false]);
        $this->overviewExpense = Subject::create(['code' => '040', 'name' => 'هزینه خدمات', 'parent_id' => null, 'type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $this->overviewCash = Subject::create(['code' => '011', 'name' => 'صندوق', 'parent_id' => null, 'type' => SubjectType::BOTH, 'is_permanent' => true]);
        config(['amir.cost' => $this->overviewExpense->id, 'amir.income' => $this->overviewIncome->id, 'amir.sales_revenue' => $this->overviewIncome->id, 'amir.service_revenue' => null]);
    }

    private function entries(string $overviewIncome, string $overviewExpense, bool $approved = true): Document
    {
        $data = ['date' => '2026-04-10'];
        if ($approved) {
            $data += ['approved_at' => now(), 'approver_id' => $this->overviewUser->id];
        }

        return DocumentService::createDocument($this->overviewUser, $data, [
            ['subject_id' => $this->overviewIncome->id, 'value' => $overviewIncome],
            ['subject_id' => $this->overviewExpense->id, 'value' => '-'.$overviewExpense],
            ['subject_id' => $this->overviewCash->id, 'value' => number_format((float) $overviewExpense - (float) $overviewIncome, 2, '.', '')],
        ]);
    }

    public function test_overview_profit_uses_only_approved_documents(): void
    {
        $this->prepareOverviewFixtures();

        $this->entries('1000.75', '400.25');
        $this->entries('5000.00', '2000.00', false);
        $report = app(FiscalYearOverviewService::class)->profitFromNonPermanentSubjects('2026-04-01', '2026-04-30');
        $this->assertEqualsWithDelta(600.50, $report['profit'], 0.00001);
    }

    public function test_overview_excludes_a_document_from_another_fiscal_year_even_if_its_subject_id_is_corrupt(): void
    {
        $this->prepareOverviewFixtures();

        $this->entries('1000.75', '400.25');
        $other = FiscalYear::factory()->create(['year' => 1405]);
        $foreign = Document::factory()->create(['fiscal_year_id' => $other->id, 'date' => '2026-04-10', 'approved_at' => now(), 'approver_id' => $this->overviewUser->id]);
        Transaction::create(['document_id' => $foreign->id, 'subject_id' => $this->overviewIncome->id, 'value' => 9999, 'user_id' => $this->overviewUser->id]);
        $report = app(FiscalYearOverviewService::class)->profitFromNonPermanentSubjects();
        $this->assertEqualsWithDelta(600.50, $report['profit'], 0.00001);
    }

    private FiscalYear $treasuryYear;

    private User $treasuryUser;

    private Bank $treasuryBank;

    private function prepareTreasuryFixtures(): void
    {
        Http::preventStrayRequests();
        $this->treasuryYear = FiscalYear::factory()->create(['year' => 1405]);
        $this->treasuryUser = User::factory()->create(['name' => 'مهدی رضایی']);
        $this->treasuryYear->users()->attach($this->treasuryUser);
        foreach (['banks.*', 'bank-accounts.*'] as $permission) {
            $this->treasuryUser->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->actingAs($this->treasuryUser);
        $this->withCookies(['active-fiscal-year-id' => (string) $this->treasuryYear->id]);
        config(['active-fiscal-year-id' => $this->treasuryYear->id]);
        $root = Subject::create(['name' => 'بانک‌ها', 'code' => '011', 'parent_id' => null, 'type' => SubjectType::BOTH, 'is_permanent' => true]);
        config(['amir.bank' => $root->id]);
        $this->treasuryBank = Bank::create(['name' => 'بانک ملی', 'fiscal_year_id' => $this->treasuryYear->id]);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['name' => 'حساب شرکت', 'number' => 'DEBUG-LOCAL-001', 'type' => 1, 'owner' => 'مهدی رضایی', 'bank_id' => $this->treasuryBank->id, 'bank_branch' => 'شعبه مرکزی'], $overrides);
    }

    private function account(): BankAccount
    {
        $this->post(route('bank-accounts.store'), $this->payload())->assertRedirect(route('bank-accounts.index'))->assertSessionHasNoErrors();

        return BankAccount::sole();
    }

    public function test_real_bank_names_can_be_created_renamed_searched_and_deleted_locally(): void
    {
        $this->prepareTreasuryFixtures();

        $this->post(route('banks.store'), ['name' => 'بانک ملت'])->assertRedirect()->assertSessionHasNoErrors();
        $treasuryBank = Bank::where('name', 'بانک ملت')->sole();
        $this->get(route('banks.index'))->assertOk()->assertSee('بانک ملت');
        $this->put(route('banks.update', $treasuryBank), ['name' => 'بانک تجارت'])->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson(route('bank-accounts.search-bank', ['q' => 'تجارت']))->assertOk()->assertJsonFragment(['text' => 'بانک تجارت']);
        $this->delete(route('banks.destroy', $treasuryBank))->assertRedirect();
        $this->assertDatabaseMissing('banks', ['id' => $treasuryBank->id]);
    }

    public function test_account_crud_keeps_its_subject_link_and_fiscal_year(): void
    {
        $this->prepareTreasuryFixtures();

        $account = $this->account();
        $subject = $account->subject;
        $this->assertNotNull($subject);
        $this->assertSame($subject->id, $account->subject_id);
        $this->assertEquals($this->treasuryYear->id, $subject->fiscal_year_id);
        $this->assertTrue((bool) $subject->is_permanent);
        $this->get(route('bank-accounts.index'))->assertOk()->assertSee('حساب شرکت');
        $this->get(route('bank-accounts.show', $account))->assertOk();
        $this->get(route('bank-accounts.edit', $account))->assertOk();
        $this->put(route('bank-accounts.update', $account), $this->payload(['name' => 'حساب جاری']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('حساب جاری', $subject->fresh()->name);
        $this->delete(route('bank-accounts.destroy', $account))->assertRedirect();
        $this->assertDatabaseMissing('bank_accounts', ['id' => $account->id]);
        $this->assertDatabaseMissing('subjects', ['id' => $subject->id]);
    }

    public function test_persian_joiners_are_valid_in_account_owner_and_branch_names(): void
    {
        $this->prepareTreasuryFixtures();

        $this->postJson(route('bank-accounts.store'), $this->payload(['name' => 'حساب پس‌انداز', 'owner' => 'علی‌رضا نیک‌نام', 'bank_branch' => 'شعبه باغ‌ملی']))->assertRedirect();
        $this->assertDatabaseHas('bank_accounts', ['owner' => 'علی‌رضا نیک‌نام']);
    }

    public function test_bank_from_another_company_year_cannot_be_used_to_create_an_account(): void
    {
        $this->prepareTreasuryFixtures();

        $other = FiscalYear::factory()->create(['year' => 1405]);
        $foreignBank = Bank::create(['name' => 'بانک صادرات', 'fiscal_year_id' => $other->id]);
        $this->postJson(route('bank-accounts.store'), $this->payload(['bank_id' => $foreignBank->id]))->assertUnprocessable()->assertJsonValidationErrors('bank_id');
        $this->assertDatabaseCount('bank_accounts', 0);
    }

    public function test_bank_from_another_company_year_cannot_be_used_to_update_an_account(): void
    {
        $this->prepareTreasuryFixtures();

        $account = $this->account();
        $other = FiscalYear::factory()->create(['year' => 1405]);
        $foreignBank = Bank::create(['name' => 'بانک صادرات', 'fiscal_year_id' => $other->id]);
        $this->putJson(route('bank-accounts.update', $account), $this->payload(['bank_id' => $foreignBank->id]))->assertUnprocessable()->assertJsonValidationErrors('bank_id');
        $this->assertSame($this->treasuryBank->id, $account->fresh()->bank_id);
    }

    public function test_deleting_a_bank_with_an_account_is_rejected_without_cascading(): void
    {
        $this->prepareTreasuryFixtures();

        $account = $this->account();
        $this->deleteJson(route('banks.destroy', $this->treasuryBank))->assertUnprocessable();
        $this->assertDatabaseHas('banks', ['id' => $this->treasuryBank->id]);
        $this->assertDatabaseHas('bank_accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('subjects', ['id' => $account->subject_id]);
    }

    public function test_deleting_a_posted_account_preserves_both_account_and_subject(): void
    {
        $this->prepareTreasuryFixtures();

        $account = $this->account();
        $document = Document::factory()->create(['fiscal_year_id' => $this->treasuryYear->id]);
        Transaction::create(['document_id' => $document->id, 'subject_id' => $account->subject_id, 'value' => -500000, 'user_id' => $this->treasuryUser->id]);
        $this->deleteJson(route('bank-accounts.destroy', $account))->assertUnprocessable();
        $this->assertDatabaseHas('bank_accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('subjects', ['id' => $account->subject_id]);
        $this->assertDatabaseHas('transactions', ['subject_id' => $account->subject_id, 'value' => -500000]);
    }

    public function test_failed_subject_creation_does_not_leave_a_partial_account(): void
    {
        $this->prepareTreasuryFixtures();

        $this->mock(SubjectService::class)->shouldReceive('createSubject')->once()->andThrow(new RuntimeException('Simulated subject failure'));
        $this->withoutExceptionHandling();
        try {
            $this->post(route('bank-accounts.store'), $this->payload());
            $this->fail('Expected simulated failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated subject failure', $e->getMessage());
        }
        $this->assertDatabaseCount('bank_accounts', 0);
    }

    public function test_duplicate_account_numbers_and_invalid_iban_are_rejected(): void
    {
        $this->prepareTreasuryFixtures();

        $this->account();
        $this->postJson(route('bank-accounts.store'), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('number');
        $this->postJson(route('bank-accounts.store'), $this->payload(['number' => 'DEBUG-LOCAL-002', 'iban' => 'IR000000000000000000000000']))->assertUnprocessable()->assertJsonValidationErrors('iban');
        $this->assertDatabaseCount('bank_accounts', 1);
    }

    public function test_account_with_a_chequebook_cannot_be_deleted(): void
    {
        $this->prepareTreasuryFixtures();

        $account = $this->account();
        $book = Chequebook::create(['bank_account_id' => $account->id, 'serial_prefix' => 'آزمون', 'first_leaf' => 1, 'last_leaf' => 25, 'next_leaf' => 1]);
        $this->deleteJson(route('bank-accounts.destroy', $account))->assertUnprocessable();
        $this->assertDatabaseHas('bank_accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('chequebooks', ['id' => $book->id]);
    }

    public function test_real_long_bank_names_accept_persian_joiners_and_respect_schema_length(): void
    {
        $this->prepareTreasuryFixtures();

        $name = 'بانک قرض‌الحسنه رسالت';
        $this->postJson(route('banks.store'), ['name' => $name])->assertRedirect();
        $treasuryBank = Bank::where('name', $name)->sole();
        $this->putJson(route('banks.update', $treasuryBank), ['name' => 'بانک قرض‌الحسنه مهر ایران'])->assertRedirect();
        $this->postJson(route('banks.store'), ['name' => str_repeat('ب', 51)])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_chequebook_register_links_preserve_account_and_book_during_navigation(): void
    {
        $this->prepareTreasuryFixtures();
        $account = $this->account();
        $this->withoutMiddleware(CheckPermission::class);
        $this->treasuryUser->givePermissionTo(Permission::findOrCreate('cheques.create', 'web'));
        $book = Chequebook::create(['bank_account_id' => $account->id, 'serial_prefix' => 'آزمون', 'first_leaf' => 1, 'last_leaf' => 25, 'next_leaf' => 1]);
        $response = $this->get(route('chequebooks.show', $book))->assertOk();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<meta charset="UTF-8">'.$response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $links = (new \DOMXPath($document))->query('//a[contains(@href, "/cheques/create?")]');
        $this->assertCount(2, $links);
        foreach ($links as $link) {
            $href = $link->getAttribute('href');
            parse_str(parse_url($href, PHP_URL_QUERY), $parameters);
            $this->assertSame((string) $account->id, $parameters['bank_account_id'] ?? null);
            $this->assertSame((string) $book->id, $parameters['chequebook_id'] ?? null);
            $this->get($href)->assertOk()->assertViewHas('selectedBankAccountId', $account->id)->assertViewHas('selectedChequebookId', $book->id);
        }
    }

    public function test_save_sale_ready_to_approve_does_not_report_a_validation_failure(): void
    {
        app()->setLocale('en');
        $year = FiscalYear::factory()->create();
        config(['active-fiscal-year-id' => $year->id]);
        $user = User::factory()->create();
        $year->users()->attach($user);
        $this->actingAs($user);
        foreach (['invoices.create', 'invoices.store', 'invoices.approve'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->importSubjects($year->id);
        $this->importConfigs($year->id);

        $customer = Customer::factory()->withGroup()->withSubject()->create();
        $group = ProductGroup::factory()->withSubjects()->create();
        $product = Product::factory()->withGroup($group)->withSubjects()->create(['average_cost' => 100]);
        $warehouse = Warehouse::create(['fiscal_year_id' => $year->id, 'name' => 'Main', 'code' => 'MAIN']);
        $stock = WarehouseProductStock::updateOrCreate(
            ['warehouse_id' => $warehouse->id, 'product_id' => $product->id],
            ['quantity' => 5, 'average_cost' => 100]
        );

        $this->post(route('invoices.store'), [
            'title' => 'Sale ready for approval',
            'date' => now()->toDateString(),
            'invoice_type' => InvoiceType::SELL->valueName(),
            'customer_id' => $customer->id,
            'document_number' => 9001,
            'invoice_number' => 9001,
            'approve' => '1',
            'warehouse_id' => $warehouse->id,
            'transactions' => [[
                'item_id' => 'product-'.$product->id,
                'quantity' => 1,
                'unit' => 100,
                'off' => 0,
                'vat' => 0,
                'total' => 100,
            ]],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('Invoice created successfully.'))
            ->assertSessionMissing('warning');

        $sale = Invoice::where('invoice_type', InvoiceType::SELL)->where('number', 9001)->sole();
        $this->assertSame(InvoiceStatus::READY_TO_APPROVE, $sale->status);
        $this->assertNull($sale->document_id);
        $this->assertEqualsWithDelta(5, (float) $stock->fresh()->quantity, 0.001);
    }
}
