<?php

namespace Tests\Feature;

use App\Enums\PayrollStatus;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Payroll;
use App\Models\User;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $fiscalYearId;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $fiscalYear = FiscalYear::factory()->create(['year' => 1405]);
        $this->fiscalYearId = $fiscalYear->id;

        $this->user = User::factory()->create();
        $fiscalYear->users()->attach($this->user);

        $this->employee = Employee::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'first_name' => 'Amir',
            'last_name' => 'Payroll',
            'code' => 'EMP-HR-1',
        ]);

        $this->actingAs($this->user);
        $this->withCookies(['active-fiscal-year-id' => $this->fiscalYearId]);
    }

    public function test_payroll_dashboard_permission_can_view_dashboard(): void
    {
        $this->grant('salary.payrolls.dashboard');
        $this->makePayroll();

        $response = $this->get(route('salary.payrolls.dashboard', [
            'year' => 1405,
            'month' => 12,
        ]));

        $response->assertOk();
        $response->assertSee('میز کار حقوق و دستمزد', false);
        $response->assertSee('Amir Payroll', false);
        $response->assertSee('درآمد کل ناخالص', false);
    }

    public function test_english_payroll_chart_uses_the_issue_date_or_prorates_the_full_pay_period(): void
    {
        $this->grant('salary.payrolls.dashboard');
        $this->makePayroll([
            'month' => 1,
            'issue_date' => '2026-03-25 16:00:00',
            'net_payment' => '100.00',
            'total_deductions' => '30.00',
        ]);
        $this->makePayroll([
            'month' => 12,
            'issue_date' => '2027-04-04 10:00:00',
            'net_payment' => '100.05',
            'total_deductions' => '33.01',
        ]);

        $response = $this->withSession(['locale' => 'en'])->get(route('salary.payrolls.dashboard', [
            'year' => 1405,
            'month' => 12,
        ]))->assertOk();
        $chart = $response->viewData('payrollChartData');
        $net = array_combine($chart['labels'], $chart['net']);
        $deductions = array_combine($chart['labels'], $chart['deductions']);

        $this->assertCount(13, $net);
        $this->assertSame(100.0, $net['Mar 2026']);
        $this->assertSame(0.0, $net['Apr 2026']);
        $this->assertSame(31.05, $net['Feb 2027']);
        $this->assertSame(69.0, $net['Mar 2027']);
        $this->assertSame(10.24, $deductions['Feb 2027']);
        $this->assertSame(22.77, $deductions['Mar 2027']);
        $this->assertEqualsWithDelta(200.05, array_sum($net), 0.001);
        $this->assertEqualsWithDelta(63.01, array_sum($deductions), 0.001);
    }

    public function test_dashboard_requires_payroll_dashboard_permission(): void
    {
        $this->makePayroll();

        $response = $this->get(route('salary.payrolls.dashboard', [
            'year' => 1405,
            'month' => 12,
        ]));

        $response->assertForbidden();
    }

    public function test_payroll_without_an_issue_date_is_split_across_the_recorded_pay_period(): void
    {
        $payroll = new Payroll([
            'year' => 1405,
            'month' => 1,
            'employee_id' => $this->employee->id,
            'total_earnings' => '40.00',
            'net_payment' => '31.00',
            'total_deductions' => '9.00',
            'employer_insurance' => '0.00',
        ]);
        $trend = app(PayrollService::class)->gregorianTrend(1405, [$payroll])->keyBy('label');

        $this->assertSame(11.0, $trend['Mar 2026']['net']);
        $this->assertSame(20.0, $trend['Apr 2026']['net']);
        $this->assertSame(3.19, $trend['Mar 2026']['deductions']);
        $this->assertSame(5.81, $trend['Apr 2026']['deductions']);
    }

    #[TestWith(['2025-02-19 00:00:00', [30.01, 0.0], [0.01, 0.0]])]
    #[TestWith(['2025-03-20 23:59:59', [0.0, 30.01], [0.0, 0.01]])]
    #[TestWith(['2025-02-18 23:59:59', [10.0, 20.01], [0.0, 0.01]])]
    #[TestWith(['2025-03-21 00:00:00', [10.0, 20.01], [0.0, 0.01]])]
    public function test_english_payroll_treats_the_first_and_last_days_of_leap_esfand_as_inclusive(
        string $issueDate,
        array $expectedNet,
        array $expectedDeductions,
    ): void {
        $payroll = new Payroll([
            'year' => 1403,
            'month' => 12,
            'employee_id' => $this->employee->id,
            'issue_date' => $issueDate,
            'total_earnings' => '30.02',
            'net_payment' => '30.01',
            'total_deductions' => '0.01',
            'employer_insurance' => '0.00',
        ]);

        $trend = app(PayrollService::class)->gregorianTrend(1403, [$payroll])->keyBy('label');
        $february = $trend['Feb 2025'];
        $march = $trend['Mar 2025'];

        $this->assertSame($expectedNet, [$february['net'], $march['net']]);
        $this->assertSame($expectedDeductions, [$february['deductions'], $march['deductions']]);
        $this->assertEqualsWithDelta(30.01, $trend->sum('net'), 0.001);
        $this->assertEqualsWithDelta(0.01, $trend->sum('deductions'), 0.001);
    }

    private function makePayroll(array $overrides = []): Payroll
    {
        return Payroll::withoutGlobalScopes()->create(array_merge([
            'fiscal_year_id' => $this->fiscalYearId,
            'employee_id' => $this->employee->id,
            'year' => 1405,
            'month' => 12,
            'total_earnings' => 250_000_000,
            'total_deductions' => 42_500_000,
            'net_payment' => 207_500_000,
            'employer_insurance' => 57_500_000,
            'tax_base_amount' => 210_000_000,
            'income_tax_amount' => 25_000_000,
            'status' => PayrollStatus::PendingManagerApproval,
        ], $overrides));
    }

    private function grant(string $permission): void
    {
        $this->user->givePermissionTo(
            Permission::firstOrCreate(['name' => $permission])
        );
    }
}
