<?php

namespace Tests\Feature;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Models\Config;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use App\Services\AncillaryCostService;
use App\Services\DocumentService;
use App\Services\GroupActionService;
use App\Services\InventoryAdjustmentService;
use App\Services\InvoiceService;
use App\Services\TransferConflictService;
use App\Services\WarehouseDashboardService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class TransferResolutionRegressionTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private User $user;

    private Customer $customer;

    private Product $product;

    private Warehouse $source;

    private Warehouse $destination;

    private int $number = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 13)->startOfDay());
        $year = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $year->id]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($year);
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.*'), Permission::findOrCreate('inventory_adjustment.*'));
        $this->actingAs($this->user);
        $this->importSubjects($year->id);
        $this->importConfigs($year->id);
        $group = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $year->id]);
        $customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $year->id]);
        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create(['fiscal_year_id' => $year->id]);
        $this->product = Product::factory()->withGroup($group)->withSubjects()->create([
            'fiscal_year_id' => $year->id,
            'quantity' => 0,
            'average_cost' => 100,
            'oversell' => false,
        ]);
        $this->source = Warehouse::create(['name' => 'Source', 'code' => 'SRC']);
        $this->destination = Warehouse::create(['name' => 'Destination', 'code' => 'DST']);
        foreach ([$this->source, $this->destination] as $warehouse) {
            WarehouseProductStock::create(['product_id' => $this->product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
        }
        $expense = Subject::factory()->create(['type' => SubjectType::DEBTOR, 'is_permanent' => false]);
        Config::updateOrCreate(['fiscal_year_id' => $year->id, 'key' => 'inventory_adjustment'], ['value' => $expense->id, 'type' => 3, 'category' => 1, 'desc' => 'ضایعات کالا']);
        config(['amir.inventory_adjustment' => $expense->id]);
    }

    public function test_transfer_resolution_does_not_fail_on_intermediate_stock_shortage(): void
    {
        $opening = $this->invoice(InvoiceType::BUY, 10, $this->source);
        $this->travel(1)->days();
        $root = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $saleDate = now()->toDateString();
        $purchase = $this->invoice(InvoiceType::BUY, 10, $this->destination, now()->addDays(2)->toDateString());
        $this->travel(1)->days();
        // Legacy imports can contain a sale dated before the purchase that funded it.
        $sale = $this->invoice(InvoiceType::SELL, 12, $this->destination, now()->addDay()->toDateString());
        $sale->update(['date' => $saleDate]);
        $this->assertSame(InvoiceStatus::APPROVED, $purchase->status);
        $this->assertSame(InvoiceStatus::APPROVED, $sale->status);
        $this->assertEquals(3, $this->stock($this->destination));

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertSame(InvoiceStatus::APPROVED, $opening->fresh()->status);
        foreach ([$sale, $purchase] as $invoice) {
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
            $this->assertNull($invoice->fresh()->document_id);
        }
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(10, $this->product->fresh()->quantity);
    }

    public function test_transfer_conflicts_use_effective_dates_before_posting_timestamps(): void
    {
        $opening = $this->invoice(InvoiceType::BUY, 10, $this->source);
        $earlierDate = now()->toDateString();
        $backdated = $this->invoice(InvoiceType::BUY, 2, $this->source, $earlierDate);
        $future = $this->invoice(InvoiceType::BUY, 3, $this->source, now()->addDays(2)->toDateString());
        $this->travel(1)->days();
        $root = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(2)->days();
        // Model a legacy posting timestamp without bypassing the current posting service.
        $backdated->document->update(['created_at' => now()]);

        $service = app(TransferConflictService::class);
        $this->assertSame([$future->id], $service->direct($root)->pluck('id')->all());
        $this->assertSame([$root->id], $service->conflictingIds(collect([$root]))->all());

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $future->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $opening->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $backdated->fresh()->status);
        $this->assertEquals(12, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
    }

    public function test_transfer_dependencies_use_transfer_dates_before_posting_timestamps(): void
    {
        $this->invoice(InvoiceType::BUY, 20, $this->source);
        $earlierDate = now()->toDateString();
        $warehouse = app(WarehouseService::class);
        $future = $warehouse->transfer($this->product, $this->source, $this->destination, 3, date: now()->addDays(2)->toDateString());
        $this->travel(1)->days();
        $root = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(2)->days();
        $backdated = $warehouse->transfer($this->product, $this->source, $this->destination, 2, date: $earlierDate);

        $this->assertSame([$future->id], app(TransferConflictService::class)->direct($root)->pluck('id')->all());

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertFalse($future->fresh()->is_active);
        $this->assertTrue($backdated->fresh()->is_active);
        $this->assertEquals(18, $this->stock($this->source));
        $this->assertEquals(2, $this->stock($this->destination));
    }

    public function test_transfer_resolution_rolls_back_when_an_invoice_has_an_external_reference_conflict_outside_the_batch(): void
    {
        $opening = $this->invoice(InvoiceType::BUY, 10, $this->source);
        $this->travel(1)->days();
        $root = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $sale = $this->invoice(InvoiceType::SELL, 2, $this->destination);
        $documentId = $sale->document_id;

        // Legacy imports may contain duplicate external references.
        Invoice::whereKey([$opening->id, $sale->id])->update(['external_reference_id' => 'duplicate']);
        $this->assertSame([$sale->id], app(TransferConflictService::class)->ordered($root)->pluck('id')->all());

        try {
            $this->resolve($root);
            $this->fail('Expected the independent reference validation to reject the batch.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('external_reference_id', $exception->errors());
        }

        $this->assertTrue($root->fresh()->is_active);
        $this->assertSame(InvoiceStatus::APPROVED, $opening->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $sale->fresh()->status);
        $this->assertSame($documentId, $sale->fresh()->document_id);
        $this->assertEquals(5, $this->stock($this->source));
        $this->assertEquals(3, $this->stock($this->destination));
    }

    public function test_product_invoice_can_be_unapproved_without_an_explicit_warehouse(): void
    {
        $invoice = $this->invoice(InvoiceType::BUY, 5, null, approve: false);
        $this->assertNull($invoice->warehouse_id);

        app(InvoiceService::class)->changeInvoiceStatus($invoice, 'approved');

        $approved = $invoice->fresh();
        $this->assertTrue($approved->status->isApproved());
        $this->assertNotNull($approved->document_id);
        $this->assertNull($approved->warehouse_id);
        $this->assertEquals(5, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(5, $this->product->fresh()->quantity);

        app(InvoiceService::class)->changeInvoiceStatus($approved, 'unapproved');

        $unapproved = $invoice->fresh();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $unapproved->status);
        $this->assertNull($unapproved->document_id);
        $this->assertNull($unapproved->warehouse_id);
        $this->assertEquals(0, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(0, $this->product->fresh()->quantity);
    }

    public function test_deleting_a_transfer_without_invoice_history_reverses_its_quantity(): void
    {
        $this->product->update(['quantity' => 10]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 10]);
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->source, $this->destination, 5);

        $this->assertEquals(5, $this->stock($this->source));
        $this->assertEquals(5, $this->stock($this->destination));
        $warehouse->deleteTransfer($transfer);

        $this->assertModelMissing($transfer);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(10, $this->product->fresh()->quantity);
        $this->assertEquals(100, $this->product->fresh()->average_cost);
    }

    public function test_resolving_transfers_without_invoice_history_restores_the_original_stock(): void
    {
        $this->product->update(['quantity' => 10]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 10]);
        $third = Warehouse::create(['name' => 'Third', 'code' => 'THIRD']);
        $warehouse = app(WarehouseService::class);
        $root = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        $later = $warehouse->transfer($this->product, $this->destination, $third, 3);

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertFalse($later->fresh()->is_active);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(0, $this->stock($third));
        $this->assertEquals(10, $this->product->fresh()->quantity);
        $this->assertEquals(100, $this->product->fresh()->average_cost);
    }

    public function test_resolving_transfer_with_later_buy_on_legacy_product_preserves_legacy_stock(): void
    {
        $this->product->update(['quantity' => 11, 'average_cost' => 175]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 11]);
        $this->invoice(InvoiceType::SELL, 1, $this->source);
        $this->travel(1)->days();
        $warehouse = app(WarehouseService::class);
        $root = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $laterBuy = $this->invoice(InvoiceType::BUY, 2, $this->destination);

        $cost = AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $laterBuy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $laterBuy->fiscal_year_id,
            'date' => now()->toDateString(),
            'type' => 'Shipping',
            'amount' => 80,
            'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $this->product->id, 'amount' => 80]],
        ], true)['ancillaryCost'];
        $this->assertSame(InvoiceStatus::APPROVED, $cost->fresh()->status);

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $laterBuy->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $cost->fresh()->status);
        $this->assertNull($laterBuy->fresh()->document_id);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(10, $this->product->fresh()->quantity);
        $this->assertEquals(175, $this->product->fresh()->average_cost);
    }

    public function test_missing_legacy_cost_rolls_back_purchase_and_transfer_reversal(): void
    {
        $this->product->update(['quantity' => 10, 'average_cost' => 175]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 10]);
        $root = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $buy = $this->invoice(InvoiceType::BUY, 2, $this->destination);
        $this->assertEquals(100, $this->product->fresh()->average_cost);

        try {
            $this->resolve($root);
            $this->fail('A purchase unit price cannot establish the previous average cost.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('average_cost', $exception->errors());
        }

        $this->assertTrue($root->fresh()->is_active);
        $this->assertSame(InvoiceStatus::APPROVED, $buy->fresh()->status);
        $this->assertModelExists($buy->document);
        $this->assertEquals(12, $this->product->fresh()->quantity);
        $this->assertEquals(5, $this->stock($this->source));
        $this->assertEquals(7, $this->stock($this->destination));
    }

    public function test_manual_loss_restores_legacy_cost_before_clearing_adjustment_snapshot(): void
    {
        $this->product->update(['quantity' => 10, 'average_cost' => 175]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 10]);
        $root = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $service = app(InventoryAdjustmentService::class);
        [$loss] = $service->saveDraft(null, $this->user, [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->destination->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
            'transactions' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_cost' => 75]],
        ]);
        $service->changeStatus($loss->invoice, InvoiceStatus::APPROVED, $this->user, true);
        $this->assertEquals(200, $this->product->fresh()->average_cost);
        $this->resolve($root);
        $this->assertEquals(175, $this->product->fresh()->average_cost);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertNull($loss->fresh()->product_cost_before);
    }

    public function test_invoice_resolution_preserves_legacy_balances_and_only_reverses_uncovered_transfers(): void
    {
        $this->product->update(['quantity' => 100]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 100]);
        $retained = $this->invoice(InvoiceType::BUY, 10, $this->source);
        $this->travel(1)->days();
        $buy = $this->invoice(InvoiceType::BUY, 5, $this->source);
        $this->travel(1)->days();
        $warehouse = app(WarehouseService::class);
        $covered = $warehouse->transfer($this->product, $this->source, $this->destination, 108);
        $short = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        app(GroupActionService::class)->inactivateDependentInvoices($buy);
        $this->assertTrue($covered->fresh()->is_active);
        $this->assertFalse($short->fresh()->is_active);
        $this->assertSame(InvoiceStatus::APPROVED, $retained->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $buy->fresh()->status);
        $this->assertEquals(110, $this->product->fresh()->quantity);
        $this->assertEquals(2, $this->stock($this->source));
        $this->assertEquals(108, $this->stock($this->destination));
    }

    public function test_funded_transfer_needs_no_warehouse_permission_for_invoice_resolution(): void
    {
        $this->invoice(InvoiceType::BUY, 10, $this->source);
        $this->travel(1)->days();
        $buy = $this->invoice(InvoiceType::BUY, 5, $this->source);
        $this->travel(1)->days();
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 8);
        $this->user->revokePermissionTo('warehouses.*');
        $this->get(route('invoices.conflicts', $buy))->assertOk()->assertViewHas('canDeactivateTransfers', true);
        $this->post(route('invoices.group-action', $buy))->assertSessionHasNoErrors()->assertRedirect(route('invoices.show', $buy));
        $this->assertTrue($transfer->fresh()->is_active);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $buy->fresh()->status);
        $this->assertEquals(2, $this->stock($this->source));
    }

    public function test_transfer_resolution_preserves_mixed_stock_of_another_product_on_the_same_sale(): void
    {
        $this->invoice(InvoiceType::BUY, 10, $this->source);
        $first = $this->product;
        $this->product = Product::factory()->withGroup($first->productGroup)->withSubjects()->create([
            'fiscal_year_id' => $first->fiscal_year_id, 'quantity' => 50, 'average_cost' => 100, 'oversell' => false,
        ]);
        WarehouseProductStock::create(['product_id' => $this->product->id, 'warehouse_id' => $this->destination->id, 'quantity' => 50]);
        $this->invoice(InvoiceType::BUY, 10, $this->destination);
        $this->travel(1)->days();
        $root = app(WarehouseService::class)->transfer($first, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $sale = $this->invoice(InvoiceType::SELL, 2, $this->destination, approve: false);
        $sale->items()->save($sale->items->sole()->replicate()->fill(['itemable_id' => $first->id]));
        app(InvoiceService::class)->changeInvoiceStatus($sale, 'approved');
        $this->assertEquals(58, $this->stock($this->destination));
        $this->resolve($root);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $sale->fresh()->status);
        $this->assertEquals(60, $this->stock($this->destination));
        $this->assertEquals(60, $this->product->fresh()->quantity);
    }

    public function test_resolving_transfer_with_later_sale_on_legacy_product_preserves_legacy_stock_and_cost(): void
    {
        $this->product->update(['quantity' => 10, 'average_cost' => 100]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 10]);
        $warehouse = app(WarehouseService::class);
        $root = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $laterSale = $this->invoice(InvoiceType::SELL, 2, $this->destination);

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $laterSale->fresh()->status);
        $this->assertNull($laterSale->fresh()->document_id);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(10, $this->product->fresh()->quantity);
        $this->assertEquals(100, $this->product->fresh()->average_cost);
    }

    public function test_reversing_a_sale_also_reverses_later_sales_in_other_warehouses(): void
    {
        $this->product->update(['quantity' => 20, 'average_cost' => 175]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 20]);
        $third = Warehouse::create(['name' => 'Third', 'code' => 'THIRD']);
        $warehouse = app(WarehouseService::class);
        $warehouse->transfer($this->product, $this->source, $third, 5);
        $this->travel(1)->days();
        $root = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $removed = $this->invoice(InvoiceType::SELL, 2, $this->destination);
        $this->travel(1)->days();
        $kept = $this->invoice(InvoiceType::SELL, 1, $third);
        $this->assertEquals(18, $kept->items->sole()->quantity_at);

        $this->resolve($root);

        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $removed->fresh()->status);
        // #534 reverses later approved movements of the same product across warehouses.
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $kept->fresh()->status);
        $this->assertNull($kept->fresh()->document_id);
        $this->assertEquals(20, $this->product->fresh()->quantity);
        $this->assertEquals(20, app(WarehouseDashboardService::class)->dashboard()['summary']['total_stock_quantity']);
    }

    public function test_legacy_transfer_reversal_inactivates_later_same_day_sales(): void
    {
        $this->product->update(['quantity' => 20]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 20]);
        $third = Warehouse::create(['name' => 'Third', 'code' => 'THIRD']);
        $warehouse = app(WarehouseService::class);
        $warehouse->transfer($this->product, $this->source, $third, 5);
        $this->travel(1)->days();
        $root = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $first = $this->invoice(InvoiceType::SELL, 1, $third);
        $this->invoice(InvoiceType::SELL, 2, $this->destination);
        $middle = $this->invoice(InvoiceType::SELL, 1, $third);
        $this->invoice(InvoiceType::SELL, 3, $this->destination);
        $last = $this->invoice(InvoiceType::SELL, 1, $third);

        $this->resolve($root);

        $this->assertEquals(20, $first->fresh()->items->sole()->quantity_at);
        $this->assertSame(InvoiceStatus::APPROVED, $first->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $middle->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $last->fresh()->status);
        $this->assertEquals(19, $this->product->fresh()->quantity);
    }

    public function test_deleting_transfer_on_legacy_product_with_old_inactive_invoice_preserves_legacy_stock(): void
    {
        $this->product->update(['quantity' => 10, 'average_cost' => 100]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 10]);
        $oldInactive = $this->invoice(InvoiceType::BUY, 1, $this->source, approve: false);
        $oldInactive->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->source, $this->destination, 5);

        $warehouse->deleteTransfer($transfer);

        $this->assertModelMissing($transfer);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(10, $this->product->fresh()->quantity);
        $this->assertEquals(100, $this->product->fresh()->average_cost);
    }

    public function test_deleting_transfer_on_legacy_product_rejects_negative_destination_stock(): void
    {
        $this->product->update(['quantity' => 10, 'average_cost' => 100, 'oversell' => false]);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->source)->update(['quantity' => 10]);
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->source, $this->destination, 5);
        WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($this->destination)->update(['quantity' => 2]);

        try {
            $warehouse->deleteTransfer($transfer);
            $this->fail('Expected deleting transfer with insufficient destination stock to fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        $this->assertTrue($transfer->fresh()->is_active);
        $this->assertEquals(5, $this->stock($this->source));
        $this->assertEquals(2, $this->stock($this->destination));
    }

    public function test_document_metadata_update_on_earlier_cost_does_not_block_adjustment_or_enter_transfer_conflicts(): void
    {
        $purchase = $this->invoice(InvoiceType::BUY, 10, $this->source);
        $this->travel(1)->days();
        $root = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $cost = AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $purchase->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $purchase->fiscal_year_id,
            'date' => now()->toDateString(),
            'type' => 'Shipping',
            'amount' => 100,
            'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $this->product->id, 'amount' => 100]],
        ], true)['ancillaryCost'];
        $this->assertSame(InvoiceStatus::APPROVED, $cost->fresh()->status);
        $this->travel(1)->days();
        $adjustments = app(InventoryAdjustmentService::class);
        [$adjustment] = $adjustments->saveDraft(null, $this->user, [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->destination->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
            'transactions' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ]);
        $adjustments->changeStatus($adjustment->invoice, InvoiceStatus::APPROVED, $this->user, true);
        $this->assertSame(InvoiceStatus::APPROVED, $adjustment->invoice->fresh()->status);
        $this->travel(1)->days();
        DocumentService::updateDocument($cost->document, ['title' => 'Updated shipping cost', 'documentable' => $cost]);

        $entries = app(TransferConflictService::class)->ordered($root);
        $this->assertSame([$adjustment->invoice_id], $entries->pluck('id')->all());

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertSame(InvoiceStatus::APPROVED, $purchase->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $cost->fresh()->status);
        $this->assertNotNull($cost->fresh()->document_id);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $adjustment->invoice->fresh()->status);
        $this->assertNull($adjustment->invoice->fresh()->document_id);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(110, $this->product->fresh()->average_cost);
    }

    public function test_standalone_adjustment_unapproval_ignores_document_metadata_update_on_earlier_cost(): void
    {
        $purchase = $this->invoice(InvoiceType::BUY, 10, $this->source);
        $this->travel(1)->days();
        $cost = AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $purchase->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $purchase->fiscal_year_id,
            'date' => now()->toDateString(),
            'type' => 'Shipping',
            'amount' => 100,
            'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $this->product->id, 'amount' => 100]],
        ], true)['ancillaryCost'];
        $this->assertSame(InvoiceStatus::APPROVED, $cost->fresh()->status);
        $this->travel(1)->days();
        $adjustments = app(InventoryAdjustmentService::class);
        [$adjustment] = $adjustments->saveDraft(null, $this->user, [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->source->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
            'transactions' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ]);
        $adjustments->changeStatus($adjustment->invoice, InvoiceStatus::APPROVED, $this->user, true);
        $this->assertSame(InvoiceStatus::APPROVED, $adjustment->invoice->fresh()->status);
        $this->travel(1)->days();
        DocumentService::updateDocument($cost->document, ['title' => 'Updated shipping cost', 'documentable' => $cost]);

        $adjustments->changeStatus($adjustment->invoice->fresh(), InvoiceStatus::UNAPPROVED, $this->user);

        $this->assertSame(InvoiceStatus::UNAPPROVED, $adjustment->invoice->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $cost->fresh()->status);
    }

    public function test_transfer_resolution_reverses_an_approved_cost_and_adjustment_with_circular_dependencies(): void
    {
        $purchase = $this->invoice(InvoiceType::BUY, 10, $this->source);
        $this->travel(1)->days();
        $root = app(WarehouseService::class)->transfer($this->product, $this->source, $this->destination, 5);
        $this->travel(1)->days();
        $cost = AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $purchase->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $purchase->fiscal_year_id,
            'date' => now()->toDateString(),
            'type' => 'Shipping',
            'amount' => 100,
            'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $this->product->id, 'amount' => 100]],
        ], true)['ancillaryCost'];
        $this->assertSame(InvoiceStatus::APPROVED, $cost->fresh()->status);
        $this->travel(1)->days();
        $adjustments = app(InventoryAdjustmentService::class);
        [$adjustment] = $adjustments->saveDraft(null, $this->user, [
            'date' => now()->toDateString(),
            'warehouse_id' => $this->destination->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE->value,
            'transactions' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ]);
        $adjustments->changeStatus($adjustment->invoice, InvoiceStatus::APPROVED, $this->user, true);
        $this->assertSame(InvoiceStatus::APPROVED, $adjustment->invoice->fresh()->status);
        $this->travel(1)->days();
        // Simulate a cost document posted after the adjustment to verify cycle handling.
        DB::table('documents')->where('id', $cost->document_id)->update(['created_at' => now()]);
        $this->assertFalse(AncillaryCostService::getChangeStatusValidation($cost->fresh())['allowed']);
        try {
            $adjustments->changeStatus($adjustment->invoice->fresh(), InvoiceStatus::UNAPPROVED, $this->user);
            $this->fail('Standalone adjustment reversal must be blocked by the later cost document.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->resolve($root);

        $this->assertModelMissing($root);
        $this->assertSame(InvoiceStatus::APPROVED, $purchase->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $cost->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $adjustment->invoice->fresh()->status);
        $this->assertNull($cost->fresh()->document_id);
        $this->assertNull($adjustment->invoice->fresh()->document_id);
        $this->assertEquals(10, $this->stock($this->source));
        $this->assertEquals(0, $this->stock($this->destination));
        $this->assertEquals(100, $this->product->fresh()->average_cost);
    }

    private function invoice(InvoiceType $type, float $quantity, ?Warehouse $warehouse, ?string $date = null, bool $approve = true): Invoice
    {
        $number = ++$this->number;
        $result = InvoiceService::createInvoice($this->user, [
            'title' => $type->valueName(),
            'date' => $date ?? now()->toDateString(),
            'invoice_type' => $type,
            'customer_id' => $this->customer->id,
            'warehouse_id' => $warehouse?->id,
            'number' => $number,
            'document_number' => $number,
        ], [[
            'itemable_type' => 'product',
            'itemable_id' => $this->product->id,
            'quantity' => $quantity,
            'unit' => 100,
            'discount' => 0,
            'vat' => 0,
        ]], false);
        if ($approve) {
            app(InvoiceService::class)->changeInvoiceStatus($result['invoice'], 'approved');
        }

        return $result['invoice']->fresh();
    }

    private function resolve(WarehouseTransfer $root): void
    {
        $conflicts = app(TransferConflictService::class);
        $conflicts->resolve($root, app(WarehouseService::class), $conflicts->snapshot($root->fresh(), $conflicts->ordered($root)));
    }

    private function stock(Warehouse $warehouse): float
    {
        return (float) WarehouseProductStock::whereBelongsTo($this->product)->whereBelongsTo($warehouse)->sole()->quantity;
    }
}
