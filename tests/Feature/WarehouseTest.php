<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Requests\StoreInvoiceRequest;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use App\Services\FiscalYearService;
use App\Services\GroupActionService;
use App\Services\ProductService;
use App\Services\TransferConflictService;
use App\Services\WarehouseService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WarehouseTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected int $fiscalYearId;

    protected function setUp(): void
    {
        parent::setUp();

        $fiscalYear = FiscalYear::factory()->create();
        $this->fiscalYearId = $fiscalYear->id;

        $this->user = User::factory()->create();
        $fiscalYear->users()->attach($this->user);
        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'warehouses.index']),
            Permission::firstOrCreate(['name' => 'warehouses.destroy']),
            Permission::firstOrCreate(['name' => 'warehouses.transfer']),
            Permission::firstOrCreate(['name' => 'warehouses.transfer.store']),
            Permission::firstOrCreate(['name' => 'warehouses.transfer-history']),
        ]);

        $this->actingAs($this->user);
        $this->withCookies(['active-fiscal-year-id' => $this->fiscalYearId]);
        config(['active-fiscal-year-id' => $this->fiscalYearId]);
    }

    private function makeWarehouse(array $overrides = []): Warehouse
    {
        return Warehouse::create(array_merge([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Warehouse '.fake()->unique()->numberBetween(1, 99999),
            'code' => 'WH-'.fake()->unique()->numberBetween(1, 99999),
        ], $overrides));
    }

    private function recordOpeningStock(Product $product, Warehouse $warehouse, float $quantity, float $unitCost): WarehouseProductStock
    {
        $invoice = Invoice::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'warehouse_id' => $warehouse->id,
            'number' => Invoice::max('number') + 1,
            'date' => now()->subDay()->toDateString(),
            'invoice_type' => InvoiceType::BEGINNING_INVENTORY,
            'status' => InvoiceStatus::APPROVED,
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
            'amount' => $quantity * $unitCost,
            'discount' => 0,
            'vat' => 0,
            'quantity_at' => 0,
            'cog_after' => $unitCost,
        ]);
        ProductService::recalculateQuantity($product);

        return WarehouseProductStock::where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
    }

    public function test_index_filters_warehouses_by_name_code_and_inventory(): void
    {
        $warehouse = $this->makeWarehouse(['name' => 'Central Warehouse', 'code' => 'CENTRAL']);
        $this->makeWarehouse(['name' => 'Branch Warehouse', 'code' => 'BRANCH']);

        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        WarehouseProductStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'quantity' => 12,
        ]);

        $this->get(route('warehouses.index', ['name' => 'Central']))->assertOk()->assertSee('Central Warehouse')->assertDontSee('Branch Warehouse');
        $this->get(route('warehouses.index', ['code' => 'CENTRAL']))->assertOk()->assertSee('Central Warehouse')->assertDontSee('Branch Warehouse');
        $this->get(route('warehouses.index', ['warehouse_inventory' => '12']))->assertOk()->assertSee('Central Warehouse')->assertDontSee('Branch Warehouse');
    }

    public function test_index_disables_delete_when_warehouse_has_stock(): void
    {
        $warehouse = $this->makeWarehouse(['name' => 'Stock Warehouse']);
        $this->makeWarehouse(['name' => 'Empty Warehouse']);

        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        WarehouseProductStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $this->get(route('warehouses.index'))->assertOk()->assertSee(__('A warehouse with stock cannot be deleted.'));
    }

    public function test_index_disables_delete_when_warehouse_has_transfer_history(): void
    {
        $source = $this->makeWarehouse(['name' => 'Source Warehouse']);
        $destination = $this->makeWarehouse(['name' => 'Destination Warehouse']);
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);

        WarehouseTransfer::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 1,
            'transferred_by' => $this->user->id,
            'transferred_at' => now()->toDateString(),
        ]);

        $this->get(route('warehouses.index'))->assertOk()->assertSee(__('A warehouse with transfer history cannot be deleted.'));
    }

    public function test_destroy_rejects_warehouse_with_transfer_history(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);

        WarehouseTransfer::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 1,
            'transferred_by' => $this->user->id,
            'transferred_at' => now()->toDateString(),
        ]);

        $this->delete(route('warehouses.destroy', $source))->assertSessionHas('error', __('A warehouse with transfer history cannot be deleted.'));
        $this->assertDatabaseHas('warehouses', ['id' => $source->id]);
    }

    public function test_transfer_history_lists_transfers_and_filters_by_product_and_date(): void
    {
        $source = $this->makeWarehouse(['name' => 'History Source']);
        $destination = $this->makeWarehouse(['name' => 'History Destination']);
        $otherSource = $this->makeWarehouse(['name' => 'Other Source']);
        $otherDestination = $this->makeWarehouse(['name' => 'Other Destination']);
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'name' => 'History Product']);
        $otherProduct = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'name' => 'Other Product']);

        WarehouseTransfer::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 2,
            'transferred_by' => $this->user->id,
            'transferred_at' => Carbon::yesterday()->toDateString(),
        ]);
        WarehouseTransfer::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'product_id' => $otherProduct->id,
            'from_warehouse_id' => $otherSource->id,
            'to_warehouse_id' => $otherDestination->id,
            'quantity' => 3,
            'transferred_by' => $this->user->id,
            'transferred_at' => Carbon::yesterday()->toDateString(),
        ]);

        $this->get(route('warehouses.transfer-history', [
            'product_name' => 'History',
            'date_from' => formatDate(Carbon::yesterday()),
            'date_to' => formatDate(Carbon::yesterday()),
        ]))->assertOk()->assertViewHas('transfers', fn ($transfers) => $transfers->total() === 1)
            ->assertSee('name="product_name"', false)
            ->assertSeeText(localizeNumber(1).' '.__('record'))
            ->assertSee('History Product')->assertSee('History Source')
            ->assertDontSee('Other Product');
    }

    public function test_transfer_records_the_transferring_user_and_appears_in_history(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Transferred Product',
            'average_cost' => 125,
        ]);

        WarehouseProductStock::create([
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 10,
        ]);

        $this->post(route('warehouses.transfer.store'), [
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 4,
        ])->assertRedirect(route('warehouses.show', $destination));

        $this->assertDatabaseHas('warehouse_transfers', [
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'transferred_by' => $this->user->id,
        ]);

        $this->get(route('warehouses.transfer-history'))->assertOk()->assertSee('Transferred Product')->assertSee($this->user->name);
    }

    public function test_inactive_transfer_is_excluded_from_stock_and_can_be_reactivated_once_or_in_bulk(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'quantity' => 6, 'average_cost' => 100]);
        $stock = $this->recordOpeningStock($product, $source, 6, 100);
        $service = app(WarehouseService::class);
        $transfer = $service->transfer($product, $source, $destination, 3);
        $service->deleteTransfer($transfer, deactivate: true);
        $this->assertEquals(6, $stock->refresh()->quantity);
        $this->get(route('warehouses.transfer-history'))->assertDontSee(route('warehouses.transfer-activate', $transfer));
        $this->post(route('warehouses.transfer-activate', $transfer))->assertForbidden();
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'warehouses.*']));
        $this->get(route('warehouses.transfer-history'))->assertSee(route('warehouses.transfer-activate', $transfer))
            ->assertSeeInOrder(['<th>'.__('Status').'</th>', '<th>'.__('Actions').'</th>'], false)
            ->assertSee('badge whitespace-nowrap badge-warning', false)
            ->assertSeeText(__('Inactive'));
        $this->post(route('warehouses.transfer-activate', $transfer))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('warehouses.transfer-activate', $transfer))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(3, $stock->refresh()->quantity);
        $this->get(route('warehouses.transfer-history'))->assertSee('badge whitespace-nowrap badge-success', false)
            ->assertSeeText(__('Active'))->assertDontSee(route('warehouses.transfer-activate', $transfer));
        $service->deleteTransfer($transfer, deactivate: true);
        app(GroupActionService::class)->approveInactiveInvoices();
        $this->assertTrue($transfer->refresh()->is_active);
        $this->assertEquals(3, $stock->refresh()->quantity);
    }

    public function test_delete_transfer_restores_both_warehouse_quantities(): void
    {
        $this->user->revokePermissionTo('warehouses.destroy');
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'warehouses.*']));

        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'quantity' => 6, 'average_cost' => 100]);
        $sourceStock = $this->recordOpeningStock($product, $source, 5, 100);
        $destinationStock = $this->recordOpeningStock($product, $destination, 1, 80);
        $productCost = $product->fresh()->average_cost;
        $transfer = app(WarehouseService::class)->transfer($product, $source, $destination, 2);
        $this->assertEquals(3, $destinationStock->fresh()->quantity);
        $this->assertDatabaseCount('inventory_adjustments', 0);
        $this->assertDatabaseCount('invoices', 2);
        $this->get(route('warehouses.transfer-history'))->assertOk()->assertSee(route('warehouses.transfer-destroy', $transfer));

        $this->from(route('warehouses.transfer-history'))->delete(route('warehouses.transfer-destroy', $transfer))
            ->assertRedirect(route('warehouses.transfer-history'))->assertSessionHasNoErrors();
        $this->assertModelMissing($transfer);
        $this->assertEquals(5, $sourceStock->fresh()->quantity);
        $this->assertEquals(1, $destinationStock->fresh()->quantity);
        $this->assertEquals(6, $product->fresh()->quantity);
        $this->assertEquals($productCost, $product->fresh()->average_cost);
        $this->delete(route('warehouses.transfer-destroy', $transfer))->assertNotFound();
    }

    public function test_transfer_deletion_does_not_rebuild_product_valuation(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'quantity' => 5, 'average_cost' => 100]);
        $sourceStock = WarehouseProductStock::create(['product_id' => $product->id, 'warehouse_id' => $source->id, 'quantity' => 5]);
        $service = app(WarehouseService::class);

        $transfer = $service->transfer($product, $source, $destination, 2);
        $service->deleteTransfer($transfer);

        $this->assertEquals(5, $sourceStock->fresh()->quantity);
        $this->assertEquals(0, WarehouseProductStock::where('warehouse_id', $destination->id)->value('quantity'));
        $this->assertEquals(5, $product->fresh()->quantity);
        $this->assertEquals(100, $product->fresh()->average_cost);
    }

    public function test_delete_transfer_requires_permission_and_rebuilds_stale_destination_stock(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'quantity' => 5, 'average_cost' => 100]);
        $sourceStock = $this->recordOpeningStock($product, $source, 5, 100);
        $transfer = app(WarehouseService::class)->transfer($product, $source, $destination, 2);
        $this->get(route('warehouses.transfer-history'))->assertOk()->assertDontSee(route('warehouses.transfer-destroy', $transfer));
        $this->delete(route('warehouses.transfer-destroy', $transfer))->assertForbidden();
        $this->user->revokePermissionTo('warehouses.destroy');
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'warehouses.*']));
        $this->get(route('warehouses.transfer-history'))->assertOk()->assertSee(route('warehouses.transfer-destroy', $transfer));
        WarehouseProductStock::where('warehouse_id', $destination->id)->update(['quantity' => 1]);
        $product->update(['average_cost' => 125]);
        $this->delete(route('warehouses.transfer-destroy', $transfer))->assertSessionHasNoErrors();
        $this->assertModelMissing($transfer);
        $this->assertEquals(5, $sourceStock->fresh()->quantity);
        $this->assertEquals(0, WarehouseProductStock::where('warehouse_id', $destination->id)->value('quantity'));
        $this->assertEquals(5, $product->fresh()->quantity);
        $this->assertEquals(125, $product->fresh()->average_cost);
    }

    public function test_delete_transfer_does_not_remove_other_transfers_or_invalidate_later_movements(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'warehouses.*']));

        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $third = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'quantity' => 10, 'average_cost' => 100]);
        $this->recordOpeningStock($product, $source, 10, 100);
        $service = app(WarehouseService::class);
        $first = $service->transfer($product, $source, $destination, 4);
        $second = $service->transfer($product, $source, $third, 2);

        $conflicts = app(TransferConflictService::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertEquals([$first->id], $conflicts->conflictingIds(collect([$first, $second]))->all());
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        $this->withSession(['locale' => 'fa'])->get(route('warehouses.transfer-history'))->assertOk()
            ->assertSee('۲ رکورد')->assertDontSee('۲ رکوردها');
        $this->get(route('warehouses.transfer-history'))->assertOk()
            ->assertSee('href="'.route('warehouses.transfer-conflicts', $first).'"', false)
            ->assertDontSee('action="'.route('warehouses.transfer-destroy', $first).'"', false)
            ->assertSee('action="'.route('warehouses.transfer-destroy', $second).'"', false)
            ->assertDontSee(route('warehouses.transfer-conflicts', $second));
        $this->get(route('warehouses.transfer-conflicts', $first))->assertOk();
        $this->assertModelExists($first);
        $this->assertModelExists($second);

        $this->delete(route('warehouses.transfer-destroy', $first))->assertRedirect(route('warehouses.transfer-conflicts', $first));
        $this->assertModelExists($first);
        $this->assertModelExists($second);
        $this->delete(route('warehouses.transfer-destroy', $second))->assertSessionHasNoErrors();
        $this->assertModelExists($first);
        $this->assertModelMissing($second);
        $this->assertEquals(6, WarehouseProductStock::where('warehouse_id', $source->id)->value('quantity'));
        $this->assertEquals(4, WarehouseProductStock::where('warehouse_id', $destination->id)->value('quantity'));
    }

    public function test_legacy_transfer_can_be_deleted_using_its_recorded_quantity(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'warehouses.*']));

        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'quantity' => 7, 'average_cost' => 100]);
        $sourceStock = $this->recordOpeningStock($product, $source, 5, 100);
        $destinationStock = $this->recordOpeningStock($product, $destination, 2, 200);
        $sourceStock->update(['quantity' => 3]);
        $destinationStock->update(['quantity' => 4]);
        $transfer = WarehouseTransfer::create([
            'product_id' => $product->id, 'from_warehouse_id' => $source->id, 'to_warehouse_id' => $destination->id,
            'quantity' => 2, 'transferred_at' => now()->toDateString(),
        ]);
        $this->delete(route('warehouses.transfer-destroy', $transfer))->assertSessionHasNoErrors();
        $this->assertModelMissing($transfer);
        $this->assertEquals(5, $sourceStock->fresh()->quantity);
        $this->assertEquals(2, $destinationStock->fresh()->quantity);
    }

    public function test_transfer_form_saves_selected_date_and_rejects_invalid_dates(): void
    {
        $this->travelTo(Carbon::parse('2024-06-15 12:00:00'));
        FiscalYear::findOrFail($this->fiscalYearId)->update(['year' => 1403]);
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId, 'quantity' => 10, 'average_cost' => 100]);
        $stock = $this->recordOpeningStock($product, $source, 10, 100);
        $payload = [
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 4,
        ];

        $this->get(route('warehouses.transfer'))->assertOk()->assertSee('name="date"', false);

        foreach (['1403/13/01', '1402/12/01'] as $date) {
            $this->post(route('warehouses.transfer.store'), $payload + ['date' => $date])
                ->assertSessionHasErrors('date');
        }
        $this->post(route('warehouses.transfer.store'), $payload + ['date' => '1403/03/24'])
            ->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('warehouse_transfers', 0);
        $this->assertEquals(10, $stock->refresh()->quantity);

        $this->post(route('warehouses.transfer.store'), $payload + ['date' => '1403/03/25'])
            ->assertRedirect(route('warehouses.show', $destination))
            ->assertSessionHasNoErrors();

        $this->assertSame('2024-06-14', WarehouseTransfer::sole()->transferred_at->toDateString());
        $this->assertEquals(6, $stock->refresh()->quantity);
    }

    public function test_transfer_form_can_save_and_start_another_transfer(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'average_cost' => 125,
        ]);

        WarehouseProductStock::create([
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 10,
        ]);

        $this->get(route('warehouses.transfer'))
            ->assertOk()
            ->assertSee('name="submit_action"', false)
            ->assertSee('value="create_new"', false);

        $this->post(route('warehouses.transfer.store'), [
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 4,
            'submit_action' => 'create_new',
        ])->assertRedirect(route('warehouses.transfer'));

        $this->assertDatabaseHas('warehouse_transfers', [
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 4,
        ]);
    }

    public function test_product_create_and_update_ignore_legacy_warehouse_field(): void
    {
        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'products.store']),
            Permission::firstOrCreate(['name' => 'products.update']),
        ]);

        $group = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $otherFiscalYear = FiscalYear::factory()->create();
        $foreignWarehouse = Warehouse::withoutGlobalScopes()->create([
            'fiscal_year_id' => $otherFiscalYear->id,
            'name' => 'Foreign Warehouse',
        ]);

        $payload = [
            'code' => 'WH-SCOPE',
            'name' => 'Scoped Product',
            'group' => $group->id,
            'warehouse_id' => $foreignWarehouse->id,
            'quantity' => '0',
        ];

        $this->post(route('products.store'), $payload)->assertSessionHasNoErrors();

        $product = Product::factory()->withGroup($group)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
        ]);
        $payload['code'] = 'WH-SCOPE-UPDATED';
        $product->update(['quantity' => 12]);

        // Older forms can still submit a stale quantity.
        $this->put(route('products.update', $product), $payload)->assertSessionHasNoErrors();
        $this->assertSame(12.0, (float) $product->fresh()->quantity);
        unset($payload['quantity']);
        $this->put(route('products.update', $product), $payload)->assertSessionHasNoErrors();
        $this->assertSame(12.0, (float) $product->fresh()->quantity);
        $this->assertFalse(array_key_exists('warehouse_id', $product->fresh()->getAttributes()));
    }

    public function test_invoice_requires_company_warehouse(): void
    {
        $otherFiscalYear = FiscalYear::factory()->create();
        $foreignWarehouse = Warehouse::withoutGlobalScopes()->create([
            'fiscal_year_id' => $otherFiscalYear->id,
            'name' => 'Foreign Invoice Warehouse',
        ]);

        $request = new StoreInvoiceRequest;
        $rules = $request->rules();

        $validator = validator([
            'warehouse_id' => $foreignWarehouse->id,
        ], [
            'warehouse_id' => $rules['warehouse_id'],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('warehouse_id', $validator->errors()->toArray());

        $missingValidator = validator([
            'warehouse_id' => null,
        ], [
            'warehouse_id' => $rules['warehouse_id'],
        ]);

        $this->assertTrue($missingValidator->fails());
    }

    public function test_product_edit_keeps_each_warehouse_balance_unchanged(): void
    {
        $source = $this->makeWarehouse();
        $newDefault = $this->makeWarehouse();
        $group = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $product = Product::factory()->withGroup($group)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'quantity' => 12,
            'average_cost' => 100,
        ]);

        WarehouseProductStock::create([
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 7,
        ]);
        WarehouseProductStock::create([
            'warehouse_id' => $newDefault->id,
            'product_id' => $product->id,
            'quantity' => 5,
        ]);

        app(ProductService::class)->update($product, [
            'name' => 'Edited Product',
            'quantity' => 3,
        ]);

        $this->assertSame(12.0, (float) $product->fresh()->quantity);
        $this->assertDatabaseHas('warehouse_product_stocks', [
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 7,
        ]);
        $this->assertDatabaseHas('warehouse_product_stocks', [
            'warehouse_id' => $newDefault->id,
            'product_id' => $product->id,
            'quantity' => 5,
        ]);
    }

    public function test_transfer_locks_source_and_destination_rows_and_never_persists_negative_stock(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);

        WarehouseProductStock::create([
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 5,
        ]);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        app(WarehouseService::class)->transfer($product, $source, $destination, 4);

        $lockingQuery = collect($queries)->first(fn ($sql) => str_contains($sql, 'warehouse_product_stocks') && str_contains($sql, 'for update'));
        $this->assertNotNull($lockingQuery);
        $this->assertStringContainsString('warehouse_id', $lockingQuery);
        $this->assertStringContainsString('order by', $lockingQuery);

        try {
            app(WarehouseService::class)->transfer($product, $source, $destination, 2);
            $this->fail('A transfer larger than the locked source balance should fail.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('warehouse_product_stocks', [
                'warehouse_id' => $source->id,
                'product_id' => $product->id,
                'quantity' => 1,
            ]);
        }

        $this->assertDatabaseMissing('warehouse_product_stocks', [
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => -1,
        ]);
    }

    public function test_warehouse_only_export_omits_product_dependent_stock_and_transfers(): void
    {
        $warehouse = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);

        WarehouseProductStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'quantity' => 3,
        ]);
        WarehouseTransfer::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'product_id' => $product->id,
            'from_warehouse_id' => $warehouse->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 1,
            'transferred_at' => now()->toDateString(),
        ]);

        $export = FiscalYearService::exportData($this->fiscalYearId, ['warehouses']);

        $this->assertArrayHasKey('warehouses', $export);
        $this->assertArrayNotHasKey('warehouse_product_stocks', $export);
        $this->assertArrayNotHasKey('warehouse_transfers', $export);
    }

    public function test_transfer_form_preselects_product_and_warehouse_from_query_parameters(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'warehouses.show']));

        $source = $this->makeWarehouse(['name' => 'Preselected Source']);
        $product = Product::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Preselected Product',
        ]);
        Product::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Unrelated Product',
        ]);

        WarehouseProductStock::create([
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 5,
        ]);

        $this->get(route('warehouses.show', $source))
            ->assertOk()
            ->assertSee("from_warehouse_id={$source->id}&amp;product_id={$product->id}", false)
            ->assertDontSee('&amp;amp;product_id=', false);

        $this->get(route('warehouses.transfer', [
            'from_warehouse_id' => $source->id,
            'product_id' => $product->id,
        ]))
            ->assertOk()
            ->assertViewHas('products', fn ($products) => $products->count() === 1 && $products->first()->id === $product->id)
            ->assertSee("selectedProduct: 'product-{$product->id}'", false)
            ->assertSee("productId: '{$product->id}'", false)
            ->assertSee('x-init="selectedValue = selectedProduct"', false)
            ->assertDontSee('@js(', false)
            ->assertSee('Preselected Product')
            ->assertDontSee('Unrelated Product')
            ->assertSee('disabled: true', false);
    }

    public function test_transfer_moves_only_quantities(): void
    {
        $source = $this->makeWarehouse();
        $destination = $this->makeWarehouse();
        $product = Product::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'average_cost' => 150,
        ]);

        WarehouseProductStock::create([
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 10,
        ]);

        $this->post(route('warehouses.transfer.store'), [
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 4,
        ])->assertRedirect(route('warehouses.show', $destination));

        $this->assertDatabaseHas('warehouse_transfers', [
            'product_id' => $product->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'quantity' => 4,
        ]);

        $this->assertDatabaseHas('warehouse_product_stocks', [
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => 6,
        ]);

        $this->assertDatabaseHas('warehouse_product_stocks', [
            'warehouse_id' => $destination->id,
            'product_id' => $product->id,
            'quantity' => 4,
        ]);
        $this->assertEquals(150, $product->fresh()->average_cost);
        $this->assertFalse(Schema::hasColumn('warehouse_product_stocks', 'average_cost'));
        $this->assertFalse(Schema::hasColumn('warehouse_transfers', 'unit_cost'));
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'warehouses.show']));
        $this->get(route('warehouses.index'))->assertOk()->assertDontSee(__('Sum Warehouse products average cost'));
        $this->get(route('warehouses.show', $destination))->assertOk()->assertDontSee(__('Average Cost'));
        $this->get(route('warehouses.transfer-history'))->assertOk()->assertDontSee('<th>'.e(__('Unit')).'</th>', false);
    }

    public function test_assign_warehouse_links_unlinked_product_with_zero_stock(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'products.assign-warehouse']));
        $warehouse = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);

        $this->post(route('products.assign-warehouse', $product), ['warehouse_id' => $warehouse->id])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('warehouse_product_stocks', [
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'quantity' => 0,
        ]);
    }

    public function test_assign_warehouse_rejects_other_fiscal_year_warehouse(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'products.assign-warehouse']));
        $otherYear = FiscalYear::factory()->create();
        $foreign = Warehouse::withoutGlobalScopes()->create([
            'fiscal_year_id' => $otherYear->id,
            'name' => 'Foreign',
            'code' => 'FOREIGN',
        ]);
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);

        $this->post(route('products.assign-warehouse', $product), ['warehouse_id' => $foreign->id])
            ->assertSessionHasErrors('warehouse_id');

        $this->assertDatabaseMissing('warehouse_product_stocks', ['product_id' => $product->id]);
    }

    public function test_assign_warehouse_rejects_product_already_linked(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'products.assign-warehouse']));
        $linked = $this->makeWarehouse();
        $other = $this->makeWarehouse();
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        WarehouseProductStock::create(['warehouse_id' => $linked->id, 'product_id' => $product->id, 'quantity' => 5]);

        $this->post(route('products.assign-warehouse', $product), ['warehouse_id' => $other->id])
            ->assertSessionHasErrors('warehouse_id');

        $this->assertDatabaseCount('warehouse_product_stocks', 1);
    }
}
