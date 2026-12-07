<?php

namespace Tests\Feature;

use App\Enums\SubjectType;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\MonthlyBudget;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CostIncomeService;
use App\Services\MonthlyBudgetService;
use App\Services\SubjectService;
use App\Services\TrialBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class CostIncomeDashboardTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private User $user;

    private int $fiscalYearId;

    private CustomerGroup $customerGroup;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.locale' => 'fa']);
        app()->setLocale('fa');

        $fiscalYear = FiscalYear::factory()->create(['year' => 1405]);
        $this->fiscalYearId = $fiscalYear->id;

        $this->user = User::factory()->create();
        $fiscalYear->users()->attach($this->user);

        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYearId]);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->fiscalYearId;
        config(['active-fiscal-year-id' => $this->fiscalYearId, 'active-company-fiscal-year' => 1405]);

        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);

        $this->customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    public function test_user_with_permission_can_view_dashboard(): void
    {
        $this->grant('reports.cost-income');

        $response = $this->actingAs($this->user)->get(route('reports.cost-income'));

        $response->assertOk()->assertViewIs('reports.cost-income.index');
        foreach (['totalIncome', 'totalCost', 'profit', 'forecastProfit', 'actualCompletedProfit', 'profitCompletionPercent', 'margin', 'monthlyIncome', 'monthlyCost', 'forecastIncome', 'forecastExpense', 'debtors', 'creditors'] as $key) {
            $response->assertViewHas($key);
        }
        $response->assertViewHas('monthlyBudgetLinks', fn (array $links) => count($links) === 12 && str_contains($links[0], 'month=1'))
            ->assertViewHas('forecastExpense', fn (array $values) => ! str_contains(json_encode(array_values($values), JSON_THROW_ON_ERROR), '-0'))
            ->assertViewHas('monthlyCost', fn (array $values) => ! str_contains(json_encode(array_values($values), JSON_THROW_ON_ERROR), '-0'))
            ->assertViewHas('monthsWithoutDocumentsLabel', fn (string $label) => str_contains($label, '، ') && str_contains($label, ' و '))
            ->assertSee('"type":"line"', false)
            ->assertSee("getElementsAtEventForMode(event, 'index', { intersect: true }", false)
            ->assertDontSee("getElementsAtEventForMode(event, 'index', { intersect: false }", false);
    }

    public function test_budget_editor_sees_bulk_forecast_modal_with_current_and_future_months_selected(): void
    {
        $this->grant('reports.cost-income', 'budgets.store', 'budgets.search-subjects');

        $response = $this->actingAs($this->user)->get(route('reports.cost-income'));
        $currentMonth = (int) toEnglish(jdate('n'));

        $response->assertOk()
            ->assertViewHas('defaultForecastMonths', range($currentMonth, 12))
            ->assertViewHas('forecastMonths', fn (array $months) => count($months) === 12)
            ->assertSee('cost-income-forecast-modal', false)
            ->assertSee(__('New Forecast'))
            ->assertSee('name="months[]"', false)
            ->assertSee('name="forecast_amount"', false)
            ->assertSee('name="subject_id"', false);
    }

    public function test_bulk_forecast_editor_is_hidden_when_subject_search_permission_is_missing(): void
    {
        $this->grant('reports.cost-income', 'budgets.store');

        $this->actingAs($this->user)->get(route('reports.cost-income'))
            ->assertOk()
            ->assertDontSee('cost-income-forecast-modal', false);
    }

    public function test_chart_uses_the_same_monthly_budget_totals_for_actual_and_historical_forecast_values(): void
    {
        $this->travelTo(Carbon::parse(jalali_to_gregorian(1405, 5, 15, '-').' 12:00:00'));
        $income = $this->nonPermanentSubject('Chart income', SubjectType::DEBTOR);
        $expense = $this->nonPermanentSubject('Chart expense', SubjectType::CREDITOR);
        $this->transaction($income->id, 900.25, jalali_to_gregorian(1405, 4, 10, '-'));
        $this->transaction($expense->id, -300.75, jalali_to_gregorian(1405, 4, 10, '-'));
        $this->grant('reports.cost-income');

        $this->actingAs($this->user)->get(route('reports.cost-income'))->assertOk()
            ->assertViewHas('monthlyIncome', fn (array $values) => $values['تیر'] === 900.25)
            ->assertViewHas('monthlyCost', fn (array $values) => $values['تیر'] === 300.75)
            ->assertViewHas('forecastIncome', fn (array $values) => $values['تیر'] === 900.25)
            ->assertViewHas('forecastExpense', fn (array $values) => $values['تیر'] === 300.75);
    }

    public function test_dashboard_calculates_full_year_forecasted_profit_and_completion(): void
    {
        $this->travelTo(Carbon::parse(jalali_to_gregorian(1405, 5, 15, '-').' 12:00:00'));
        $income = $this->nonPermanentSubject('Forecast income', SubjectType::CREDITOR);
        $expense = $this->nonPermanentSubject('Forecast expense', SubjectType::DEBTOR);
        foreach (range(1, 12) as $month) {
            MonthlyBudget::create(['fiscal_year_id' => $this->fiscalYearId, 'subject_id' => $income->id, 'month' => $month, 'budget_type' => 'income', 'forecast_amount' => 1000]);
            MonthlyBudget::create(['fiscal_year_id' => $this->fiscalYearId, 'subject_id' => $expense->id, 'month' => $month, 'budget_type' => 'expense', 'forecast_amount' => 400]);
        }
        $this->transaction($income->id, 900, jalali_to_gregorian(1405, 4, 10, '-'));
        $this->transaction($expense->id, -300, jalali_to_gregorian(1405, 4, 10, '-'));
        $this->grant('reports.cost-income');

        $this->actingAs($this->user)->get(route('reports.cost-income'))->assertOk()
            ->assertViewHas('forecastProfit', 7200.0)
            ->assertViewHas('actualCompletedProfit', 600.0)
            ->assertViewHas('profitCompletionPercent', 8);
    }

    public function test_english_budget_chart_rebuckets_actuals_and_prorates_forecasts_by_days(): void
    {
        $income = $this->nonPermanentSubject('Forecast income', SubjectType::CREDITOR);
        $expense = $this->nonPermanentSubject('Forecast expense', SubjectType::DEBTOR);
        foreach (range(1, 12) as $month) {
            MonthlyBudget::create(['fiscal_year_id' => $this->fiscalYearId, 'subject_id' => $income->id, 'month' => $month, 'budget_type' => 'income', 'forecast_amount' => 310]);
            MonthlyBudget::create(['fiscal_year_id' => $this->fiscalYearId, 'subject_id' => $expense->id, 'month' => $month, 'budget_type' => 'expense', 'forecast_amount' => 100]);
        }
        $this->transaction($income->id, 100.25, '2026-03-25');
        $this->transaction($income->id, 200.50, '2026-04-02');
        $this->transaction($income->id, 300, '2027-03-08');
        $this->transaction($expense->id, -50.50, '2026-04-02');
        $this->transaction($income->id, 1000, '2026-04-04', approved: false);
        $this->grant('reports.cost-income');

        $response = $this->actingAs($this->user)->withSession(['locale' => 'en'])->get(route('reports.cost-income'))->assertOk();
        $actualIncome = $response->viewData('monthlyIncome');
        $this->assertCount(13, $actualIncome);
        $this->assertSame(100.25, $actualIncome['Mar 2026']);
        $this->assertSame(200.50, $actualIncome['Apr 2026']);
        $this->assertSame(300.0, $actualIncome['Mar 2027']);
        $this->assertSame(600.75, array_sum($actualIncome));
        $this->assertSame(50.50, $response->viewData('monthlyCost')['Apr 2026']);
        $this->assertSame(110.0, $response->viewData('forecastIncome')['Mar 2026']);
        $this->assertSame(35.48, $response->viewData('forecastExpense')['Mar 2026']);
        $this->assertEqualsWithDelta(3720.0, array_sum($response->viewData('forecastIncome')), 0.001);
        $this->assertEqualsWithDelta(1200.0, array_sum($response->viewData('forecastExpense')), 0.001);
        $this->assertSame(route('budgets.index', ['month' => 12]), $response->viewData('monthlyBudgetLinks')[12]);
        $june = array_search('Jun 2026', array_keys($actualIncome), true);
        $this->assertSame(route('budgets.index', ['month' => 3]), $response->viewData('monthlyBudgetLinks')[$june]);
        $response->assertSee('Open the Khordad 1405 workbench')->assertSee('the Jalali month with the most overlap');
    }

    public function test_english_budget_actual_totals_use_the_same_periods_as_the_chart(): void
    {
        app()->setLocale('en');
        $temporary = $this->nonPermanentSubject('Temporary root', SubjectType::BOTH);
        $counter = $this->permanentCounterSubject();

        $this->balancedDocument([[$temporary, 100]], '2026-06-20', $counter);
        $this->balancedDocument([[$temporary, -100]], '2026-06-22', $counter);

        $analysis = app(MonthlyBudgetService::class)->fullYearAnalysis();
        $chart = $analysis['chart'];
        $june = array_search('Jun 2026', $chart['labels'], true);

        $this->assertSame(2, $chart['documentCounts'][$june]);
        $this->assertSame(0.0, $chart['actualIncome'][$june]);
        $this->assertSame(0.0, $chart['actualExpense'][$june]);
        $this->assertSame(0.0, $analysis['totals']['actualIncome']);
        $this->assertSame(0.0, $analysis['totals']['actualExpense']);
    }

    public function test_english_budget_chart_includes_leap_esfand_day_thirty_and_stops_before_nowruz(): void
    {
        $this->travelTo(Carbon::parse('2025-04-02 12:00:00'));
        $this->setFiscalYear(1403);
        $income = $this->nonPermanentSubject('Leap year forecast income', SubjectType::CREDITOR);
        $counter = $this->permanentCounterSubject();
        MonthlyBudget::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'subject_id' => $income->id,
            'month' => 12,
            'budget_type' => 'income',
            'forecast_amount' => '100.01',
        ]);
        foreach (['2025-02-28' => 25.25, '2025-03-20' => 74.75, '2025-03-21' => 1000] as $date => $amount) {
            $document = $this->balancedDocument([[$income, $amount]], $date, $counter);
            // Match MariaDB DATE storage when running the fixture on SQLite.
            Document::query()->whereKey($document->id)->update(['date' => $date]);
        }
        $this->grant('reports.cost-income');

        $response = $this->actingAs($this->user)->withSession(['locale' => 'en'])->get(route('reports.cost-income'))->assertOk();
        $actual = $response->viewData('monthlyIncome');
        $forecast = $response->viewData('forecastIncome');

        $this->assertSame(array_keys($actual), array_keys($forecast));
        $this->assertSame('Mar 2025', array_key_last($actual));
        $this->assertSame(25.25, $actual['Feb 2025']);
        $this->assertSame(74.75, $actual['Mar 2025']);
        $this->assertSame(100.0, array_sum($actual));
        // Leap Esfand has 10 days in February and 20 in March.
        $this->assertSame(33.34, $forecast['Feb 2025']);
        $this->assertSame(66.67, $forecast['Mar 2025']);
        $this->assertEqualsWithDelta(100.01, array_sum($forecast), 0.001);
    }

    public function test_missing_document_months_use_the_configured_english_list_separators(): void
    {
        config(['app.locale' => 'en']);
        app()->setLocale('en');
        $this->grant('reports.cost-income');

        $response = $this->actingAs($this->user)->get(route('reports.cost-income'));

        $response->assertOk();
        $response->assertViewHas('monthsWithoutDocumentsLabel', fn (string $label) => str_contains($label, ', ')
            && str_contains($label, ' and ') && ! str_contains($label, '، ') && ! str_contains($label, ' و '));
    }

    public function test_user_without_permission_is_forbidden(): void
    {
        $this->actingAs($this->user)->get(route('reports.cost-income'))->assertForbidden();
    }

    public function test_summary_classifies_balance_by_sign_and_computes_profit(): void
    {
        $income = $this->nonPermanentSubject('Sales revenue');
        $cost = $this->nonPermanentSubject('Wages');

        $this->transaction($income->id, 1000);
        $this->transaction($cost->id, -400);

        $summary = $this->service()->summary();

        $this->assertSame([
            'totalIncome' => 1000,
            'totalCost' => 400,
            'profit' => 600,
            'margin' => 60,
            'incomeBreakdown' => ['Sales revenue' => 1000],
            'costBreakdown' => ['Wages' => 400],
        ], collect($summary)->only(['totalIncome', 'totalCost', 'profit', 'margin', 'incomeBreakdown', 'costBreakdown'])->all());
    }

    public function test_approved_subject_sum_includes_transactions_on_the_root_and_its_descendants(): void
    {
        $root = $this->nonPermanentSubject('Approved hierarchy root', SubjectType::CREDITOR);
        $child = $this->childSubject($root, 'Approved hierarchy child', SubjectType::CREDITOR);

        $this->transaction($root->id, 700);
        $this->transaction($child->id, 300);
        $this->transaction($root->id, 500, approved: false);

        $subjectService = new SubjectService;

        $this->assertSame(1000.0, SubjectService::sumSubject($root, approvedOnly: true));
        $this->assertSame(1500, $subjectService->sumSubjectWithDateRange($root)[1]);
        $this->assertSame(1000, $subjectService->sumApprovedSubjectWithDateRange($root)[1]);
    }

    public function test_summary_excludes_permanent_subjects(): void
    {
        $income = $this->nonPermanentSubject('Service revenue');
        $this->transaction($income->id, 1000);

        // A permanent subject (e.g. a balance-sheet account) must never affect P&L.
        $permanent = $this->subject('Bank', permanent: true);
        $this->transaction($permanent->id, 9999);

        $summary = $this->service()->summary();

        $this->assertSame(1000, $summary['totalIncome']);
        $this->assertSame(0, $summary['totalCost']);
    }

    public function test_unapproved_documents_are_excluded_from_actuals_and_system_forecasts(): void
    {
        $income = $this->nonPermanentSubject('Draft-only income', SubjectType::CREDITOR);
        $this->transaction($income->id, 1000, jalali_to_gregorian(1405, 1, 10, '-'), approved: false);

        $monthly = $this->service()->monthlyIncomeAndCost();
        $analysis = app(MonthlyBudgetService::class)->analysis(1);

        $this->assertSame(0.0, (float) $monthly['income']['فروردین']);
        $this->assertFalse($analysis['hasDocuments']);
        $this->assertNull($analysis['actualIncome']);
        $this->assertSame(0.0, $analysis['forecastIncome']);
    }

    public function test_summary_margin_is_zero_when_there_is_no_income(): void
    {
        $cost = $this->nonPermanentSubject('Rent');
        $this->transaction($cost->id, -500);

        $summary = $this->service()->summary();

        $this->assertSame(0, $summary['totalIncome']);
        $this->assertSame(500, $summary['totalCost']);
        $this->assertSame(-500, $summary['profit']);
        $this->assertSame(0, $summary['margin']);
    }

    public function test_monthly_income_and_cost_buckets_by_month_and_sign(): void
    {
        $income = $this->nonPermanentSubject('Sales');
        $cost = $this->nonPermanentSubject('Cost');

        $this->transaction($income->id, 1000, jalali_to_gregorian(1405, 5, 10, '-')); // مرداد
        $this->transaction($income->id, -200, jalali_to_gregorian(1405, 8, 11, '-'));  // آبان؛ برگشت درآمد باید جمع سالانه را کاهش دهد
        $this->transaction($cost->id, -300, jalali_to_gregorian(1405, 8, 12, '-'));   // آبان

        $monthly = $this->service()->monthlyIncomeAndCost();
        $signedMonthly = $this->service()->monthlyIncomeAndCostByMonth();

        $this->assertSame([1000, -200, 300, 0], [
            $monthly['income']['مرداد'],
            $monthly['income']['آبان'],
            $monthly['cost']['آبان'],
            $monthly['cost']['مرداد'],
        ]);
        $this->assertSame(-200, $signedMonthly['income'][8]);
        $this->assertSame(-300, $signedMonthly['cost'][8]);
        $this->assertSame($this->service()->summary()['totalIncome'], array_sum($signedMonthly['income']));

        $this->grant('reports.cost-income');
        $this->actingAs($this->user)->get(route('reports.cost-income'))->assertOk()
            ->assertViewHas('monthlyIncome', fn (array $values) => $values['آبان'] === 200.0)
            ->assertViewHas('monthlyCost', fn (array $values) => $values['آبان'] === 300.0);
    }

    public function test_monthly_totals_match_trial_balance_from_roots_to_deepest_descendants(): void
    {
        $incomeRoot = $this->nonPermanentSubject('Hierarchy income root', SubjectType::CREDITOR);
        $incomeChild = $this->childSubject($incomeRoot, 'Hierarchy income child', SubjectType::CREDITOR);
        $incomeLeaf = $this->childSubject($incomeChild, 'Hierarchy income leaf', SubjectType::CREDITOR);
        $expenseRoot = $this->nonPermanentSubject('Hierarchy expense root', SubjectType::DEBTOR);
        $expenseChild = $this->childSubject($expenseRoot, 'Hierarchy expense child', SubjectType::DEBTOR);
        $expenseLeaf = $this->childSubject($expenseChild, 'Hierarchy expense leaf', SubjectType::DEBTOR);
        $counter = $this->permanentCounterSubject();

        $document = $this->balancedDocument([
            [$incomeRoot, 100],
            [$incomeChild, 200],
            [$incomeLeaf, 300],
            [$expenseRoot, -50],
            [$expenseChild, -150],
            [$expenseLeaf, -250],
        ], jalali_to_gregorian(1405, 4, 15, '-'), $counter);

        $monthly = $this->service()->monthlyIncomeAndCost();
        $trialBalance = app(TrialBalanceService::class)->getTrialBalanceData(new Request([
            'start_document_number' => 1,
        ]));
        $trialIncome = $trialBalance['subjects']->firstWhere('id', $incomeRoot->id);
        $trialExpense = $trialBalance['subjects']->firstWhere('id', $expenseRoot->id);

        $this->assertSame(0.0, (float) $document->transactions()->sum('value'));
        $this->assertNotNull($trialIncome);
        $this->assertNotNull($trialExpense);
        $this->assertSame(600.0, (float) $trialIncome->balance);
        $this->assertSame(-450.0, (float) $trialExpense->balance);
        $this->assertSame(600, $monthly['income']['تیر']);
        $this->assertSame(450, $monthly['cost']['تیر']);
    }

    public function test_monthly_totals_net_each_root_tree_once_before_classifying_income_or_cost(): void
    {
        $incomeRoot = $this->nonPermanentSubject('Netted income root', SubjectType::CREDITOR);
        $incomeChild = $this->childSubject($incomeRoot, 'Netted income child', SubjectType::BOTH);
        $incomeLeaf = $this->childSubject($incomeChild, 'Netted income leaf', SubjectType::BOTH);
        $expenseRoot = $this->nonPermanentSubject('Netted expense root', SubjectType::DEBTOR);
        $expenseChild = $this->childSubject($expenseRoot, 'Netted expense child', SubjectType::BOTH);
        $expenseLeaf = $this->childSubject($expenseChild, 'Netted expense leaf', SubjectType::BOTH);
        $counter = $this->permanentCounterSubject();

        $this->balancedDocument([
            [$incomeRoot, 1000],
            [$incomeLeaf, -200],
            [$expenseRoot, 100],
            [$expenseLeaf, -900],
        ], jalali_to_gregorian(1405, 7, 10, '-'), $counter);

        $monthly = $this->service()->monthlyIncomeAndCost();

        $this->assertSame([800, 800, 0, 0], [
            $monthly['income']['مهر'],
            $monthly['cost']['مهر'],
            $monthly['income']['آبان'],
            $monthly['cost']['آبان'],
        ]);
    }

    public function test_monthly_totals_include_leap_esfand_day_thirty_and_exclude_next_fiscal_year(): void
    {
        $this->setFiscalYear(1403);
        $income = $this->nonPermanentSubject('Leap year income', SubjectType::CREDITOR);
        $expense = $this->nonPermanentSubject('Leap year expense', SubjectType::DEBTOR);
        $counter = $this->permanentCounterSubject();

        $this->balancedDocument([
            [$income, 700],
            [$expense, -400],
        ], jalali_to_gregorian(1403, 12, 30, '-'), $counter);
        $this->balancedDocument([
            [$income, 900],
            [$expense, -600],
        ], jalali_to_gregorian(1404, 1, 1, '-'), $counter);

        $monthly = $this->service()->monthlyIncomeAndCost();

        $this->assertSame([700, 400, 0, 0], [
            $monthly['income']['اسفند'],
            $monthly['cost']['اسفند'],
            $monthly['income']['فروردین'],
            $monthly['cost']['فروردین'],
        ]);
    }

    public function test_top_customers_splits_debtors_and_creditors_by_sign(): void
    {
        $debtor = $this->customerWithBalance('Owes us', -700);
        $creditor = $this->customerWithBalance('We owe', 500);

        $result = $this->service()->topCustomers();

        $this->assertCount(1, $result['debtors']);
        $this->assertCount(1, $result['creditors']);
        $this->assertSame([
            ['subject_id' => $debtor->subject_id, 'amount' => 700],
            ['subject_id' => $creditor->subject_id, 'amount' => 500],
        ], collect(['debtors', 'creditors'])->map(fn (string $type) => collect($result[$type][0])->only(['subject_id', 'amount'])->all())->all());
    }

    private function service(): CostIncomeService
    {
        return new CostIncomeService(new SubjectService);
    }

    private function nonPermanentSubject(string $name, SubjectType $type = SubjectType::BOTH): Subject
    {
        return $this->subject($name, $type);
    }

    private function childSubject(Subject $parent, string $name, SubjectType $type): Subject
    {
        return $this->subject($name, $type, $parent);
    }

    private function subject(string $name, SubjectType $type = SubjectType::BOTH, ?Subject $parent = null, bool $permanent = false): Subject
    {
        return Subject::factory()->when($parent, fn ($factory) => $factory->withParent($parent))->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => $name,
            'type' => $type,
            'is_permanent' => $permanent,
        ]);
    }

    private function permanentCounterSubject(): Subject
    {
        return $this->subject('Monthly totals counter account', permanent: true);
    }

    /**
     * @param  array<int, array{0: Subject, 1: int|float}>  $lines
     */
    private function balancedDocument(array $lines, string $date, Subject $counter): Document
    {
        $document = $this->makeDocument($date);
        $total = array_sum(array_column($lines, 1));
        $lines[] = [$counter, -$total];

        foreach ($lines as [$subject, $value]) {
            Transaction::create([
                'value' => $value,
                'subject_id' => $subject->id,
                'document_id' => $document->id,
                'user_id' => $this->user->id,
                'desc' => 'monthly hierarchy test',
            ]);
        }

        return $document;
    }

    private function setFiscalYear(int $year): void
    {
        FiscalYear::findOrFail($this->fiscalYearId)->update(['year' => $year]);
        config(['active-company-fiscal-year' => $year]);
    }

    private function customerWithBalance(string $name, int $balance): Customer
    {
        $customer = Customer::factory()
            ->withGroup($this->customerGroup)
            ->withSubject()
            ->create(['fiscal_year_id' => $this->fiscalYearId, 'name' => $name]);

        $this->transaction($customer->subject_id, $balance);

        return $customer;
    }

    private function transaction(int $subjectId, float $value, ?string $date = null, bool $approved = true): Transaction
    {
        $document = $this->makeDocument($date ?? jalali_to_gregorian(1405, 1, 1, '-'), $approved);

        return Transaction::create([
            'value' => $value,
            'subject_id' => $subjectId,
            'document_id' => $document->id,
            'user_id' => $this->user->id,
            'desc' => 'test',
        ]);
    }

    private function makeDocument(string $date, bool $approved = true): Document
    {
        return Document::create([
            'number' => Document::withoutGlobalScopes()->max('number') + 1,
            'date' => $date,
            'creator_id' => $this->user->id,
            'approved_at' => $approved ? now() : null,
            'approver_id' => $approved ? $this->user->id : null,
            'title' => 'test',
            'fiscal_year_id' => $this->fiscalYearId,
        ]);
    }

    private function grant(string ...$permissions): void
    {
        $this->user->givePermissionTo(collect($permissions)->map(fn (string $permission) => Permission::firstOrCreate(['name' => $permission]))->all());
    }
}
