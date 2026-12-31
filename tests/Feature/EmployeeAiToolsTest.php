<?php

namespace Tests\Feature;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Ai\Tools\Employee\CancelPersonnelRequestTool;
use App\Ai\Tools\Employee\CreatePersonnelRequestTool;
use App\Ai\Tools\Employee\GetMyProfileTool;
use App\Ai\Tools\Employee\ListMyPayrollsTool;
use App\Ai\Tools\Employee\ListMyPersonnelRequestsTool;
use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Enums\ThursdayStatus;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Payroll;
use App\Models\PersonnelRequest;
use App\Models\User;
use App\Models\WorkShift;
use App\Models\WorkSite;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Tools\Request as AiToolRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EmployeeAiToolsTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $fiscalYear;

    private User $user;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->fiscalYear = FiscalYear::factory()->create(['year' => 1405]);
        config([
            'active-fiscal-year-id' => $this->fiscalYear->id,
            'active-company-id' => $this->fiscalYear->company_id,
        ]);

        $this->user = User::factory()->create();
        $this->user->fiscalYears()->sync([$this->fiscalYear->id]);
        $this->user->givePermissionTo(collect([
            'employee-portal.dashboard',
            'employee-portal.employee.show',
            'employee-portal.payrolls',
            'employee-portal.personnel-requests.index',
            'employee-portal.personnel-requests.store',
            'employee-portal.personnel-requests.destroy',
        ])->map(fn (string $name) => Permission::firstOrCreate(['name' => $name]))->all());

        $this->employee = $this->makeEmployee($this->user, ['leave_remain' => 150]);
    }

    private function makeEmployee(User $user, array $attributes = []): Employee
    {
        return Employee::factory()->create($attributes + [
            'fiscal_year_id' => $this->fiscalYear->id,
            'work_site_id' => WorkSite::factory()->create(['fiscal_year_id' => $this->fiscalYear->id])->id,
            'work_shift_id' => WorkShift::factory()->create([
                'fiscal_year_id' => $this->fiscalYear->id,
                'start_time' => '08:00',
                'end_time' => '16:00',
                'float' => 0,
                'thursday_status' => ThursdayStatus::FULL_DAY,
            ])->id,
            'user_id' => $user->id,
        ]);
    }

    private function runTool(object $tool, array $arguments = []): string
    {
        return (string) $tool->handle(new AiToolRequest($arguments));
    }

    public function test_employee_gets_self_service_tools_and_accounting_only_user_does_not(): void
    {
        $names = (new AccountingAssistantAgent($this->user, $this->fiscalYear))->authorizedToolNames();

        $this->assertContains('get_my_employee_profile', $names);
        $this->assertContains('list_my_payrolls', $names);
        $this->assertContains('create_my_personnel_request', $names);
        $this->assertNotContains('list_my_attendance_logs', $names);
        $this->assertNotContains('list_invoices', $names);

        $accountant = User::factory()->create();
        $accountant->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.index']));
        $this->assertNotContains('list_my_payrolls', (new AccountingAssistantAgent($accountant, $this->fiscalYear))->authorizedToolNames());

        $noRecord = User::factory()->create();
        $noRecord->givePermissionTo(Permission::firstOrCreate(['name' => 'employee-portal.payrolls']));
        $this->assertSame(['list_guides', 'read_guide', 'find_menu'], (new AccountingAssistantAgent($noRecord, $this->fiscalYear))->authorizedToolNames());
    }

    public function test_profile_returns_remaining_leave(): void
    {
        $data = json_decode($this->runTool(new GetMyProfileTool($this->user)), true);

        $this->assertSame(150, $data['remaining_paid_leave']['minutes']);
        $this->assertSame('02:30', $data['remaining_paid_leave']['hours']);
    }

    public function test_payroll_list_never_exposes_amounts(): void
    {
        Payroll::factory()->create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'employee_id' => $this->employee->id,
            'year' => 1405,
            'month' => 2,
            'total_earnings' => 98765432,
            'net_payment' => 87654321,
        ]);

        $raw = $this->runTool(new ListMyPayrollsTool($this->user));
        $data = json_decode($raw, true);

        $this->assertCount(1, $data['payrolls']);
        $this->assertSame(2, $data['payrolls'][0]['month']);
        $this->assertStringNotContainsString('98765432', $raw);
        $this->assertStringNotContainsString('87654321', $raw);
        $this->assertStringNotContainsString('net_payment', $raw);
    }

    public function test_create_daily_leave_uses_shift_hours_and_is_pending(): void
    {
        $data = json_decode($this->runTool(new CreatePersonnelRequestTool($this->user), [
            'request_type' => 'LEAVE_DAILY',
            'request_date' => '1405/02/10',
            'reason' => 'Family trip',
        ]), true);

        $this->assertTrue($data['created']);
        $this->assertSame('pending', $data['status']);

        $this->assertDatabaseHas('personnel_requests', [
            'employee_id' => $this->employee->id,
            'request_type' => PersonnelRequestType::LEAVE_DAILY->value,
            'status' => PersonnelRequestStatus::PENDING->value,
            'reason' => 'Family trip',
        ]);
        $this->assertSame('2026-04-30', PersonnelRequest::firstOrFail()->start_date->toDateString());
    }

    public function test_hourly_request_requires_times_and_rejects_bad_input(): void
    {
        app()->setLocale('fa');
        $tool = new CreatePersonnelRequestTool($this->user);

        $this->assertStringContainsString('وارد کردن ساعت شروع و ساعت پایان برای این نوع درخواست الزامی است.', $this->runTool($tool, ['request_type' => 'REMOTE_WORK', 'request_date' => '1405/02/10']));
        $this->assertStringContainsString('فرمت تاریخ درخواست معتبر نیست.', $this->runTool($tool, ['request_type' => 'REMOTE_WORK', 'request_date' => 'nonsense', 'start_time' => '08:00', 'end_time' => '09:00']));
        $this->assertStringContainsString('MCP tool error', $this->runTool($tool, ['request_type' => 'REMOTE_WORK', 'request_date' => '1405/02/10', 'start_time' => '10:00', 'end_time' => '09:00']));
        $this->assertSame(0, PersonnelRequest::count());

        $ok = json_decode($this->runTool($tool, ['request_type' => 'REMOTE_WORK', 'request_date' => '2026-05-01', 'start_time' => '8:5', 'end_time' => '12:00']), true);
        $this->assertTrue($ok['created']);
        $this->assertSame('08:05', $ok['start_time']);
    }

    public function test_employee_lists_and_cancels_only_their_own_pending_requests(): void
    {
        app()->setLocale('fa');
        $mine = PersonnelRequest::factory()->create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'employee_id' => $this->employee->id,
            'request_type' => PersonnelRequestType::REMOTE_WORK->value,
            'status' => PersonnelRequestStatus::PENDING,
        ]);
        $approved = PersonnelRequest::factory()->create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'employee_id' => $this->employee->id,
            'request_type' => PersonnelRequestType::REMOTE_WORK->value,
            'status' => PersonnelRequestStatus::APPROVED,
        ]);
        $other = $this->makeEmployee(User::factory()->create());
        $theirs = PersonnelRequest::factory()->create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'employee_id' => $other->id,
            'request_type' => PersonnelRequestType::REMOTE_WORK->value,
            'status' => PersonnelRequestStatus::PENDING,
        ]);

        $list = json_decode($this->runTool(new ListMyPersonnelRequestsTool($this->user)), true);
        $this->assertEqualsCanonicalizing([$mine->id, $approved->id], array_column($list['requests'], 'id'));

        $cancel = new CancelPersonnelRequestTool($this->user);
        $this->assertStringContainsString('درخواست پرسنلی پیدا نشد.', $this->runTool($cancel, ['request_id' => $theirs->id]));
        $this->assertDatabaseHas('personnel_requests', ['id' => $theirs->id]);
        $this->assertStringContainsString('MCP tool error', $this->runTool($cancel, ['request_id' => $approved->id]));
        $this->assertDatabaseHas('personnel_requests', ['id' => $approved->id]);

        $this->assertTrue(json_decode($this->runTool($cancel, ['request_id' => $mine->id]), true)['cancelled']);
        $this->assertDatabaseMissing('personnel_requests', ['id' => $mine->id]);
    }

    public function test_tool_is_denied_without_its_permission(): void
    {
        $this->user->revokePermissionTo('employee-portal.payrolls');

        $this->assertStringContainsString('MCP tool error', $this->runTool(new ListMyPayrollsTool($this->user)));
        $this->assertNotContains('list_my_payrolls', (new AccountingAssistantAgent($this->user->fresh(), $this->fiscalYear))->authorizedToolNames());
    }

    public function test_employee_home_shows_only_permitted_blocks_and_never_a_blank_desk(): void
    {
        foreach (['home', 'ai.use', 'employee-portal.monthly-attendances', 'employee-portal.personnel-requests.create'] as $name) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $name]));
        }

        $response = $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYear->id])
            ->actingAs($this->user)
            ->get(route('home'));

        $response->assertOk()
            ->assertSee('data-home-operational-summary', false)
            ->assertSee('data-operational-card="my-pending-requests"', false)
            ->assertSee('data-operational-card="my-leave-balance"', false)
            ->assertSee('data-operational-card="my-month-attendance"', false)
            ->assertSee('data-operational-card="my-latest-payslip"', false)
            ->assertDontSee('data-operational-card="draft-invoices"', false)
            ->assertDontSee('data-private-metric=', false)
            ->assertSee('data-home-side-desk', false)
            ->assertSee(route('employee-portal.personnel-requests.create'), false)
            ->assertSee(route('employee-portal.payrolls'), false);
    }

    public function test_home_without_card_or_desk_permissions_shows_full_width_assistant_only(): void
    {
        $limited = User::factory()->create();
        $limited->fiscalYears()->sync([$this->fiscalYear->id]);
        foreach (['home', 'ai.use', 'employee-portal.dashboard'] as $name) {
            $limited->givePermissionTo(Permission::firstOrCreate(['name' => $name]));
        }
        $this->makeEmployee($limited);

        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYear->id])
            ->actingAs($limited)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-home-operational-summary', false)
            ->assertDontSee('data-home-side-desk', false)
            ->assertSee('lg:col-span-12', false)
            ->assertSee('data-home-ai-assistant', false);
    }

    public function test_ai_permission_migration_creates_permission_without_granting_it_to_roles(): void
    {
        $home = Role::create(['name' => 'Staff', 'guard_name' => 'web']);
        $home->givePermissionTo(Permission::firstOrCreate(['name' => 'home']));
        $superAdmin = Role::create(['name' => 'Super-Admin', 'guard_name' => 'web']);
        Permission::findByName('ai.use', 'web')->delete();

        // RefreshDatabase already created the usage table. Exercise permission registration for existing roles.
        Schema::shouldReceive('create')->once()->with('ai_token_usages', \Mockery::type(\Closure::class));
        $migration = require database_path('migrations/2026_12_06_000002_create_ai_token_usages_table.php');
        $migration->up();

        $permission = Permission::findByName('ai.use', 'web');
        $this->assertFalse($home->fresh()->hasPermissionTo($permission));
        $this->assertFalse($superAdmin->fresh()->hasPermissionTo($permission));
    }

    public function test_role_seeding_preserves_existing_ai_grants_without_creating_new_ones(): void
    {
        $seeder = app(RolesAndPermissionsSeeder::class);
        $seeder->seedPermissionsAndRoles();

        $permission = Permission::findByName('ai.use', 'web');
        $this->assertSame(0, $permission->roles()->count());

        $admin = Role::findByName(__('Admin'), 'web');
        $admin->givePermissionTo($permission);

        $seeder->seedPermissionsAndRoles();

        $this->assertSame([$admin->id], $permission->roles()->pluck('roles.id')->all());
    }
}
