<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Payroll;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\HomeService;
use App\Services\SubjectService;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class HomeServiceChartTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private User $user;

    private Customer $customer;

    private int $fiscalYearId;

    protected function setUp(): void
    {
        parent::setUp();

        $fiscalYear = FiscalYear::factory()->create(['year' => 1405]);
        $this->fiscalYearId = $fiscalYear->id;
        $this->user = User::factory()->create();
        $fiscalYear->users()->attach($this->user);

        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYearId]);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->fiscalYearId;
        config(['active-fiscal-year-id' => $this->fiscalYearId, 'active-company-fiscal-year' => 1405]);

        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);

        $customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    public function test_total_sell_amount_includes_only_approved_sales(): void
    {
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 1, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 100);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 2, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 200);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 3, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 300);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 4, '-'), InvoiceType::SELL, InvoiceStatus::UNAPPROVED, amount: 9000);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 5, '-'), InvoiceType::BUY, InvoiceStatus::APPROVED, amount: 8000);

        $this->assertSame(600.0, $this->service()->totalSellAmount());
    }

    public function test_total_sell_amount_is_scoped_to_the_active_company(): void
    {
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 1, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 400);

        $otherFiscalYear = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $otherFiscalYear->id]);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 2, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 9000);

        config(['active-fiscal-year-id' => $this->fiscalYearId]);

        $this->assertSame(400.0, $this->service()->totalSellAmount());
    }

    public function test_total_buy_amount_includes_only_approved_purchases(): void
    {
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 1, '-'), InvoiceType::BUY, InvoiceStatus::APPROVED, amount: 100);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 2, '-'), InvoiceType::BUY, InvoiceStatus::APPROVED, amount: 200);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 3, '-'), InvoiceType::BUY, InvoiceStatus::APPROVED, amount: 300);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 4, '-'), InvoiceType::BUY, InvoiceStatus::UNAPPROVED, amount: 9000);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 5, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 8000);

        $this->assertSame(600.0, $this->service()->totalBuyAmount());
    }

    public function test_average_invoice_amounts_include_only_approved_invoices(): void
    {
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 1, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 100);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 2, '-'), InvoiceType::SELL, InvoiceStatus::APPROVED, amount: 300);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 3, '-'), InvoiceType::SELL, InvoiceStatus::UNAPPROVED, amount: 9000);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 4, '-'), InvoiceType::BUY, InvoiceStatus::APPROVED, amount: 200);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 5, '-'), InvoiceType::BUY, InvoiceStatus::APPROVED, amount: 400);

        $this->assertSame(200.0, $this->service()->averageSellAmount());
        $this->assertSame(300.0, $this->service()->averageBuyAmount());
    }

    public function test_warehouse_financial_values_use_current_product_costs_and_prices(): void
    {
        $productA = $this->makeProduct();
        $productA->update(['quantity' => 2, 'average_cost' => 100, 'selling_price' => 160]);
        $productB = $this->makeProduct();
        $productB->update(['quantity' => 3, 'average_cost' => 300, 'selling_price' => 440]);

        $this->assertSame(1640.0, $this->service()->totalWarehouseRetailValue());
        $this->assertSame(200.0, $this->service()->averageWarehouseUnitCost());
        $this->assertSame(300.0, $this->service()->averageWarehouseSellingPrice());
    }

    public function test_employee_payroll_summary_uses_the_latest_payroll(): void
    {
        $employee = Employee::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'user_id' => $this->user->id]);
        Payroll::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'employee_id' => $employee->id, 'year' => 1405, 'month' => 1]);
        Payroll::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'employee_id' => $employee->id,
            'year' => 1405,
            'month' => 2,
            'net_payment' => 700,
            'total_earnings' => 1000,
            'total_deductions' => 300,
            'income_tax_amount' => 100,
        ]);

        $this->assertSame([
            'net_payment' => 700.0,
            'total_earnings' => 1000.0,
            'total_deductions' => 300.0,
            'income_tax_amount' => 100.0,
        ], $this->service()->employeePayrollSummary($this->user));
    }

    public function test_total_warehouse_value_sums_inventory_subject_balances(): void
    {
        $product = $this->makeProduct();
        $inventorySubject = Subject::withoutGlobalScopes()->find($product->inventory_subject_id);

        $doc = $this->makeDocument(jalali_to_gregorian(1405, 5, 10, '-'));
        Transaction::create([
            'value' => 1500,
            'subject_id' => $inventorySubject->id,
            'document_id' => $doc->id,
            'user_id' => $this->user->id,
            'desc' => 'inventory value',
        ]);

        $this->assertSame(1500.0, $this->service()->totalWarehouseValue());
    }

    public function test_total_warehouse_value_aggregates_across_multiple_products(): void
    {
        $productA = $this->makeProduct();
        $productB = $this->makeProduct();

        $subjectA = Subject::withoutGlobalScopes()->find($productA->inventory_subject_id);
        $subjectB = Subject::withoutGlobalScopes()->find($productB->inventory_subject_id);

        $doc = $this->makeDocument(jalali_to_gregorian(1405, 3, 1, '-'));
        Transaction::create(['value' => 600, 'subject_id' => $subjectA->id, 'document_id' => $doc->id, 'user_id' => $this->user->id, 'desc' => 'a']);
        Transaction::create(['value' => 400, 'subject_id' => $subjectB->id, 'document_id' => $doc->id, 'user_id' => $this->user->id, 'desc' => 'b']);

        $this->assertSame(1000.0, $this->service()->totalWarehouseValue());
    }

    public function test_total_warehouse_value_is_zero_when_no_products_exist(): void
    {
        $this->assertSame(0.0, $this->service()->totalWarehouseValue());
    }

    public function test_total_warehouse_value_skips_products_without_inventory_subject(): void
    {
        $product = $this->makeProduct();
        $product->update(['inventory_subject_id' => null]);

        $this->assertSame(0.0, $this->service()->totalWarehouseValue());
    }

    public function test_latest_quick_access_data_returns_ten_rows_for_accounting_and_sales(): void
    {
        foreach (range(1, 12) as $day) {
            $date = jalali_to_gregorian(1405, 2, $day, '-');
            $invoice = $this->makeInvoice($date, $day % 2 === 0 ? InvoiceType::SELL : InvoiceType::BUY);

            $document = $this->makeDocument($date);
            $document->update([
                'approved_at' => $date,
                'documentable_id' => $day === 12 ? $invoice->id : null,
                'documentable_type' => $day === 12 ? Invoice::class : null,
            ]);
        }

        $unapprovedInvoice = $this->makeInvoice(
            jalali_to_gregorian(1405, 2, 13, '-'),
            InvoiceType::SELL,
            InvoiceStatus::UNAPPROVED,
        );
        $unapprovedDocument = $this->makeDocument(jalali_to_gregorian(1405, 2, 13, '-'));

        $data = $this->service()->latestQuickAccessData(['accounting', 'sales']);

        $this->assertSame(10, $data['accounting']->count());
        $this->assertSame(10, $data['sales']->count());
        $this->assertFalse($data['accounting']->contains('href', route('documents.show', $unapprovedDocument)));
        $this->assertFalse($data['sales']->contains('label', __('Invoice').' #'.$unapprovedInvoice->number));
        $this->assertSame('documentable', $data['accounting']->first()['typeKey']);
        $this->assertSame(__('Automatic document'), $data['accounting']->first()['type']);
        $this->assertSame(route('invoices.show', $invoice), $data['accounting']->first()['typeHref']);
        $this->assertTrue($data['accounting']->contains('typeKey', 'manual_document'));
        $this->assertSame('sell', $data['sales']->first()['typeKey']);
        $this->assertSame(route('invoices.show', $invoice), $data['sales']->first()['href']);
    }

    public function test_side_desk_shows_the_six_latest_eligible_records_for_a_sales_user(): void
    {
        $invoices = collect(range(1, 12))->map(fn (int $day) => $this->makeInvoice(
            jalali_to_gregorian(1405, 2, $day, '-'),
            InvoiceType::SELL,
            InvoiceStatus::APPROVED,
        ));
        $unapproved = $this->makeInvoice(jalali_to_gregorian(1405, 2, 13, '-'), InvoiceType::SELL, InvoiceStatus::UNAPPROVED);
        $document = $this->makeDocument(jalali_to_gregorian(1405, 2, 13, '-'));
        $document->update(['approved_at' => $document->date]);

        $this->signInWith(['ai.use', 'invoices.index']);
        $invoiceLink = fn (Invoice $invoice) => 'href="'.route('invoices.show', $invoice).'"';
        $response = $this->get(route('home'))->assertOk()
            ->assertSeeInOrder($invoices->reverse()->take(6)->map($invoiceLink)->all(), false)
            ->assertDontSee($invoiceLink($invoices[5]), false)
            ->assertDontSee($invoiceLink($unapproved), false)
            ->assertDontSee('href="'.route('documents.show', $document).'"', false);

        $this->assertSame(6, substr_count($response->getContent(), 'data-side-activity'));
    }

    public function test_seller_sees_only_role_specific_quick_links(): void
    {
        $this->signInWith(['home.summary', 'invoices.index', 'invoices.create', 'customers.create', 'crm.dashboard', 'ancillary-costs.index']);

        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertViewHas('canFinancial', false)
            ->assertViewHas('canSales', true)
            ->assertViewHas('canInventory', false)
            ->assertViewHas('homeVariant', 'sales')
            ->assertSee('data-home-variant="sales"', false)
            ->assertSee('data-home-area="sell-invoices-link"', false)
            ->assertSee('data-home-area="buy-invoices-link"', false)
            ->assertSee('data-home-area="create-sell-invoice-link"', false)
            ->assertSee('data-home-area="create-customer-link"', false)
            ->assertSee('data-home-area="crm-dashboard"', false)
            ->assertSee('data-home-area="ancillary-costs"', false)
            ->assertSee(route('invoices.index', ['invoice_type' => 'buy']), false)
            ->assertSee('data-home-ai-assistant', false)
            ->assertSee('data-operational-card="draft-invoices"', false)
            ->assertDontSee('data-operational-card="low-stock-products"', false)
            ->assertDontSee('data-private-metric=', false)
            ->assertDontSee('data-home-area="accounting"', false)
            ->assertDontSee('data-home-area="sales"', false)
            ->assertDontSee('data-home-area="inventory"', false)
            ->assertDontSee('data-home-area="crm"', false)
            ->assertDontSee('data-home-area="employee"', false);
    }

    public function test_warehousekeeper_does_not_receive_sales_content_from_product_access(): void
    {
        $this->signInWith(['home.summary', 'products.index', 'products.create', 'products.report', 'products.import', 'products.export', 'warehouse.dashboard']);

        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertViewHas('canSales', false)
            ->assertViewHas('canInventory', true)
            ->assertViewHas('homeVariant', 'inventory')
            ->assertSee('data-home-variant="inventory"', false)
            ->assertSee('data-home-area="create-product-link"', false)
            ->assertSee('data-home-area="warehouse-dashboard"', false)
            ->assertSee('data-home-area="inventory-report"', false)
            ->assertSee('data-home-area="import-products-link"', false)
            ->assertSee('data-home-area="export-products-link"', false)
            ->assertSee('data-home-ai-assistant', false)
            ->assertSee('data-operational-card="low-stock-products"', false)
            ->assertDontSee('data-operational-card="draft-invoices"', false)
            ->assertDontSee('data-private-metric=', false)
            ->assertDontSee('data-home-area="inventory"', false)
            ->assertDontSee('data-home-area="sales"', false);
    }

    public function test_services_only_user_receives_service_quick_links(): void
    {
        $this->signInWith(['services.index', 'services.create']);

        $this->get(route('home'))->assertOk()
            ->assertViewHas('homeVariant', 'services')
            ->assertSee('data-home-area="create-service-link"', false)
            ->assertDontSee('data-home-area="services"', false);
    }

    public function test_company_overview_does_not_expose_sales_from_product_access(): void
    {
        $this->signInWith(['reports.company-overview', 'products.index']);

        $this->get(route('reports.company-overview'))->assertOk()
            ->assertViewHas('canSales', false)
            ->assertViewHas('canInventory', true)
            ->assertViewMissing('monthlySellAmount')
            ->assertViewMissing('sellAmountPerProducts')
            ->assertViewMissing('totalBuyAmount')
            ->assertSee(route('reports.company-overview'), false);
    }

    public function test_company_overview_demo_action_uses_registered_route(): void
    {
        config(['app.debug' => true, 'app.env' => 'testing']);
        $this->signInWith(['reports.company-overview', 'reports.company-overview.seed-demo-data', 'reports.company-overview.refresh-database', 'products.index']);

        $this->get(route('reports.company-overview'))->assertOk()
            ->assertSee(route('reports.company-overview.seed-demo-data'), false)
            ->assertSee(route('reports.company-overview.refresh-database'), false)
            ->assertSee(__('Do you want to refresh your database?'))
            ->assertSee(__('Are you sure you want to refresh the database? This will delete all current tables and data and rebuild the database with demo data.'));
    }

    public function test_database_refresh_uses_the_original_migration_and_seed_command(): void
    {
        config(['app.debug' => true, 'app.env' => 'testing']);
        $this->signInWith(['reports.company-overview.refresh-database']);
        Artisan::shouldReceive('call')->once()->with('migrate:fresh', ['--seed' => true])->andReturn(0);

        $this->post(route('reports.company-overview.refresh-database'))
            ->assertRedirect(route('home'))
            ->assertSessionHas('success', __('Refresh database completed successfully.'));
    }

    public function test_database_refresh_reports_command_failure(): void
    {
        config(['app.debug' => true, 'app.env' => 'testing']);
        $this->signInWith(['reports.company-overview.refresh-database']);
        Artisan::shouldReceive('call')->once()->with('migrate:fresh', ['--seed' => true])
            ->andThrow(new \RuntimeException('Refresh failed'));

        $this->post(route('reports.company-overview.refresh-database'))
            ->assertRedirect(route('home'))
            ->assertSessionHas('error', __('An error occurred while refreshing the database.'));
    }

    public function test_database_refresh_is_unavailable_outside_debug_or_in_production(): void
    {
        $this->signInWith(['reports.company-overview.refresh-database']);
        Artisan::shouldReceive('call')->never();

        foreach ([[false, 'testing'], [true, 'production']] as [$debug, $environment]) {
            config(['app.debug' => $debug, 'app.env' => $environment]);

            $this->post(route('reports.company-overview.refresh-database'))->assertNotFound();
        }
    }

    public function test_demo_seeding_uses_the_existing_seeder_for_the_active_fiscal_year(): void
    {
        config(['app.debug' => true, 'app.env' => 'testing']);
        $this->signInWith(['reports.company-overview.seed-demo-data']);
        $this->mock(DemoSeeder::class)->shouldReceive('run')->once()->with($this->fiscalYearId);

        $this->post(route('reports.company-overview.seed-demo-data'))
            ->assertRedirect(route('home'))
            ->assertSessionHas('success', __('Demo data has been added to the database.'));
    }

    public function test_company_overview_applies_profit_and_loss_date_filters(): void
    {
        $this->signInWith(['reports.company-overview', 'documents.show']);
        $incomeSubject = Subject::create([
            'code' => '900',
            'name' => 'Filtered income',
            'parent_id' => null,
            'fiscal_year_id' => $this->fiscalYearId,
            'type' => SubjectType::CREDITOR,
            'is_permanent' => false,
        ]);

        foreach ([2 => 700, 3 => 1900] as $month => $value) {
            $document = $this->makeDocument(jalali_to_gregorian(1405, $month, 1, '-'));
            Transaction::create([
                'value' => $value,
                'subject_id' => $incomeSubject->id,
                'document_id' => $document->id,
                'user_id' => $this->user->id,
                'desc' => 'filtered income',
            ]);
        }

        $this->get(route('reports.company-overview', [
            'start_date' => '1405/02/01',
            'end_date' => '1405/02/29',
        ]))->assertOk()
            ->assertViewHas('profit', 700.0)
            ->assertSeeInOrder(['data-profit-card', 'data-profit-metric', 'name="start_date"'], false)
            ->assertSee('name="start_date"', false)
            ->assertSee('value="1405/02/01"', false)
            ->assertSee('name="end_date"', false)
            ->assertSee('value="1405/02/29"', false);
    }

    public function test_company_overview_defaults_missing_profit_dates_to_the_fiscal_year(): void
    {
        $this->signInWith(['reports.company-overview', 'documents.show']);
        $incomeSubject = Subject::create([
            'code' => '901',
            'name' => 'Fiscal year income',
            'parent_id' => null,
            'fiscal_year_id' => $this->fiscalYearId,
            'type' => SubjectType::CREDITOR,
            'is_permanent' => false,
        ]);
        $fiscalYear = FiscalYear::findOrFail($this->fiscalYearId);
        [$fiscalStart, $fiscalEnd] = $fiscalYear->range();

        foreach ([
            [$fiscalStart->copy()->subDay()->toDateString(), 100],
            [$fiscalStart->copy()->addDay()->toDateString(), 700],
            [$fiscalEnd->copy()->addDay()->toDateString(), 1900],
        ] as [$date, $value]) {
            $document = $this->makeDocument($date);
            Transaction::create([
                'value' => $value,
                'subject_id' => $incomeSubject->id,
                'document_id' => $document->id,
                'user_id' => $this->user->id,
                'desc' => 'fiscal year income',
            ]);
        }

        foreach ([
            [],
            ['start_date' => convertToJalali($fiscalStart, true)],
            ['end_date' => convertToJalali($fiscalEnd, true)],
        ] as $filters) {
            $this->get(route('reports.company-overview', $filters))->assertOk()
                ->assertViewHas('profit', 700.0)
                ->assertSee('value="'.convertToJalali($fiscalStart, true).'"', false)
                ->assertSee('value="'.convertToJalali($fiscalEnd, true).'"', false);
        }
    }

    public function test_company_overview_rejects_an_inverted_profit_interval(): void
    {
        $this->signInWith(['reports.company-overview', 'documents.show']);

        $this->get(route('reports.company-overview', [
            'start_date' => '1405/03/01',
            'end_date' => '1405/02/01',
        ]))->assertSessionHasErrors('end_date');
    }

    public function test_accounting_user_does_not_see_removed_catalog_cards(): void
    {
        $this->signInWith(['home.summary', 'documents.show', 'documents.index', 'reports.ledger', 'bank-accounts.index', 'invoices.index', 'products.index']);

        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertViewHas('homeVariant', 'accounting')
            ->assertSee('data-home-variant="accounting"', false)
            ->assertDontSee('data-home-area="accounting"', false)
            ->assertDontSee('data-home-area="sales"', false)
            ->assertDontSee('data-home-area="inventory"', false)
            ->assertDontSee('data-home-area="services"', false)
            ->assertDontSee('data-home-area="crm"', false)
            ->assertSee('data-home-ai-assistant', false)
            ->assertSee('data-operational-card="unapproved-documents"', false)
            ->assertSee('data-operational-card="draft-invoices"', false)
            ->assertSee('data-operational-card="low-stock-products"', false)
            ->assertSee(route('documents.index', ['status' => 'unapproved']), false)
            ->assertSee(route('products.index', ['need_order' => 1]), false)
            ->assertDontSee('data-private-metric=', false);
    }

    public function test_mixed_business_permissions_are_combined_but_personal_portal_is_hidden(): void
    {
        $this->signInWith(['home.summary', 'invoices.index', 'products.index', 'employee-portal.dashboard']);

        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertViewHas('canSeePersonalPortal', false)
            ->assertViewHas('homeVariant', 'operations')
            ->assertSee('data-home-variant="operations"', false)
            ->assertSee('data-home-area="sell-invoices-link"', false)
            ->assertSee('data-home-area="buy-invoices-link"', false)
            ->assertSee('data-home-area="employee-overview"', false)
            ->assertDontSee('data-home-area="create-sell-invoice-link"', false)
            ->assertDontSee('data-home-area="create-product-link"', false)
            ->assertDontSee('data-home-area="employee-attendance"', false)
            ->assertDontSee('data-home-area="sales"', false)
            ->assertDontSee('data-home-area="inventory"', false);
    }

    public function test_legacy_platform_permission_uses_the_normal_workspace_variant(): void
    {
        $this->signInWith(['access-super-admin-panel', 'customers.index']);

        $this->get(route('home'))->assertOk()
            ->assertViewHas('homeVariant', 'crm')
            ->assertSee('data-home-variant="crm"', false)
            ->assertDontSee('href="'.url('/management').'"', false);
    }

    public function test_company_administrator_gets_the_administration_variant(): void
    {
        $this->signInWith(['documents.show', 'configs.index']);

        $this->get(route('home'))->assertOk()
            ->assertViewHas('homeVariant', 'admin')
            ->assertSee('data-home-variant="admin"', false);
    }

    public function test_employee_only_user_gets_the_employee_variant(): void
    {
        $user = $this->signInWith([
            'home.summary',
            'employee-portal.dashboard',
            'employee-portal.employee.show',
            'employee-portal.attendance-logs',
            'employee-portal.monthly-attendances',
            'employee-portal.payrolls',
            'employee-portal.personnel-requests.index',
        ]);
        Employee::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'user_id' => $user->id]);

        $this->get(route('home'))->assertOk()
            ->assertViewHas('homeVariant', 'employee')
            ->assertSee('data-home-variant="employee"', false)
            ->assertSee('data-home-area="employee-overview"', false)
            ->assertSee('data-home-area="employee-profile"', false)
            ->assertSee('data-home-area="employee-attendance"', false)
            ->assertSee('data-home-area="employee-monthly-attendance"', false)
            ->assertSee('data-home-area="employee-payroll"', false)
            ->assertSee('data-home-area="employee-requests"', false)
            ->assertSee('data-home-ai-assistant', false)
            ->assertDontSee('data-private-metric=', false)
            ->assertDontSee('data-home-area="employee"', false);
    }

    public function test_initial_home_request_does_not_expose_private_metric_values(): void
    {
        $this->signInWith(['home.summary', 'documents.show', 'invoices.index', 'products.index']);
        $privateAmount = 987654321;
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 1, '-'), InvoiceType::SELL, amount: $privateAmount);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-home-ai-assistant', false)
            ->assertDontSee('data-private-metric=', false)
            ->assertDontSee(formatNumber($privateAmount), false);
    }

    public function test_each_private_summary_metric_is_fetched_independently(): void
    {
        $this->signInWith(['home.summary', 'documents.show', 'invoices.index', 'products.index']);

        $incomeSubject = Subject::create([
            'code' => '900',
            'name' => 'Dashboard income',
            'parent_id' => null,
            'fiscal_year_id' => $this->fiscalYearId,
            'type' => SubjectType::CREDITOR,
            'is_permanent' => false,
        ]);
        $costSubject = Subject::create([
            'code' => '901',
            'name' => 'Dashboard cost',
            'parent_id' => null,
            'fiscal_year_id' => $this->fiscalYearId,
            'type' => SubjectType::DEBTOR,
            'is_permanent' => false,
        ]);
        $profitDocument = $this->makeDocument(jalali_to_gregorian(1405, 2, 1, '-'));
        Transaction::create([
            'value' => 1700,
            'subject_id' => $incomeSubject->id,
            'document_id' => $profitDocument->id,
            'user_id' => $this->user->id,
            'desc' => 'dashboard income',
        ]);
        Transaction::create([
            'value' => -450,
            'subject_id' => $costSubject->id,
            'document_id' => $profitDocument->id,
            'user_id' => $this->user->id,
            'desc' => 'dashboard cost',
        ]);

        $this->makeInvoice(jalali_to_gregorian(1405, 2, 2, '-'), InvoiceType::SELL, amount: 2500.5);
        $this->makeInvoice(jalali_to_gregorian(1405, 2, 3, '-'), InvoiceType::BUY, amount: 1750);

        $productA = $this->makeProduct();
        $productA->update(['quantity' => 2, 'average_cost' => 100, 'selling_price' => 160]);
        $productB = $this->makeProduct();
        $productB->update(['quantity' => 3, 'average_cost' => 300, 'selling_price' => 440]);

        $inventoryDocument = $this->makeDocument(jalali_to_gregorian(1405, 2, 4, '-'));
        Transaction::create([
            'value' => 3750,
            'subject_id' => $productA->inventory_subject_id,
            'document_id' => $inventoryDocument->id,
            'user_id' => $this->user->id,
            'desc' => 'dashboard inventory value',
        ]);

        $this->getJson(route('home.summary', ['metric' => 'profit']))->assertOk()->assertExactJson([
            'metric' => 'profit',
            'formattedValue' => formatNumber(1250),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'sales']))->assertOk()->assertExactJson([
            'metric' => 'sales',
            'formattedValue' => formatNumber(2500.5),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'inventory']))->assertOk()->assertExactJson([
            'metric' => 'inventory',
            'formattedValue' => formatNumber(3750),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'expenses']))->assertOk()->assertExactJson([
            'metric' => 'expenses',
            'formattedValue' => formatNumber(450),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'purchases']))->assertOk()->assertExactJson([
            'metric' => 'purchases',
            'formattedValue' => formatNumber(1750),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'average_sales']))->assertOk()->assertExactJson([
            'metric' => 'average_sales',
            'formattedValue' => formatNumber(2500.5),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'average_purchases']))->assertOk()->assertExactJson([
            'metric' => 'average_purchases',
            'formattedValue' => formatNumber(1750),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'inventory_retail']))->assertOk()->assertExactJson([
            'metric' => 'inventory_retail',
            'formattedValue' => formatNumber(1640),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'inventory_average_cost']))->assertOk()->assertExactJson([
            'metric' => 'inventory_average_cost',
            'formattedValue' => formatNumber(200),
            'unit' => __('Rial'),
        ]);

        $this->getJson(route('home.summary', ['metric' => 'inventory_average_price']))->assertOk()->assertExactJson([
            'metric' => 'inventory_average_price',
            'formattedValue' => formatNumber(300),
            'unit' => __('Rial'),
        ]);
    }

    public function test_employee_private_payroll_metrics_are_fetched_independently(): void
    {
        $user = $this->signInWith(['home.summary', 'employee-portal.dashboard']);
        $employee = Employee::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'user_id' => $user->id]);
        Payroll::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'employee_id' => $employee->id,
            'year' => 1405,
            'month' => 2,
            'net_payment' => 700,
            'total_earnings' => 1000,
            'total_deductions' => 300,
            'income_tax_amount' => 100,
        ]);

        foreach ([
            'employee_net_payment' => 700,
            'employee_earnings' => 1000,
            'employee_deductions' => 300,
            'employee_tax' => 100,
        ] as $metric => $value) {
            $this->getJson(route('home.summary', ['metric' => $metric]))->assertOk()->assertExactJson([
                'metric' => $metric,
                'formattedValue' => formatNumber($value),
                'unit' => __('Rial'),
            ]);
        }
    }

    public function test_metric_specific_permission_is_enforced(): void
    {
        $this->signInWith(['home.summary', 'invoices.index']);

        $this->getJson(route('home.summary', ['metric' => 'profit']))->assertForbidden();
    }

    public function test_unknown_private_summary_metric_returns_not_found(): void
    {
        $this->signInWith(['home.summary', 'invoices.index']);

        $this->getJson(route('home.summary', ['metric' => 'unknown']))->assertStatus(422)->assertJsonValidationErrors(['metric']);
    }

    private function signInWith(array $permissions): User
    {
        $user = User::factory()->create();
        FiscalYear::find($this->fiscalYearId)->users()->attach($user);

        $permissionModels = collect(['home', 'ai.use', ...$permissions])->unique()->map(fn (string $name) => Permission::firstOrCreate(['name' => $name]));

        $user->givePermissionTo($permissionModels);
        $this->actingAs($user);

        return $user;
    }

    private function service(): HomeService
    {
        return new HomeService(new SubjectService);
    }

    private function makeProduct(): Product
    {
        $group = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);

        return Product::factory()->withGroup($group)->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    private function makeInvoice(
        string $date,
        InvoiceType $type = InvoiceType::BUY,
        InvoiceStatus $status = InvoiceStatus::APPROVED,
        float $amount = 100,
    ): Invoice {
        return Invoice::create([
            'number' => Invoice::withoutGlobalScopes()->max('number') + 1,
            'date' => $date,
            'invoice_type' => $type,
            'status' => $status,
            'customer_id' => $this->customer->id,
            'creator_id' => $this->user->id,
            'subtraction' => 0,
            'vat' => 0,
            'amount' => $amount,
            'title' => 'test',
        ]);
    }

    private function makeDocument(string $date): Document
    {
        return Document::create([
            'number' => Document::withoutGlobalScopes()->max('number') + 1,
            'date' => $date,
            'creator_id' => $this->user->id,
            'title' => 'test',
            'fiscal_year_id' => $this->fiscalYearId,
        ]);
    }
}
