<?php

namespace Tests\Feature;

use App\Enums\ConfigTitle;
use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Models\Config;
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
use App\Models\WarehouseTransfer;
use App\Services\DocumentService;
use App\Services\FiscalYearService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\WarehouseDashboardService;
use App\Services\WarehouseService;
use Database\Seeders\ProductSeeder;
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
        $this->user->givePermissionTo(Permission::findByName('inventory_adjustment.*', 'web'));
        $this->actingAs($this->user)->withCookie('active-fiscal-year-id', $this->year->id);
        config(['active-fiscal-year-id' => $this->year->id]);

        $this->warehouse = Warehouse::create(['name' => 'Main', 'code' => 'MAIN']);
        $this->product = Product::factory()->withGroup()->withSubjects()->create();
        $this->expense = Subject::factory()->create(['type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        Config::create(['fiscal_year_id' => $this->year->id, 'key' => 'inventory_adjustment', 'value' => $this->expense->id, 'type' => 3, 'category' => 1, 'desc' => 'ضایعات کالا']);
        $opening = $this->purchase('2026-12-10', 5, 100);
        (new InvoiceService)->changeInvoiceStatus($opening, 'approved');
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(100, $this->product->average_cost);
    }

    public function test_empty_adjustment_index_shows_the_centered_message_and_guide(): void
    {
        $this->get(route('inventory_adjustment.index'))
            ->assertOk()
            ->assertSee('<td colspan="10" class="px-4 py-6 text-center text-base-content/50">', false)
            ->assertSee(__('No inventory adjustments found.'))
            ->assertSee('warehouse/inventory-adjustments/inventory-adjustments');
    }

    public function test_adjustment_index_displays_invoice_numbers_and_statuses(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.bookmark'), Permission::findOrCreate('invoices.sort-numbers'));
        $approved = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $approved), ['confirm' => 1])->assertSessionHasNoErrors();
        $draft = $this->createDraft();

        $this->get(route('inventory_adjustment.index'))
            ->assertOk()
            ->assertSee(__('Invoice Number'))
            ->assertSee('badge badge-outline whitespace-nowrap', false)
            ->assertSee(route('invoices.bookmark', $draft->invoice))
            ->assertSee(route('invoices.sort-numbers'))
            ->assertSee('target="_blank" rel="noopener">'.__('Show'), false)
            ->assertSee(route('inventory_adjustment.edit', $draft))
            ->assertSee(route('inventory_adjustment.approve', $draft))
            ->assertSee(route('inventory_adjustment.unapprove', $approved))
            ->assertDontSee(route('inventory_adjustment.edit', $approved))
            ->assertSee('data-tip="'.__('Unapprove the invoice first to edit').'"', false)
            ->assertSee('data-tip="'.__('Unapprove the invoice first to delete').'"', false)
            ->assertSeeInOrder([
                route('inventory_adjustment.show', $draft),
                formatDocumentNumber($draft->invoice->number),
                __('Draft'),
                route('inventory_adjustment.show', $approved),
                formatDocumentNumber($approved->invoice->number),
                InvoiceStatus::APPROVED->label(),
            ]);
    }

    public function test_adjustment_accounting_document_links_respect_document_permissions(): void
    {
        $approved = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $approved), ['confirm' => 1])->assertSessionHasNoErrors();
        $draft = $this->createDraft();
        $document = $approved->refresh()->invoice->document;
        $documentUrl = route('documents.show', $document);
        $link = 'href="'.$documentUrl.'"';
        $pages = [route('inventory_adjustment.index'), route('inventory_adjustment.show', $approved)];

        foreach ($pages as $page) {
            $this->get($page)->assertOk()->assertDontSee($link, false);
        }

        $this->user->givePermissionTo(Permission::findOrCreate('documents.show'));

        $this->get(route('inventory_adjustment.index'))->assertOk()
            ->assertSee($link.' title="'.__('View Document').'"', false)
            ->assertSee(formatDocumentNumber($document->number));

        $this->get(route('inventory_adjustment.show', $approved))->assertOk()
            ->assertSee($link, false)
            ->assertSeeText(__('View Document').' '.formatDocumentNumber($document->number));

        $this->get(route('inventory_adjustment.show', $draft))->assertOk()->assertDontSee($link, false);
        $this->get($documentUrl)->assertOk();
    }

    public function test_adjustment_approval_warnings_are_shown_on_list_and_details(): void
    {
        $this->purchase('2026-12-11', 1, 100);
        $draft = $this->createDraft();

        foreach ([route('inventory_adjustment.index'), route('inventory_adjustment.show', $draft)] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-tip="'.__('Warnings').':', false)
                ->assertSee(route('inventory_adjustment.approve', $draft))
                ->assertSee('name="confirm" value="1"', false);
        }

        $this->post(route('inventory_adjustment.approve', $draft))->assertRedirect(route('inventory_adjustment.show', $draft));
        $this->assertSame(InvoiceStatus::PENDING, $draft->invoice->refresh()->status);
    }

    public function test_adjustment_actions_explain_closed_year_and_purchase_only_controls(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.transfer'), Permission::findOrCreate('invoices.sort-numbers'));
        $this->user->fiscalYears()->attach(FiscalYear::factory()->create(['year' => 1404]));
        $draft = $this->createDraft();
        $this->year->update(['closed_at' => now()]);

        $this->get(route('inventory_adjustment.index'))->assertOk()
            ->assertSee(__('Sort invoice numbers'))
            ->assertDontSee(route('invoices.sort-numbers'))
            ->assertDontSee(route('inventory_adjustment.approve', $draft))
            ->assertSee('data-tip="'.__('This fiscal year is already closed.').'"', false);

        $this->get(route('inventory_adjustment.show', $draft))->assertOk()
            ->assertSee('data-tip="'.__('This fiscal year is already closed.').'"', false)
            ->assertSee('data-tip="'.__('Fiscal year transfer is unavailable for inventory adjustments.').'"', false)
            ->assertDontSee(route('inventory_adjustment.edit', $draft));
    }

    public function test_adjustment_details_use_matching_large_action_sizes_and_the_short_edit_label(): void
    {
        $adjustment = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $adjustment))->assertSessionHasNoErrors();
        app()->setLocale('fa');

        $response = $this->get(route('inventory_adjustment.show', $adjustment))->assertOk();

        $this->assertSame(2, substr_count($response->getContent(), 'lg:w-32'));
        $response->assertSee('badge badge-sm md:badge-md lg:badge-lg h-auto whitespace-nowrap py-1', false);
        $response->assertSee('ویرایش')->assertDontSee('ویرایش فاکتور');
    }

    public function test_conflict_action_label_stays_on_one_line_on_large_screens(): void
    {
        $adjustment = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $adjustment))->assertSessionHasNoErrors();
        $this->travel(1)->hours();
        $laterPurchase = $this->purchase('2026-12-13', 2, 200);
        (new InvoiceService)->changeInvoiceStatus($laterPurchase, 'approved');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.conflicts', 'web'));
        app()->setLocale('fa');

        $this->get(route('inventory_adjustment.show', $adjustment))
            ->assertOk()
            ->assertSee('lg:whitespace-nowrap', false)
            ->assertSee('رفع تعارض و غیرفعال‌سازی فاکتور');
    }

    public function test_jalali_invoice_dates_are_saved_and_filter_the_index_inclusively(): void
    {
        app()->setLocale('fa');
        $date = formatDate('2026-12-11');
        $editedDate = formatDate('2026-12-12');
        $this->get(route('inventory_adjustment.create'))->assertOk()
            ->assertSee('name="date" value="'.toEnglish(formatDate(now())).'"', false)
            ->assertSee('role="table" aria-label="'.__('Items').'"', false)
            ->assertSee('role="columnheader">'.__('Quantity').'</div>', false)
            ->assertSee('@scroll.window.capture="row.positionDropdown?.()"', false)
            ->assertSee('aria-label="'.__('Unit Cost').'"', false)
            ->assertDontSee('aria-label="'.__('Unit Cost').'" readonly', false)
            ->assertSee('aria-label="'.__('Total').'" readonly', false);

        $draft = $this->createDraft(['date' => $date]);
        $this->assertSame('2026-12-11', $draft->invoice->date->toDateString());
        $this->get(route('inventory_adjustment.edit', $draft))->assertOk()
            ->assertSee('name="date" value="'.toEnglish($date).'"', false);

        $updateUrl = route('inventory_adjustment.update', $draft);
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

        $this->get(route('inventory_adjustment.index', ['start_date' => $editedDate, 'end_date' => $editedDate, 'status' => 'pending']))
            ->assertOk()
            ->assertSee(route('inventory_adjustment.show', $draft))
            ->assertDontSee(route('inventory_adjustment.show', $earlier))
            ->assertDontSee(route('inventory_adjustment.show', $later));
    }

    public function test_warehouses_index_links_to_adjustments_when_permitted(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.index'));
        $this->get(route('warehouses.index'))->assertOk()->assertSee(route('inventory_adjustment.index'));

        $this->user->revokePermissionTo('inventory_adjustment.*');
        $this->get(route('warehouses.index'))->assertOk()->assertDontSee(route('inventory_adjustment.index'));
    }

    public function test_english_forms_use_gregorian_dates(): void
    {
        app()->setLocale('en');
        $date = '2026-12-11';
        $draft = $this->createDraft(['date' => $date]);

        $this->withSession(['locale' => 'en'])->get(route('inventory_adjustment.edit', $draft))
            ->assertOk()->assertSee('type="date" name="date"', false)->assertSee('value="'.$date.'"', false);
        $this->withSession(['locale' => 'en'])->get(route('inventory_adjustment.index', ['start_date' => $date, 'end_date' => $date]))
            ->assertOk()->assertSee('type="date" name="start_date"', false)->assertSee('type="date" name="end_date"', false)
            ->assertSee(route('inventory_adjustment.show', $draft));
    }

    public function test_adjustment_deletion_requires_unapproval_and_removes_lines_and_attachment(): void
    {
        Storage::fake('local');
        $draft = $this->createDraft(['attachment' => UploadedFile::fake()->create('minutes.pdf', 5, 'application/pdf')]);
        $invoice = $draft->invoice;
        $item = $invoice->items()->sole();
        $path = $draft->attachment_path;
        $url = route('inventory_adjustment.destroy', $draft);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasErrors('invoice');
        $this->assertModelExists($draft);
        Storage::disk('local')->assertExists($path);
        $this->assertEquals(3, $this->stock()->quantity);

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->delete($url)->assertRedirect(route('inventory_adjustment.index'));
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
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->user->givePermissionTo(Permission::findOrCreate('payments.*'));
        $error = [__('Inventory adjustments cannot have payments.')];

        $this->post(route('payments.store', $invoice), ['amount' => 1, 'subject_id' => $this->expense->id])
            ->assertSessionHas('error', $error);
        $this->post(route('payments.store-cheque', $invoice))->assertSessionHas('error', $error);

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('cheques', 0);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
    }

    public function test_loss_uses_configured_subject_on_create_and_edit(): void
    {
        $other = Subject::factory()->create(['type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $this->get(route('inventory_adjustment.create'))->assertOk()->assertDontSee('name="expense_subject_id"', false);
        $draft = $this->createDraft(['expense_subject_id' => $other->id]);
        $this->assertEquals($this->expense->id, $draft->expense_subject_id);

        Config::where('key', 'inventory_adjustment')->update(['value' => $other->id]);
        $this->put(route('inventory_adjustment.update', $draft), $this->draftData([]))->assertSessionHasNoErrors();
        $this->assertEquals($other->id, $draft->fresh()->expense_subject_id);
    }

    public function test_loss_requires_valid_configured_subject(): void
    {
        Config::where('key', 'inventory_adjustment')->delete();
        $this->post(route('inventory_adjustment.store'), $this->draftData([]))->assertSessionHasErrors('expense_subject_id');
    }

    public function test_loss_posts_once_using_the_saved_cost_and_appears_in_reports(): void
    {
        Storage::fake('local');
        $this->withSession(['locale' => 'fa']);
        $this->get(route('inventory_adjustment.create', ['product_id' => $this->product->id]))
            ->assertOk()->assertSee(__('Inventory Adjustment'));
        $this->assertSame('ضایعات کالا', ConfigTitle::INVENTORY_ADJUSTMENT->label());

        $draft = $this->createDraft(['attachment' => UploadedFile::fake()->createWithContent('minutes.pdf', '%PDF-1.7')]);

        $this->assertNull($draft->approved_at);
        $this->assertNull($draft->document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEmpty(app(WarehouseDashboardService::class)->report()['adjustments']);
        $this->get(route('inventory_adjustment.attachment', $draft))->assertDownload('minutes.pdf');

        $this->post(route('inventory_adjustment.approve', $draft))->assertRedirect(route('inventory_adjustment.show', $draft));
        $this->post(route('inventory_adjustment.approve', $draft))->assertRedirect(route('inventory_adjustment.show', $draft));
        $draft->refresh();

        $this->assertSame(InventoryAdjustmentReason::DEFECTIVE, $draft->reason);
        $this->assertEquals(3, $this->product->refresh()->quantity);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(100, $this->product->average_cost);
        $this->assertEquals(100, $draft->unit_cost);
        $this->assertEquals('2026-12-13', $draft->approved_at->toDateString());
        $this->assertEquals('2026-12-13', $draft->document->date->toDateString());
        $this->assertNotNull($draft->document->approved_at);
        $description = 'ضایعات کالا "'.$this->product->name.'" به دلیل "معیوب شدن"';
        $this->assertSame($description, $draft->document->title);
        $this->assertSame([$description, $description], $draft->document->transactions()->orderBy('id')->pluck('desc')->all());
        $this->assertEquals(-200, $draft->document->transactions()->where('subject_id', $this->expense->id)->sole()->value);
        $this->assertEquals(200, $draft->document->transactions()->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertEquals(0, $draft->document->transactions()->sum('value'));
        $this->assertSame(1, Document::where('documentable_type', InventoryAdjustment::class)->count());

        $report = app(WarehouseDashboardService::class)->report();
        $row = $report['rows']->sole();
        $this->assertEquals([2, 3, 300], [$row['outbound'], $row['stock'], $row['inventory_account']]);
        $this->assertTrue($report['adjustments']->sole()->is($draft));

        $this->get(route('inventory_adjustment.show', $draft))->assertOk()->assertSee('minutes.pdf');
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

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(100, $draft->refresh()->unit_cost);
        $this->assertEquals(200, $draft->document->transactions()->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertWarehouseAndLedgerValue(1300, $otherWarehouse);
        $this->assertEquals(162.50, $this->product->refresh()->average_cost);

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertWarehouseAndLedgerValue(1500, $otherWarehouse);
        $this->assertEquals(150, $this->product->refresh()->average_cost);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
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
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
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
            'destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value,
            'date' => formatDate(now()->addDay()),
        ]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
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
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();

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
        $draft = $this->createDraft(['quantity' => 7, 'destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();

        $this->travel(1)->days();
        $nextPurchase = $this->purchase(now()->toDateString(), 1, 100);
        (new InvoiceService)->changeInvoiceStatus($nextPurchase, 'approved');
        $movements = $this->movements($this->warehouse, ['buy', 'inventory_adjustment'])->keyBy('invoice_id');
        $this->assertSame('ambiguous', $movements[$purchase->id]['stock_source']);
        $this->assertNull($movements[$draft->invoice_id]['stock_after']);
        $this->assertEquals([0, 1], [$movements[$nextPurchase->id]['stock_before'], $movements[$nextPurchase->id]['stock_after']]);
    }

    public function test_damaged_warehouse_cannot_be_both_source_and_destination_of_draft(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $data = $this->draftData([
            'warehouse_id' => $damaged->id,
            'destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value,
        ]);
        $this->post(route('inventory_adjustment.store'), $data)->assertSessionHasErrors('warehouse_id');
        $this->assertDatabaseCount('inventory_adjustments', 0);

        $draft = $this->createDraft();
        $this->put(route('inventory_adjustment.update', $draft), $data)->assertSessionHasErrors('warehouse_id');
        $this->assertEquals($this->warehouse->id, $draft->fresh()->warehouse_id);
    }

    public function test_damaged_transfer_preserves_value_and_product_quantity(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $draft = $this->createDraft(['destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value]);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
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

        $draft = $this->createDraft(['warehouse_id' => $freeStock->id, 'destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value]);
        $this->assertEquals(0, $draft->invoice->amount);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();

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
            ->assertRedirect(route('inventory_adjustment.create'));
        $this->get(route('invoices.show', $invoice))->assertRedirect(route('inventory_adjustment.show', $draft));
        $this->get(route('invoices.edit', $invoice))->assertRedirect(route('inventory_adjustment.edit', $draft));
        $this->get(route('inventory_adjustment.edit', $draft))
            ->assertOk()->assertViewIs('inventory-adjustments.form')
            ->assertSee(route('inventory_adjustment.update', $draft))
            ->assertViewHas('rows', fn (array $rows) => (float) $rows[0]['quantity'] === 2.0);

        $updateUrl = route('inventory_adjustment.update', $draft);
        $data = [
            'date' => formatDate(now()),
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
            'destination' => InventoryAdjustmentReason::LOSS->value,
            'quantity' => 3,
        ];
        $originalPath = $draft->attachment_path;
        $this->put($updateUrl, $data)->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($originalPath);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $posted = $draft->refresh()->document;
        $this->assertTrue($invoice->refresh()->document->is($posted));
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertEquals(300, $invoice->amount);
        $this->assertEquals(2, $this->stock()->quantity);
        $this->put($updateUrl, $data)->assertForbidden();

        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'documents.*', 'guard_name' => 'web']));
        $this->get(route('documents.edit', $posted))->assertRedirect(route('documents.index'));

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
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
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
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
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('quantity');
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(4, $other->refresh()->quantity);
        $this->assertNull($invoice->refresh()->document_id);

        $rows[1]['quantity'] = '1';
        $this->put(route('inventory_adjustment.update', $draft), [
            'date' => formatDate(now()),
            'transactions' => $rows,
            'description' => 'Stock count',
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
            'destination' => InventoryAdjustmentReason::LOSS->value,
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

        $this->get(route('inventory_adjustment.show', $draft))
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

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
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
        $this->post(route('inventory_adjustment.approve', $first))->assertSessionHasNoErrors();
        $this->post(route('inventory_adjustment.approve', $second))->assertSessionHasNoErrors();
        $purchase = $this->purchase('2026-12-13', 2, 200);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');

        foreach ([route('inventory_adjustment.index'), route('inventory_adjustment.show', $first)] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-tip="'.__('Errors').':', false)
                ->assertSee(route('invoices.conflicts', $first->invoice))
                ->assertDontSee(route('inventory_adjustment.unapprove', $first));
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

    public function test_transfer_history_migration_links_existing_rows_as_defective_without_replaying_stock(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $transfer = WarehouseTransfer::create([
            'product_id' => $this->product->id,
            'from_warehouse_id' => $this->warehouse->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 2,
            'unit_cost' => 100,
            'description' => 'Historical transfer',
            'transferred_at' => '2026-12-11',
            'transferred_by' => $this->user->id,
        ]);
        $this->stock()->update(['quantity' => 3]);
        WarehouseProductStock::create(['product_id' => $this->product->id, 'warehouse_id' => $destination->id, 'quantity' => 2, 'average_cost' => 100]);

        config(['active-fiscal-year-id' => FiscalYear::factory()->create()->id]);
        $migration = require database_path('migrations/2026_12_19_000001_link_warehouse_transfers_to_inventory_adjustments.php');
        $migration->up();
        $migration->up();
        config(['active-fiscal-year-id' => $this->year->id]);

        $this->assertModelExists($transfer);
        $adjustment = $transfer->inventoryAdjustment()->sole();
        $this->assertSame(InventoryAdjustmentReason::DEFECTIVE, $adjustment->reason);
        $this->assertSame(InventoryAdjustmentReason::TRANSFER, $adjustment->destination);
        $this->assertTrue($adjustment->destinationWarehouse->is($destination));
        $this->assertSame(InvoiceStatus::APPROVED, $adjustment->invoice->status);
        $this->assertSame('2026-12-11', $adjustment->invoice->date->toDateString());
        $this->assertSame('Historical transfer', $adjustment->invoice->description);
        $this->assertEquals($this->user->id, $adjustment->approver_id);
        $this->assertEquals(200, $adjustment->invoice->items()->sole()->amount);
        $this->assertNull($adjustment->invoice->document_id);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($destination)->quantity);
        $this->assertEquals(5, $this->product->fresh()->quantity);
        $this->get(route('inventory_adjustment.show', $adjustment))->assertOk()
            ->assertSee('Secondary')
            ->assertSee('بهای اولیه موجودی انبارها برای این انتقال در دسترس نیست.')
            ->assertDontSee('بهای اولیه موجودی انبارها برای این انتقال در دسترس نیست..');

        $invoice = $adjustment->invoice;
        $migration->down();
        $this->assertModelExists($transfer);
        $this->assertModelMissing($adjustment);
        $this->assertModelMissing($invoice);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($destination)->quantity);
    }

    public function test_new_warehouse_transfer_creates_one_linked_adjustment_and_restores_through_export(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2, 'Transfer note');
        $adjustment = $transfer->inventoryAdjustment()->sole();
        $this->assertSame(InventoryAdjustmentReason::TRANSFER, $adjustment->destination);
        $this->assertSame(InventoryAdjustmentReason::TRANSFER, $adjustment->reason);
        $this->assertSame(InvoiceStatus::APPROVED, $adjustment->invoice->status);
        $this->assertEquals(2, $adjustment->quantity);
        $this->assertEquals(100, $adjustment->unit_cost);
        $this->assertEquals(200, $adjustment->invoice->amount);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($destination)->quantity);
        $this->assertEquals(5, $adjustment->stock_before);
        $this->assertEquals(5, $adjustment->source_stock_before);
        $this->assertEquals(0, $adjustment->destination_stock_before);
        $this->assertEquals(100, $adjustment->source_cost_before);
        $this->assertEquals(100, $adjustment->destination_cost_before);
        $this->assertWarehouseAndLedgerValue(500, $destination);
        $this->assertEquals(-2, $this->movements($this->warehouse)->sole()['stock_delta']);

        $data = FiscalYearService::exportData($this->year->id);
        $restored = FiscalYearService::importData($data, ['name' => 'Restored Company', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $restored->id]);
        $restoredTransfer = WarehouseTransfer::sole();
        $this->assertNotSame($transfer->id, $restoredTransfer->id);
        $restoredAdjustment = $restoredTransfer->inventoryAdjustment()->sole();
        $this->assertEquals(200, $restoredAdjustment->invoice->amount);
        $this->assertEquals($restoredTransfer->to_warehouse_id, $restoredAdjustment->destination_warehouse_id);
        $this->assertEquals(5, ProductService::recalculateQuantity(Product::sole()));
    }

    public function test_quantity_recalculation_preserves_opening_stock_and_history_across_transfers(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
        $adjustment = $transfer->inventoryAdjustment()->sole();
        $purchaseItem = Invoice::where('invoice_type', InvoiceType::BUY)->firstOrFail()->items()->sole();

        $this->product->update(['quantity' => 99]);
        WarehouseProductStock::query()->where('product_id', $this->product->id)->update(['quantity' => 99]);
        InvoiceItem::query()->whereIn('invoice_id', [$purchaseItem->invoice_id, $adjustment->invoice_id])
            ->update(['quantity_at' => 99]);

        $this->assertEquals(5, ProductService::recalculateQuantity($this->product));
        $this->assertEquals([3, 100], [$this->stock()->quantity, $this->stock()->average_cost]);
        $this->assertEquals([2, 100], [$this->stock($destination)->quantity, $this->stock($destination)->average_cost]);
        $this->assertEquals(5, $this->stock()->quantity + $this->stock($destination)->quantity);
        $this->assertEquals(0, $purchaseItem->fresh()->quantity_at);
        $this->assertEquals(5, $adjustment->invoice->items()->sole()->fresh()->quantity_at);
        $this->assertEquals(2, $adjustment->invoice->items()->sole()->quantity);

        $this->user->givePermissionTo(Permission::findOrCreate('products.show', 'web'));
        $historyResponse = $this->get(route('products.show', $this->product))->assertOk();
        $transferRow = collect(explode('</tr>', $historyResponse->getContent()))
            ->first(fn (string $row) => str_contains($row, route('invoices.show', $adjustment->invoice_id)));
        $this->assertNotNull($transferRow);
        $this->assertStringContainsString(formatNumber(5), $transferRow);

        $this->assertEquals(5, ProductService::recalculateQuantity($this->product));
        $this->assertEquals([3, 100], [$this->stock()->quantity, $this->stock()->average_cost]);
        $this->assertEquals([2, 100], [$this->stock($destination)->quantity, $this->stock($destination)->average_cost]);
    }

    public function test_quantity_recalculation_reconciles_same_day_transfer_and_loss_with_different_id_sequences(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        // Advance the invoice sequence independently of documents on both SQLite and MariaDB.
        $purchase = Invoice::where('invoice_type', InvoiceType::BUY)->sole();
        $unusedDraft = $purchase->replicate(['document_id', 'status', 'number']);
        $unusedDraft->forceFill([
            'id' => max($purchase->id, $purchase->document_id) + 10,
            'number' => $purchase->number + 1,
            'status' => InvoiceStatus::UNAPPROVED,
            'date' => '2026-12-15',
        ])->save();
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
        $loss = $this->createDraft(['quantity' => 1]);
        $this->post(route('inventory_adjustment.approve', $loss), ['confirm' => 1])->assertSessionHasNoErrors();
        $this->assertGreaterThan($loss->invoice->document_id, $transfer->inventoryAdjustment->invoice_id);
        $this->assertEquals(3, $loss->fresh()->source_stock_before);

        $this->product->update(['quantity' => 99]);
        WarehouseProductStock::query()->where('product_id', $this->product->id)->update(['quantity' => 99]);
        for ($run = 0; $run < 2; $run++) {
            $this->assertEquals(4, ProductService::recalculateQuantity($this->product));
            $this->assertEquals(2, $this->stock()->quantity);
            $this->assertEquals(2, $this->stock($destination)->quantity);
            $this->assertEquals(4, $this->stock()->quantity + $this->stock($destination)->quantity);
            $this->assertEquals(5, $transfer->inventoryAdjustment->invoice->items()->sole()->quantity_at);
            $this->assertEquals(5, $loss->invoice->items()->sole()->quantity_at);
        }
    }

    #[TestWith([0])]
    #[TestWith([3])]
    public function test_quantity_recalculation_rebuilds_warehouse_without_adjustment_snapshot(int $legacyOpening): void
    {
        $this->stock()->update(['quantity' => 5 + $legacyOpening]);
        $this->product->update(['quantity' => 5 + $legacyOpening]);
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $thirdWarehouse = Warehouse::create(['name' => 'Third', 'code' => 'THIRD']);
        $purchase = $this->purchase('2026-12-11', 4, 100, warehouse: $thirdWarehouse);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        app(WarehouseService::class)->transfer($this->product->fresh(), $this->warehouse, $destination, 2);
        $this->product->update(['quantity' => 99]);
        WarehouseProductStock::query()->where('product_id', $this->product->id)->update(['quantity' => 99]);

        for ($run = 0; $run < 2; $run++) {
            $this->assertEquals(9 + $legacyOpening, ProductService::recalculateQuantity($this->product));
            $this->assertEquals(3 + $legacyOpening, $this->stock()->quantity);
            $this->assertEquals(2, $this->stock($destination)->quantity);
            $this->assertEquals(4, $this->stock($thirdWarehouse)->quantity);
            $this->assertEquals(9 + $legacyOpening, WarehouseProductStock::where('product_id', $this->product->id)->sum('quantity'));
        }
    }

    public function test_quantity_recalculation_rejects_unreconciled_legacy_warehouse_openings(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        foreach (['Third', 'Fourth'] as $name) {
            $warehouse = Warehouse::create(['name' => $name, 'code' => strtoupper($name)]);
            WarehouseProductStock::create([
                'product_id' => $this->product->id, 'warehouse_id' => $warehouse->id,
                'quantity' => 3, 'average_cost' => 100,
            ]);
        }
        $this->product->update(['quantity' => 11]);
        app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
        $this->assertEquals(11, ProductService::recalculateQuantity($this->product));
        $this->assertEquals(11, WarehouseProductStock::where('product_id', $this->product->id)->sum('quantity'));

        WarehouseProductStock::where('product_id', $this->product->id)
            ->whereNotIn('warehouse_id', [$this->warehouse->id, $destination->id])->update(['quantity' => 99]);
        try {
            ProductService::recalculateQuantity($this->product);
            $this->fail('An ambiguous legacy opening must be reported.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }
        $this->assertEquals(11, $this->product->fresh()->quantity);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($destination)->quantity);
    }

    public function test_product_seed_transfer_can_be_unapproved_using_its_captured_stock_snapshot(): void
    {
        $damagedWarehouse = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        (new ProductSeeder)->run();

        $adjustment = InventoryAdjustment::query()->whereNotNull('warehouse_transfer_id')->firstOrFail();
        $transfer = $adjustment->warehouseTransfer;
        $sourceBefore = $adjustment->source_stock_before;
        $sourceCostBefore = $adjustment->source_cost_before;
        $destinationBefore = $adjustment->destination_stock_before;
        $destinationCostBefore = $adjustment->destination_cost_before;
        $productBefore = $adjustment->stock_before;

        $this->assertFalse($adjustment->isRecordedWarehouseTransfer());
        $this->assertNotNull($sourceBefore);
        $this->assertNotNull($sourceCostBefore);
        $this->assertNotNull($destinationBefore);
        $this->assertNotNull($destinationCostBefore);
        $this->assertNotNull($productBefore);

        $this->assertEquals($productBefore, ProductService::recalculateQuantity($adjustment->product));
        $this->assertEquals($productBefore, WarehouseProductStock::where('product_id', $adjustment->product_id)->sum('quantity'));

        $this->post(route('inventory_adjustment.unapprove', $adjustment))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('warehouse_transfers', ['id' => $transfer->id]);
        $this->assertEquals($sourceBefore, WarehouseProductStock::where('product_id', $adjustment->product_id)
            ->where('warehouse_id', $adjustment->warehouse_id)->value('quantity'));
        $this->assertEquals($sourceCostBefore, WarehouseProductStock::where('product_id', $adjustment->product_id)
            ->where('warehouse_id', $adjustment->warehouse_id)->value('average_cost'));
        $this->assertEquals($destinationBefore, WarehouseProductStock::where('product_id', $adjustment->product_id)
            ->where('warehouse_id', $damagedWarehouse->id)->value('quantity'));
        $this->assertEquals($destinationCostBefore, WarehouseProductStock::where('product_id', $adjustment->product_id)
            ->where('warehouse_id', $damagedWarehouse->id)->value('average_cost'));
        $this->assertEquals($productBefore, $adjustment->product->refresh()->quantity);
    }

    public function test_transfer_and_stock_changes_roll_back_if_adjustment_creation_fails(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        InvoiceItem::creating(fn () => throw new \RuntimeException('Unable to write the adjustment item.'));

        try {
            app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
            $this->fail('The failed adjustment did not abort the transfer.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to write the adjustment item.', $exception->getMessage());
        }

        $this->assertEquals(0, WarehouseTransfer::count());
        $this->assertEquals(0, InventoryAdjustment::count());
        $this->assertEquals(0, Invoice::where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)->count());
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(0, WarehouseProductStock::where('warehouse_id', $destination->id)->count());
    }

    public function test_adjustment_can_transfer_to_selected_warehouse_with_a_reason_and_editable_cost(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $this->get(route('inventory_adjustment.create'))->assertOk()->assertSee('name="destination_warehouse_id"', false);
        $this->post(route('inventory_adjustment.store'), $this->draftData([
            'destination' => InventoryAdjustmentReason::TRANSFER->value,
            'destination_warehouse_id' => $this->warehouse->id,
        ]))->assertSessionHasErrors('destination_warehouse_id');
        $draft = $this->createDraft([
            'reason' => InventoryAdjustmentReason::BROKEN->value,
            'destination' => InventoryAdjustmentReason::TRANSFER->value,
            'destination_warehouse_id' => $destination->id,
            'unit_cost' => 130,
        ]);
        $this->assertSame(InventoryAdjustmentReason::BROKEN, $draft->reason);
        $this->assertTrue($draft->destinationWarehouse->is($destination));
        foreach ([route('inventory_adjustment.index'), route('inventory_adjustment.show', $draft)] as $url) {
            $this->get($url)->assertOk()->assertSee('انبار مقصد')->assertSee('Secondary')->assertSee('خراب شده');
        }
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $transfer = $draft->refresh()->warehouseTransfer;
        $this->assertTrue($transfer->toWarehouse->is($destination));
        $this->assertTrue($transfer->inventoryAdjustment()->sole()->is($draft));
        $this->assertEquals(130, $transfer->unit_cost);
        $this->assertWarehouseAndLedgerValue(500, $destination);
        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertModelMissing($transfer);
        $this->assertTrue($draft->refresh()->destinationWarehouse->is($destination));
        $this->assertEquals(5, $this->stock()->quantity);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertTrue($draft->refresh()->warehouseTransfer->toWarehouse->is($destination));
    }

    public function test_user_can_change_the_unit_cost_of_a_loss_and_reverse_its_valuation(): void
    {
        $draft = $this->createDraft(['unit_cost' => '۱۲۰']);
        $this->assertEquals(120, $draft->invoice->items()->sole()->unit_price);
        $this->get(route('inventory_adjustment.edit', $draft))->assertOk()->assertSee('120');
        $this->put(route('inventory_adjustment.update', $draft), $this->draftData(['unit_cost' => 130]))->assertSessionHasNoErrors();
        $this->assertEquals(260, $draft->invoice->fresh()->amount);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(130, $draft->refresh()->unit_cost);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(80, $this->stock()->average_cost);
        $this->assertEquals(80, $this->product->fresh()->average_cost);
        $this->assertEquals(260, $draft->document->transactions()->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertEquals(0, $draft->document->transactions()->sum('value'));
        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(100, $this->stock()->average_cost);
        $this->assertEquals(100, $this->product->fresh()->average_cost);
        $this->assertEquals(130, $draft->refresh()->unit_cost);
    }

    public function test_untouched_draft_uses_the_current_warehouse_cost_when_approved(): void
    {
        $draft = $this->createDraft(['unit_cost' => '']);
        $this->assertFalse($draft->manual_unit_cost);
        $this->assertNull($draft->unit_cost);
        $this->assertEquals(100, $draft->invoice->items()->sole()->unit_price);

        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 200), 'approved');
        $this->assertEquals(150, $this->stock()->average_cost);
        $this->get(route('inventory_adjustment.edit', $draft))->assertOk()->assertSee('row.unit_cost ??');

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertFalse($draft->refresh()->manual_unit_cost);
        $this->assertEquals(150, $draft->unit_cost);
        $this->assertEquals(300, $draft->invoice->fresh()->amount);
        $this->assertEquals(150, $this->stock()->average_cost);
        $this->assertEquals(8, $this->stock()->quantity);
        $this->assertEquals(1200, app(WarehouseDashboardService::class)->report()['rows']->sole()['inventory_account']);

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertNull($draft->refresh()->unit_cost);

        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 300), 'approved');
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(200, $draft->refresh()->unit_cost);
        $this->assertEquals(200, $this->stock()->average_cost);
    }

    public function test_untouched_transfer_draft_uses_the_current_warehouse_cost_when_approved(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $draft = $this->createDraft(['destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value, 'unit_cost' => '']);
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 200), 'approved');

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertFalse($draft->refresh()->manual_unit_cost);
        $this->assertEquals(150, $draft->warehouseTransfer->unit_cost);
        $this->assertWarehouseAndLedgerValue(1500, $damaged);
    }

    public function test_legacy_draft_with_a_stale_cost_requires_confirmation_by_editing(): void
    {
        $draft = $this->createDraft(['unit_cost' => 100]);
        $draft->forceFill(['manual_unit_cost' => null])->save();
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 200), 'approved');

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('unit_cost');
        $this->assertNull($draft->refresh()->approved_at);
        $this->assertEquals(10, $this->stock()->quantity);

        $this->put(route('inventory_adjustment.update', $draft), $this->draftData(['unit_cost' => 130]))->assertSessionHasNoErrors();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertTrue($draft->refresh()->manual_unit_cost);
        $this->assertEquals(130, $draft->unit_cost);
        $this->assertEquals(155, $this->stock()->average_cost);
    }

    public function test_user_can_change_transfer_unit_cost_without_changing_total_inventory_value(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $draft = $this->createDraft(['destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value, 'unit_cost' => 130]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $transfer = $draft->refresh()->warehouseTransfer;
        $this->assertEquals(130, $transfer->unit_cost);
        $this->assertTrue($transfer->inventoryAdjustment()->sole()->is($draft));
        $this->assertEquals(80, $this->stock()->average_cost);
        $this->assertEquals(130, $this->stock($damaged)->average_cost);
        $this->assertWarehouseAndLedgerValue(500, $damaged);
        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertModelMissing($transfer);
        $this->assertEquals(100, $this->stock()->average_cost);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_unavailable_custom_unit_cost_does_not_change_stock_or_posting(): void
    {
        $draft = $this->createDraft(['unit_cost' => 300]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('unit_cost');
        $this->assertNull($draft->refresh()->approved_at);
        $this->assertNull($draft->invoice->document_id);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(100, $this->stock()->average_cost);
    }

    public function test_loss_cost_rounding_requires_confirmation_and_saves_the_rounded_average(): void
    {
        $draft = $this->createDraft(['unit_cost' => 101]);
        $this->post(route('inventory_adjustment.approve', $draft))
            ->assertRedirect(route('inventory_adjustment.show', $draft));
        $this->assertNull($draft->refresh()->approved_at);
        $this->get(route('inventory_adjustment.show', $draft))->assertSee(__('Average cost rounding may cause a small difference in inventory value.'));

        $this->post(route('inventory_adjustment.approve', $draft), ['confirm' => 1])->assertSessionHasNoErrors();
        $this->assertNotNull($draft->refresh()->approved_at);
        $this->assertEquals([3, 99.33], [$this->stock()->quantity, $this->stock()->average_cost]);
        $this->assertEquals(298, app(WarehouseDashboardService::class)->report()['rows']->sole()['inventory_account']);
    }

    public function test_transfer_cost_rounding_requires_confirmation_and_uses_the_rounded_average(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        WarehouseProductStock::create(['product_id' => $this->product->id, 'warehouse_id' => $damaged->id, 'quantity' => 1, 'average_cost' => 80]);
        $draft = $this->createDraft(['destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value]);

        $this->post(route('inventory_adjustment.approve', $draft))
            ->assertRedirect(route('inventory_adjustment.show', $draft));
        $this->assertNull($draft->refresh()->approved_at);

        $this->post(route('inventory_adjustment.approve', $draft), ['confirm' => 1])->assertSessionHasNoErrors();
        $this->assertNotNull($draft->refresh()->warehouse_transfer_id);
        $this->assertEquals([3, 100], [$this->stock()->quantity, $this->stock()->average_cost]);
        $this->assertEquals([3, 93.33], [$this->stock($damaged)->quantity, $this->stock($damaged)->average_cost]);
    }

    public function test_unapproving_a_damaged_warehouse_transfer_restores_both_warehouse_costs(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $this->stock()->update(['average_cost' => 0]);
        WarehouseProductStock::create(['product_id' => $this->product->id, 'warehouse_id' => $damaged->id, 'quantity' => 1, 'average_cost' => 81]);
        $draft = $this->createDraft(['destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value]);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $transfer = $draft->refresh()->warehouseTransfer;
        $this->assertEquals(27, $this->stock($damaged)->average_cost);

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $draft->invoice->status);
        $this->assertModelMissing($transfer);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(0, $this->stock()->average_cost);
        $this->assertEquals(1, $this->stock($damaged)->quantity);
        $this->assertEquals(81, $this->stock($damaged)->average_cost);
    }

    public function test_unapproval_with_a_later_product_movement_preserves_posting_and_stock(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $posted = $draft->refresh()->document;
        $this->travel(1)->hours();
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-13', 2, 200), 'approved');

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasErrors('status');
        $this->assertSame(InvoiceStatus::APPROVED, $draft->invoice->status);
        $this->assertModelExists($posted);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(140, $this->product->refresh()->average_cost);
    }

    public function test_net_zero_invoice_movements_posted_after_a_loss_block_unapproval(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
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

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasErrors('status');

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

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('quantity');

        $this->assertNull($draft->refresh()->approved_at);
        $this->assertNull($draft->document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_adjustment_cannot_be_approved_without_permission_or_in_a_closed_year(): void
    {
        $draft = $this->createDraft();
        $this->user->revokePermissionTo('inventory_adjustment.*');
        $this->post(route('inventory_adjustment.approve', $draft))->assertForbidden();

        $this->user->givePermissionTo('inventory_adjustment.*');
        $this->year->update(['closed_at' => now()]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('fiscal_year');
        $this->assertNull($draft->refresh()->approved_at);
    }

    public function test_super_admin_can_manage_adjustments_without_adjustment_permission(): void
    {
        $draft = $this->createDraft();
        $permission = Permission::findByName('inventory_adjustment.*', 'web');
        $this->user->revokePermissionTo($permission);

        $superAdmin = Role::findOrCreate('Super-Admin', 'web');
        $superAdmin->revokePermissionTo($permission);
        $this->user->assignRole($superAdmin);

        $this->assertFalse($this->user->getAllPermissions()->contains('name', 'inventory_adjustment.*'));

        $this->get(route('inventory_adjustment.index'))->assertOk();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
    }

    public function test_invoice_wildcard_does_not_grant_adjustment_access(): void
    {
        $draft = $this->createDraft();
        $this->user->revokePermissionTo('inventory_adjustment.*');
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.*', 'guard_name' => 'web']));

        $this->get(route('inventory_adjustment.edit', $draft))->assertForbidden();
        $this->getJson(route('inventory_adjustment.edit-search-products', ['q' => $this->product->name]))->assertForbidden();
        $this->post(route('invoices.change-status', [$draft->invoice, 'approved']))->assertForbidden();
        $this->assertFalse($draft->invoice->refresh()->status->isApproved());
        $this->assertNull($draft->invoice->document_id);
        $this->assertEquals(5, $this->stock()->quantity);

        $this->user->givePermissionTo('inventory_adjustment.*');
        $this->get(route('inventory_adjustment.edit', $draft))->assertOk();
        $this->post(route('invoices.change-status', [$draft->invoice, 'approved']))->assertSessionHasNoErrors();
        $this->assertTrue($draft->invoice->refresh()->status->isApproved());

        $this->user->revokePermissionTo('inventory_adjustment.*');
        $this->post(route('invoices.change-status', [$draft->invoice, 'unapproved']))->assertForbidden();
        $this->post(route('invoices.approve', $draft->invoice))->assertForbidden();
        $this->assertTrue($draft->invoice->refresh()->status->isApproved());
        $this->assertNotNull($draft->invoice->document_id);
        $this->assertEquals(3, $this->stock()->quantity);

        $this->user->givePermissionTo('inventory_adjustment.*');
        $this->put(route('invoices.update', $draft->invoice), [])->assertNotFound();
        $this->delete(route('invoices.destroy', $draft->invoice))->assertNotFound();
        $this->get(route('invoices.print', $draft->invoice))->assertNotFound();
    }

    public function test_group_operations_require_adjustment_permission_for_dependent_invoices(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $purchase = $this->purchase('2026-12-12', 1, 100);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $draft = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $documentId = $draft->invoice->fresh()->document_id;

        $this->user->revokePermissionTo('inventory_adjustment.*');
        $this->post(route('invoices.group-action', $purchase))->assertForbidden();
        $this->assertTrue($purchase->fresh()->status->isApproved());
        $this->assertTrue($draft->invoice->fresh()->status->isApproved());
        $this->assertEquals($documentId, $draft->invoice->fresh()->document_id);
        $this->assertEquals(4, $this->stock()->quantity);

        $this->user->givePermissionTo('inventory_adjustment.*');
        $this->post(route('invoices.group-action', $purchase))->assertSessionHasNoErrors();
        $this->user->revokePermissionTo('inventory_adjustment.*');
        $this->post(route('invoices.inactive.approve'))->assertForbidden();
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $purchase->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $draft->invoice->fresh()->status);
        $this->assertNull($draft->invoice->fresh()->document_id);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_api_adjustment_approval_requires_permission_and_rounding_confirmation(): void
    {
        $draft = $this->createDraft(['unit_cost' => 101]);
        $this->user->givePermissionTo(Permission::findOrCreate('api.access'), Permission::findOrCreate('invoices.approve'));
        $this->user->revokePermissionTo('inventory_adjustment.*');
        $token = $this->user->createToken('Invoice approval', ['invoices.approve'])->plainTextToken;
        $url = route('api.invoices.approve', [$this->year->id, $draft->invoice_id]);

        app('auth')->forgetGuards();
        $this->withToken($token)->postJson($url, ['confirm' => true])->assertForbidden();
        $this->assertNull($draft->invoice->fresh()->document_id);
        $this->assertEquals(5, $this->stock()->quantity);

        $this->user->givePermissionTo('inventory_adjustment.*');
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson($url)->assertStatus(409)->assertJsonPath('needs_confirmation', true);
        $this->withToken($token)->postJson($url, ['confirm' => true])->assertOk();
        $this->assertTrue($draft->invoice->fresh()->status->isApproved());
        $this->assertEquals([3, 99.33], [$this->stock()->quantity, $this->stock()->average_cost]);
    }

    public function test_mcp_adjustment_approval_requires_permission_and_rounding_confirmation(): void
    {
        $draft = $this->createDraft(['unit_cost' => 101]);
        $this->user->givePermissionTo(Permission::findOrCreate('api.access'), Permission::findOrCreate('invoices.approve'));
        $this->user->revokePermissionTo('inventory_adjustment.*');
        $token = $this->user->createToken('Invoice approval', ['invoices.approve'])->plainTextToken;
        $payload = [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'approve_invoice', 'arguments' => [
                'fiscal_year_id' => $this->year->id, 'invoice_id' => $draft->invoice_id, 'confirm' => true,
            ]],
        ];

        $this->withToken($token)->postJson('/api/mcp', $payload)->assertOk()->assertJsonPath('result.isError', true);
        $this->assertNull($draft->invoice->fresh()->document_id);
        $this->assertEquals(5, $this->stock()->quantity);

        $this->user->givePermissionTo('inventory_adjustment.*');
        $payload['params']['arguments']['confirm'] = false;
        $this->withToken($token)->postJson('/api/mcp', $payload)->assertOk()->assertJsonPath('result.isError', true);
        $this->assertNull($draft->invoice->fresh()->document_id);
        $payload['params']['arguments']['confirm'] = true;
        $this->withToken($token)->postJson('/api/mcp', $payload)->assertOk()->assertJsonMissing(['isError' => true]);
        $this->assertTrue($draft->invoice->fresh()->status->isApproved());
        $this->assertEquals([3, 99.33], [$this->stock()->quantity, $this->stock()->average_cost]);
    }

    public function test_bulk_reactivation_requires_confirmation_when_updated_purchase_causes_loss_rounding(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $purchase = $this->purchase('2026-12-12', 1, 100);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        $draft = $this->createDraft(['unit_cost' => 101]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertTrue($draft->invoice->fresh()->status->isApproved());

        $this->post(route('invoices.group-action', $purchase))->assertSessionHasNoErrors();
        $purchase->items()->sole()->update(['quantity' => 3, 'amount' => 300]);
        $purchase->update(['amount' => 300]);

        $this->post(route('invoices.inactive.approve'))
            ->assertRedirect(route('invoices.inactive'))
            ->assertSessionHas('warning', __('Average cost rounding may cause a small difference in inventory value.'));
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $purchase->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $draft->invoice->fresh()->status);
        $this->assertNull($draft->invoice->fresh()->document_id);
        $this->assertEquals(5, $this->stock()->quantity);

        $this->get(route('invoices.inactive'))->assertOk()
            ->assertSee(__('Average cost rounding may cause a small difference in inventory value.'))
            ->assertSee(__('Confirm and approve all'));

        $this->post(route('invoices.inactive.approve'), ['confirm_inventory_adjustments' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($purchase->fresh()->status->isApproved());
        $this->assertTrue($draft->invoice->fresh()->status->isApproved());
        $this->assertNotNull($draft->invoice->fresh()->document_id);
        $this->assertEquals([6, 99.67], [$this->stock()->quantity, $this->stock()->average_cost]);
    }

    public function test_recalculate_quantity_orders_same_day_losses_with_invoice_postings(): void
    {
        // Create the first invoice earliest, but post it after the second invoice and the loss.
        $laterPosting = $this->purchase('2026-12-15', 3, 100);
        $earlierPosting = $this->purchase('2026-12-11', 2, 100);
        (new InvoiceService)->changeInvoiceStatus($earlierPosting, 'approved');

        $draft = $this->createDraft(['date' => formatDate('2026-12-12'), 'quantity' => 1]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        (new InvoiceService)->changeInvoiceStatus($laterPosting, 'approved');

        $sameDay = '2026-12-13';
        $laterPosting->updateQuietly(['date' => $sameDay]);
        $earlierPosting->updateQuietly(['date' => $sameDay]);
        $draft->invoice->updateQuietly(['date' => $sameDay]);

        $this->assertEquals(9, ProductService::recalculateQuantity($this->product->fresh()));
        $this->assertEquals(5, $earlierPosting->items()->sole()->fresh()->quantity_at);
        $this->assertEquals(6, $laterPosting->items()->sole()->fresh()->quantity_at);
    }

    public function test_inventory_adjustment_permission_is_seeded_without_automatic_role_assignment(): void
    {
        app(RolesAndPermissionsSeeder::class)->seedPermissionsAndRoles();

        $permission = Permission::findByName('inventory_adjustment.*', 'web');
        foreach (['Super-Admin', __('Admin'), __('Accountant'), __('Warehousekeeper')] as $roleName) {
            $this->assertFalse(Role::findByName($roleName, 'web')->hasPermissionTo($permission), $roleName);
        }
        $this->assertFalse(Role::findByName(__('Seller'), 'web')->hasPermissionTo($permission));

        $warehousekeeper = Role::findByName(__('Warehousekeeper'), 'web');
        $warehousekeeper->givePermissionTo($permission);
        app(RolesAndPermissionsSeeder::class)->seedPermissionsAndRoles();
        $this->assertTrue($warehousekeeper->fresh()->hasPermissionTo($permission));
    }

    public function test_permission_migration_creates_adjustment_permission_without_assigning_roles(): void
    {
        $warehousekeeper = Role::create(['name' => __('Warehousekeeper', [], 'fa'), 'guard_name' => 'web']);
        $accountant = Role::create(['name' => __('Accountant', [], 'fa'), 'guard_name' => 'web']);
        $seller = Role::create(['name' => __('Seller', [], 'fa'), 'guard_name' => 'web']);

        app()->setLocale('en');

        $permission = Permission::findByName('inventory_adjustment.*', 'web');
        $this->assertFalse($warehousekeeper->fresh()->hasPermissionTo($permission));
        $this->assertFalse($accountant->fresh()->hasPermissionTo($permission));
        $this->assertFalse($seller->fresh()->hasPermissionTo($permission));
    }

    public function test_fiscal_year_round_trip_preserves_adjustments_and_their_postings(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $loss = $this->createDraft(['quantity' => 1]);
        $transfer = $this->createDraft(['destination' => InventoryAdjustmentReason::DAMAGED_WAREHOUSE->value]);
        $this->post(route('inventory_adjustment.approve', $loss))->assertSessionHasNoErrors();
        $this->post(route('inventory_adjustment.approve', $transfer))->assertSessionHasNoErrors();

        $data = FiscalYearService::exportData($this->year->id);
        $importedYear = FiscalYearService::importData($data, ['name' => 'Restored Company', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $importedYear->id]);

        $importedLoss = InventoryAdjustment::approvedLosses()->sole();
        $this->assertNotSame($loss->id, $importedLoss->id);
        $this->assertEquals($importedYear->id, $importedLoss->document->fiscal_year_id);
        $this->assertEquals(0, $importedLoss->document->transactions()->sum('value'));
        $this->assertEquals(100, $importedLoss->unit_cost);
        $this->assertFalse($importedLoss->manual_unit_cost);
        $this->assertEquals(100, $importedLoss->product_cost_before);
        $this->assertSame(InvoiceType::INVENTORY_ADJUSTMENT, $importedLoss->invoice->invoice_type);
        $this->assertSame(InvoiceStatus::APPROVED, $importedLoss->invoice->status);
        $this->assertTrue($importedLoss->invoice->document->is($importedLoss->document));
        $this->assertEquals($data['inventory-adjustments'][0]['invoice']['number'], $importedLoss->invoice->number);

        $importedTransfer = InventoryAdjustment::where('destination', InventoryAdjustmentReason::DAMAGED_WAREHOUSE)->sole();
        $this->assertNotSame($damaged->id, $importedTransfer->warehouseTransfer->to_warehouse_id);
        $this->assertSame('DAMAGED', $importedTransfer->warehouseTransfer->toWarehouse->code);
        $this->assertEquals(4, ProductService::recalculateQuantity($importedLoss->product));
    }

    public function test_linked_document_cannot_be_deleted_independently(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);
        DocumentService::deleteDocument($draft->document()->sole()->id);
    }

    public function test_partial_fiscal_year_export_rejects_approved_losses_without_documents(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);
        FiscalYearService::exportData($this->year->id, ['subjects', 'products']);
    }

    public function test_partial_fiscal_year_restore_requires_and_preserves_loss_postings(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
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
        $this->post(route('inventory_adjustment.store'), $this->draftData($overrides))->assertRedirect()->assertSessionHasNoErrors();

        return InventoryAdjustment::latest('id')->firstOrFail();
    }

    private function draftData(array $overrides): array
    {
        return $overrides + [
            'date' => formatDate(now()),
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
            'destination' => InventoryAdjustmentReason::LOSS->value,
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
