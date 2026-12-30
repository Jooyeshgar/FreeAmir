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
use App\Services\AncillaryCostService;
use App\Services\DocumentService;
use App\Services\FiscalYearService;
use App\Services\InventoryAdjustmentService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\WarehouseDashboardService;
use App\Services\WarehouseService;
use Database\Seeders\ProductSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    public function test_inventory_movements_do_not_store_balance_snapshots(): void
    {
        $columns = ['stock_before', 'source_stock_before', 'destination_stock_before', 'source_cost_before', 'destination_cost_before'];
        foreach (['warehouse_transfers', 'inventory_adjustments'] as $table) {
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column));
            }
        }
        $this->assertFalse(Schema::hasIndex('inventory_adjustments', 'inventory_adjustments_product_approval_index'));
    }

    public function test_empty_adjustment_index_shows_the_centered_message_and_guide(): void
    {
        $this->get(route('inventory_adjustment.index'))
            ->assertOk()
            ->assertSee('<td colspan="9" class="px-4 py-6 text-center text-base-content/50">', false)
            ->assertSee(__('No inventory adjustments found.'))
            ->assertSee('warehouse/inventory-adjustments/inventory-adjustments');
    }

    public function test_transfer_resolution_lists_adjustment_number_and_preserves_the_inactive_draft(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.group-action'));
        $destination = Warehouse::create(['name' => 'Destination', 'code' => 'DEST']);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
        $draft = $this->createDraft(['warehouse_id' => $destination->id, 'number' => 125]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $preview = $this->get(route('warehouses.transfer-conflicts', $transfer))->assertOk()
            ->assertSee(route('inventory_adjustment.show', $draft))->assertSee(formatDocumentNumber(125));
        $this->post(route('warehouses.transfer-resolve', $transfer), ['snapshot' => $preview->viewData('snapshot')])->assertSessionHasNoErrors()->assertRedirect(route('warehouses.transfer-history'));
        $this->assertTrue($draft->refresh()->invoice->status->isApprovedInactive());
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
    }

    public function test_transfer_resolution_reverses_same_second_adjustments_in_approval_order(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.*'));
        $this->freezeTime();
        $destination = Warehouse::create(['name' => 'Destination', 'code' => 'DEST']);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 5);
        $documents = Document::count();

        $later = $this->createDraft(['warehouse_id' => $destination->id, 'date' => formatDate(now()->addDays(2))]);
        $earlier = $this->createDraft(['warehouse_id' => $destination->id, 'date' => formatDate(now()->addDay())]);
        $this->post(route('inventory_adjustment.approve', $earlier))->assertSessionHasNoErrors();
        $this->post(route('inventory_adjustment.approve', $later))->assertSessionHasNoErrors();
        $earlier->refresh();
        $later->refresh();
        $this->assertGreaterThan($later->id, $earlier->id);
        $this->assertLessThan($later->invoice->document_id, $earlier->invoice->document_id);
        $this->assertEquals($earlier->approved_at, $later->approved_at);

        $this->get(route('inventory_adjustment.show', $later))->assertOk()
            ->assertSee(route('inventory_adjustment.unapprove', $later));
        $this->get(route('inventory_adjustment.show', $earlier))->assertOk()
            ->assertDontSee(route('inventory_adjustment.unapprove', $earlier));
        $this->get(route('inventory_adjustment.index'))->assertOk()
            ->assertSee(route('inventory_adjustment.unapprove', $later))
            ->assertDontSee(route('inventory_adjustment.unapprove', $earlier));
        $this->post(route('inventory_adjustment.unapprove', $earlier))->assertSessionHasErrors('status');

        $preview = $this->get(route('warehouses.transfer-conflicts', $transfer))->assertOk()
            ->assertSee(route('inventory_adjustment.show', $later))
            ->assertSee(route('inventory_adjustment.show', $earlier));
        $this->post(route('warehouses.transfer-resolve', $transfer), ['snapshot' => $preview->viewData('snapshot')])
            ->assertSessionHasNoErrors()->assertRedirect(route('warehouses.transfer-history'));

        $this->assertModelMissing($transfer);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $later->fresh()->invoice->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $earlier->fresh()->invoice->status);
        $this->assertEquals($documents, Document::count());
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(0, $this->stock($destination)->quantity);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(100, $this->product->average_cost);
    }

    public function test_transfer_resolution_handles_deadlock_between_adjustment_and_ancillary_cost(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.*'));
        $destination = Warehouse::create(['name' => 'Destination', 'code' => 'DEST']);
        $customer = Customer::factory()->withGroup()->withSubject()->create(['fiscal_year_id' => $this->year->id]);
        $day1 = now()->startOfDay()->toDateString();
        $day3 = now()->startOfDay()->addDays(2)->toDateString();
        $day4 = now()->startOfDay()->addDays(3)->toDateString();
        $day5 = now()->startOfDay()->addDays(4)->toDateString();

        $this->travelTo(now()->startOfDay());
        $buy = InvoiceService::createInvoice(
            $this->user,
            [
                'title' => 'Opening Buy',
                'date' => $day1,
                'invoice_type' => InvoiceType::BUY,
                'customer_id' => $customer->id,
                'warehouse_id' => $this->warehouse->id,
                'document_number' => 501,
                'number' => 501,
            ],
            [[
                'itemable_type' => 'product',
                'itemable_id' => $this->product->id,
                'quantity' => 5,
                'unit' => 100,
                'discount' => 0,
                'vat' => 0,
            ]],
            true
        )['invoice'];
        $cost = AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $buy->id,
            'customer_id' => $customer->id,
            'fiscal_year_id' => $this->year->id,
            'date' => $day1,
            'type' => 'Shipping',
            'amount' => 50,
            'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $this->product->id, 'amount' => 50]],
        ], true)['ancillaryCost'];
        $this->assertTrue($cost->refresh()->status->isApproved());

        $this->travelTo(now()->startOfDay()->addDay());
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 5);

        $this->travelTo(now()->startOfDay()->addDays(2));
        $sale = InvoiceService::createInvoice(
            $this->user,
            [
                'title' => 'Later Sale',
                'date' => $day3,
                'invoice_type' => InvoiceType::SELL,
                'customer_id' => $customer->id,
                'warehouse_id' => $destination->id,
                'document_number' => 502,
                'number' => 502,
            ],
            [[
                'itemable_type' => 'product',
                'itemable_id' => $this->product->id,
                'quantity' => 1,
                'unit' => 150,
                'discount' => 0,
                'vat' => 0,
            ]],
            false
        )['invoice'];
        (new InvoiceService)->changeInvoiceStatus($sale, 'approved');
        $this->assertTrue($sale->refresh()->status->isApproved());

        $this->travelTo(now()->startOfDay()->addDays(3));
        $adjustment = $this->createDraft(['warehouse_id' => $destination->id, 'date' => formatDate($day4), 'quantity' => 1]);
        $this->post(route('inventory_adjustment.approve', $adjustment))->assertSessionHasNoErrors();
        $this->assertTrue($adjustment->refresh()->invoice->status->isApproved());

        $this->travelTo(now()->startOfDay()->addDays(4));
        DB::table('ancillary_costs')->where('id', $cost->id)->update(['date' => $day5]);
        DB::table('documents')->where('id', $cost->document_id)->update(['created_at' => now()]);

        // Confirm mutual standalone deadlock before resolution.
        $this->assertFalse(AncillaryCostService::getChangeStatusValidation($cost->refresh())['allowed']);
        try {
            (new InvoiceService)->changeInvoiceStatus($adjustment->invoice->refresh(), 'unapproved');
            $this->fail('Expected standalone adjustment unapproval to be blocked by the later ancillary cost posting.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $preview = $this->get(route('warehouses.transfer-conflicts', $transfer))->assertOk();
        $this->post(route('warehouses.transfer-resolve', $transfer), ['snapshot' => $preview->viewData('snapshot')])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('warehouses.transfer-history'));

        $this->assertModelMissing($transfer);
        $this->assertTrue($buy->refresh()->status->isApproved());
        $this->assertTrue($sale->refresh()->status->isApprovedInactive());
        $this->assertTrue($adjustment->refresh()->invoice->status->isApprovedInactive());
        $this->assertTrue($cost->refresh()->status->isApprovedInactive());
        $this->assertEquals(10, $this->stock()->quantity);
        $this->assertEquals(0, $this->stock($destination)->quantity);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
    }

    public function test_bulk_reactivation_restores_transfer_chain_before_dependent_adjustment(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.*'));
        $middle = Warehouse::create(['name' => 'Middle', 'code' => 'MID']);
        $destination = Warehouse::create(['name' => 'Destination', 'code' => 'DEST']);
        $warehouse = app(WarehouseService::class);
        $first = $warehouse->transfer($this->product, $this->warehouse, $middle, 5);
        $second = $warehouse->transfer($this->product, $middle, $destination, 3);
        $adjustment = $this->createDraft(['warehouse_id' => $destination->id]);
        $this->post(route('inventory_adjustment.approve', $adjustment))->assertSessionHasNoErrors();

        $invoice = $adjustment->invoice;
        $service = app(InvoiceService::class);
        $service->changeInvoiceStatus($invoice, 'approved_inactive');
        $warehouse->deleteTransfer($second, deactivate: true);
        $warehouse->deleteTransfer($first, deactivate: true);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->refresh()->status);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(0, $this->stock($middle)->quantity);
        $this->assertEquals(0, $this->stock($destination)->quantity);
        $documents = Document::count();

        $this->post(route('invoices.inactive.approve'), ['transfer_ids' => $first->id.','.$second->id])
            ->assertRedirect(route('invoices.index', ['invoice_type' => InvoiceType::BUY->valueName()]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($first->refresh()->is_active);
        $this->assertTrue($second->refresh()->is_active);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->refresh()->status);
        $this->assertSame($documents + 1, Document::count());
        $this->assertEquals(3, ProductService::recalculateQuantity($this->product));
        $this->assertEquals(0, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($middle)->quantity);
        $this->assertEquals(1, $this->stock($destination)->quantity);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
    }

    public function test_manual_adjustment_number_is_editable_unique_and_advances_the_default(): void
    {
        $draft = $this->createDraft(['number' => '۱۲۵']);
        $this->assertEquals(125, $draft->invoice->number);
        $this->assertEquals(126, $this->createDraft()->invoice->number);
        $this->put(route('inventory_adjustment.update', $draft), $this->draftData(['number' => 126, 'edit_version' => $this->editVersion($draft)]))->assertSessionHasErrors('number');
        $this->put(route('inventory_adjustment.update', $draft), $this->draftData(['number' => 127, 'edit_version' => $this->editVersion($draft)]))->assertSessionHasNoErrors();
        $this->assertEquals(127, $draft->refresh()->invoice->number);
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
            ->assertSee(route('invoices.sort-numbers.preview', ['fiscal_year_id' => $this->year->id]))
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
        $purchase = $this->purchase('2026-12-11', 1, 100);
        $draft = $this->createDraft();

        foreach ([route('inventory_adjustment.index'), route('inventory_adjustment.show', $draft)] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-tip="'.__('Warnings').':', false)
                ->assertSee(route('inventory_adjustment.approve', $draft))
                ->assertSee('data-confirm-message="'.__('This invoice has warnings for change its status, are you sure to change status?').'"', false)
                ->assertSee('data-warning="'.__('Warnings').':', false)
                ->assertSee(__('Buy Invoices').': '.formatDocumentNumber($purchase->number))
                ->assertSee('onsubmit="return window.confirm(this.dataset.warning', false)
                ->assertSee('name="confirm" value="1"', false);
        }

        $this->post(route('inventory_adjustment.approve', $draft))->assertRedirect(route('inventory_adjustment.show', $draft));
        $this->assertSame(InvoiceStatus::PENDING, $draft->invoice->refresh()->status);
        $this->post(route('inventory_adjustment.approve', $draft), ['confirm' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($draft->invoice->refresh()->status->isApproved());
    }

    public function test_adjustment_actions_explain_closed_year_and_purchase_only_controls(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.transfer'), Permission::findOrCreate('invoices.sort-numbers'));
        $this->user->fiscalYears()->attach(FiscalYear::factory()->create(['year' => 1404]));
        $draft = $this->createDraft();
        $this->year->update(['closed_at' => now()]);

        $this->get(route('inventory_adjustment.index'))->assertOk()
            ->assertSee(__('Sort invoice numbers'))
            ->assertDontSee(route('invoices.sort-numbers.preview'))
            ->assertDontSee(route('invoices.sort-numbers'))
            ->assertDontSee(route('inventory_adjustment.approve', $draft))
            ->assertSee('data-tip="'.__('This fiscal year is already closed.').'"', false);

        $this->get(route('inventory_adjustment.show', $draft))->assertOk()
            ->assertSee('data-tip="'.__('This fiscal year is already closed.').'"', false)
            ->assertSee('data-tip="'.__('Fiscal year transfer is unavailable for inventory adjustments.').'"', false)
            ->assertDontSee(route('inventory_adjustment.edit', $draft));
    }

    public function test_adjustment_details_use_matching_small_actions_with_back_on_the_right(): void
    {
        $adjustment = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $adjustment))->assertSessionHasNoErrors();
        app()->setLocale('fa');

        $response = $this->get(route('inventory_adjustment.show', $adjustment))->assertOk();

        $response->assertSee('dir="rtl" class="flex w-full min-w-0 flex-nowrap items-center gap-2 overflow-x-auto', false)
            ->assertSee('flex shrink-0 flex-nowrap items-center gap-2 ms-auto', false)
            ->assertSee(route('inventory_adjustment.unapprove', $adjustment))
            ->assertDontSee(route('invoices.approve', $adjustment->invoice))
            ->assertDontSee('lg:btn-md', false);
        $actions = str($response->getContent())->after('id="adjustment-actions"')->before('</section>');
        preg_match_all('/class="(btn btn-sm [^"]+)"/', (string) $actions, $matches);
        $this->assertCount(5, $matches[1]);
        foreach ($matches[1] as $classes) {
            $this->assertStringContainsString('w-auto shrink-0 whitespace-nowrap', $classes);
        }
        $response->assertSee('badge badge-sm md:badge-md lg:badge-lg h-auto whitespace-nowrap py-1', false);
        $response->assertSee('ویرایش')->assertDontSee('ویرایش فاکتور');
    }

    public function test_approved_adjustment_can_be_deactivated_and_reactivated_from_details(): void
    {
        $adjustment = $this->createDraft();
        $showUrl = route('inventory_adjustment.show', $adjustment);
        $this->get($showUrl)->assertOk()->assertDontSee('name="inactive"', false);

        $this->post(route('inventory_adjustment.approve', $adjustment))->assertSessionHasNoErrors();
        $documentId = $adjustment->invoice->fresh()->document_id;

        $this->get($showUrl)->assertOk()
            ->assertSee('name="inactive" value="1"', false)
            ->assertSee(__('Approve inactive'));
        $this->post(route('inventory_adjustment.unapprove', $adjustment), ['inactive' => 1])
            ->assertRedirect($showUrl)->assertSessionHasNoErrors();

        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $adjustment->invoice->fresh()->status);
        $this->assertDatabaseMissing('documents', ['id' => $documentId]);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->get($showUrl)->assertOk()->assertDontSee('name="inactive"', false)->assertSee(__('Activate'));

        $this->post(route('inventory_adjustment.approve', $adjustment))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::APPROVED, $adjustment->invoice->fresh()->status);
        $this->assertEquals(3, $this->stock()->quantity);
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

        $this->get(route('inventory_adjustment.index'))->assertOk()
            ->assertSee(route('invoices.conflicts', $adjustment->invoice))
            ->assertDontSee('btn btn-sm btn-warning btn-disabled cursor-not-allowed" disabled>'.__('Unapprove'), false);

        $this->get(route('inventory_adjustment.show', $adjustment))
            ->assertOk()
            ->assertSee('w-auto shrink-0 whitespace-nowrap btn-accent', false)
            ->assertDontSee('name="inactive"', false)
            ->assertDontSee('w-32', false)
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
        $version = $this->editVersion($draft);
        $this->put($updateUrl, $this->draftData(['date' => '۱۴۰۵/۱۲/۳۲', 'edit_version' => $version]))->assertSessionHasErrors('date');
        $this->put($updateUrl, $this->draftData(['date' => formatDate('2025-12-12'), 'edit_version' => $version]))->assertSessionHasErrors('date');
        $this->put($updateUrl, $this->draftData([
            'edit_version' => $version,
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

    public function test_warehouses_index_has_no_adjustment_action(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.index'));
        $this->get(route('warehouses.index'))->assertOk()
            ->assertDontSee('class="btn btn-sm btn-outline" href="'.route('inventory_adjustment.index').'"', false);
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
        $this->get(route('inventory_adjustment.show', $draft))->assertOk()->assertSee('id="adjustment-actions" dir="ltr"', false);
        $this->withSession(['locale' => 'fa'])->get(route('inventory_adjustment.show', $draft))->assertOk()->assertSee('id="adjustment-actions" dir="rtl"', false);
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

    public function test_loss_uses_configured_subject_at_approval(): void
    {
        $other = Subject::factory()->create(['type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        $this->get(route('inventory_adjustment.create'))->assertOk()->assertDontSee('name="expense_subject_id"', false);
        $draft = $this->createDraft(['expense_subject_id' => $other->id]);
        $this->assertArrayNotHasKey('expense_subject_id', $draft->getAttributes());

        Config::where('key', 'inventory_adjustment')->update(['value' => $other->id]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(-200, $draft->refresh()->document->transactions()->where('subject_id', $other->id)->sole()->value);
        Config::where('key', 'inventory_adjustment')->update(['value' => $this->expense->id]);
        $this->get(route('inventory_adjustment.show', $draft))->assertOk()->assertViewHas('expenseSubject', fn ($subject) => $subject->is($other));
    }

    #[TestWith([40, 120, 200, 100])]
    #[TestWith([100, 0, 200, 100])]
    public function test_recovery_cost_splits_approved_posting_and_keeps_inventory_balanced(int $recoveryCost, int $expenseAmount, int $inventoryAmount, int $remainingAverage): void
    {
        $scrap = $this->configureScrapInventory();
        $draft = $this->createDraft(['recovery_cost' => $recoveryCost]);

        $this->assertEquals($recoveryCost, $draft->recovery_cost);
        $this->assertEquals($expenseAmount, $draft->invoice->amount);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->get(route('inventory_adjustment.edit', $draft))->assertOk()
            ->assertViewHas('rows', fn ($rows) => (float) $rows[0]['recovery_cost'] === (float) $recoveryCost);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $draft->refresh();
        $transactions = $draft->document->transactions();
        $this->assertEquals(-$expenseAmount, (clone $transactions)->where('subject_id', $this->expense->id)->sole()->value);
        $this->assertEquals(-2 * $recoveryCost, (clone $transactions)->where('subject_id', $scrap->id)->sole()->value);
        $this->assertEquals($inventoryAmount, (clone $transactions)->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertEquals(0, $transactions->sum('value'));
        $this->assertEquals(100, $draft->unit_cost);
        $this->assertEquals($expenseAmount, $draft->invoice->refresh()->amount);
        $this->assertEquals($expenseAmount, $draft->invoice->items()->sole()->amount);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals($remainingAverage, $this->product->refresh()->average_cost);
        $this->assertWarehouseAndLedgerValue(500 - $inventoryAmount, $this->warehouse);
        $this->get(route('inventory_adjustment.show', $draft))->assertOk()
            ->assertViewHas('expenseSubject', fn ($subject) => $subject->is($this->expense))
            ->assertViewHas('recoverySubject', fn ($subject) => $subject->is($scrap));
        $this->assertEquals(3, ProductService::recalculateQuantity($this->product));
        $this->assertEquals($remainingAverage, $this->product->refresh()->average_cost);

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
        $this->assertEquals($recoveryCost, $draft->refresh()->recovery_cost);
        $this->assertNull($draft->document);
    }

    public function test_recovery_cost_cannot_exceed_unit_cost(): void
    {
        $this->configureScrapInventory();

        $this->post(route('inventory_adjustment.store'), $this->draftData(['recovery_cost' => 101]))
            ->assertSessionHasErrors('transactions.0.recovery_cost');
        $this->post(route('inventory_adjustment.store'), $this->draftData(['unit_cost' => 50, 'recovery_cost' => 51]))
            ->assertSessionHasErrors('transactions.0.recovery_cost');
        $this->assertSame(0, InventoryAdjustment::count());

        $draft = $this->createDraft(['unit_cost' => 100, 'recovery_cost' => 100]);
        $draft->forceFill(['unit_cost' => 80])->save();
        $this->post(route('inventory_adjustment.approve', $draft), ['confirm' => 1])->assertSessionHasErrors('recovery_cost');
        $this->assertNull($draft->refresh()->approved_at);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_recovery_requires_a_valid_scrap_inventory_account_at_approval(): void
    {
        $this->post(route('inventory_adjustment.store'), $this->draftData(['recovery_cost' => -1]))
            ->assertSessionHasErrors('transactions.0.recovery_cost');

        $draft = $this->createDraft(['recovery_cost' => 40]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('recovery_cost');

        $this->configureScrapInventory();
        Config::where('key', 'scrap_inventory')->update(['value' => $this->product->inventory_subject_id]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('recovery_cost');
        $this->assertNull($draft->refresh()->document);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_loss_requires_valid_configured_subject(): void
    {
        Config::where('key', 'inventory_adjustment')->delete();
        $this->post(route('inventory_adjustment.store'), $this->draftData([]))->assertSessionHasErrors('expense_subject_id');
    }

    public function test_loss_approval_rejects_missing_expense_configuration(): void
    {
        $draft = $this->createDraft();
        Config::where('key', 'inventory_adjustment')->delete();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('expense_subject_id');
        $this->assertNull($draft->fresh()->approved_at);
        $this->assertNull($draft->fresh()->document);
        $this->assertEquals(5, $this->stock()->quantity);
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
        $this->assertEquals(150, $draft->invoice->items()->sole()->unit_price);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(150, $draft->refresh()->unit_cost);
        $this->assertEquals(300, $draft->document->transactions()->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertWarehouseAndLedgerValue(1200, $otherWarehouse);
        $this->assertEquals(150, $this->product->refresh()->average_cost);

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertWarehouseAndLedgerValue(1500, $otherWarehouse);
        $this->assertEquals(150, $this->product->refresh()->average_cost);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $purchase = $this->purchase('2026-12-13', 2, 200, warehouse: $otherWarehouse);
        $invoices = new InvoiceService;
        $invoices->changeInvoiceStatus($purchase, 'approved');
        $this->assertEquals(160, $this->product->refresh()->average_cost);
        $this->assertEquals(160, $purchase->items()->sole()->cog_after);
        $this->assertWarehouseAndLedgerValue(1600, $otherWarehouse);

        $nextPurchase = $this->purchase('2026-12-13', 2, 200, warehouse: $otherWarehouse);
        $invoices->changeInvoiceStatus($nextPurchase, 'approved');
        $this->assertEquals(166.67, $this->product->refresh()->average_cost);
        $invoices->changeInvoiceStatus($nextPurchase, 'unapproved');
        $this->assertEquals(160, $this->product->refresh()->average_cost);

        $invoices->changeInvoiceStatus($purchase, 'unapproved');
        $this->assertEquals(150, $this->product->refresh()->average_cost);
        $this->assertWarehouseAndLedgerValue(1200, $otherWarehouse);
    }

    public function test_draft_defaults_to_product_average_on_selected_date(): void
    {
        $otherWarehouse = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 200, warehouse: $otherWarehouse), 'approved');
        $this->assertEquals(150, $this->product->fresh()->average_cost);

        $draft = $this->createDraft(['date' => formatDate('2026-12-11')]);
        $this->assertEquals(100, $draft->invoice->items()->sole()->unit_price);

        $this->put(route('inventory_adjustment.update', $draft), $this->draftData(['date' => formatDate('2026-12-13'), 'edit_version' => $this->editVersion($draft)]))
            ->assertSessionHasNoErrors();
        $this->assertEquals(150, $draft->invoice->items()->sole()->unit_price);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(150, $draft->refresh()->unit_cost);
        $this->assertEquals([-300, 300], $draft->document->transactions()->orderBy('value')->pluck('value')->all());
        $this->assertEquals(150, $this->product->fresh()->average_cost);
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
            'edit_version' => $this->editVersion($draft),
            'date' => formatDate(now()),
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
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
        $data['edit_version'] = $this->editVersion($draft);
        $this->put($updateUrl, $data + ['attachment' => UploadedFile::fake()->create('replacement.pdf', 5, 'application/pdf')])
            ->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($originalPath);
        Storage::disk('local')->assertExists($draft->refresh()->attachment_path);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(100, $invoice->refresh()->amount);
        $this->assertEquals(4, $this->stock()->quantity);
    }

    public function test_stale_adjustment_draft_cannot_overwrite_a_newer_edit_or_posting(): void
    {
        $draft = $this->createDraft(['unit_cost' => 100]);
        $url = route('inventory_adjustment.update', $draft);
        $editUrl = route('inventory_adjustment.edit', $draft);
        $version = $this->editVersion($draft);
        $this->get($editUrl)->assertOk()->assertSee('name="edit_version" value="'.$version.'"', false);

        $this->put($url, $this->draftData(['unit_cost' => 130]))->assertSessionHasErrors(['edit_version' => __('The invoice has changed. Reload it before editing.')]);
        $this->put($url, $this->draftData(['edit_version' => $version, 'unit_cost' => 130]))->assertSessionHasNoErrors();
        $current = $this->editVersion($draft);
        $this->assertNotSame($version, $current);

        $this->from($editUrl)->put($url, $this->draftData(['edit_version' => $version, 'unit_cost' => 140]))
            ->assertRedirect($editUrl)->assertSessionHasErrors('invoice');
        $this->get($editUrl)->assertOk()->assertSee('name="edit_version" value="'.$version.'"', false);
        $this->assertEquals(130, $draft->fresh()->unit_cost);
        $this->assertEquals(130, $draft->invoice->items()->sole()->unit_price);

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $documentId = $draft->invoice->fresh()->document_id;
        $this->assertNotNull($documentId);
        $this->put($url, $this->draftData(['edit_version' => $current, 'unit_cost' => 140]))->assertForbidden();
        $this->assertThrows(fn () => app(InventoryAdjustmentService::class)->saveDraft($draft, $this->user, [
            'edit_version' => $current,
            'date' => now()->toDateString(),
            'warehouse_id' => $this->warehouse->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE,
            'transactions' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_cost' => 140]],
        ]), ValidationException::class, __('The invoice has changed. Reload it before editing.'));
        $this->assertEquals($documentId, $draft->invoice->fresh()->document_id);
        $this->assertEquals(130, $draft->fresh()->unit_cost);
        $this->assertEquals(3, $this->stock()->quantity);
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
            'edit_version' => $this->editVersion($draft),
            'date' => formatDate(now()),
            'transactions' => $rows,
            'description' => 'Stock count',
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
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
            ->assertSee('Broken packaging')
            ->assertSeeInOrder(['Count shortage', '</table>', '</div>', __('Total items: :count', ['count' => localizeNumber(2)])], false)
            ->assertSee('Stock count');
        $this->user->givePermissionTo(Permission::findOrCreate('products.show'));
        $this->withSession(['locale' => 'fa'])->get(route('products.show', $other))
            ->assertOk()
            ->assertSee(route('invoices.show', $invoice))
            ->assertSee('>ورودی</th>', false)
            ->assertSee('>خروجی</th>', false)
            ->assertSee('class="badge badge-warning gap-2"', false)
            ->assertSee('title="ضایعات کالا به تعداد ۱ و مبلغ ۶۰ (بهای تمام شده واحد ۶۰)"', false)
            ->assertSee('title="خرید به تعداد ۴ و مبلغ ۲۴۰ (بهای تمام شده واحد ۶۰)"', false)
            ->assertDontSee('ضایعات کالا ۱');
        $this->get(route('products.show', $this->product))
            ->assertOk()
            ->assertSee('title="ضایعات کالا به تعداد ۲.۵ و مبلغ ۲۵۰ (بهای تمام شده واحد ۱۰۰)"', false);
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

    public function test_new_warehouse_transfer_is_independent_and_restores_through_export(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2, 'Transfer note');
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertEquals(0, Invoice::where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)->count());
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($destination)->quantity);
        $this->assertWarehouseAndLedgerValue(500, $destination);
        $this->assertEmpty($this->movements($this->warehouse));

        $data = FiscalYearService::exportData($this->year->id);
        $restored = FiscalYearService::importData($data, ['name' => 'Restored Company', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $restored->id]);
        $restoredTransfer = WarehouseTransfer::sole();
        $this->assertNotSame($transfer->id, $restoredTransfer->id);
        $this->assertEquals(0, InventoryAdjustment::count());
        $this->assertEquals(0, Invoice::where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)->count());
        $this->assertEquals(5, ProductService::recalculateQuantity(Product::sole()));
    }

    public function test_quantity_recalculation_preserves_opening_stock_and_history_across_transfers(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
        $purchaseItem = Invoice::where('invoice_type', InvoiceType::BUY)->firstOrFail()->items()->sole();

        $this->product->update(['quantity' => 99, 'average_cost' => 999]);
        WarehouseProductStock::query()->where('product_id', $this->product->id)->update(['quantity' => 99]);
        InvoiceItem::query()->where('invoice_id', $purchaseItem->invoice_id)
            ->update(['quantity_at' => 99]);

        $this->assertEquals(5, ProductService::recalculateQuantity($this->product));
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($destination)->quantity);
        $this->assertEquals(5, $this->stock()->quantity + $this->stock($destination)->quantity);
        $this->assertEquals(0, $purchaseItem->fresh()->quantity_at);

        $this->assertEquals(5, ProductService::recalculateQuantity($this->product));
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(2, $this->stock($destination)->quantity);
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
        app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
        $loss = $this->createDraft(['quantity' => 1]);
        $this->post(route('inventory_adjustment.approve', $loss), ['confirm' => 1])->assertSessionHasNoErrors();

        $this->product->update(['quantity' => 99, 'average_cost' => 999]);
        WarehouseProductStock::query()->where('product_id', $this->product->id)->update(['quantity' => 99]);
        for ($run = 0; $run < 2; $run++) {
            $this->assertEquals(4, ProductService::recalculateQuantity($this->product));
            $this->assertEquals(2, $this->stock()->quantity);
            $this->assertEquals(2, $this->stock($destination)->quantity);
            $this->assertEquals(4, $this->stock()->quantity + $this->stock($destination)->quantity);
            $this->assertEquals(5, $loss->invoice->items()->sole()->quantity_at);
        }
    }

    public function test_quantity_recalculation_ignores_unrecorded_opening_stock(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        $thirdWarehouse = Warehouse::create(['name' => 'Third', 'code' => 'THIRD']);
        $purchase = $this->purchase('2026-12-11', 4, 150, warehouse: $thirdWarehouse);
        (new InvoiceService)->changeInvoiceStatus($purchase, 'approved');
        app(WarehouseService::class)->transfer($this->product->fresh(), $this->warehouse, $destination, 2);
        $this->product->update(['quantity' => 99, 'average_cost' => 999]);
        WarehouseProductStock::query()->where('product_id', $this->product->id)->update(['quantity' => 99]);

        for ($run = 0; $run < 2; $run++) {
            $this->assertEquals(9, ProductService::recalculateQuantity($this->product));
            $this->assertEquals(3, $this->stock()->quantity);
            $this->assertEquals(2, $this->stock($destination)->quantity);
            $this->assertEquals(4, $this->stock($thirdWarehouse)->quantity);
            $this->assertEquals(122.22, $this->product->fresh()->average_cost);
        }
    }

    public function test_product_seed_transfer_can_be_deleted_using_invoice_history(): void
    {
        Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        (new ProductSeeder)->run();
        $transfer = WarehouseTransfer::firstOrFail();
        $this->assertEquals(0, InventoryAdjustment::count());
        $quantity = $transfer->product->quantity;
        $sourceQuantity = WarehouseProductStock::where('product_id', $transfer->product_id)
            ->where('warehouse_id', $transfer->from_warehouse_id)->value('quantity');
        $destinationQuantity = WarehouseProductStock::where('product_id', $transfer->product_id)
            ->where('warehouse_id', $transfer->to_warehouse_id)->value('quantity');
        $this->assertEquals($quantity, ProductService::recalculateQuantity($transfer->product));
        app(WarehouseService::class)->deleteTransfer($transfer);
        $this->assertModelMissing($transfer);
        $this->assertEquals($sourceQuantity + $transfer->quantity, WarehouseProductStock::where('product_id', $transfer->product_id)
            ->where('warehouse_id', $transfer->from_warehouse_id)->value('quantity'));
        $this->assertEquals($destinationQuantity - $transfer->quantity, WarehouseProductStock::where('product_id', $transfer->product_id)
            ->where('warehouse_id', $transfer->to_warehouse_id)->value('quantity'));
    }

    public function test_transfer_and_stock_changes_roll_back_if_transfer_creation_fails(): void
    {
        $destination = Warehouse::create(['name' => 'Secondary', 'code' => 'SECONDARY']);
        WarehouseTransfer::creating(fn () => throw new \RuntimeException('Unable to write the transfer.'));

        try {
            app(WarehouseService::class)->transfer($this->product, $this->warehouse, $destination, 2);
            $this->fail('The failed write did not abort the transfer.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unable to write the transfer.', $exception->getMessage());
        }
        $this->assertEquals(0, WarehouseTransfer::count());
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEquals(0, WarehouseProductStock::where('warehouse_id', $destination->id)->count());
    }

    public function test_adjustments_always_recognize_final_loss_and_reject_transfer_reason(): void
    {
        $this->get(route('inventory_adjustment.create'))
            ->assertOk()
            ->assertDontSee('name="destination"', false)
            ->assertDontSee('name="destination_warehouse_id"', false);
        $this->post(route('inventory_adjustment.store'), $this->draftData(['reason' => 7]))
            ->assertSessionHasErrors('reason');

        $draft = $this->createDraft(['destination' => 6]);
        $this->assertSame(InventoryAdjustmentReason::LOSS, $draft->destination);
        $this->get(route('inventory_adjustment.show', $draft))
            ->assertOk()
            ->assertDontSee(__('Destination Warehouse'));
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertNotNull($draft->refresh()->document);
        $this->assertEquals(3, $this->stock()->quantity);
    }

    public function test_user_can_change_the_unit_cost_of_a_loss_and_reverse_its_valuation(): void
    {
        $draft = $this->createDraft(['unit_cost' => '۱۲۰']);
        $this->assertEquals(120, $draft->invoice->items()->sole()->unit_price);
        $this->get(route('inventory_adjustment.edit', $draft))->assertOk()->assertSee('120');
        $this->put(route('inventory_adjustment.update', $draft), $this->draftData(['unit_cost' => 130, 'edit_version' => $this->editVersion($draft)]))->assertSessionHasNoErrors();
        $this->assertEquals(260, $draft->invoice->fresh()->amount);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(130, $draft->refresh()->unit_cost);
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(80, $this->product->fresh()->average_cost);
        $this->assertEquals(260, $draft->document->transactions()->where('subject_id', $this->product->inventory_subject_id)->sole()->value);
        $this->assertEquals(0, $draft->document->transactions()->sum('value'));
        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(100, $this->product->fresh()->average_cost);
        $this->assertEquals(130, $draft->refresh()->unit_cost);
    }

    public function test_untouched_draft_uses_the_product_cost_on_invoice_date_when_approved(): void
    {
        $draft = $this->createDraft(['unit_cost' => '']);
        $this->assertFalse($draft->manual_unit_cost);
        $this->assertNull($draft->unit_cost);
        $this->assertEquals(100, $draft->invoice->items()->sole()->unit_price);

        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 200), 'approved');
        $this->get(route('inventory_adjustment.edit', $draft))->assertOk()->assertSee('row.unit_cost ??');

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertFalse($draft->refresh()->manual_unit_cost);
        $this->assertEquals(150, $draft->unit_cost);
        $this->assertEquals(300, $draft->invoice->fresh()->amount);
        $this->assertEquals(8, $this->stock()->quantity);
        $this->assertEquals(1200, app(WarehouseDashboardService::class)->report()['rows']->sole()['inventory_account']);

        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertNull($draft->refresh()->unit_cost);

        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 300), 'approved');
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(200, $draft->refresh()->unit_cost);
    }

    public function test_legacy_draft_with_a_stale_cost_requires_confirmation_by_editing(): void
    {
        $draft = $this->createDraft(['unit_cost' => 100]);
        $draft->forceFill(['manual_unit_cost' => null])->save();
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-12', 5, 200), 'approved');

        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('unit_cost');
        $this->assertNull($draft->refresh()->approved_at);
        $this->assertEquals(10, $this->stock()->quantity);

        $this->put(route('inventory_adjustment.update', $draft), $this->draftData(['unit_cost' => 130, 'edit_version' => $this->editVersion($draft)]))->assertSessionHasNoErrors();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $this->assertTrue($draft->refresh()->manual_unit_cost);
        $this->assertEquals(130, $draft->unit_cost);
    }

    public function test_unavailable_custom_unit_cost_does_not_change_stock_or_posting(): void
    {
        $draft = $this->createDraft(['unit_cost' => 300]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasErrors('unit_cost');
        $this->assertNull($draft->refresh()->approved_at);
        $this->assertNull($draft->invoice->document_id);
        $this->assertEquals(5, $this->stock()->quantity);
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
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(298, app(WarehouseDashboardService::class)->report()['rows']->sole()['inventory_account']);

        $this->product->update(['quantity' => 999, 'average_cost' => 999]);
        $this->stock()->update(['quantity' => 999]);
        $this->assertEquals(3, ProductService::recalculateQuantity($this->product));
        $this->assertEquals(3, $this->stock()->quantity);
        $this->assertEquals(99.33, $this->product->fresh()->average_cost);
        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasNoErrors();
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_unapproval_with_a_later_product_movement_preserves_posting_and_stock(): void
    {
        $draft = $this->createDraft();
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        $posted = $draft->refresh()->document;
        $this->travel(1)->hours();
        (new InvoiceService)->changeInvoiceStatus($this->purchase('2026-12-13', 2, 200), 'approved');

        $preview = $this->get(route('inventory_adjustment.show', $draft))->assertOk()->viewData('changeStatusValidation');
        $errors = $preview->messages->where('type', 'error')->pluck('text')->all();
        $this->assertCount(1, $errors);
        $listed = $this->get(route('inventory_adjustment.index'))->assertOk()->viewData('invoices')->first();
        $this->assertSame($errors, $listed->changeStatusValidation->messages->where('type', 'error')->pluck('text')->all());
        $this->post(route('inventory_adjustment.unapprove', $draft))->assertSessionHasErrors(['status' => $errors[0]]);
        $this->assertSame($errors, session('errors')->get('status'));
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

        $this->user->givePermissionTo(Permission::findOrCreate('products.show'));
        $this->withSession(['locale' => 'fa'])->get(route('products.show', $this->product))
            ->assertOk()
            ->assertSee('title="فروش به تعداد ۲ و مبلغ ۲۸۰ (بهای تمام شده واحد ۱۴۰)"', false);
    }

    public function test_adjustment_status_preview_does_not_query_per_row(): void
    {
        $this->createDraft();
        $url = route('inventory_adjustment.index');
        $this->get($url)->assertOk();
        $queries = function () use ($url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $single = $queries();
        $this->createDraft();
        $this->createDraft();
        $this->assertSame($single, $queries());
    }

    public function test_insufficient_stock_leaves_draft_and_ledger_untouched(): void
    {
        $this->product->update(['oversell' => 1]);
        $draft = $this->createDraft(['quantity' => 6]);

        foreach ([route('inventory_adjustment.index'), route('inventory_adjustment.show', $draft)] as $url) {
            $this->get($url)->assertOk()
                ->assertSee(__('The source warehouse does not have enough stock.'))
                ->assertSee('tabindex="0" aria-label="'.__('Errors'), false)
                ->assertDontSee(route('inventory_adjustment.approve', $draft));
        }

        $this->get(route('inventory_adjustment.show', $draft))->assertOk()
            ->assertSee('alert alert-error', false)
            ->assertSee('min-w-0 max-w-full overflow-x-auto', false)
            ->assertSee('table table-xs w-full min-w-3xl', false);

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

    public function test_web_invoice_approval_preserves_adjustment_rounding_confirmation(): void
    {
        $draft = $this->createDraft(['unit_cost' => 101]);
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.change-status'));
        $url = route('invoices.change-status', [$draft->invoice, 'approved']);

        $this->post($url)
            ->assertSessionHas('confirm_invoice_status_change', true)
            ->assertSessionHas('warning', __('Average cost rounding may cause a small difference in inventory value.'));
        $this->assertNull($draft->invoice->fresh()->document_id);
        $this->assertEquals(5, $this->stock()->quantity);

        $this->post($url, ['confirm' => true])->assertSessionHas('success');
        $this->assertNotNull($draft->invoice->fresh()->document_id);
        $this->assertEquals(3, $this->stock()->quantity);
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
        $this->assertEquals(3, $this->stock()->quantity);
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
        $this->assertEquals(3, $this->stock()->quantity);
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
        $this->assertEquals(6, $this->stock()->quantity);
    }

    public function test_recalculate_quantity_orders_same_day_losses_by_document_id_and_warns(): void
    {
        // Create the first invoice earliest, but post it after the second invoice and the loss.
        $laterPosting = $this->purchase('2026-12-15', 3, 100);
        $earlierPosting = $this->purchase('2026-12-11', 2, 100);
        (new InvoiceService)->changeInvoiceStatus($earlierPosting, 'approved');

        $draft = $this->createDraft(['date' => formatDate('2026-12-12'), 'quantity' => 1]);
        $this->post(route('inventory_adjustment.approve', $draft))->assertSessionHasNoErrors();
        (new InvoiceService)->changeInvoiceStatus($laterPosting, 'approved');

        $this->assertGreaterThan($laterPosting->id, $earlierPosting->id);
        $this->assertLessThan($draft->invoice->document_id, $earlierPosting->document_id);
        $this->assertLessThan($laterPosting->document_id, $draft->invoice->document_id);

        $sameDay = '2026-12-13';
        $laterPosting->updateQuietly(['date' => $sameDay]);
        $earlierPosting->updateQuietly(['date' => $sameDay]);
        $draft->invoice->updateQuietly(['date' => $sameDay]);

        $ambiguous = false;
        $this->assertEquals(9, ProductService::recalculateQuantity($this->product->fresh(), ambiguous: $ambiguous));
        $this->assertTrue($ambiguous);
        $this->assertEquals(5, $earlierPosting->items()->sole()->fresh()->quantity_at);
        $this->assertEquals(6, $laterPosting->items()->sole()->fresh()->quantity_at);
        $this->assertEquals(9, ProductService::recalculateQuantity($this->product->fresh(), ambiguous: $ambiguous));
        $this->assertEquals(5, $earlierPosting->items()->sole()->fresh()->quantity_at);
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
        $this->configureScrapInventory();
        $loss = $this->createDraft(['quantity' => 1, 'recovery_cost' => 40]);
        $this->post(route('inventory_adjustment.approve', $loss))->assertSessionHasNoErrors();

        $data = FiscalYearService::exportData($this->year->id);
        $importedYear = FiscalYearService::importData($data, ['name' => 'Restored Company', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $importedYear->id]);

        $importedLoss = InventoryAdjustment::approvedLosses()->sole();
        $this->assertNotSame($loss->id, $importedLoss->id);
        $this->assertEquals($importedYear->id, $importedLoss->document->fiscal_year_id);
        $this->assertEquals(0, $importedLoss->document->transactions()->sum('value'));
        $this->assertEquals(100, $importedLoss->unit_cost);
        $this->assertEquals(40, $importedLoss->recovery_cost);
        $importedScrap = Config::where('key', 'scrap_inventory')->value('value');
        $this->assertEquals(-40, $importedLoss->document->transactions()->where('subject_id', $importedScrap)->sole()->value);
        $this->assertFalse($importedLoss->manual_unit_cost);
        $this->assertEquals(100, $importedLoss->product_cost_before);
        $this->assertSame(InvoiceType::INVENTORY_ADJUSTMENT, $importedLoss->invoice->invoice_type);
        $this->assertSame(InvoiceStatus::APPROVED, $importedLoss->invoice->status);
        $this->assertTrue($importedLoss->invoice->document->is($importedLoss->document));
        $this->assertEquals($data['inventory-adjustments'][0]['invoice']['number'], $importedLoss->invoice->number);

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
        $this->assertEquals($this->product->fresh()->quantity, WarehouseProductStock::where('product_id', $this->product->id)->sum('quantity'));
        $this->assertEquals($expected, $this->product->fresh()->quantity * $this->product->fresh()->average_cost);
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

    private function configureScrapInventory(): Subject
    {
        $scrap = Subject::factory()->create(['type' => SubjectType::DEBTOR, 'is_permanent' => true]);
        Config::create([
            'fiscal_year_id' => $this->year->id,
            'key' => 'scrap_inventory',
            'value' => $scrap->id,
            'type' => 3,
            'category' => 1,
            'desc' => 'موجودی ضایعات',
        ]);

        return $scrap;
    }

    private function createDraft(array $overrides = []): InventoryAdjustment
    {
        $this->post(route('inventory_adjustment.store'), $this->draftData($overrides))->assertRedirect()->assertSessionHasNoErrors();

        return InventoryAdjustment::latest('id')->firstOrFail();
    }

    private function editVersion(InventoryAdjustment $draft): string
    {
        return $this->get(route('inventory_adjustment.edit', $draft))->assertOk()->viewData('editVersion');
    }

    private function draftData(array $overrides): array
    {
        return $overrides + [
            'date' => formatDate(now()),
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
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
