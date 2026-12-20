<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\MoadianHistory;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use App\Services\InvoiceNumberService;
use App\Services\InvoiceService;
use App\Services\MoadianService;
use App\Services\WarehouseService;
use Cookie;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Jooyeshgar\Moadian\Facades\Moadian;
use Jooyeshgar\Moadian\Invoice as MoadianInvoice;
use Jooyeshgar\Moadian\Moadian as MoadianClient;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class VoidSellInvoiceTest extends TestCase
{
    use InvoiceTestHelper, RefreshDatabase, SeederHelper;

    protected User $user;

    protected Customer $customer;

    protected int $fiscalYearId;

    protected int $nextInvoiceNumber = 7000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;

        Cache::forever('active_fiscal_year_id', $this->fiscalYearId);
        Cookie::queue('active-fiscal-year-id', (string) $this->fiscalYearId);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->fiscalYearId;

        $this->user = User::factory()->create();

        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'invoices.index']),
            Permission::firstOrCreate(['name' => 'invoices.void']),
            Permission::firstOrCreate(['name' => 'invoices.void-form']),
            Permission::firstOrCreate(['name' => 'invoices.show']),
            Permission::firstOrCreate(['name' => 'invoices.edit']),
            Permission::firstOrCreate(['name' => 'invoices.update']),
            Permission::firstOrCreate(['name' => 'invoices.change-status']),
            Permission::firstOrCreate(['name' => 'products.show']),
            Permission::firstOrCreate(['name' => 'products.update']),
            Permission::firstOrCreate(['name' => 'products.recalculate-quantity']),
        ]);

        $this->actingAs($this->user);

        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);

        ProductGroup::factory()->withSubjects()->create(['name' => 'عمومی', 'vat' => 10, 'fiscal_year_id' => $this->fiscalYearId]);
        $customerGroup = CustomerGroup::factory()->withSubject()->create(['name' => 'عمومی', 'description' => 'گروه مشتریان عمومی', 'fiscal_year_id' => $this->fiscalYearId]);

        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    public function test_void_route_validates_required_fields(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7001, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7002, '2026-07-02')['invoice'];
        $response = $this->from(route('invoices.show', $sell))->post(route('invoices.void', $sell), []);

        $response->assertSessionHasErrors(['date', 'invoice_number']);
    }

    public function test_void_route_accepts_the_thirty_first_day_of_a_valid_jalali_month(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7004, '2026-07-20');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7005, '2026-07-21')['invoice'];

        $response = $this->post(route('invoices.void', $sell), [
            'date' => '1405/04/31',
            'invoice_number' => 7006,
        ]);

        $response->assertRedirect(route('invoices.show', $sell));
        $response->assertSessionDoesntHaveErrors('date');
        $this->assertSame('2026-07-22', $sell->voidInvoice()->firstOrFail()->date->format('Y-m-d'));
    }

    public function test_void_route_rejects_a_nonexistent_jalali_date(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7007, '2026-09-20');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7008, '2026-09-21')['invoice'];

        $response = $this->from(route('invoices.void-form', $sell))->post(route('invoices.void', $sell), [
            'date' => '1405/07/31',
            'invoice_number' => 7009,
        ]);

        $response->assertRedirect(route('invoices.void-form', $sell));
        $response->assertSessionHasErrors('date');
        $this->assertFalse($sell->voidInvoice()->exists());
    }

    public function test_approved_sell_invoice_can_be_voided_and_restores_inventory(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];

        $product = $this->findProduct($product->id);
        $this->assertEquals(6, $product->quantity);
        $this->assertEqualsWithDelta(100, $product->average_cost, 0.01);

        $response = $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7013]); // 2026-07-03

        $response->assertRedirect(route('invoices.show', $sell));

        $sell = $this->findInvoice($sell->id);
        $voidInvoice = $sell->voidInvoice()->with('document', 'items')->first();
        $product = $this->findProduct($product->id);

        $this->assertNotNull($voidInvoice);
        $this->assertSame(InvoiceType::VOID, $voidInvoice->invoice_type);
        $this->assertSame(InvoiceStatus::APPROVED, $voidInvoice->status);
        $this->assertSame($sell->id, $voidInvoice->returned_invoice_id);
        $this->assertNotNull($voidInvoice->document_id);
        $this->assertEquals(10, $product->quantity);

        $this->assertEqualsWithDelta(100, $product->average_cost, 0.01);
        $this->assertTrue($voidInvoice->voidedInvoice()->exists());
    }

    public function test_void_invoice_edit_updates_metadata_without_reposting(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sell->voidInvoice()->firstOrFail();
        $document = $void->document;
        $items = $void->items()->orderBy('id')->get()->toArray();
        $transactions = $document->transactions()->orderBy('id')->get()->toArray();
        $stock = WarehouseProductStock::query()->where('product_id', $product->id)->orderBy('id')->get()->toArray();
        $productBeforeEdit = $product->fresh()->only(['quantity', 'average_cost']);

        $this->get(route('invoices.show', $void))->assertOk()->assertSee(route('invoices.edit', $void), false);
        $this->get(route('invoices.edit', $void))->assertOk()
            ->assertViewIs('invoices.edit-void')->assertSee('1405/04/12')->assertSee('name="warehouse_id"', false);

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '۱۴۰۵/۰۴/۱۳',
            'invoice_number' => '۷۰۱۴',
            'title' => 'عنوان اصلاح‌شده',
            'returned_invoice_id' => null,
            'invoice_type' => 'sell',
            'transactions' => [],
            'amount' => 0,
        ])->assertRedirect(route('invoices.show', $void))->assertSessionHasNoErrors();

        $edited = $void->fresh();
        $this->assertSame('2026-07-04', $edited->date->toDateString());
        $this->assertEquals(7014, $edited->number);
        $this->assertSame('عنوان اصلاح‌شده', $edited->title);
        $this->assertSame($void->only(['document_id', 'returned_invoice_id', 'invoice_type', 'status', 'amount', 'warehouse_id']),
            $edited->only(['document_id', 'returned_invoice_id', 'invoice_type', 'status', 'amount', 'warehouse_id']));
        $this->assertSame('2026-07-04', $document->fresh()->date->toDateString());
        $this->assertSame(__('For Void').' عنوان اصلاح‌شده', $document->fresh()->title);
        $this->assertSame($items, $edited->items()->orderBy('id')->get()->toArray());
        $this->assertSame($transactions, $document->transactions()->orderBy('id')->get()->toArray());
        $this->assertSame($productBeforeEdit, $product->fresh()->only(['quantity', 'average_cost']));
        $this->assertSame($stock, WarehouseProductStock::query()->where('product_id', $product->id)->orderBy('id')->get()->toArray());

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/13',
            'invoice_number' => '7015',
            'title' => '',
        ])->assertSessionHasNoErrors();

        $this->assertNull($void->fresh()->title);
        $this->assertSame(__('For Void').' '.__('Invoice #').'7015', $document->fresh()->title);
    }

    public function test_void_invoice_edit_changes_warehouse_and_reposts_stock(): void
    {
        $product = $this->createProduct();
        $mainWarehouse = $product->warehouseStocks()->firstOrFail()->warehouse;

        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->get(route('invoices.void-form', $sell))->assertOk()->assertSee('name="warehouse_id"', false);

        $this->post(route('invoices.void', $sell), [
            'date' => '1405/04/12',
            'invoice_number' => 7013,
            'warehouse_id' => $mainWarehouse->id,
        ]);
        $void = $sell->voidInvoice()->firstOrFail();

        $otherWarehouse = Warehouse::create([
            'name' => 'انبار مقصد',
            'code' => 'DESTINATION',
            'fiscal_year_id' => $this->fiscalYearId,
        ]);

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/12',
            'invoice_number' => '7013',
            'title' => null,
            'warehouse_id' => $otherWarehouse->id,
        ])->assertRedirect(route('invoices.show', $void))->assertSessionHasNoErrors();

        $edited = $void->fresh();
        $this->assertSame($otherWarehouse->id, (int) $edited->warehouse_id);
        $this->assertSame(6.0, (float) WarehouseProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $mainWarehouse->id)->value('quantity'));
        $this->assertSame(4.0, (float) WarehouseProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $otherWarehouse->id)->value('quantity'));
        $this->assertSame(10.0, (float) $this->findProduct($product->id)->quantity);
    }

    public function test_void_creation_can_return_stock_to_a_different_warehouse(): void
    {
        $product = $this->createProduct();
        $sourceStock = $product->warehouseStocks()->sole();
        $destination = Warehouse::create(['name' => 'انبار مقصد', 'code' => 'DESTINATION']);

        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $destinationItem = $this->productItem($product, 10, 200);
        $destinationItem['warehouse_id'] = $destination->id;
        $this->buy([$destinationItem], true, 7012, '2026-07-02');
        $sale = $this->sell([$this->productItem($product, 4, 250)], true, 7013, '2026-07-03')['invoice'];
        $saleCost = (float) $sale->items()->sole()->cog_after;

        $this->post(route('invoices.void', $sale), [
            'date' => '1405/04/13',
            'invoice_number' => 7014,
            'warehouse_id' => $destination->id,
        ])->assertRedirect(route('invoices.show', $sale))->assertSessionHasNoErrors();

        $this->assertSame((int) $sourceStock->warehouse_id, (int) $sale->fresh()->warehouse_id);
        $this->assertSame($destination->id, (int) $sale->voidInvoice()->sole()->warehouse_id);
        $this->assertEqualsWithDelta(6, $sourceStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $sourceStock->fresh()->average_cost, 0.001);
        $destinationStock = $product->warehouseStocks()->where('warehouse_id', $destination->id)->sole();
        $this->assertEqualsWithDelta(14, $destinationStock->quantity, 0.001);
        $this->assertEqualsWithDelta(round((10 * 200 + 4 * $saleCost) / 14, 2), $destinationStock->average_cost, 0.001);
        $this->assertEqualsWithDelta(20, $product->fresh()->quantity, 0.001);
    }

    public function test_sent_moadian_original_sale_can_be_edited_after_void_is_unapproved(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('moadian.edit-sent-invoices'));

        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $sell->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sell->voidInvoice()->firstOrFail();

        $this->from(route('invoices.show', $sell))->get(route('invoices.edit', $sell))
            ->assertRedirect(route('invoices.show', $sell))->assertSessionHas('error');
        $this->post(route('invoices.change-status', [$void, 'unapproved', 'confirm' => 1]))->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::UNAPPROVED, $void->fresh()->status);
        $this->get(route('invoices.edit', $sell))->assertOk();
    }

    public function test_sent_moadian_void_invoice_can_be_edited_with_moadian_permission(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('moadian.edit-sent-invoices'));

        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sell->voidInvoice()->firstOrFail();
        $history = $void->moadianHistories()->create(['data' => [
            'status' => 'SUCCESS',
            'taxid' => 'submitted-tax-id',
            'invoice' => ['inno' => '0000001B65'],
        ]]);
        $submittedHistory = $history->fresh()->getAttributes();
        $originalWarehouse = $sell->warehouse;
        $destination = Warehouse::create(['name' => 'انبار مقصد', 'code' => 'DESTINATION']);

        $this->post(route('invoices.change-status', [$void, 'unapproved', 'confirm' => 1]))
            ->assertSessionHas('error', __('The status of invoices sent to Moadian cannot be changed here.'));
        $this->assertSame(InvoiceStatus::APPROVED, $void->fresh()->status);

        $this->get(route('invoices.edit', $void))->assertOk()->assertViewIs('invoices.edit-void');

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/13',
            'invoice_number' => '7014',
            'title' => 'ویرایش مودیان',
            'warehouse_id' => $destination->id,
        ])->assertRedirect(route('invoices.show', $void))->assertSessionHasNoErrors();

        $edited = $void->fresh();
        $this->assertSame('2026-07-04', $edited->date->toDateString());
        $this->assertEquals(7014, $edited->number);
        $this->assertSame('ویرایش مودیان', $edited->title);
        $this->assertSame($destination->id, (int) $edited->warehouse_id);
        $this->assertSame($originalWarehouse->id, (int) $sell->fresh()->warehouse_id);
        $this->assertSame($void->document_id, $edited->document_id);
        $this->assertSame($submittedHistory, $edited->moadianHistories()->sole()->getAttributes());
        $this->assertEqualsWithDelta(6, $product->warehouseStocks()->where('warehouse_id', $originalWarehouse->id)->sole()->quantity, 0.001);
        $destinationStock = $product->warehouseStocks()->where('warehouse_id', $destination->id)->sole();
        $this->assertEqualsWithDelta(4, $destinationStock->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $destinationStock->average_cost, 0.001);
    }

    #[DataProvider('legacySaleStockCases')]
    public function test_void_creation_assigns_the_selected_warehouse_and_relocates_the_legacy_sale(
        bool $recalculateFirst,
        int $soldQuantity,
        int $destinationQuantity,
        int $destinationCost
    ): void {
        $product = $this->createProduct();
        $fallbackStock = $product->warehouseStocks()->sole();
        $warehouse = Warehouse::create(['name' => 'انبار انتخابی', 'code' => 'SELECTED']);
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        if ($destinationQuantity > 0) {
            $destinationItem = $this->productItem($product, $destinationQuantity, $destinationCost);
            $destinationItem['warehouse_id'] = $warehouse->id;
            $this->buy([$destinationItem], true, 7012, '2026-07-01');
        }
        $saleItem = $this->productItem($product, $soldQuantity, 400);
        $saleItem['warehouse_id'] = null;
        $sale = $this->sell([$saleItem], true, 7013, '2026-07-02')['invoice'];
        $this->assertNull($sale->warehouse_id);
        $this->assertEqualsWithDelta(10 - $soldQuantity, $fallbackStock->fresh()->quantity, 0.001);

        if ($recalculateFirst) {
            $this->post(route('products.recalculate-quantity', $product))->assertRedirect(route('products.show', $product));
            $this->assertEqualsWithDelta(10 - $soldQuantity, $fallbackStock->fresh()->quantity, 0.001);
        }
        $saleCost = (float) $sale->items()->sole()->cog_after;
        $this->post(route('invoices.void', $sale), [
            'date' => '1405/04/12',
            'invoice_number' => 7014,
            'warehouse_id' => $warehouse->id,
        ])->assertRedirect(route('invoices.show', $sale))->assertSessionHasNoErrors();
        $void = $sale->voidInvoice()->firstOrFail();
        $this->assertSame($warehouse->id, (int) $void->warehouse_id);
        $this->assertSame($warehouse->id, (int) $sale->fresh()->warehouse_id);
        $this->assertSame($sale->document_id, $sale->fresh()->document_id);
        $this->assertEqualsWithDelta(10, $fallbackStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $fallbackStock->fresh()->average_cost, 0.001);
        $selectedStock = $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole();
        $this->assertEqualsWithDelta($destinationQuantity, $selectedStock->quantity, 0.001);
        $expectedDestinationCost = $destinationQuantity > 0
            ? round((($destinationQuantity - $soldQuantity) * $destinationCost + $soldQuantity * $saleCost) / $destinationQuantity, 2)
            : 0;
        $this->assertEqualsWithDelta($expectedDestinationCost, $selectedStock->average_cost, 0.001);
        $this->assertEqualsWithDelta(10 + $destinationQuantity, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta($product->fresh()->quantity, $product->warehouseStocks()->sum('quantity'), 0.001);
    }

    public static function legacySaleStockCases(): array
    {
        return [
            'fully depleted fallback' => [false, 10, 0, 0],
            'previously recalculated fallback' => [true, 4, 0, 0],
            'different warehouse costs' => [false, 4, 10, 300],
            'different costs after recalculation' => [true, 4, 10, 300],
        ];
    }

    #[DataProvider('legacySaleRecalculationCases')]
    public function test_void_keeps_other_warehouse_less_sales_in_fallback_stock(bool $recalculateFirst): void
    {
        $product = $this->createProduct();
        $fallbackStock = $product->warehouseStocks()->sole();
        $selected = Warehouse::create(['name' => 'انبار انتخابی', 'code' => 'SELECTED']);
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([array_replace($this->productItem($product, 4, 400), ['warehouse_id' => null])], true, 7012, '2026-07-02')['invoice'];
        $otherSale = $this->sell([array_replace($this->productItem($product, 2, 400), ['warehouse_id' => null])], true, 7013, '2026-07-02')['invoice'];

        if ($recalculateFirst) {
            $this->post(route('products.recalculate-quantity', $product))->assertRedirect(route('products.show', $product));
            $this->assertEqualsWithDelta(4, $fallbackStock->fresh()->quantity, 0.001);
        }

        $this->post(route('invoices.void', $sale), [
            'date' => '1405/04/12',
            'invoice_number' => 7014,
            'warehouse_id' => $selected->id,
        ])->assertRedirect(route('invoices.show', $sale))->assertSessionHasNoErrors();

        $this->assertNull($otherSale->fresh()->warehouse_id);
        $this->assertEqualsWithDelta(8, $fallbackStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $fallbackStock->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(0, $product->warehouseStocks()->where('warehouse_id', $selected->id)->sole()->quantity, 0.001);
        $this->assertEqualsWithDelta(8, $product->fresh()->quantity, 0.001);
    }

    public static function legacySaleRecalculationCases(): array
    {
        return ['as posted' => [false], 'after recalculation' => [true]];
    }

    public function test_void_reassignment_reprices_purchases_posted_after_the_legacy_sale(): void
    {
        $product = $this->createProduct();
        $fallbackStock = $product->warehouseStocks()->sole();
        $selectedWarehouse = Warehouse::create(['name' => 'انبار انتخابی', 'code' => 'SELECTED']);

        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $selectedPurchase = $this->productItem($product, 10, 300);
        $selectedPurchase['warehouse_id'] = $selectedWarehouse->id;
        $this->buy([$selectedPurchase], true, 7012, '2026-07-01');

        $saleItem = $this->productItem($product, 4, 400);
        $saleItem['warehouse_id'] = null;
        $sale = $this->sell([$saleItem], true, 7013, '2026-07-02')['invoice'];
        $this->assertEqualsWithDelta(200, $sale->items()->sole()->cog_after, 0.001);

        $laterFallbackPurchase = $this->productItem($product, 10, 300);
        $this->buy([$laterFallbackPurchase], true, 7014, '2026-07-03');
        $laterSelectedPurchase = $this->productItem($product, 10, 500);
        $laterSelectedPurchase['warehouse_id'] = $selectedWarehouse->id;
        $this->buy([$laterSelectedPurchase], true, 7015, '2026-07-03');

        $this->assertEqualsWithDelta(16, $fallbackStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(225, $fallbackStock->fresh()->average_cost, 0.001);
        $selectedStock = $product->warehouseStocks()->where('warehouse_id', $selectedWarehouse->id)->sole();
        $this->assertEqualsWithDelta(20, $selectedStock->quantity, 0.001);
        $this->assertEqualsWithDelta(400, $selectedStock->average_cost, 0.001);

        $this->post(route('invoices.void', $sale), [
            'date' => '1405/04/13',
            'invoice_number' => 7016,
            'warehouse_id' => $selectedWarehouse->id,
        ])->assertRedirect(route('invoices.show', $sale))->assertSessionHasNoErrors();

        $this->assertSame($selectedWarehouse->id, (int) $sale->fresh()->warehouse_id);
        $this->assertSame($selectedWarehouse->id, (int) $sale->voidInvoice()->sole()->warehouse_id);
        $this->assertEqualsWithDelta(20, $fallbackStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(200, $fallbackStock->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(20, $selectedStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(380, $selectedStock->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(40, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(40, $product->warehouseStocks()->sum('quantity'), 0.001);
    }

    #[DataProvider('sameSecondWarehouseMovementCases')]
    public function test_void_uses_the_posted_cost_after_a_same_second_transfer_and_purchase(bool $useSelectedWarehouse): void
    {
        $product = $this->createProduct();
        $fallbackStock = $product->warehouseStocks()->sole();
        $transferDestination = Warehouse::create(['name' => 'انبار انتقال', 'code' => 'TRANSFER']);
        $selected = Warehouse::create(['name' => 'انبار انتخابی', 'code' => 'SELECTED']);
        $warehouse = $useSelectedWarehouse ? $selected : $fallbackStock->warehouse;
        $firstCost = $useSelectedWarehouse ? 300 : 100;
        $secondCost = $useSelectedWarehouse ? 500 : 300;
        $transferQuantity = $useSelectedWarehouse ? 6 : 10;

        if ($useSelectedWarehouse) {
            $this->buy([$this->productItem($product, 10, 100)], true, 7010, '2026-07-01');
        }
        $this->travelTo(now()->setDate(2026, 7, 1), function () use ($product, $warehouse, $transferDestination, $firstCost, $secondCost, $transferQuantity) {
            $firstPurchase = array_replace($this->productItem($product, 10, $firstCost), ['warehouse_id' => $warehouse->id]);
            $this->buy([$firstPurchase], true, 7011, '2026-07-01');
            app(WarehouseService::class)->transfer($product->fresh(), $warehouse, $transferDestination, $transferQuantity);
            $secondPurchase = array_replace($this->productItem($product, $transferQuantity, $secondCost), ['warehouse_id' => $warehouse->id]);
            $this->buy([$secondPurchase], true, 7012, '2026-07-01');
        });
        $sale = $this->sell([array_replace($this->productItem($product, 4, 400), ['warehouse_id' => null])], true, 7013, '2026-07-02')['invoice'];
        $movementStock = $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole();
        $postedCost = $useSelectedWarehouse ? 420 : 300;
        $this->assertEqualsWithDelta($postedCost, $movementStock->average_cost, 0.001);
        $saleCost = (float) $sale->items()->sole()->cog_after;

        $this->post(route('invoices.void', $sale), [
            'date' => '1405/04/12',
            'invoice_number' => 7014,
            'warehouse_id' => $selected->id,
        ])->assertRedirect(route('invoices.show', $sale))->assertSessionHasNoErrors();

        $this->assertSame($selected->id, $sale->fresh()->warehouse_id);
        $this->assertSame($selected->id, $sale->voidInvoice()->sole()->warehouse_id);
        $this->assertEqualsWithDelta(10, $fallbackStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta($useSelectedWarehouse ? 100 : 300, $fallbackStock->fresh()->average_cost, 0.001);
        $selectedStock = $product->warehouseStocks()->where('warehouse_id', $selected->id)->sole();
        $this->assertEqualsWithDelta($useSelectedWarehouse ? 10 : 0, $selectedStock->quantity, 0.001);
        $this->assertEqualsWithDelta($useSelectedWarehouse ? round((6 * $postedCost + 4 * $saleCost) / 10, 2) : 0, $selectedStock->average_cost, 0.001);
        $transferredStock = $product->warehouseStocks()->where('warehouse_id', $transferDestination->id)->sole();
        $this->assertEqualsWithDelta($transferQuantity, $transferredStock->quantity, 0.001);
        $this->assertEqualsWithDelta($firstCost, $transferredStock->average_cost, 0.001);
    }

    public static function sameSecondWarehouseMovementCases(): array
    {
        return ['fallback warehouse' => [false], 'selected warehouse' => [true]];
    }

    public function test_void_into_the_fallback_warehouse_corrects_an_older_stock_recalculation(): void
    {
        $product = $this->createProduct();
        $fallbackStock = $product->warehouseStocks()->sole();
        $otherWarehouse = Warehouse::create(['name' => 'انبار دوم', 'code' => 'SECOND']);
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $this->buy([array_replace($this->productItem($product, 10, 300), ['warehouse_id' => $otherWarehouse->id])], true, 7012, '2026-07-01');
        $sale = $this->sell([array_replace($this->productItem($product, 4, 400), ['warehouse_id' => null])], true, 7013, '2026-07-02')['invoice'];
        $this->assertEqualsWithDelta(200, $sale->items()->sole()->cog_after, 0.001);
        // The old stock recalculation omitted the warehouse-less sale from fallback stock.
        $fallbackStock->update(['quantity' => 10]);

        $this->post(route('invoices.void', $sale), [
            'date' => '1405/04/12',
            'invoice_number' => 7014,
            'warehouse_id' => $fallbackStock->warehouse_id,
        ])->assertRedirect(route('invoices.show', $sale))->assertSessionHasNoErrors();

        $this->assertSame($fallbackStock->warehouse_id, $sale->fresh()->warehouse_id);
        $this->assertEqualsWithDelta(10, $fallbackStock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(140, $fallbackStock->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(20, $product->warehouseStocks()->sum('quantity'), 0.001);
    }

    public function test_moadian_void_edit_syncs_a_legacy_sale_with_a_missing_warehouse(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('moadian.edit-sent-invoices'));

        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $warehouse = Warehouse::create(['name' => 'انبار انتخابی', 'code' => 'SELECTED']);
        $previousWarehouse = Warehouse::create(['name' => 'انبار قبلی', 'code' => 'PREVIOUS']);
        $this->travelTo(now()->setDate(2026, 7, 2), function () use ($product, $sale, $warehouse) {
            app(WarehouseService::class)->transfer($product->fresh(), $sale->warehouse, $warehouse, 2);
        });
        $this->post(route('invoices.void', $sale), [
            'date' => '1405/04/12',
            'invoice_number' => 7013,
            'warehouse_id' => $previousWarehouse->id,
        ])->assertRedirect(route('invoices.show', $sale))->assertSessionHasNoErrors();
        $void = $sale->voidInvoice()->firstOrFail();
        // Simulate older voids where the source sale's warehouse was never synchronized.
        $fallbackWarehouseId = $sale->warehouse_id;
        $sale->update(['warehouse_id' => null]);
        $this->post(route('products.recalculate-quantity', $product))->assertRedirect(route('products.show', $product));
        $history = $void->moadianHistories()->create(['data' => ['status' => 'SUCCESS']])->fresh()->getAttributes();

        $this->get(route('invoices.edit', $void))->assertOk()->assertSee(__('Save these changes in FreeAmir only? The submitted Moadian version and its history will remain unchanged.'));

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/12',
            'invoice_number' => '7013',
            'title' => $void->title,
            'warehouse_id' => $warehouse->id,
        ])->assertRedirect(route('invoices.show', $void))->assertSessionHasNoErrors();

        $this->assertSame($warehouse->id, (int) $void->fresh()->warehouse_id);
        $this->assertSame($warehouse->id, (int) $sale->fresh()->warehouse_id);
        $this->assertSame($history, $void->moadianHistories()->sole()->getAttributes());
        $stocks = $product->warehouseStocks()->get()->keyBy('warehouse_id');
        $this->assertEqualsWithDelta(8, $stocks[$fallbackWarehouseId]->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $stocks[$fallbackWarehouseId]->average_cost, 0.001);
        $this->assertEqualsWithDelta(0, $stocks[$previousWarehouse->id]->quantity, 0.001);
        $this->assertEqualsWithDelta(0, $stocks[$previousWarehouse->id]->average_cost, 0.001);
        $this->assertEqualsWithDelta(2, $stocks[$warehouse->id]->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $stocks[$warehouse->id]->average_cost, 0.001);
    }

    public function test_void_invoice_edit_rejects_invalid_metadata_and_moadian_invoices(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sell->voidInvoice()->firstOrFail();
        $updateUrl = route('invoices.update', $void);
        $editUrl = route('invoices.edit', $void);

        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/10', 'invoice_number' => 7013])->assertSessionHasErrors('date');
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/07/31', 'invoice_number' => 7013])->assertSessionHasErrors('date');
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1406/01/01', 'invoice_number' => 7013])->assertSessionHasErrors('date');
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/12', 'invoice_number' => 7012])->assertSessionHasErrors('invoice_number');
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/12', 'invoice_number' => 7011])->assertSessionHas('number_order_warning');

        MoadianHistory::create(['invoice_id' => $void->id, 'data' => ['status' => 'SUCCESS']]);
        $this->from(route('invoices.show', $void))->get($editUrl)->assertRedirect(route('invoices.show', $void));
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/13', 'invoice_number' => 7014])->assertForbidden();
        $this->assertSame($void->getAttributes(), $void->fresh()->getAttributes());
    }

    public function test_void_invoice_date_cannot_cross_a_posted_sale_for_the_same_product(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 8, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sale->voidInvoice()->firstOrFail();
        $laterSale = $this->sell([$this->productItem($product, 5, 180)], true, 7014, '2026-07-04')['invoice'];
        $laterItem = $laterSale->items()->sole();
        $this->assertEquals(10, $laterItem->quantity_at);

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/14', 'invoice_number' => '7015', 'title' => 'عنوان اصلاح‌شده',
        ])->assertSessionHasErrors('date');

        $this->assertSame($void->getAttributes(), $void->fresh()->getAttributes());
        $this->assertSame('2026-07-03', $void->document->date->toDateString());
        $this->assertEquals(10, $laterItem->fresh()->quantity_at);
        $this->assertEquals(5, $product->fresh()->quantity);

        // A later approved sale also blocks an earlier void's financial date edit on the same day.
        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/13', 'invoice_number' => '7013',
        ])->assertSessionHasErrors('invoice');
        $this->assertSame('2026-07-03', $void->fresh()->date->toDateString());

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/12', 'invoice_number' => '7013', 'title' => 'عنوان اصلاح‌شده',
        ])->assertRedirect(route('invoices.show', $void))->assertSessionHasNoErrors();
        $this->assertSame('عنوان اصلاح‌شده', $void->fresh()->title);
        $this->assertSame($void->document_id, $void->fresh()->document_id);
    }

    public function test_void_invoice_date_cannot_move_backward_across_a_purchase_for_the_same_product(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->buy([$this->productItem($product, 10, 300)], true, 7013, '2026-07-04');
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/14', 'invoice_number' => 7014]);
        $void = $sale->voidInvoice()->firstOrFail();

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/12', 'invoice_number' => '7014',
        ])->assertSessionHasErrors('date');

        $this->assertSame('2026-07-05', $void->fresh()->date->toDateString());
        $this->assertSame('2026-07-05', $void->document->date->toDateString());
    }

    public function test_void_invoice_date_cannot_cross_a_transfer_from_its_warehouse(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 8, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sale->voidInvoice()->firstOrFail();
        $destination = Warehouse::create(['name' => 'انبار دوم', 'code' => 'SECOND']);
        $this->travelTo(now()->setDate(2026, 7, 4), function () use ($product, $void, $destination) {
            app(WarehouseService::class)->transfer($product->fresh(), $void->warehouse, $destination, 5);
        });

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/14', 'invoice_number' => '7013',
        ])->assertSessionHasErrors('date');
        $this->assertSame('2026-07-03', $void->fresh()->date->toDateString());
    }

    public function test_void_edit_and_moadian_send_preserve_distinct_whole_serials(): void
    {
        $this->configureMoadian();
        $product = $this->createProduct(['sstid' => '1234567890123']);
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sale->voidInvoice()->firstOrFail();
        $otherSale = $this->sell([$this->productItem($product, 4, 180)], true, 7014, '2026-07-03')['invoice'];
        $this->post(route('invoices.void', $otherSale), ['date' => '1405/04/12', 'invoice_number' => 7015]);
        $otherVoid = $otherSale->voidInvoice()->firstOrFail();

        $payload = ['date' => '1405/04/12', 'title' => 'شماره اصلاح‌شده'];
        foreach (['7015.25', '۷۰۱۵/۵۰', '1099511627776'] as $invalid) {
            $this->put(route('invoices.update', $void), ['edit_version' => InvoiceService::editVersion($void->fresh())] + $payload + ['invoice_number' => $invalid])
                ->assertSessionHasErrors('invoice_number');
        }
        $this->assertEquals(7013, $void->fresh()->number);

        $numbers = [$void->id => '1099511627775', $otherVoid->id => '1099511627774'];
        $this->put(route('invoices.update', $void), ['edit_version' => InvoiceService::editVersion($void->fresh())] + $payload + ['invoice_number' => $numbers[$void->id]])
            ->assertRedirect(route('invoices.show', $void))->assertSessionHasNoErrors();
        $this->put(route('invoices.update', $otherVoid), ['edit_version' => InvoiceService::editVersion($otherVoid->fresh())] + $payload + ['invoice_number' => $numbers[$void->id]])
            ->assertSessionHasErrors('invoice_number');
        $this->put(route('invoices.update', $otherVoid), ['edit_version' => InvoiceService::editVersion($otherVoid->fresh())] + $payload + ['invoice_number' => $numbers[$otherVoid->id]])
            ->assertRedirect(route('invoices.show', $otherVoid))->assertSessionHasNoErrors();
        $this->assertSame(__('For Void').' '.$payload['title'], $void->document->title);

        $sentTaxIds = [];
        foreach ([$void, $otherVoid] as $pending) {
            $client = Mockery::mock();
            Moadian::shouldReceive('for')->once()->andReturn($client);
            $client->shouldReceive('sendInvoice')->once()->andReturnUsing(function (MoadianInvoice $submitted) use ($pending, $numbers, &$sentTaxIds) {
                $saved = $pending->fresh();
                $taxId = $submitted->toArray()['header']['taxid'];
                $this->assertSame($taxId, $saved->taxID);
                $this->assertSame(dechex((int) $numbers[$pending->id]), strtolower(substr($taxId, 11, 10)));
                $this->assertSame('UNKNOWN', $saved->moadianHistories()->sole()->data['status']);

                $this->put(route('invoices.update', $pending), [
                    'edit_version' => InvoiceService::editVersion($pending->fresh()),
                    'date' => '1405/04/13',
                    'invoice_number' => '7016',
                    'title' => 'ویرایش هم‌زمان',
                ])->assertForbidden();

                $sentTaxIds[] = $taxId;

                return new class
                {
                    public function getBody(): array
                    {
                        return ['result' => [['status' => 'SUCCESS', 'referenceNumber' => 'test-reference']]];
                    }
                };
            });

            $this->assertTrue(app(MoadianService::class)->sendInvoice($pending));
            $saved = $pending->fresh();
            $this->assertSame(
                InvoiceNumberService::decimalNumber($numbers[$pending->id]),
                InvoiceNumberService::decimalNumber($saved->number),
            );
            $this->assertSame($payload['title'], $saved->title);
            $this->assertSame('2026-07-03', $saved->date->toDateString());
            $this->assertSame('SUCCESS', $saved->moadianHistories()->sole()->data['status']);
        }
        $this->assertNotSame($sentTaxIds[0], $sentTaxIds[1]);
    }

    public function test_void_moadian_preflight_timeout_does_not_lock_the_invoice_and_can_be_retried(): void
    {
        $this->configureMoadian();
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.send-moadian'));
        $product = $this->createProduct(['sstid' => '1234567890123']);
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sale->voidInvoice()->firstOrFail();
        $sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);

        $preflightClient = Mockery::mock();
        $retryClient = Mockery::mock();
        Moadian::shouldReceive('for')->twice()->andReturn($preflightClient, $retryClient);
        $preflightClient->shouldReceive('sendInvoice')->once()->andThrow(new ConnectException(
            'Timed out before invoice submission',
            new Request('GET', '/requestsmanager/api/v2/server-information'),
        ));
        $retryClient->shouldReceive('sendInvoice')->once()->andReturn(new class
        {
            public function getBody(): array
            {
                return ['result' => [['status' => 'SUCCESS', 'referenceNumber' => 'retry-reference']]];
            }
        });

        $sendUrl = route('invoices.send-moadian', $void);
        $this->post($sendUrl)->assertSessionHasErrors('invoice');
        $this->assertSame('FAILED', $void->moadianHistories()->sole()->data['status']);
        $this->assertFalse($void->fresh()->isSentToMoadian());

        $this->put(route('invoices.update', $void), [
            'edit_version' => InvoiceService::editVersion($void->fresh()),
            'date' => '1405/04/12',
            'invoice_number' => '7014',
            'title' => 'قابل ویرایش پس از خطای پیش‌ارسال',
        ])->assertSessionHasNoErrors();

        $this->post($sendUrl)->assertSessionHasNoErrors();
        $this->assertSame('SUCCESS', $void->moadianHistories()->latest('id')->firstOrFail()->data['status']);
    }

    #[DataProvider('pendingMoadianHistoryCases')]
    public function test_void_moadian_post_timeout_can_be_resolved_by_tax_id(bool $hasPriorReference, bool $hasLaterStatusCheck): void
    {
        $this->configureMoadian();
        $this->user->givePermissionTo([
            Permission::findOrCreate('invoices.send-moadian'),
            Permission::findOrCreate('invoices.moadian-check-status'),
            Permission::findOrCreate('invoices.moadian-histories.show'),
        ]);
        $this->user->fiscalYears()->syncWithoutDetaching([$this->fiscalYearId]);
        $product = $this->createProduct(['sstid' => '1234567890123']);
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sale->voidInvoice()->firstOrFail();
        $sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);

        $sendClient = Mockery::mock(MoadianClient::class);
        $inquiryClient = Mockery::mock(MoadianClient::class);
        $resolvedClient = Mockery::mock(MoadianClient::class);
        Moadian::shouldReceive('for')->times(3)->andReturn($sendClient, $inquiryClient, $resolvedClient);
        $sendClient->shouldReceive('sendInvoice')->once()->andThrow(new ConnectException(
            'Timed out after invoice submission started',
            new Request('POST', '/requestsmanager/api/v2/invoice'),
        ));
        $inquiryClient->shouldReceive('inquiryInvoiceStatus')->once()->andReturnUsing(function (string $taxID) use ($void) {
            $this->assertSame($void->fresh()->taxID, $taxID);

            return new class
            {
                public function isSuccessful(): bool
                {
                    return true;
                }

                public function getBody(): array
                {
                    return ['result' => [['status' => 'UNKNOWN']]];
                }
            };
        });
        $resolvedClient->shouldReceive('inquiryInvoiceStatus')->once()->andReturnUsing(function (string $taxID) use ($void) {
            $this->assertSame($void->fresh()->taxID, $taxID);

            return new class
            {
                public function isSuccessful(): bool
                {
                    return true;
                }

                public function getBody(): array
                {
                    return ['result' => [['status' => 'FAILED']]];
                }
            };
        });

        $sendUrl = route('invoices.send-moadian', $void);
        $updateUrl = route('invoices.update', $void);
        $void->update(['number' => '7013.50']);
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/12', 'invoice_number' => '۷۰۱۳/۵۰', 'title' => 'عنوان اصلاح‌شده'])
            ->assertSessionHasNoErrors();
        $this->assertEquals(7013.5, $void->fresh()->number);
        $this->post($sendUrl)->assertSessionHasErrors();
        $this->assertFalse($void->moadianHistories()->exists());
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/12', 'invoice_number' => 7013])
            ->assertSessionHasNoErrors();

        $previousAttempt = ['status' => 'FAILED', 'referenceNumber' => 'earlier-reference'];
        if ($hasPriorReference) {
            $void->moadianHistories()->create(['data' => $previousAttempt]);
        }

        $this->post($sendUrl)->assertSessionHasErrors('invoice');
        $pendingHistory = $void->moadianHistories()->latest('id')->firstOrFail();
        $this->assertSame('UNKNOWN', $pendingHistory->data['status']);
        $this->assertTrue($pendingHistory->data['submissionPending']);
        $this->assertSame($void->fresh()->taxID, $pendingHistory->data['taxID']);

        if ($hasLaterStatusCheck) {
            // Older code could append a status check for the previous reference after the retry timed out.
            $void->moadianHistories()->create(['data' => $previousAttempt]);
        }

        $otherHistories = $void->moadianHistories()->whereKeyNot($pendingHistory->id)->pluck('data', 'id')->all();
        $this->assertTrue($void->fresh()->hasPendingMoadianSubmission());
        $this->post($sendUrl)->assertSessionHasErrors();
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/12', 'invoice_number' => 7014])
            ->assertForbidden();

        $historyUrl = route('invoices.moadian-histories.show', $void);
        $checkStatusUrl = route('invoices.moadian-check-status', $void);
        $this->get($historyUrl)->assertOk()->assertSee($checkStatusUrl, false);
        $this->post($checkStatusUrl)->assertSessionHas('error');
        $this->assertTrue($void->fresh()->hasPendingMoadianSubmission());
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/12', 'invoice_number' => 7014])
            ->assertForbidden();

        $this->post($checkStatusUrl)->assertSessionHas('success');
        $resolvedHistory = $pendingHistory->fresh();
        $this->assertSame('FAILED', $resolvedHistory->data['status']);
        $this->assertSame($pendingHistory->data['taxID'], $resolvedHistory->data['taxID']);
        $this->assertArrayNotHasKey('submissionPending', $resolvedHistory->data);
        $this->assertSame($otherHistories, $void->moadianHistories()->whereKeyNot($pendingHistory->id)->pluck('data', 'id')->all());
        $this->assertFalse($void->fresh()->hasPendingMoadianSubmission());
        $this->assertFalse($void->fresh()->isSentToMoadian());
        $this->put($updateUrl, ['edit_version' => InvoiceService::editVersion($void->fresh()), 'date' => '1405/04/12', 'invoice_number' => 7014])
            ->assertSessionHasNoErrors();
    }

    public static function pendingMoadianHistoryCases(): array
    {
        return [
            'first submission' => [false, false],
            'retry after a referenced attempt' => [true, false],
            'retry followed by a check of the old reference' => [true, true],
        ];
    }

    private function configureMoadian(): void
    {
        Storage::fake();
        Storage::put('key.pem', 'fake private key');
        Storage::put('certificate.pem', 'fake certificate');
        FiscalYear::findOrFail($this->fiscalYearId)->company->update([
            'moadian_username' => 'ABC123',
            'tax_id' => '12345678901234',
            'private_key_path' => 'key.pem',
            'certificate_path' => 'certificate.pem',
        ]);
    }

    public function test_void_edit_rejects_missing_and_stale_versions(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7011, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 4, 180)], true, 7012, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/12', 'invoice_number' => 7013]);
        $void = $sale->voidInvoice()->firstOrFail();
        $payload = ['date' => '1405/04/12', 'invoice_number' => 7013, 'title' => 'Stale title'];
        $version = InvoiceService::editVersion($void);
        $void->update(['title' => 'New title']);

        $this->put(route('invoices.update', $void), $payload)->assertSessionHasErrors('edit_version');
        $this->put(route('invoices.update', $void), $payload + ['edit_version' => $version])->assertSessionHasErrors('invoice');
        $this->assertSame('New title', $void->fresh()->title);
    }

    public function test_void_invoice_edit_confirms_number_order_warnings_before_saving(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 1, '2026-07-01');
        $sale = $this->sell([$this->productItem($product, 4, 180)], true, 100, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sale), ['date' => '1405/04/12', 'invoice_number' => 112]);
        $void = $sale->voidInvoice()->firstOrFail();
        $otherProduct = $this->createProduct();
        $this->buy([$this->productItem($otherProduct, 10, 100)], true, 2, '2026-07-01');
        $otherSale = $this->sell([$this->productItem($otherProduct, 4, 180)], true, 1513, '2026-07-04')['invoice'];

        $payload = ['date' => '۱۴۰۵/۰۴/۱۴', 'invoice_number' => '۱۱۲', 'title' => 'عنوان اصلاح‌شده', 'edit_version' => InvoiceService::editVersion($void->fresh())];
        $editUrl = route('invoices.edit', $void);
        $updateUrl = route('invoices.update', $void);
        $showUrl = route('invoices.show', $void);

        $this->from($editUrl)->put($updateUrl, $payload)
            ->assertRedirect($editUrl)
            ->assertSessionHas('number_order_warning')
            ->assertSessionHasInput('date', $payload['date'])
            ->assertSessionHasInput('title', $payload['title']);
        $token = session('number_order_token');
        $this->assertSame('2026-07-03', $void->fresh()->date->toDateString());
        $this->assertSame('2026-07-03', $void->document->date->toDateString());

        $this->get($editUrl)->assertOk()
            ->assertSee('role="alertdialog"', false)
            ->assertSee('value="'.$token.'"', false);

        $this->from($editUrl)->put($updateUrl, array_replace($payload, [
            'date' => '1405/04/15',
            'confirm_number_order' => $token,
        ]))->assertRedirect($editUrl)->assertSessionHas('number_order_warning');
        $this->assertSame('2026-07-03', $void->fresh()->date->toDateString());

        $history = MoadianHistory::create(['invoice_id' => $otherSale->id, 'data' => ['status' => 'SUCCESS']]);
        $this->from($editUrl)->put($updateUrl, $payload + ['confirm_number_order' => $token])
            ->assertRedirect($editUrl)
            ->assertSessionHasErrors('invoice_number')
            ->assertSessionMissing('number_order_warning');
        $this->assertSame('2026-07-03', $void->fresh()->date->toDateString());
        $history->delete();

        $this->put($updateUrl, $payload + ['confirm_number_order' => $token])
            ->assertRedirect($showUrl)->assertSessionHasNoErrors();
        $this->assertSame('2026-07-05', $void->fresh()->date->toDateString());
        $this->assertSame('2026-07-05', $void->document->fresh()->date->toDateString());
    }

    public function test_void_invoice_keeps_original_sell_cost_snapshot_on_items(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7021, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7022, '2026-07-02')['invoice'];
        $sellItem = $this->findInvoiceItem($sell, $product);

        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7023]); // 2026-07-03

        $voidInvoice = $this->findInvoice($sell->voidInvoice()->firstOrFail()->id);
        $voidItem = $this->findInvoiceItem($voidInvoice, $product);

        $this->assertEqualsWithDelta($sellItem->cog_after, $voidItem->cog_after, 0.01);
        $this->assertEqualsWithDelta(6, $voidItem->quantity_at, 0.01);
    }

    public function test_product_history_adds_void_invoice_quantity_to_remaining_stock(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7024, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7025, '2026-07-02')['invoice'];

        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7026]); // 2026-07-03

        $voidInvoice = $sell->voidInvoice()->firstOrFail();
        $response = $this->get(route('products.show', $product));

        $response->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $remainingCell = $xpath->query(sprintf('//tr[.//a[@href="%s"]]/td[last()]', route('invoices.show', $voidInvoice)))->item(0);

        $this->assertNotNull($remainingCell);
        $this->assertSame(formatNumber(10), trim($remainingCell->textContent));
    }

    public function test_product_stock_can_be_recalculated_from_invoices_in_all_companies(): void
    {
        $product = $this->createProduct();
        $otherFiscalYear = FiscalYear::factory()->create(['year' => 1404]);
        $otherFiscalYear->company->update(['name' => 'Other Fiscal Year']);

        $invoice = $this->buy([$this->productItem($product, 10, 100)], true, 7024, '2026-07-01')['invoice'];
        $invoice->updateQuietly(['fiscal_year_id' => $otherFiscalYear->id]);

        $product->update(['quantity' => 999]);

        $response = $this->post(route('products.recalculate-quantity', $product));

        $response->assertRedirect(route('products.show', $product));
        $this->assertSame(10.0, (float) $this->findProduct($product->id)->quantity);
    }

    public function test_recalculating_product_stock_updates_invoice_item_quantity_snapshots(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 10, 100)], true, 7027, '2026-07-01')['invoice'];
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7028, '2026-07-02')['invoice'];
        $returnSell = $this->returnSell([$this->productItem($product, 2, 180)], $sell->id, true, 7029, '2026-07-03')['invoice'];

        foreach ([$buy, $sell, $returnSell] as $invoice) {
            $this->findInvoiceItem($invoice, $product)->update(['quantity_at' => 999]);
        }
        $product->update(['quantity' => 999]);

        $this->post(route('products.recalculate-quantity', $product))
            ->assertRedirect(route('products.show', $product));

        $this->assertSame(0.0, (float) $this->findInvoiceItem($buy, $product)->quantity_at);
        $this->assertSame(10.0, (float) $this->findInvoiceItem($sell, $product)->quantity_at);
        $this->assertSame(6.0, (float) $this->findInvoiceItem($returnSell, $product)->quantity_at);
        $this->assertSame(8.0, (float) $this->findProduct($product->id)->quantity);
    }

    public function test_unapproving_void_invoice_reapplies_the_original_sell_inventory_effect(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7031, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7032, '2026-07-02')['invoice'];

        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7033]); // 2026-07-03

        $voidInvoice = $this->findInvoice($sell->voidInvoice()->firstOrFail()->id);
        $this->unapproveInvoice($voidInvoice);

        $product = $this->findProduct($product->id);
        $voidInvoice = $this->findInvoice($voidInvoice->id);

        $this->assertSame(InvoiceStatus::UNAPPROVED, $voidInvoice->status);
        $this->assertNull($voidInvoice->document_id);
        $this->assertEquals(6, $product->quantity);
        $this->assertEqualsWithDelta(100, $product->average_cost, 0.01);
    }

    public function test_approved_sell_invoice_can_be_voided_from_show_page_without_moadian_history(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7041, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7042, '2026-07-02')['invoice'];

        $this->get(route('invoices.show', $sell))->assertOk()->assertSee(route('invoices.void-form', $sell));

        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7043])->assertRedirect(); // 2026-07-03
    }

    public function test_void_invoice_can_only_be_sent_to_moadian_after_original_invoice_succeeds(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7141, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7142, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7143])->assertRedirect(); // 2026-07-03

        $voidInvoice = $this->findInvoice($sell->voidInvoice()->firstOrFail()->id);
        $message = __('The original invoice must be sent successfully to Moadian before sending its void invoice.');

        $decision = (new MoadianService)->validateSendMoadian($voidInvoice);

        $this->assertTrue($decision->messages->contains(fn ($item) => $item->text === $message));

        MoadianHistory::create(['invoice_id' => $sell->id, 'data' => ['status' => 'SUCCESS']]);

        $decision = (new MoadianService)->validateSendMoadian($this->findInvoice($voidInvoice->id));

        $this->assertFalse($decision->messages->contains(fn ($item) => $item->text === $message));
    }

    public function test_void_invoice_send_button_reflects_original_moadian_status(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.send-moadian']));
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7151, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7152, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7153])->assertRedirect(); // 2026-07-03

        $voidInvoice = $sell->voidInvoice()->firstOrFail();

        $this->get(route('invoices.show', $voidInvoice))->assertOk()->assertSee(__('The original invoice must be sent successfully to Moadian before sending its void invoice.'))->assertDontSee('action="'.route('invoices.send-moadian', $voidInvoice).'"', false);

        MoadianHistory::create(['invoice_id' => $sell->id, 'data' => ['status' => 'success']]);

        $this->get(route('invoices.show', $voidInvoice))->assertOk()->assertSee('action="'.route('invoices.send-moadian', $voidInvoice).'"', false);
    }

    public function test_sell_index_can_filter_only_voided_sell_invoices(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 20, 100)], true, 7044, '2026-07-01');
        $voidedSell = $this->sell([$this->productItem($product, 4, 180)], true, 7045, '2026-07-02')['invoice'];
        $regularSell = $this->sell([$this->productItem($product, 3, 185)], true, 7046, '2026-07-03')['invoice'];

        $this->post(route('invoices.void', $voidedSell), ['date' => '1405/04/13', 'invoice_number' => 7047])->assertRedirect(); // 2026-07-04

        $response = $this->get(route('invoices.index', ['invoice_type' => 'sell', 'voided' => '1']));
        $buyIndexResponse = $this->get(route('invoices.index', ['invoice_type' => 'buy']));

        $response->assertOk();
        $response->assertSee((string) formatDocumentNumber($voidedSell->number));
        $response->assertDontSee((string) formatDocumentNumber($regularSell->number));
        $response->assertSee(__('Voided'));

        $buyIndexResponse->assertOk();
        $buyIndexResponse->assertDontSee(__('Voided'));
    }

    public function test_void_index_lists_a_voided_service_sale(): void
    {
        $warehouse = Warehouse::create(['name' => 'انبار اصلی', 'code' => 'MAIN']);
        $serviceGroup = ServiceGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $service = Service::factory()->withGroup($serviceGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $sell = $this->sell([[
            'itemable_type' => 'service',
            'itemable_id' => $service->id,
            'quantity' => 2,
            'unit' => 500,
            'discount' => 0,
            'vat' => 0,
        ]], true, 7161, '2026-07-01')['invoice'];

        $this->post(route('invoices.void', $sell), [
            'date' => '1405/04/11',
            'invoice_number' => 7162,
            'warehouse_id' => $warehouse->id,
        ])->assertRedirect(route('invoices.show', $sell))->assertSessionHasNoErrors(); // 2026-07-02

        $response = $this->get(route('invoices.index', ['invoice_type' => 'void']));

        $response->assertOk();
        $response->assertSee((string) formatDocumentNumber(7162));
    }

    public function test_voiding_is_blocked_for_unapproved_sell_invoice(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7051, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], false, 7052, '2026-07-02')['invoice'];

        $response = $this->from(route('invoices.show', $sell))->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7053]); // 2026-07-03

        $response->assertRedirect(route('invoices.show', $sell));
        $response->assertSessionHas('error', [__('Invoice must be approved before voiding.')]);
        $this->assertFalse($this->findInvoice($sell->id)->voidInvoice()->exists());
    }

    public function test_voiding_is_blocked_for_non_sell_invoice(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 10, 100)], true, 7061, '2026-07-01')['invoice'];

        $response = $this->from(route('invoices.show', $buy))->post(route('invoices.void', $buy), ['date' => '1405/04/11', 'invoice_number' => 7062]); // 2026-07-02

        $response->assertRedirect(route('invoices.show', $buy));
        $response->assertSessionHas('error', [__('Only sell invoices are eligible for voiding.')]);
        $this->assertDatabaseMissing('invoices', ['invoice_type' => InvoiceType::VOID->value, 'returned_invoice_id' => $buy->id]);
    }

    public function test_voiding_is_blocked_when_return_sell_exists(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7071, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 7072, '2026-07-02')['invoice'];
        $this->returnSell([$this->productItem($product, 1, 180)], $sell->id, true, 7073, '2026-07-03');

        $response = $this->from(route('invoices.show', $sell))->post(route('invoices.void', $sell), ['date' => '1405/04/13', 'invoice_number' => 7074]); // 2026-07-04

        $response->assertRedirect(route('invoices.show', $sell));
        $response->assertSessionHas('error', [__('Only sales invoices that have not been returned are eligible for voiding.')]);
        $this->assertFalse($this->findInvoice($sell->id)->voidInvoice()->exists());
    }

    public function test_voiding_is_blocked_when_invoice_has_already_been_voided(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7081, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 7082, '2026-07-02')['invoice'];

        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7083]); // 2026-07-03

        $response = $this->from(route('invoices.show', $sell))->post(route('invoices.void', $sell), ['date' => '1405/04/13', 'invoice_number' => 7084]); // 2026-07-04

        $response->assertRedirect(route('invoices.show', $sell));
        $response->assertSessionHas('error', [__('Invoice has voided already.')]);

        $voidInvoicesCount = Invoice::withoutGlobalScopes()->where('invoice_type', InvoiceType::VOID)->where('returned_invoice_id', $sell->id)->count();

        $this->assertSame(1, $voidInvoicesCount);
    }

    public function test_voiding_is_blocked_when_void_date_is_before_original_invoice_date(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7091, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 7092, '2026-07-03')['invoice'];

        $response = $this->from(route('invoices.show', $sell))->post(route('invoices.void', $sell), ['date' => '1405/04/11', 'invoice_number' => 7093]); // 2026-07-02

        $response->assertRedirect(route('invoices.show', $sell));
        $response->assertSessionHas('error', [__('Void invoice date cannot be earlier than the invoice date.')]);
        $this->assertFalse($this->findInvoice($sell->id)->voidInvoice()->exists());
    }

    public function test_original_sell_invoice_cannot_be_unapproved_while_void_invoice_exists(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7101, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 7102, '2026-07-02')['invoice'];

        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7103]); // 2026-07-03

        $decision = InvoiceService::getChangeStatusDecision($this->findInvoice($sell->id), 'unapproved');

        $this->assertTrue($decision->hasErrors());
        $this->assertFalse($decision->canProceed);
        $this->assertStringContainsString(
            (string) $sell->voidInvoice()->firstOrFail()->number,
            $decision->messages->first(fn ($message) => $message->type === 'error')?->text ?? ''
        );
    }

    public function test_original_sell_invoice_can_be_unapproved_after_void_invoice_is_unapproved(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7104, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 7105, '2026-07-02')['invoice'];
        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7106]);

        $void = $sell->voidInvoice()->firstOrFail();
        $this->post(route('invoices.change-status', [$void, 'unapproved', 'confirm' => 1]))->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::UNAPPROVED, $void->fresh()->status);

        $decision = InvoiceService::getChangeStatusDecision($this->findInvoice($sell->id), 'unapproved');

        $this->assertFalse($decision->hasErrors());
        $this->assertTrue($decision->canProceed);

        $this->post(route('invoices.change-status', [$sell, 'unapproved']))->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::UNAPPROVED, $sell->fresh()->status);
    }

    public function test_original_sell_invoice_can_be_unapproved_when_return_sell_is_unapproved(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 100)], true, 7107, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 7108, '2026-07-02')['invoice'];
        $this->returnSell([$this->productItem($product, 1, 180)], $sell->id, false, 7109, '2026-07-03');

        $decision = InvoiceService::getChangeStatusDecision($this->findInvoice($sell->id), 'unapproved');

        $this->assertFalse($decision->hasErrors());
        $this->assertTrue($decision->canProceed);

        $this->post(route('invoices.change-status', [$sell, 'unapproved']))->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::UNAPPROVED, $sell->fresh()->status);
    }

    public function test_void_form_is_blocked_for_ineligible_sell_invoice_from_ui_flow(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7111, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], false, 7112, '2026-07-02')['invoice'];

        $response = $this->from(route('invoices.show', $sell))->get(route('invoices.void-form', $sell));

        $response->assertRedirect(route('invoices.show', $sell));
        $response->assertSessionHas('error', [__('Invoice must be approved before voiding.')]);
    }

    public function test_show_page_disables_void_action_for_sell_invoice_with_return(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7121, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 7122, '2026-07-02')['invoice'];
        $this->returnSell([$this->productItem($product, 1, 180)], $sell->id, true, 7123, '2026-07-03');

        $this->get(route('invoices.show', $sell))
            ->assertOk()->assertSee(__('Only approved sell invoices without return invoices can be voided.'))
            ->assertDontSee(route('invoices.void-form', $sell), false);
    }

    public function test_show_pages_display_bidirectional_void_links_for_manual_navigation(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 7131, '2026-07-01');
        $sell = $this->sell([$this->productItem($product, 4, 180)], true, 7132, '2026-07-02')['invoice'];

        $this->post(route('invoices.void', $sell), ['date' => '1405/04/12', 'invoice_number' => 7133]); // 2026-07-03

        $sell = $this->findInvoice($sell->id);
        $voidInvoice = $sell->voidInvoice()->firstOrFail();

        $this->get(route('invoices.show', $sell))
            ->assertOk()->assertSee(__('This invoice is voided.'))
            ->assertSee(route('invoices.show', $voidInvoice), false)->assertSee(__('Invoice has voided already.'));

        $this->get(route('invoices.show', $voidInvoice))
            ->assertOk()->assertSee(__('The void invoice of sell invoice number #:number', ['number' => formatDocumentNumber($sell->number)]))
            ->assertSee(route('invoices.show', $sell), false);
    }

    public function test_all_product_stocks_can_be_recalculated_at_once(): void
    {
        $first = $this->createProduct();
        $second = $this->createProduct();

        $this->buy([$this->productItem($first, 10, 100), $this->productItem($second, 6, 100)], true, 7141, '2026-07-01');
        $this->sell([$this->productItem($first, 4, 180)], true, 7142, '2026-07-02');

        $first->update(['quantity' => 999]);
        $second->update(['quantity' => 999]);

        $this->post(route('products.recalculate-all-quantities'))
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('success')
            ->assertSessionHasNoErrors();

        $this->assertSame(6.0, (float) $this->findProduct($first->id)->quantity);
        $this->assertSame(6.0, (float) $this->findProduct($second->id)->quantity);
    }

    public function test_bulk_recalculation_isolates_a_failing_product_and_names_it(): void
    {
        $good = $this->createProduct();
        $bad = $this->createProduct();

        $this->buy([$this->productItem($good, 10, 100), $this->productItem($bad, 3, 100)], true, 7151, '2026-07-01');
        $good->update(['quantity' => 999]);
        $bad->update(['quantity' => 999]);

        Product::saving(function (Product $product) use ($bad) {
            if ($product->id === $bad->id) {
                throw new \RuntimeException('boom');
            }
        });

        $this->post(route('products.recalculate-all-quantities'))
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('success')
            ->assertSessionHasErrors(['recalculate']);

        $this->assertStringContainsString($bad->name, session('errors')->first('recalculate'));
        $this->assertSame(10.0, (float) $this->findProduct($good->id)->quantity);
        $this->assertSame(999.0, (float) $this->findProduct($bad->id)->quantity);
    }

    public function test_bulk_recalculation_is_rejected_for_a_closed_fiscal_year(): void
    {
        $product = $this->createProduct();
        $product->update(['quantity' => 999]);
        FiscalYear::find($this->fiscalYearId)->update(['closed_at' => now()]);

        $this->post(route('products.recalculate-all-quantities'))->assertSessionHasErrors('fiscal_year');

        $this->assertSame(999.0, (float) $this->findProduct($product->id)->quantity);
    }

    public function test_bulk_recalculation_requires_the_recalculate_quantity_permission(): void
    {
        $this->user->revokePermissionTo('products.recalculate-quantity');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->post(route('products.recalculate-all-quantities'))->assertForbidden();
    }

    public function test_bulk_recalculation_applies_warehouse_transfers(): void
    {
        $product = $this->createProduct();
        $main = Warehouse::withoutGlobalScopes()->where('fiscal_year_id', $this->fiscalYearId)->where('code', 'MAIN')->firstOrFail();
        $other = Warehouse::withoutGlobalScopes()->create(['fiscal_year_id' => $this->fiscalYearId, 'code' => 'SECOND', 'name' => 'انبار دوم']);

        $this->buy([$this->productItem($product, 10, 100)], true, 7161, '2026-07-01');
        WarehouseTransfer::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'product_id' => $product->id,
            'from_warehouse_id' => $main->id,
            'to_warehouse_id' => $other->id,
            'quantity' => 3,
            'unit_cost' => 100,
            'transferred_at' => '2026-07-02',
        ]);

        $product->update(['quantity' => 999]);
        WarehouseProductStock::query()->where('product_id', $product->id)->update(['quantity' => 999]);

        $this->post(route('products.recalculate-all-quantities'))->assertSessionHasNoErrors();

        $this->assertSame(10.0, (float) $this->findProduct($product->id)->quantity);
        $this->assertSame(7.0, (float) WarehouseProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $main->id)->value('quantity'));
        $this->assertSame(3.0, (float) WarehouseProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $other->id)->value('quantity'));
    }

    public function test_products_index_shows_the_bulk_recalculation_button_to_permitted_users(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'products.index']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee(route('products.recalculate-all-quantities'), false)
            ->assertSee(__('Recalculate stock of all products'));
    }

    public function test_products_index_hides_the_bulk_recalculation_button_without_permission(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'products.index']));
        $this->user->revokePermissionTo('products.recalculate-quantity');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->get(route('products.index'))
            ->assertOk()
            ->assertDontSee(route('products.recalculate-all-quantities'), false)
            ->assertDontSee(__('Recalculate stock of all products'));
    }

    public function test_products_index_disables_the_bulk_recalculation_button_in_a_closed_fiscal_year(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'products.index']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        FiscalYear::find($this->fiscalYearId)->update(['closed_at' => now()]);

        $html = $this->get(route('products.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<button[^>]*\bdisabled\b[^>]*title="'.preg_quote(e(__('This fiscal year is already closed.')), '/').'"[^>]*>\s*'.preg_quote(e(__('Recalculate stock of all products')), '/').'/s',
            $html
        );
    }
}
