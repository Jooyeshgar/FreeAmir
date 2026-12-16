<?php

namespace Tests\Feature;

use App\Enums\InventoryAdjustment as AdjustmentOption;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Services\DocumentService;
use App\Services\FiscalYearService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\WarehouseDashboardService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventoryAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year;

    private User $user;

    private Product $product;

    private Subject $expense;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 12, 13)->setTime(12, 0));
        $this->year = FiscalYear::factory()->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->year);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'inventory-adjustments.*', 'guard_name' => 'web']));
        $this->actingAs($this->user)->withCookie('active-fiscal-year-id', $this->year->id);
        config(['active-fiscal-year-id' => $this->year->id]);

        $this->warehouse = Warehouse::create(['name' => 'Main', 'code' => 'MAIN']);
        $this->product = Product::factory()->withGroup()->withSubjects()->create();
        $this->expense = Subject::factory()->create(['type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $opening = $this->purchase('2026-12-10', 5, 100);
        (new InvoiceService)->changeInvoiceStatus($opening, 'approved');
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(100, $this->product->average_cost);
    }

    public function test_empty_adjustment_index_shows_the_centered_message_and_guide(): void
    {
        $this->get(route('inventory-adjustments.index'))
            ->assertOk()
            ->assertSee('<td colspan="9" class="px-4 py-6 text-center text-base-content/50">', false)
            ->assertSee(__('No inventory adjustments found.'))
            ->assertSee('warehouse/inventory-adjustments/inventory-adjustments');
    }

    public function test_adjustment_index_displays_invoice_numbers_and_statuses(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.bookmark'), Permission::findOrCreate('invoices.sort-numbers'));
        $approved = $this->createDraft();
        $this->post(route('inventory-adjustments.approve', $approved), ['confirm' => 1])->assertSessionHasNoErrors();
        $draft = $this->createDraft();

        $this->get(route('inventory-adjustments.index'))
            ->assertOk()
            ->assertSee(__('Invoice Number'))
            ->assertSee(route('invoices.bookmark', $draft->invoice))
            ->assertSee(route('invoices.sort-numbers'))
            ->assertSee('target="_blank" rel="noopener">'.__('Show'), false)
            ->assertSee(route('inventory-adjustments.edit', $draft))
            ->assertSee(route('inventory-adjustments.approve', $draft))
            ->assertSee(route('inventory-adjustments.unapprove', $approved))
            ->assertDontSee(route('inventory-adjustments.edit', $approved))
            ->assertSee('data-tip="'.__('Unapprove the invoice first to edit').'"', false)
            ->assertSee('data-tip="'.__('Unapprove the invoice first to delete').'"', false)
            ->assertSeeInOrder([
                route('inventory-adjustments.show', $draft),
                formatDocumentNumber($draft->invoice->number),
                __('Draft'),
                route('inventory-adjustments.show', $approved),
                formatDocumentNumber($approved->invoice->number),
                InvoiceStatus::APPROVED->label(),
            ]);
    }

    public function test_adjustment_approval_warnings_are_shown_on_list_and_details(): void
    {
        $this->purchase('2026-12-11', 1, 100);
        $draft = $this->createDraft();

        foreach ([route('inventory-adjustments.index'), route('inventory-adjustments.show', $draft)] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-tip="'.__('Warnings').':', false)
                ->assertSee(route('inventory-adjustments.approve', $draft))
                ->assertSee('name="confirm" value="1"', false);
        }

        $this->post(route('inventory-adjustments.approve', $draft))->assertRedirect(route('inventory-adjustments.show', $draft));
        $this->assertSame(InvoiceStatus::PENDING, $draft->invoice->refresh()->status);
    }

    public function test_adjustment_actions_explain_closed_year_and_purchase_only_controls(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.transfer'), Permission::findOrCreate('invoices.sort-numbers'));
        $this->user->fiscalYears()->attach(FiscalYear::factory()->create(['year' => 1404]));
        $draft = $this->createDraft();
        $this->year->update(['closed_at' => now()]);

        $this->get(route('inventory-adjustments.index'))->assertOk()
            ->assertSee(__('Sort invoice numbers'))
            ->assertDontSee(route('invoices.sort-numbers'))
            ->assertDontSee(route('inventory-adjustments.approve', $draft))
            ->assertSee('data-tip="'.__('This fiscal year is already closed.').'"', false);

        $this->get(route('inventory-adjustments.show', $draft))->assertOk()
            ->assertSee('data-tip="'.__('This fiscal year is already closed.').'"', false)
            ->assertSee('data-tip="'.__('Fiscal year transfer is unavailable for inventory adjustments.').'"', false)
            ->assertDontSee(route('inventory-adjustments.edit', $draft));
    }

    public function test_jalali_invoice_dates_are_saved_and_filter_the_index_inclusively(): void
    {
        app()->setLocale('fa');
        $date = formatDate('2026-12-11');
        $editedDate = formatDate('2026-12-12');
        $this->get(route('inventory-adjustments.create'))->assertOk()
            ->assertSee('name="date" value="'.toEnglish(formatDate(now())).'"', false)
            ->assertSee('role="table" aria-label="'.__('Items').'"', false)
            ->assertSee('role="columnheader">'.__('Quantity').'</div>', false)
            ->assertSee('@scroll.window.capture="positionDropdown()"', false)
            ->assertSee('aria-label="'.__('Unit Cost').'" readonly', false)
            ->assertSee('aria-label="'.__('Total').'" readonly', false);

        $draft = $this->createDraft(['date' => $date]);
        $this->assertSame('2026-12-11', $draft->invoice->date->toDateString());
        $this->get(route('inventory-adjustments.edit', $draft))->assertOk()
            ->assertSee('name="date" value="'.toEnglish($date).'"', false);

        $updateUrl = route('inventory-adjustments.update', $draft);
        $this->put($updateUrl, $this->draftData(['date' => '۱۴۰۵/۱۲/۳۲']))->assertSessionHasErrors('date');
        $this->put($updateUrl, $this->draftData(['date' => formatDate('2025-12-12')]))->assertSessionHasErrors('date');
        $this->put($updateUrl, $this->draftData([
            'date' => toEnglish($editedDate),
            'quantity' => '۱.۲۵',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('2026-12-12', $draft->invoice->fresh()->date->toDateString());
        $this->assertEquals(1.25, $draft->refresh()->quantity);
        $earlier = $this->createDraft(['date' => $date]);
        $later = $this->createDraft();

        $this->get(route('inventory-adjustments.index', ['start_date' => $editedDate, 'end_date' => $editedDate, 'status' => 'pending']))
            ->assertOk()
            ->assertSee(route('inventory-adjustments.show', $draft))
            ->assertDontSee(route('inventory-adjustments.show', $earlier))
            ->assertDontSee(route('inventory-adjustments.show', $later));
    }

    public function test_warehouses_index_links_to_adjustments_when_permitted(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.index'));
        $this->get(route('warehouses.index'))->assertOk()->assertSee(route('inventory-adjustments.index'));

        $this->user->revokePermissionTo('inventory-adjustments.*');
        $this->get(route('warehouses.index'))->assertOk()->assertDontSee(route('inventory-adjustments.index'));
    }

    public function test_english_forms_use_gregorian_dates(): void
    {
        app()->setLocale('en');
        $date = '2026-12-11';
        $draft = $this->createDraft(['date' => $date]);

        $this->withSession(['locale' => 'en'])->get(route('inventory-adjustments.edit', $draft))
            ->assertOk()->assertSee('type="date" name="date"', false)->assertSee('value="'.$date.'"', false);
        $this->withSession(['locale' => 'en'])->get(route('inventory-adjustments.index', ['start_date' => $date, 'end_date' => $date]))
            ->assertOk()->assertSee('type="date" name="start_date"', false)->assertSee('type="date" name="end_date"', false)
            ->assertSee(route('inventory-adjustments.show', $draft));
    }

    public function test_adjustment_deletion_requires_unapproval_and_removes_lines_and_attachment(): void
    {
        Storage::fake('local');
        $draft = $this->createDraft(['attachment' => UploadedFile::fake()->create('minutes.pdf', 5, 'application/pdf')]);
        $invoice = $draft->invoice;
        $item = $invoice->items()->sole();
        $path = $draft->attachment_path;
        $url = route('inventory-adjustments.destroy', $draft);

        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasErrors('invoice');
        $this->assertModelExists($draft);
        Storage::disk('local')->assertExists($path);
        $this->assertEquals(3, $this->stock()->quantity);

        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasNoErrors();
        $this->delete($url)->assertRedirect(route('inventory-adjustments.index'));
        $this->assertModelMissing($draft);
        $this->assertModelMissing($item);
        $this->assertModelMissing($invoice);
        Storage::disk('local')->assertMissing($path);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_adjustment_rejects_regular_and_cheque_payments(): void
    {
        $draft = $this->createDraft();
        $invoice = $draft->invoice;
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $this->user->givePermissionTo(Permission::findOrCreate('payments.*'));
        $error = [__('Inventory adjustments cannot have payments.')];

        $this->post(route('payments.store', $invoice), ['amount' => 1, 'subject_id' => $this->expense->id])
            ->assertSessionHas('error', $error);
        $this->post(route('payments.store-cheque', $invoice))->assertSessionHas('error', $error);

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('cheques', 0);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
    }

    public function test_expense_picker_limits_initial_options_and_restores_a_remote_selection(): void
    {
        for ($i = 0; $i < 15; $i++) {
            Subject::factory()->create(['is_permanent' => false]);
        }
        $remote = Subject::factory()->create(['name' => 'Remote loss account', 'is_permanent' => false]);

        $this->get(route('inventory-adjustments.create'))
            ->assertOk()
            ->assertViewHas('expenseSubjectTree', fn (array $tree) => ! in_array($remote->id, array_column($tree, 'id'), true))
            ->assertSee(route('inventory-adjustments.search-expense-subjects'))
            ->assertSee('makeSelectBox(options)', false)
            ->assertSee('makeSubjectSelect(options)', false);

        $this->withSession(['_old_input' => ['expense_subject_id' => (string) $remote->id]])
            ->get(route('inventory-adjustments.create'))
            ->assertOk()
            ->assertViewHas('selectedExpenseSubject', fn (Subject $subject) => $subject->is($remote))
            ->assertViewHas('expenseSubjectTree', fn (array $tree) => in_array($remote->id, array_column($tree, 'id'), true));
    }

    public function test_remote_expense_search_returns_grouped_eligible_accounts_for_the_active_year(): void
    {
        $parent = Subject::factory()->create(['name' => 'Remote loss heading', 'is_permanent' => false]);
        $leaf = Subject::factory()->withParent($parent)->create(['name' => 'Remote loss account']);
        Subject::factory()->withParent($parent)->create(['name' => 'Unmatched expense']);
        Subject::factory()->create(['name' => 'Remote loss creditor', 'type' => SubjectType::CREDITOR, 'is_permanent' => false]);
        Subject::factory()->create(['name' => 'Remote loss permanent', 'is_permanent' => true]);
        Subject::factory()->create([
            'name' => 'Remote loss other year',
            'fiscal_year_id' => FiscalYear::factory()->create()->id,
            'is_permanent' => false,
        ]);
        $url = route('inventory-adjustments.search-expense-subjects', ['q' => 'Remote loss']);
        $this->user->revokePermissionTo('inventory-adjustments.*');
        $this->getJson($url)->assertForbidden();

        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'inventory-adjustments.create', 'guard_name' => 'web']));
        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $parent->id)
            ->assertJsonCount(1, '0.children')
            ->assertJsonPath('0.children.0.id', $leaf->id)
            ->assertJsonPath('0.children.0.code', $leaf->code);
    }

    public function test_loss_posts_once_using_the_saved_cost_and_appears_in_reports(): void
    {
        Storage::fake('local');
        $this->get(route('inventory-adjustments.create', ['product_id' => $this->product->id]))
            ->assertOk()->assertSee(__('Inventory Adjustment'));

        $draft = $this->createDraft(['attachment' => UploadedFile::fake()->createWithContent('minutes.pdf', '%PDF-1.7')]);

        $this->assertNull($draft->approved_at);
        $this->assertNull($draft->document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEmpty(app(WarehouseDashboardService::class)->report()['adjustments']);
        $this->get(route('inventory-adjustments.attachment', $draft))->assertDownload('minutes.pdf');

        $this->post(route('inventory-adjustments.approve', $draft))->assertRedirect(route('inventory-adjustments.show', $draft));
        $this->post(route('inventory-adjustments.approve', $draft))->assertRedirect(route('inventory-adjustments.show', $draft));
        $draft->refresh();

        $this->assertSame(AdjustmentOption::DEFECTIVE, $draft->reason);
        $this->assertEquals(3, $this->product->refresh()->quantity);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(100, $this->product->average_cost);
        $this->assertEquals(100, $draft->unit_cost);
        $this->assertEquals('2026-12-13', $draft->approved_at->toDateString());
        $this->assertEquals('2026-12-13', $draft->document->date->toDateString());
        $this->assertNotNull($draft->document->approved_at);
        $this->assertEquals(-200, $draft->document->transactions()->where('subject_id', $this->expense->id)->sole()->value);
        $this->assertEquals(200, $draft->document->transactions()->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertEquals(0, $draft->document->transactions()->sum('value'));
        $this->assertSame(1, Document::where('documentable_type', InventoryAdjustment::class)->count());

        $report = app(WarehouseDashboardService::class)->report();
        $row = $report['rows']->sole();
        $this->assertEquals([2, 3, 300], [$row['outbound'], $row['stock'], $row['inventory_account']]);
        $this->assertTrue($report['adjustments']->sole()->is($draft));

        $this->get(route('inventory-adjustments.show', $draft))->assertOk()->assertSee('minutes.pdf');
        $movement = $this->movements($this->warehouse)->sole();
        $this->assertSame('inventory_adjustment', $movement['type_code']);
        $this->assertEquals([5, 3, 200], [$movement['stock_before'], $movement['stock_after'], $movement['amount']]);

        $this->assertEquals(3, ProductService::recalculateQuantity($this->product));
        $this->assertEquals(3, $this->stock()->quantity);

        $this->travel(1)->hours();
        $purchase = $this->purchase('2026-12-13', 2, 200);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $this->assertEquals(140, $this->product->refresh()->average_cost);
        $this->assertEquals(5, ProductService::recalculateQuantity($this->product));
        $this->assertEquals(3, $purchase->items()->sole()->quantity_at);
    }

    #[TestWith(['2026-12-12'], 'loss on the previous day')]
    #[TestWith(['2026-12-13'], 'loss on the same day')]
    public function test_loss_reconciles_warehouse_value_and_inventory_account_when_averages_differ(string $lossDate): void
    {
        $otherWarehouse = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $purchase = $this->purchase('2026-12-11', 5, 200, warehouse: $otherWarehouse);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $this->assertEquals(150, $this->product->refresh()->average_cost);
        $draft = $this->createDraft(['date' => formatDate($lossDate)]);
        $this->assertSame($lossDate, $draft->invoice->date->toDateString());
        $this->assertEquals(100, $draft->invoice->items()->sole()->unit_price);

        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(100, $draft->refresh()->unit_cost);
        $this->assertEquals(200, $draft->document->transactions()->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertWarehouseAndLedgerValue(1300, $otherWarehouse);
        $this->assertEquals(162.50, $this->product->refresh()->average_cost);

        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertWarehouseAndLedgerValue(1500, $otherWarehouse);
        $this->assertEquals(150, $this->product->refresh()->average_cost);

        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $purchase = $this->purchase('2026-12-13', 2, 200, warehouse: $otherWarehouse);
        $invoices = new InvoiceService;
        $invoices->changeInvoiceStatus($purchase, 'approved');
        $this->assertEquals(170, $this->product->refresh()->average_cost);
        $this->assertEquals(170, $purchase->items()->sole()->cog_after);
        $this->assertWarehouseAndLedgerValue(1700, $otherWarehouse);

        $nextPurchase = $this->purchase('2026-12-13', 2, 200, warehouse: $otherWarehouse);
        $invoices->changeInvoiceStatus($nextPurchase, 'approved');
        $this->assertEquals(175, $this->product->refresh()->average_cost);
        $invoices->changeInvoiceStatus($nextPurchase, 'unapproved');
        $this->assertEquals(170, $this->product->refresh()->average_cost);

        $invoices->changeInvoiceStatus($purchase, 'unapproved');
        $this->assertEquals(162.50, $this->product->refresh()->average_cost);
        $this->assertWarehouseAndLedgerValue(1300, $otherWarehouse);
    }

    public function test_dashboard_and_report_apply_approved_loss_on_its_invoice_date(): void
    {
        $this->product->update(['quantity_warning' => 3]);
        $draft = $this->createDraft(['date' => formatDate(now()->addDays(2))]);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(3, $this->stock()->quantity);
        $dashboard = app(WarehouseDashboardService::class);
        $before = $dashboard->dashboard(['period' => 'month'])['summary'];
        $this->assertEquals([5, 500], [$before['total_stock_quantity'], $before['total_inventory_value']]);
        $reportBefore = $dashboard->report(['min_quantity' => 5]);
        $row = $reportBefore['rows']->sole();
        $this->assertEquals([5, 5, 0, 500], [$row['stock'], $row['warehouse_'.$this->warehouse->id], $row['outbound'], $row['inventory_account']]);
        $this->assertEmpty($reportBefore['adjustments']);
        $this->assertEmpty($dashboard->report(['need_order' => true])['rows']);

        $this->travel(2)->days();
        $onDate = $dashboard->dashboard(['period' => 'month'])['summary'];
        $this->assertEquals([3, 300], [$onDate['total_stock_quantity'], $onDate['total_inventory_value']]);
        $reportOnDate = $dashboard->report(['need_order' => true]);
        $row = $reportOnDate['rows']->sole();
        $this->assertEquals([3, 3, 2, 300], [$row['stock'], $row['warehouse_'.$this->warehouse->id], $row['outbound'], $row['inventory_account']]);
        $this->assertTrue($reportOnDate['adjustments']->sole()->is($draft));
        $this->assertEmpty($dashboard->report(['min_quantity' => 5])['rows']);
    }

    public function test_warehouse_report_applies_both_sides_of_a_future_damaged_transfer_on_its_invoice_date(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $draft = $this->createDraft([
            'destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value,
            'date' => formatDate(now()->addDay()),
        ]);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $report = app(WarehouseDashboardService::class);
        $row = $report->report()['rows']->sole();
        $this->assertEquals([5, 5, 0, 500], [$row['stock'], $row['warehouse_'.$this->warehouse->id], $row['warehouse_'.$damaged->id], $row['inventory_account']]);

        $this->travel(1)->days();
        $onDate = $report->report();
        $row = $onDate['rows']->sole();
        $this->assertEquals([5, 3, 2, 500], [$row['stock'], $row['warehouse_'.$this->warehouse->id], $row['warehouse_'.$damaged->id], $row['inventory_account']]);
        $this->assertTrue($onDate['adjustments']->sole()->is($draft));
    }

    public function test_warehouse_report_applies_a_future_purchase_on_its_invoice_date(): void
    {
        $purchase = $this->purchase(now()->addDay()->toDateString(), 2, 100);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $report = app(WarehouseDashboardService::class);
        $row = $report->report()['rows']->sole();
        $this->assertEquals([5, 5, 5, 500], [$row['stock'], $row['warehouse_'.$this->warehouse->id], $row['inbound'], $row['inventory_account']]);

        $this->travel(1)->days();
        $row = $report->report()['rows']->sole();
        $this->assertEquals([7, 7, 7, 700], [$row['stock'], $row['warehouse_'.$this->warehouse->id], $row['inbound'], $row['inventory_account']]);
    }

    public function test_movements_use_document_order_for_a_purchase_and_loss_posted_in_the_same_second(): void
    {
        $purchase = $this->purchase(now()->toDateString(), 2, 100);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $draft = $this->createDraft(['quantity' => 7]);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();

        $this->travel(1)->days();
        $nextPurchase = $this->purchase(now()->toDateString(), 1, 100);
        (new InvoiceService)->changeInvoiceStatus($nextPurchase, 'approved');
        $movements = $this->movements($this->warehouse, ['buy', 'inventory_adjustment'])->keyBy('invoice_id');
        $this->assertEquals([5, 7], [$movements[$purchase->id]['stock_before'], $movements[$purchase->id]['stock_after']]);
        $this->assertEquals([7, 0], [$movements[$draft->invoice_id]['stock_before'], $movements[$draft->invoice_id]['stock_after']]);
        $this->assertEquals([0, 1], [$movements[$nextPurchase->id]['stock_before'], $movements[$nextPurchase->id]['stock_after']]);
    }

    public function test_ambiguous_movement_order_carries_the_net_quantity_into_the_next_day(): void
    {
        Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $purchase = $this->purchase(now()->toDateString(), 2, 100);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $draft = $this->createDraft(['quantity' => 7, 'destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value]);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();

        $this->travel(1)->days();
        $nextPurchase = $this->purchase(now()->toDateString(), 1, 100);
        (new InvoiceService)->changeInvoiceStatus($nextPurchase, 'approved');
        $movements = $this->movements($this->warehouse, ['buy', 'inventory_adjustment'])->keyBy('invoice_id');
        $this->assertSame('ambiguous', $movements[$purchase->id]['stock_source']);
        $this->assertNull($movements[$draft->invoice_id]['stock_after']);
        $this->assertEquals([0, 1], [$movements[$nextPurchase->id]['stock_before'], $movements[$nextPurchase->id]['stock_after']]);
    }

    public function test_damaged_transfer_preserves_value_and_product_quantity(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $draft = $this->createDraft(['destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value]);

        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $draft->refresh();

        $this->assertNull($draft->expense_subject_id);
        $this->assertNull($draft->document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($damaged)->quantity);
        $this->assertEquals(100, $this->stock($damaged)->average_cost);
        $this->assertTrue($draft->warehouseTransfer->toWarehouse->is($damaged));
        $this->assertEquals(0, app(WarehouseDashboardService::class)->report()['rows']->sole()['outbound']);
        $this->assertEquals(-2, $this->movements($this->warehouse)->sole()['stock_delta']);
        $this->assertEquals(2, $this->movements($damaged)->sole()['stock_delta']);
        $this->assertEquals(0, $this->movements()->sole()['stock_delta']);

    }

    public function test_damaged_transfer_keeps_zero_cost_stock_at_zero_without_changing_the_inventory_account(): void
    {
        $freeStock = Warehouse::create(['name' => 'Zero cost stock', 'code' => 'FREE']);
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $purchase = $this->purchase('2026-12-11', 5, 0, warehouse: $freeStock);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $this->assertWarehouseAndLedgerValue(500, $freeStock);

        $draft = $this->createDraft(['warehouse_id' => $freeStock->id, 'destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value]);
        $this->assertEquals(0, $draft->invoice->amount);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();

        $this->assertEquals(0, $draft->refresh()->warehouseTransfer->unit_cost);
        $this->assertNull($draft->invoice->document_id);
        $this->assertEquals([3, 0], [$this->stock($freeStock)->quantity, $this->stock($freeStock)->average_cost]);
        $this->assertEquals([2, 0], [$this->stock($damaged)->quantity, $this->stock($damaged)->average_cost]);
        $this->assertWarehouseAndLedgerValue(500, $freeStock);
    }

    public function test_adjustment_invoice_has_dedicated_views_and_can_be_edited_after_unapproval(): void
    {
        Storage::fake('local');
        $draft = $this->createDraft(['attachment' => UploadedFile::fake()->create('original.pdf', 5, 'application/pdf')]);
        $invoice = $draft->invoice;
        $this->assertSame(InvoiceType::INVENTORY_ADJUSTMENT, $invoice->invoice_type);
        $this->assertSame(InvoiceStatus::PENDING, $invoice->status);
        $this->assertTrue($invoice->inventoryAdjustment->is($draft));

        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.*', 'guard_name' => 'web']));
        $this->get(route('invoices.all', ['invoice_type' => 'inventory_adjustment']))
            ->assertOk()->assertSee(route('invoices.show', $invoice));
        $this->get(route('invoices.create', ['invoice_type' => 'inventory_adjustment']))
            ->assertRedirect(route('inventory-adjustments.create'));
        $this->get(route('invoices.show', $invoice))->assertRedirect(route('inventory-adjustments.show', $draft));
        $this->get(route('invoices.edit', $invoice))->assertRedirect(route('inventory-adjustments.edit', $draft));
        $this->get(route('inventory-adjustments.edit', $draft))
            ->assertOk()->assertViewIs('inventory-adjustments.form')
            ->assertSee(route('inventory-adjustments.update', $draft))
            ->assertViewHas('rows', fn (array $rows) => (float) $rows[0]['quantity'] === 2.0);

        $updateUrl = route('inventory-adjustments.update', $draft);
        $data = [
            'date' => formatDate(now()),
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => AdjustmentOption::DEFECTIVE->value,
            'destination' => AdjustmentOption::LOSS->value,
            'quantity' => 3,
        ];
        $originalPath = $draft->attachment_path;
        $this->put($updateUrl, $data)->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($originalPath);

        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $posted = $draft->refresh()->document;
        $this->assertTrue($invoice->refresh()->document->is($posted));
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertEquals(300, $invoice->amount);
        $this->assertEquals(2, $this->stock()->quantity);
        $this->put($updateUrl, $data)->assertForbidden();

        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'documents.*', 'guard_name' => 'web']));
        $this->get(route('documents.edit', $posted))->assertRedirect(route('documents.index'));

        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasNoErrors();
        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->refresh()->status);
        $this->assertNull($invoice->document_id);
        $this->assertModelMissing($posted);
        $this->assertDatabaseMissing('transactions', ['document_id' => $posted->id]);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEmpty(app(WarehouseDashboardService::class)->report()['adjustments']);

        $data['quantity'] = 1;
        $this->put($updateUrl, $data + ['attachment' => UploadedFile::fake()->create('replacement.pdf', 5, 'application/pdf')])
            ->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($originalPath);
        Storage::disk('local')->assertExists($draft->refresh()->attachment_path);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(100, $invoice->refresh()->amount);
        $this->assertEquals(4, $this->stock()->quantity);
    }

    public function test_multiple_products_post_to_one_document_and_appear_in_product_history(): void
    {
        $other = Product::factory()->withGroup()->withSubjects()->create(['name' => 'Second product']);
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-10', 4, 60, $other), 'approved');

        $rows = [
            ['product_id' => $this->product->id, 'quantity' => '۲.۵', 'desc' => 'Broken packaging'],
            ['product_id' => $other->id, 'quantity' => '5', 'desc' => 'Count shortage'],
        ];
        $draft = $this->createDraft(['transactions' => $rows, 'description' => 'Stock count']);
        $invoice = $draft->invoice;
        $draft = $invoice->inventoryAdjustment;

        $this->assertEquals(550, $invoice->amount);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasErrors('quantity');
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(4, $other->refresh()->quantity);
        $this->assertNull($invoice->refresh()->document_id);

        $rows[1]['quantity'] = '1';
        $this->put(route('inventory-adjustments.update', $draft), [
            'date' => formatDate(now()),
            'transactions' => $rows,
            'description' => 'Stock count',
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => AdjustmentOption::DEFECTIVE->value,
            'destination' => AdjustmentOption::LOSS->value,
        ])->assertSessionHasNoErrors();

        $this->user->givePermissionTo(Permission::findOrCreate('invoices.change-status'));
        $this->post(route('invoices.change-status', [$invoice, 'approved']))->assertSessionHasNoErrors();
        $posted = $invoice->refresh()->document;
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertEquals(310, $invoice->amount);
        $this->assertEquals(0, $posted->transactions()->sum('value'));
        $this->assertEquals([-250, 250, -60, 60], $posted->transactions()->orderBy('id')->pluck('value')->map(fn ($value) => (int) $value)->all());
        $this->assertEquals(2.5, $this->product->refresh()->quantity);
        $this->assertEquals(3, $other->refresh()->quantity);
        $this->assertEquals(100, $this->product->average_cost);
        $this->assertEquals(60, $other->average_cost);

        $this->get(route('inventory-adjustments.show', $draft))
            ->assertOk()
            ->assertSee(__('Issued on :date', ['date' => formatDate($invoice->date)]))
            ->assertSee(__('Grand total'))
            ->assertSee(__('Total items: :count', ['count' => localizeNumber(2)]))
            ->assertSee('Broken packaging')
            ->assertSee('Count shortage')
            ->assertSee('Stock count');
        $this->user->givePermissionTo(Permission::findOrCreate('products.show'));
        $this->get(route('products.show', $other))->assertOk()->assertSee(route('invoices.show', $invoice));
        $this->assertEquals(3, ProductService::recalculateQuantity($other));

        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertModelMissing($posted);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(4, $other->refresh()->quantity);

        $data = FiscalYearService::exportData($this->year->id);
        $importedYear = FiscalYearService::importData($data, ['name' => 'Restored stock count', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $importedYear->id]);
        $restored = Invoice::where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)->sole();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $restored->status);
        $this->assertCount(2, $restored->inventoryAdjustments);
        $this->assertSame(['Broken packaging', 'Count shortage'], $restored->items()->orderBy('id')->pluck('description')->all());
    }

    public function test_group_actions_reverse_and_reactivate_adjustments_in_invoice_order(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $first = $this->createDraft(['quantity' => 1]);
        $second = $this->createDraft(['quantity' => 2]);
        $this->post(route('inventory-adjustments.approve', $first))->assertSessionHasNoErrors();
        $this->post(route('inventory-adjustments.approve', $second))->assertSessionHasNoErrors();
        $purchase = $this->purchase('2026-12-13', 2, 200);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');

        foreach ([route('inventory-adjustments.index'), route('inventory-adjustments.show', $first)] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-tip="'.__('Errors').':', false)
                ->assertSee(route('invoices.conflicts', $first->invoice))
                ->assertDontSee(route('inventory-adjustments.unapprove', $first));
        }

        $this->get(route('invoices.conflicts', $first->invoice))->assertOk()
            ->assertSee(route('invoices.show', $second->invoice))->assertSee(route('invoices.show', $purchase));
        $this->post(route('invoices.group-action', $first->invoice))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $first->invoice->refresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $second->invoice->refresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $purchase->refresh()->status);
        $this->assertEquals(5, $this->stock()->quantity);

        $this->post(route('invoices.inactive.approve'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::APPROVED, $first->invoice->refresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $second->invoice->refresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $purchase->refresh()->status);
        $this->assertEquals(4, $this->stock()->quantity);
        $this->assertEquals(150, $this->product->refresh()->average_cost);
    }

    public function test_unapproving_a_damaged_warehouse_transfer_restores_both_warehouse_costs(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $this->stock()->update(['average_cost' => 0]);
        WarehouseProductStock::create(['product_id' => $this->product->id, 'warehouse_id' => $damaged->id, 'quantity' => 1, 'average_cost' => 80]);
        $draft = $this->createDraft(['destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value]);

        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $transfer = $draft->refresh()->warehouseTransfer;
        $this->assertEquals(26.67, $this->stock($damaged)->average_cost);

        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $draft->invoice->status);
        $this->assertModelMissing($transfer);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(0, $this->stock()->average_cost);
        $this->assertEquals(1, $this->stock($damaged)->quantity);
        $this->assertEquals(80, $this->stock($damaged)->average_cost);
    }

    public function test_unapproval_with_a_later_product_movement_preserves_posting_and_stock(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $posted = $draft->refresh()->document;
        $this->travel(1)->hours();
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-13', 2, 200), 'approved');

        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasErrors('status');
        $this->assertSame(InvoiceStatus::APPROVED, $draft->invoice->status);
        $this->assertModelExists($posted);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(140, $this->product->refresh()->average_cost);
    }

    public function test_net_zero_invoice_movements_posted_after_a_loss_block_unapproval(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $posted = $draft->refresh()->document;
        $invoices = new InvoiceService;
        $purchase = $this->purchase('2026-12-13', 2, 200);
        $invoices->changeInvoiceStatus($purchase, 'approved');
        $sale = $this->purchase('2026-12-13', 2, 300);
        $sale->update(['invoice_type' => InvoiceType::SELL]);
        $invoices->changeInvoiceStatus($sale, 'approved');

        // A restored history can contain postings made after the loss whose
        // effective dates sort before it. The stock snapshots still match.
        $purchase->updateQuietly(['date' => '2026-12-11']);
        $sale->updateQuietly(['date' => '2026-12-12']);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(3, $this->product->refresh()->quantity);

        $this->post(route('inventory-adjustments.unapprove', $draft))->assertSessionHasErrors('status');

        $this->assertSame(InvoiceStatus::APPROVED, $draft->invoice->status);
        $this->assertModelExists($posted);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(140, $this->product->refresh()->average_cost);
        $this->assertEquals(3, $purchase->items()->sole()->quantity_at);
        $this->assertEquals(5, $sale->items()->sole()->quantity_at);
    }

    public function test_insufficient_stock_leaves_draft_and_ledger_untouched(): void
    {
        $this->product->update(['oversell' => 1]);
        $draft = $this->createDraft(['quantity' => 6]);

        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasErrors('quantity');

        $this->assertNull($draft->refresh()->approved_at);
        $this->assertNull($draft->document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_adjustment_cannot_be_approved_without_permission_or_in_a_closed_year(): void
    {
        $draft = $this->createDraft();
        $this->user->revokePermissionTo('inventory-adjustments.*');
        $this->post(route('inventory-adjustments.approve', $draft))->assertForbidden();

        $this->user->givePermissionTo('inventory-adjustments.*');
        $this->year->update(['closed_at' => now()]);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasErrors('fiscal_year');
        $this->assertNull($draft->refresh()->approved_at);
    }

    public function test_super_admin_can_manage_adjustments_without_adjustment_permission(): void
    {
        $draft = $this->createDraft();
        $permission = Permission::findByName('inventory-adjustments.*', 'web');
        $this->user->revokePermissionTo($permission);

        $superAdmin = Role::findOrCreate('Super-Admin', 'web');
        $superAdmin->revokePermissionTo($permission);
        $this->user->assignRole($superAdmin);

        $this->assertFalse($this->user->getAllPermissions()->contains('name', 'inventory-adjustments.*'));

        $this->get(route('inventory-adjustments.index'))->assertOk();
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
    }

    public function test_invoice_wildcard_does_not_grant_adjustment_access(): void
    {
        $draft = $this->createDraft();
        $this->user->revokePermissionTo('inventory-adjustments.*');
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.*', 'guard_name' => 'web']));

        $this->get(route('inventory-adjustments.edit', $draft))->assertForbidden();
        $this->getJson(route('inventory-adjustments.edit-search-products', ['q' => $this->product->name]))->assertForbidden();
        $this->post(route('invoices.change-status', [$draft->invoice, 'approved']))->assertForbidden();

        $this->user->givePermissionTo('inventory-adjustments.*');
        $this->get(route('inventory-adjustments.edit', $draft))->assertOk();
        $this->post(route('invoices.change-status', [$draft->invoice, 'approved']))->assertSessionHasNoErrors();
        $this->assertTrue($draft->invoice->refresh()->status->isApproved());

        $this->put(route('invoices.update', $draft->invoice), [])->assertNotFound();
        $this->delete(route('invoices.destroy', $draft->invoice))->assertNotFound();
        $this->get(route('invoices.print', $draft->invoice))->assertNotFound();
    }

    public function test_deactivating_an_adjustment_requires_unapprove_permission(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $document = $draft->invoice->refresh()->document;

        $this->user->revokePermissionTo('inventory-adjustments.*');
        $this->user->givePermissionTo(
            Permission::firstOrCreate(['name' => 'invoices.approve', 'guard_name' => 'web']),
            Permission::firstOrCreate(['name' => 'inventory-adjustments.approve', 'guard_name' => 'web']),
        );

        $this->post(route('invoices.approve', $draft->invoice))->assertForbidden();

        $this->assertSame(InvoiceStatus::APPROVED, $draft->invoice->refresh()->status);
        $this->assertModelExists($document);
        $this->assertEquals(3, $this->product->refresh()->quantity);
    }

    public function test_invoice_group_action_requires_unapprove_permission_for_dependent_adjustments(): void
    {
        $purchase = $this->purchase('2026-12-11', 1, 100);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $draft = $this->createDraft(['date' => formatDate('2026-12-12'), 'quantity' => 1]);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $document = $draft->invoice->refresh()->document;

        $this->user->revokePermissionTo('inventory-adjustments.*');
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.group-action', 'guard_name' => 'web']));

        $this->post(route('invoices.group-action', $purchase))->assertForbidden();

        $this->assertSame(InvoiceStatus::APPROVED, $draft->invoice->refresh()->status);
        $this->assertModelExists($document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
    }

    public function test_recalculate_quantity_orders_same_day_losses_with_invoice_postings(): void
    {
        // Create the first invoice earliest, but post it after the second invoice and the loss.
        $laterPosting = $this->purchase('2026-12-15', 3, 100);
        $earlierPosting = $this->purchase('2026-12-11', 2, 100);
        (new InvoiceService)->changeInvoiceStatus($earlierPosting, 'approved');

        $draft = $this->createDraft(['date' => formatDate('2026-12-12'), 'quantity' => 1]);
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        (new InvoiceService)->changeInvoiceStatus($laterPosting, 'approved');

        $sameDay = '2026-12-13';
        $laterPosting->updateQuietly(['date' => $sameDay]);
        $earlierPosting->updateQuietly(['date' => $sameDay]);
        $draft->invoice->updateQuietly(['date' => $sameDay]);

        $this->assertEquals(9, ProductService::recalculateQuantity($this->product->fresh()));
        $this->assertEquals(5, $earlierPosting->items()->sole()->fresh()->quantity_at);
        $this->assertEquals(6, $laterPosting->items()->sole()->fresh()->quantity_at);
    }

    public function test_inventory_adjustment_permission_is_seeded_for_roles_that_manage_stock_and_accounting(): void
    {
        app(RolesAndPermissionsSeeder::class)->seedPermissionsAndRoles();

        $permission = Permission::findByName('inventory-adjustments.*', 'web');
        foreach (['Super-Admin', __('Admin'), __('Accountant'), __('Warehousekeeper')] as $roleName) {
            $this->assertTrue(Role::findByName($roleName, 'web')->hasPermissionTo($permission), $roleName);
        }
        $this->assertFalse(Role::findByName(__('Seller'), 'web')->hasPermissionTo($permission));
    }

    public function test_permission_migration_creates_adjustment_permission_without_assigning_roles(): void
    {
        $warehousekeeper = Role::create(['name' => __('Warehousekeeper', [], 'fa'), 'guard_name' => 'web']);
        $accountant = Role::create(['name' => __('Accountant', [], 'fa'), 'guard_name' => 'web']);
        $seller = Role::create(['name' => __('Seller', [], 'fa'), 'guard_name' => 'web']);

        app()->setLocale('en');
        $migration = require database_path('migrations/2026_12_16_000001_add_inventory_adjustment_permission.php');
        $migration->up();

        $permission = Permission::findByName('inventory-adjustments.*', 'web');
        $this->assertFalse($warehousekeeper->fresh()->hasPermissionTo($permission));
        $this->assertFalse($accountant->fresh()->hasPermissionTo($permission));
        $this->assertFalse($seller->fresh()->hasPermissionTo($permission));
    }

    public function test_fiscal_year_round_trip_preserves_adjustments_and_their_postings(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $loss = $this->createDraft(['quantity' => 1]);
        $transfer = $this->createDraft(['destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value]);
        $this->post(route('inventory-adjustments.approve', $loss))->assertSessionHasNoErrors();
        $this->post(route('inventory-adjustments.approve', $transfer))->assertSessionHasNoErrors();

        $data = FiscalYearService::exportData($this->year->id);
        $importedYear = FiscalYearService::importData($data, ['name' => 'Restored Company', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $importedYear->id]);

        $importedLoss = InventoryAdjustment::approvedLosses()->sole();
        $this->assertNotSame($loss->id, $importedLoss->id);
        $this->assertEquals($importedYear->id, $importedLoss->document->fiscal_year_id);
        $this->assertEquals(0, $importedLoss->document->transactions()->sum('value'));
        $this->assertEquals(100, $importedLoss->unit_cost);
        $this->assertEquals(100, $importedLoss->product_cost_before);
        $this->assertSame(InvoiceType::INVENTORY_ADJUSTMENT, $importedLoss->invoice->invoice_type);
        $this->assertSame(InvoiceStatus::APPROVED, $importedLoss->invoice->status);
        $this->assertTrue($importedLoss->invoice->document->is($importedLoss->document));
        $this->assertEquals($data['inventory-adjustments'][0]['invoice']['number'], $importedLoss->invoice->number);

        $importedTransfer = InventoryAdjustment::where('destination', AdjustmentOption::DAMAGED_WAREHOUSE)->sole();
        $this->assertNotSame($damaged->id, $importedTransfer->warehouseTransfer->to_warehouse_id);
        $this->assertSame('DAMAGED', $importedTransfer->warehouseTransfer->toWarehouse->code);
        $this->assertEquals(4, ProductService::recalculateQuantity($importedLoss->product));
    }

    public function test_linked_document_cannot_be_deleted_independently(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);
        DocumentService::deleteDocument($draft->document()->sole()->id);
    }

    public function test_partial_fiscal_year_export_rejects_approved_losses_without_documents(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);
        FiscalYearService::exportData($this->year->id, ['subjects', 'products']);
    }

    public function test_partial_fiscal_year_restore_requires_and_preserves_loss_postings(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory-adjustments.approve', $draft))->assertSessionHasNoErrors();
        $data = FiscalYearService::exportData($this->year->id, ['subjects', 'products', 'documents']);

        try {
            $incomplete = array_diff_key($data, array_flip(['documents', 'transactions', 'document_files']));
            FiscalYearService::importData($incomplete, ['name' => 'Incomplete Restore', 'fiscal_year' => 1405]);
            $this->fail('A restore without the approved loss posting was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tables_to_copy', $exception->errors());
        }
        $this->assertDatabaseMissing('companies', ['name' => 'Incomplete Restore']);

        $year = FiscalYearService::importData($data, ['name' => 'Partial Restore', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $year->id]);
        $loss = InventoryAdjustment::approvedLosses()->sole();
        $this->assertTrue($loss->invoice->document->is($loss->document));
        $this->assertEquals([-200, 200], $loss->document->transactions()->orderBy('value')->pluck('value')->all());
        $this->assertEquals(3, $loss->product->quantity);
    }

    private function assertWarehouseAndLedgerValue(int $expected, Warehouse $otherWarehouse): void
    {
        $main = $this->stock();
        $other = $this->stock($otherWarehouse);
        $this->assertEquals($expected, $main->quantity * $main->average_cost + $other->quantity * $other->average_cost);
        $row = app(WarehouseDashboardService::class)->report()['rows']->sole();
        $this->assertEquals($expected, $row['inventory_account']);
    }

    private function movements(?Warehouse $warehouse = null, array $types = ['inventory_adjustment']): Collection
    {
        foreach (['api.access', 'invoices.show'] as $permission) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $token = $this->user->createToken('Movements', ['invoices.show'])->plainTextToken;
        $arguments = [
            'product_id' => $this->product->id,
            'fiscal_year_id' => $this->year->id,
            'types' => $types,
            'group_by' => 'month',
        ];
        if ($warehouse) {
            $arguments['warehouse_id'] = $warehouse->id;
        }

        $response = $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'get_product_movements', 'arguments' => $arguments],
        ])->assertOk();
        $result = $response->json('result');
        $this->assertFalse($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return collect(json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['movements']);
    }

    private function createDraft(array $overrides = []): InventoryAdjustment
    {
        $this->post(route('inventory-adjustments.store'), $this->draftData($overrides))->assertRedirect()->assertSessionHasNoErrors();

        return InventoryAdjustment::latest('id')->firstOrFail();
    }

    private function draftData(array $overrides): array
    {
        return $overrides + [
            'date' => formatDate(now()),
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => AdjustmentOption::DEFECTIVE->value,
            'destination' => AdjustmentOption::LOSS->value,
            'quantity' => '2.00',
        ];
    }

    private function stock(?Warehouse $warehouse = null): WarehouseProductStock
    {
        return WarehouseProductStock::query()
            ->whereBelongsTo($this->product)
            ->whereBelongsTo($warehouse ?? $this->warehouse)
            ->sole();
    }

    private function purchase(string $date, int $quantity, int $unitCost, ?Product $product = null, ?Warehouse $warehouse = null): Invoice
    {
        $product ??= $this->product;
        $customer = Customer::factory()->withGroup()->withSubject()->create();
        $invoice = Invoice::create([
            'number' => Invoice::max('number') + 1,
            'date' => $date,
            'invoice_type' => InvoiceType::BUY,
            'status' => InvoiceStatus::UNAPPROVED,
            'warehouse_id' => ($warehouse ?? $this->warehouse)->id,
            'customer_id' => $customer->id,
            'creator_id' => $this->user->id,
            'amount' => $quantity * $unitCost,
            'vat' => 0,
            'subtraction' => 0,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Product::class,
            'itemable_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $unitCost,
            'discount' => 0,
            'amount' => $quantity * $unitCost,
            'quantity_at' => $product->refresh()->quantity,
            'vat' => 0,
        ]);

        return $invoice;
    }
}
