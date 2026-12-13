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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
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
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'));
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
        $this->get(route('warehouses.adjustments-index'))
            ->assertOk()
            ->assertSee('class="px-4 py-8 text-center text-base-content/50"', false)
            ->assertSee(__('No inventory adjustments found.'))
            ->assertSee('warehouse/inventory-adjustments/inventory-adjustments');
    }

    public function test_expense_picker_limits_initial_options_and_restores_a_remote_selection(): void
    {
        for ($i = 0; $i < 15; $i++) {
            Subject::factory()->create(['is_permanent' => false]);
        }
        $remote = Subject::factory()->create(['name' => 'Remote loss account', 'is_permanent' => false]);

        $this->get(route('warehouses.adjustments-create'))
            ->assertOk()
            ->assertViewHas('expenseSubjectTree', fn (array $tree) => ! in_array($remote->id, array_column($tree, 'id'), true))
            ->assertSee(route('warehouses.adjustments-search-expense-subjects'))
            ->assertSeeInOrder(['initialOptions: options', 'const inventoryAdjustmentProductFactory', 'initialTree: options'], false);

        $this->withSession(['_old_input' => ['expense_subject_id' => (string) $remote->id]])
            ->get(route('warehouses.adjustments-create'))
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
        $url = route('warehouses.adjustments-search-expense-subjects', ['q' => 'Remote loss']);
        $this->user->revokePermissionTo('warehouses.*');
        $this->getJson($url)->assertForbidden();

        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.adjustments-create'));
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
        $this->get(route('warehouses.adjustments-create', ['product_id' => $this->product->id]))
            ->assertOk()->assertSee(__('Inventory Adjustment'));

        $draft = $this->createDraft(['attachment' => UploadedFile::fake()->createWithContent('minutes.pdf', '%PDF-1.7')]);

        $this->assertNull($draft->approved_at);
        $this->assertNull($draft->document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(5, $this->stock()->quantity);
        $this->assertEmpty(app(WarehouseDashboardService::class)->report()['adjustments']);
        $this->get(route('warehouses.adjustments-attachment', $draft))->assertDownload('minutes.pdf');

        $this->post(route('warehouses.adjustments-approve', $draft))->assertRedirect(route('warehouses.adjustments-show', $draft));
        $this->post(route('warehouses.adjustments-approve', $draft))->assertRedirect(route('warehouses.adjustments-show', $draft));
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

        $this->get(route('warehouses.adjustments-show', $draft))->assertOk()->assertSee('minutes.pdf');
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

    public function test_damaged_transfer_preserves_value_and_product_quantity(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $draft = $this->createDraft(['destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value]);

        $this->post(route('warehouses.adjustments-approve', $draft))->assertSessionHasNoErrors();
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

    public function test_insufficient_stock_leaves_draft_and_ledger_untouched(): void
    {
        $this->product->update(['oversell' => 1]);
        $draft = $this->createDraft(['quantity' => 6]);

        $this->post(route('warehouses.adjustments-approve', $draft))->assertSessionHasErrors('quantity');

        $this->assertNull($draft->refresh()->approved_at);
        $this->assertNull($draft->document);
        $this->assertEquals(5, $this->product->refresh()->quantity);
        $this->assertEquals(5, $this->stock()->quantity);
    }

    public function test_adjustment_cannot_be_approved_without_permission_or_in_a_closed_year(): void
    {
        $draft = $this->createDraft();
        $this->user->revokePermissionTo('warehouses.*');
        $this->post(route('warehouses.adjustments-approve', $draft))->assertForbidden();

        $this->user->givePermissionTo('warehouses.*');
        $this->year->update(['closed_at' => now()]);
        $this->post(route('warehouses.adjustments-approve', $draft))->assertSessionHasErrors('fiscal_year');
        $this->assertNull($draft->refresh()->approved_at);
    }

    public function test_fiscal_year_round_trip_preserves_adjustments_and_their_postings(): void
    {
        $damaged = Warehouse::create(['name' => 'Damaged', 'code' => 'DAMAGED']);
        $loss = $this->createDraft(['quantity' => 1]);
        $transfer = $this->createDraft(['destination' => AdjustmentOption::DAMAGED_WAREHOUSE->value]);
        $this->post(route('warehouses.adjustments-approve', $loss))->assertSessionHasNoErrors();
        $this->post(route('warehouses.adjustments-approve', $transfer))->assertSessionHasNoErrors();

        $data = FiscalYearService::exportData($this->year->id);
        $importedYear = FiscalYearService::importData($data, ['name' => 'Restored Company', 'fiscal_year' => 1405]);
        config(['active-fiscal-year-id' => $importedYear->id]);

        $importedLoss = InventoryAdjustment::approvedLosses()->sole();
        $this->assertNotSame($loss->id, $importedLoss->id);
        $this->assertEquals($importedYear->id, $importedLoss->document->fiscal_year_id);
        $this->assertEquals(0, $importedLoss->document->transactions()->sum('value'));
        $this->assertEquals(100, $importedLoss->unit_cost);

        $importedTransfer = InventoryAdjustment::where('destination', AdjustmentOption::DAMAGED_WAREHOUSE)->sole();
        $this->assertNotSame($damaged->id, $importedTransfer->warehouseTransfer->to_warehouse_id);
        $this->assertSame('DAMAGED', $importedTransfer->warehouseTransfer->toWarehouse->code);
        $this->assertEquals(4, ProductService::recalculateQuantity($importedLoss->product));
    }

    public function test_linked_document_cannot_be_deleted_independently(): void
    {
        $draft = $this->createDraft();
        $this->post(route('warehouses.adjustments-approve', $draft))->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);
        DocumentService::deleteDocument($draft->document()->sole()->id);
    }

    private function movements(?Warehouse $warehouse = null): Collection
    {
        foreach (['api.access', 'invoices.show'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $this->user->createToken('Movements', ['invoices.show'])->plainTextToken;
        $arguments = [
            'product_id' => $this->product->id,
            'fiscal_year_id' => $this->year->id,
            'types' => ['inventory_adjustment'],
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
        $this->post(route('warehouses.adjustments-store'), $overrides + [
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'expense_subject_id' => $this->expense->id,
            'reason' => AdjustmentOption::DEFECTIVE->value,
            'destination' => AdjustmentOption::LOSS->value,
            'quantity' => '2.00',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return InventoryAdjustment::latest('id')->firstOrFail();
    }

    private function stock(?Warehouse $warehouse = null): WarehouseProductStock
    {
        return WarehouseProductStock::query()
            ->whereBelongsTo($this->product)
            ->whereBelongsTo($warehouse ?? $this->warehouse)
            ->sole();
    }

    private function purchase(string $date, int $quantity, int $unitCost): Invoice
    {
        $customer = Customer::factory()->withGroup()->withSubject()->create();
        $invoice = Invoice::create([
            'number' => Invoice::max('number') + 1,
            'date' => $date,
            'invoice_type' => InvoiceType::BUY,
            'status' => InvoiceStatus::UNAPPROVED,
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => $customer->id,
            'creator_id' => $this->user->id,
            'amount' => $quantity * $unitCost,
            'vat' => 0,
            'subtraction' => 0,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Product::class,
            'itemable_id' => $this->product->id,
            'quantity' => $quantity,
            'unit_price' => $unitCost,
            'discount' => 0,
            'amount' => $quantity * $unitCost,
            'quantity_at' => $this->product->refresh()->quantity,
            'vat' => 0,
        ]);

        return $invoice;
    }
}
