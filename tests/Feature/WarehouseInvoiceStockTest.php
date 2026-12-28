<?php

namespace Tests\Feature;

use App\Enums\FiscalYearSection;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Requests\StoreInvoiceRequest;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Services\AncillaryCostService;
use App\Services\FiscalYearService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class WarehouseInvoiceStockTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private FiscalYear $fiscalYear;

    private int $fiscalYearId;

    private User $user;

    private Customer $customer;

    private Product $product;

    private Warehouse $mainWarehouse;

    private Warehouse $emptyWarehouse;

    private int $nextInvoiceNumber = 9000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fiscalYear = FiscalYear::factory()->create();
        $this->fiscalYearId = $this->fiscalYear->id;
        config(['active-fiscal-year-id' => $this->fiscalYearId]);

        $this->user = User::factory()->create();
        $this->fiscalYear->users()->attach($this->user);
        $this->actingAs($this->user);

        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);

        $group = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);

        $this->mainWarehouse = $this->warehouse('Main');
        $this->emptyWarehouse = $this->warehouse('Empty');
        $this->product = Product::factory()->withGroup($group)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'quantity' => 0,
            'average_cost' => 100,
        ]);

        $this->setStock($this->mainWarehouse, 0);
        $this->setStock($this->emptyWarehouse, 0);
    }

    public function test_store_route_type_controls_creation_and_redirect(): void
    {
        app()->setLocale('en');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.store'));

        foreach ([InvoiceType::SELL, InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::RETURN_BUY, InvoiceType::BEGINNING_INVENTORY] as $type) {
            $payload = $this->formPayload($type, 1, $this->mainWarehouse, false);
            unset($payload['invoice_type']);
            if ($type === InvoiceType::BUY) {
                $payload['invoice_type'] = 'sell';
            }
            if (in_array($type, [InvoiceType::RETURN_SELL, InvoiceType::RETURN_BUY], true)) {
                $payload['include_last_years_invoices'] = '1';
            }

            $this->post(route('invoices.store', ['invoice_type' => $type->valueName()]), $payload)
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('invoices.index', ['invoice_type' => $type->valueName()]));
            $this->assertDatabaseHas('invoices', [
                'number' => $payload['invoice_number'],
                'invoice_type' => $type->value,
            ]);
        }
    }

    public function test_store_route_rejects_unsupported_types_and_the_legacy_url(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.store'));

        $this->post('/invoices/unknown', ['invoice_type' => 'sell'])->assertStatus(404);
        foreach (['void', 'inventory_adjustment'] as $type) {
            $this->post('/invoices/'.$type, ['invoice_type' => 'sell'])->assertStatus(405);
        }
        $this->post('/invoices', ['invoice_type' => 'sell'])->assertStatus(405);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_store_route_keeps_specific_and_wildcard_permissions(): void
    {
        app()->setLocale('en');
        $url = route('invoices.store', ['invoice_type' => 'sell']);
        $payload = $this->formPayload(InvoiceType::SELL, 1, $this->mainWarehouse, false);
        $this->post($url, $payload)->assertForbidden();

        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('invoices', ['number' => $payload['invoice_number'], 'invoice_type' => InvoiceType::SELL->value]);
    }

    public function test_buy_and_sell_use_selected_warehouse_and_unapproval_reverses_each_change(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);

        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);

        $sell = $this->createInvoice(InvoiceType::SELL, 4, $this->mainWarehouse, false);
        $this->approve($sell);

        $this->assertStock($this->mainWarehouse, 6);
        $this->unapprove($sell);
        $this->assertStock($this->mainWarehouse, 10);

        $this->unapprove($buy);
        $this->assertStock($this->mainWarehouse, 0);
    }

    public function test_return_invoices_apply_and_reverse_stock_in_the_selected_warehouse(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $sell = $this->createInvoice(InvoiceType::SELL, 6, $this->mainWarehouse, false);
        $this->approve($sell);

        $returnSell = $this->createInvoice(InvoiceType::RETURN_SELL, 2, $this->emptyWarehouse, true, $sell);
        $this->assertStock($this->mainWarehouse, 4);
        $this->assertStock($this->emptyWarehouse, 2);

        $this->unapprove($returnSell);
        $this->assertStock($this->emptyWarehouse, 0);

        $returnBuy = $this->createInvoice(InvoiceType::RETURN_BUY, 3, $this->mainWarehouse, true, $buy);
        $this->assertStock($this->mainWarehouse, 1);

        $this->unapprove($returnBuy);
        $this->assertStock($this->mainWarehouse, 4);
    }

    public function test_sell_approval_checks_the_selected_warehouse_instead_of_product_total(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $sell = $this->createInvoice(InvoiceType::SELL, 1, $this->emptyWarehouse, false);

        $decision = InvoiceService::getChangeStatusDecision($sell, InvoiceStatus::APPROVED);

        $this->assertFalse($decision->canProceed);
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_recalculate_quantity_rebuilds_each_warehouse_stock(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $this->createInvoice(InvoiceType::BUY, 4, $this->emptyWarehouse, true);
        $sell = $this->createInvoice(InvoiceType::SELL, 3, $this->mainWarehouse, true);
        $this->approve($sell);

        WarehouseProductStock::query()->update(['quantity' => 0]);
        $this->product->update(['quantity' => 0]);

        $quantity = ProductService::recalculateQuantity($this->product->fresh());

        $this->assertEqualsWithDelta(11, $quantity, 0.001);
        $this->assertStock($this->mainWarehouse, 7);
        $this->assertStock($this->emptyWarehouse, 4);
    }

    public function test_recalculate_quantity_includes_warehouse_transfer_history(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        app(WarehouseService::class)->transfer($this->product->fresh(), $this->mainWarehouse, $this->emptyWarehouse, 4);
        $sell = $this->createInvoice(InvoiceType::SELL, 1, $this->emptyWarehouse, true);
        $this->approve($sell);

        WarehouseProductStock::query()->update(['quantity' => 0]);
        $this->product->update(['quantity' => 0]);

        $quantity = ProductService::recalculateQuantity($this->product->fresh());

        $this->assertEqualsWithDelta(9, $quantity, 0.001);
        $this->assertStock($this->mainWarehouse, 6);
        $this->assertStock($this->emptyWarehouse, 3);
        $this->assertEqualsWithDelta(100, (float) $this->product->fresh()->average_cost, 0.001);
    }

    public function test_cost_recalculation_preserves_posting_order(): void
    {
        $at = now()->setTime(12, 0);
        $this->travelTo($at->copy()->addSeconds(1));
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true, null, 100);
        $this->travelTo($at->copy()->addSeconds(2));
        $this->createInvoice(InvoiceType::BUY, 10, $this->emptyWarehouse, true, null, 200);
        $this->travelTo($at->copy()->addSeconds(3));
        app(WarehouseService::class)->transfer($this->product->fresh(), $this->mainWarehouse, $this->emptyWarehouse, 4);
        $this->travelTo($at->copy()->addSeconds(4));
        $sell = $this->createInvoice(InvoiceType::SELL, 10, $this->emptyWarehouse, false);
        $this->approve($sell);

        $this->product->update(['quantity' => 999, 'average_cost' => 999]);
        $this->product->warehouseStocks()->update(['quantity' => 999]);

        $this->assertEquals(10, ProductService::recalculateQuantity($this->product));
        $this->assertStock($this->mainWarehouse, 6);
        $this->assertStock($this->emptyWarehouse, 4);
        $this->assertEqualsWithDelta(150, (float) $this->product->fresh()->average_cost, 0.001);
    }

    public function test_recalculate_quantity_uses_approved_beginning_inventory_instead_of_previous_fiscal_year_stock(): void
    {
        $previousFiscalYear = FiscalYear::factory()->create([
            'year' => (int) $this->fiscalYear->year - 1,
        ]);
        $previousGroup = ProductGroup::factory()->create(['fiscal_year_id' => $previousFiscalYear->id]);
        $previousProduct = Product::factory()->withGroup($previousGroup)->create([
            'fiscal_year_id' => $previousFiscalYear->id,
            'code' => $this->product->code,
            'quantity' => 12,
        ]);
        $previousMainWarehouse = Warehouse::create([
            'fiscal_year_id' => $previousFiscalYear->id,
            'name' => $this->mainWarehouse->name,
            'code' => $this->mainWarehouse->code,
        ]);
        WarehouseProductStock::create([
            'warehouse_id' => $previousMainWarehouse->id,
            'product_id' => $previousProduct->id,
            'quantity' => 12,
            'average_cost' => 100,
        ]);

        $beginningInventory = $this->createBeginningInventory($this->product, 5, $this->mainWarehouse, 900, '2026-01-01');
        $buy = $this->createInvoice(InvoiceType::BUY, 4, $this->mainWarehouse, true, null, 100, '2026-01-02');
        $sell = $this->createInvoice(InvoiceType::SELL, 2, $this->mainWarehouse, false, null, 100, '2026-01-03');
        $this->approve($sell);

        $this->assertSame(InvoiceStatus::APPROVED, $beginningInventory->status);
        $this->assertEqualsWithDelta(7, (float) $this->product->fresh()->quantity, 0.001);
        $this->assertStock($this->mainWarehouse, 7);

        $this->product->update(['quantity' => 999]);
        WarehouseProductStock::query()->where('product_id', $this->product->id)->update(['quantity' => 999]);
        InvoiceItem::query()->whereIn('invoice_id', [$buy->id, $sell->id, $beginningInventory->id])->update(['quantity_at' => 999]);

        $quantity = ProductService::recalculateQuantity($this->product->fresh());

        $this->assertEqualsWithDelta(7, $quantity, 0.001);
        $this->assertStock($this->mainWarehouse, 7);
        $this->assertEqualsWithDelta(0, (float) $beginningInventory->items()->firstOrFail()->quantity_at, 0.001);
        $this->assertEqualsWithDelta(5, (float) $buy->items()->firstOrFail()->quantity_at, 0.001);
        $this->assertEqualsWithDelta(9, (float) $sell->items()->firstOrFail()->quantity_at, 0.001);
    }

    public function test_approved_beginning_inventory_replaces_unsupported_stock_updates_cost_and_creates_accounting(): void
    {
        $this->setStock($this->mainWarehouse, 2);
        $this->product->update(['quantity' => 2, 'average_cost' => 125]);
        $documentCount = Document::count();
        $transactionCount = Transaction::count();

        $invoice = $this->createBeginningInventory($this->product, 5, $this->mainWarehouse, 900);

        $this->assertSame(InvoiceType::BEGINNING_INVENTORY, $invoice->invoice_type);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertNull($invoice->customer_id);
        $this->assertNotNull($invoice->document_id);
        $this->assertSame($documentCount + 1, Document::count());
        $this->assertSame($transactionCount + 2, Transaction::count());
        $this->assertDatabaseHas('transactions', [
            'document_id' => $invoice->document_id,
            'subject_id' => (int) config('amir.beginning_inventory'),
            'value' => 4500,
        ]);
        $this->assertEqualsWithDelta(5, (float) $this->product->fresh()->quantity, 0.001);
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertEqualsWithDelta(0, (float) $invoice->items->first()->quantity_at, 0.001);
        $this->assertEqualsWithDelta(900, (float) $this->product->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(0, (float) $invoice->document->transactions()->sum('value'), 0.001);
        $this->assertEqualsWithDelta(5, ProductService::recalculateQuantity($this->product->fresh()), 0.001);
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertEqualsWithDelta(0, (float) $invoice->items()->firstOrFail()->quantity_at, 0.001);
        $this->assertEqualsWithDelta(900, (float) $invoice->items->first()->unit_price, 0.001);
    }

    public function test_editing_beginning_inventory_reverses_old_product_and_warehouse_before_applying_replacement(): void
    {
        $secondGroup = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $secondProduct = Product::factory()->withGroup($secondGroup)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'quantity' => 0,
            'average_cost' => 240,
        ]);
        $this->setStock($this->emptyWarehouse, 0, $secondProduct);
        $invoice = $this->createBeginningInventory($this->product, 5, $this->mainWarehouse, 900);

        InvoiceService::updateInvoice(
            $invoice->id,
            $this->beginningInventoryData($this->emptyWarehouse, 910),
            [[
                'itemable_type' => 'product',
                'itemable_id' => $secondProduct->id,
                'quantity' => 3,
                'unit' => 800,
                'discount' => 0,
                'vat' => 0,
            ]],
            true
        );

        $this->assertEqualsWithDelta(0, (float) $this->product->fresh()->quantity, 0.001);
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertEqualsWithDelta(3, (float) $secondProduct->fresh()->quantity, 0.001);
        $this->assertStockForProduct($this->emptyWarehouse, $secondProduct, 3);
        $this->assertEqualsWithDelta(0, (float) $this->product->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(800, (float) $secondProduct->fresh()->average_cost, 0.001);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->document_id);
    }

    public function test_deleting_and_recalculating_beginning_inventory_preserve_its_quantity_lifecycle(): void
    {
        $invoice = $this->createBeginningInventory($this->product, 6, $this->mainWarehouse, 900);
        WarehouseProductStock::query()->update(['quantity' => 0]);
        $this->product->update(['quantity' => 0]);

        $this->assertEqualsWithDelta(6, ProductService::recalculateQuantity($this->product->fresh()), 0.001);
        $this->assertStock($this->mainWarehouse, 6);

        (new InvoiceService)->changeInvoiceStatus($invoice->fresh(), 'unapproved');
        InvoiceService::deleteInvoice($invoice->id);

        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);
        $this->assertEqualsWithDelta(0, (float) $this->product->fresh()->quantity, 0.001);
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertEqualsWithDelta(0, (float) $this->product->fresh()->average_cost, 0.001);
    }

    public function test_fiscal_year_import_remaps_invoice_warehouse(): void
    {
        $serviceGroup = ServiceGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $service = Service::factory()->withGroup($serviceGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $invoice = Invoice::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'number' => ++$this->nextInvoiceNumber,
            'date' => now()->toDateString(),
            'invoice_type' => InvoiceType::SELL,
            'status' => InvoiceStatus::UNAPPROVED,
            'customer_id' => $this->customer->id,
            'creator_id' => $this->user->id,
            'warehouse_id' => $this->mainWarehouse->id,
            'subtraction' => 0,
            'vat' => 0,
            'amount' => 200,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_id' => $this->product->id,
            'itemable_type' => Product::class,
            'quantity' => 1,
            'unit_price' => 100,
            'discount' => 0,
            'vat' => 0,
            'amount' => 100,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_id' => $service->id,
            'itemable_type' => Service::class,
            'quantity' => 1,
            'unit_price' => 100,
            'discount' => 0,
            'vat' => 0,
            'amount' => 100,
        ]);

        $exportData = FiscalYearService::exportData($this->fiscalYearId, [
            FiscalYearSection::SUBJECTS->value,
            FiscalYearSection::CUSTOMERS->value,
            FiscalYearSection::PRODUCTS->value,
            FiscalYearSection::SERVICES->value,
            FiscalYearSection::INVOICES->value,
        ]);
        $target = FiscalYearService::importData($exportData, [
            'name' => 'Imported warehouse invoice year',
            'fiscal_year' => 1406,
        ]);

        $targetWarehouse = Warehouse::withoutGlobalScopes()
            ->where('fiscal_year_id', $target->id)
            ->where('code', $this->mainWarehouse->code)
            ->firstOrFail();
        $targetInvoice = Invoice::withoutGlobalScopes()
            ->where('fiscal_year_id', $target->id)
            ->where('number', $invoice->number)
            ->firstOrFail();
        $this->assertNotSame($this->mainWarehouse->id, $targetWarehouse->id);
        $this->assertSame($targetWarehouse->id, $targetInvoice->warehouse_id);
        $this->assertSame(
            $target->id,
            Warehouse::withoutGlobalScopes()->findOrFail($targetInvoice->warehouse_id)->fiscal_year_id
        );
    }

    public function test_approved_sell_form_validation_checks_the_selected_warehouse(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);

        $errors = $this->validateForm($this->formPayload(InvoiceType::SELL, 1, $this->emptyWarehouse, true));

        $this->assertArrayHasKey('transactions.0.quantity', $errors);
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_approved_sell_edit_validation_restores_only_the_original_selected_warehouse_quantity(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $sell = $this->createInvoice(InvoiceType::SELL, 4, $this->mainWarehouse, false);
        $this->approve($sell);

        $payload = $this->formPayload(InvoiceType::SELL, 4, $this->emptyWarehouse, true);
        $errors = $this->validateForm($payload, $sell);
        $this->assertArrayHasKey('transactions.0.quantity', $errors);

        $this->assertSame($this->mainWarehouse->id, $sell->fresh()->warehouse_id);
        $this->assertStock($this->mainWarehouse, 6);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_return_buy_form_validation_checks_selected_warehouse_stock(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);

        $errors = $this->validateForm($this->formPayload(
            InvoiceType::RETURN_BUY,
            1,
            $this->emptyWarehouse,
            true,
            $buy
        ));

        $this->assertArrayHasKey('transactions.0.quantity', $errors);
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_invoice_form_rejects_missing_and_cross_company_warehouse(): void
    {
        $foreignFiscalYear = FiscalYear::factory()->create();
        $foreignWarehouse = Warehouse::withoutGlobalScopes()->create([
            'fiscal_year_id' => $foreignFiscalYear->id,
            'name' => 'Foreign',
            'code' => 'FOREIGN',
        ]);

        $missingPayload = $this->formPayload(InvoiceType::BUY, 1, $this->mainWarehouse, false);
        unset($missingPayload['warehouse_id']);

        $this->assertArrayHasKey('warehouse_id', $this->validateForm($missingPayload));
        $this->assertArrayHasKey(
            'warehouse_id',
            $this->validateForm($this->formPayload(InvoiceType::BUY, 1, $foreignWarehouse, false))
        );

        $buy = $this->createInvoice(InvoiceType::BUY, 2, $this->mainWarehouse, true);
        $missingReturn = $this->formPayload(InvoiceType::RETURN_BUY, 1, $this->mainWarehouse, false, $buy);
        unset($missingReturn['warehouse_id']);

        $this->assertArrayHasKey('warehouse_id', $this->validateForm($missingReturn));
        $this->assertArrayHasKey(
            'warehouse_id',
            $this->validateForm($this->formPayload(InvoiceType::RETURN_BUY, 1, $foreignWarehouse, false, $buy))
        );
    }

    public function test_editing_pending_invoice_changes_warehouse_without_changing_stock(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $sell = $this->createInvoice(InvoiceType::SELL, 2, $this->mainWarehouse, false);

        InvoiceService::updateInvoice($sell->id, $this->invoiceData(InvoiceType::SELL, $this->emptyWarehouse), [
            $this->item(2),
        ]);

        $this->assertSame($this->emptyWarehouse->id, $sell->fresh()->warehouse_id);
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_editing_approved_invoice_reverses_old_warehouse_quantity_before_reapplying(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 4, $this->mainWarehouse, true);

        InvoiceService::updateInvoice($buy->id, $this->invoiceData(InvoiceType::BUY, $this->emptyWarehouse), [
            $this->item(2),
        ], true);

        $this->assertStock($this->mainWarehouse, 0);
        $this->assertStock($this->emptyWarehouse, 2);
        $this->assertSame($this->emptyWarehouse->id, $buy->fresh()->warehouse_id);
    }

    public function test_stock_mutation_rejects_an_outgoing_invoice_that_would_make_warehouse_negative_in_persian(): void
    {
        $this->stockMutationRejectsAnOutgoingInvoiceThatWouldMakeWarehouseNegative('fa', 'موجودی انبار انتخاب‌شده برای کالای کالای آزمایشی (کد: 00123) کافی نیست.');
    }

    public function test_stock_mutation_rejects_an_outgoing_invoice_that_would_make_warehouse_negative_in_english(): void
    {
        $this->stockMutationRejectsAnOutgoingInvoiceThatWouldMakeWarehouseNegative('en', 'The selected warehouse does not have enough stock for product کالای آزمایشی (code: 00123).');
    }

    private function stockMutationRejectsAnOutgoingInvoiceThatWouldMakeWarehouseNegative(string $locale, string $expectedMessage): void
    {
        app()->setLocale($locale);
        $this->product->update(['name' => 'کالای آزمایشی', 'code' => '00123', 'oversell' => false]);
        $sell = $this->createInvoice(InvoiceType::SELL, 1, $this->emptyWarehouse, false);
        $sell->update(['status' => InvoiceStatus::READY_TO_APPROVE]);

        try {
            (new InvoiceService)->changeInvoiceStatus($sell, 'approved');
            $this->fail('Approval should reject insufficient warehouse stock.');
        } catch (ValidationException $exception) {
            $this->assertSame(['quantity' => [$expectedMessage]], $exception->errors());
        }

        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertSame(InvoiceStatus::READY_TO_APPROVE, $sell->fresh()->status);
        $this->assertEqualsWithDelta(0, (float) $this->product->fresh()->quantity, 0.001);
    }

    public function test_void_restores_and_unapproval_removes_stock_from_original_sell_warehouse(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $sell = $this->createInvoice(InvoiceType::SELL, 4, $this->mainWarehouse, false);
        $this->approve($sell);

        $void = (new InvoiceService)->voidInvoice($sell, $this->user, now()->toDateString(), ++$this->nextInvoiceNumber)['invoice'];

        $this->assertSame($this->mainWarehouse->id, $void->warehouse_id);
        $this->assertStock($this->mainWarehouse, 10);

        $this->unapprove($void);
        $this->assertStock($this->mainWarehouse, 6);
    }

    public function test_service_purchases_and_returns_can_be_created_and_edited_without_a_warehouse(): void
    {
        $this->withoutVite();
        $this->app->setLocale('en');
        foreach (['invoices.create', 'invoices.store', 'invoices.edit', 'invoices.update', 'invoices.approve'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }

        $serviceGroup = ServiceGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $service = Service::factory()->withGroup($serviceGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->setStock($this->mainWarehouse, 5);

        $mixedPurchase = $this->formPayload(InvoiceType::BUY, 1, $this->mainWarehouse, false);
        $mixedPurchase['transactions'][] = [...$mixedPurchase['transactions'][0], 'item_id' => 'service-'.$service->id];
        unset($mixedPurchase['warehouse_id']);
        $this->assertArrayHasKey('warehouse_id', $this->validateForm($mixedPurchase));

        $this->get(route('invoices.create', ['invoice_type' => 'buy']))
            ->assertOk()
            ->assertSee(__('Select Supplier'))
            ->assertSee('name="warehouse_id"', false);

        $buy = null;
        foreach ([InvoiceType::BUY, InvoiceType::RETURN_BUY] as $type) {
            $this->get(route('invoices.create', [
                'invoice_type' => $type->valueName(),
                'service_buy' => '1',
                'returned_invoice_id' => $buy?->id,
            ]))
                ->assertOk()
                ->assertSee('action="'.route('invoices.store', ['invoice_type' => $type->valueName()]).'"', false)
                ->assertSee(__('Select Supplier'))
                ->assertDontSee('name="warehouse_id"', false);

            $payload = $this->formPayload($type, $buy ? 1 : 2, $this->mainWarehouse, true, $buy);
            if ($buy) {
                $payload['date'] = $buy->date->copy()->addDay()->toDateString();
            }
            unset($payload['warehouse_id']);
            $payload['transactions'][0]['item_id'] = 'service-'.$service->id;

            $this->post(route('invoices.store', ['invoice_type' => $type->valueName()]), $payload)->assertSessionHasNoErrors();
            $invoice = Invoice::where('invoice_type', $type)->where('number', $payload['invoice_number'])->firstOrFail();
            $this->assertNull($invoice->warehouse_id);

            $editHtml = $this->get(route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
                ->assertSee(__('Select Supplier'))
                ->assertDontSee('name="warehouse_id"', false)
                ->getContent();
            // The edit form must submit the type name the update request validates against.
            $this->assertMatchesRegularExpression(
                '/<input[^>]*name="invoice_type"[^>]*value="'.$type->valueName().'"/',
                $editHtml
            );

            // Existing service invoices can still have a warehouse assigned.
            $invoice->update(['warehouse_id' => $this->mainWarehouse->id]);
            $payload['invoice_id'] = $invoice->id;
            $payload['title'] = 'Updated service invoice';
            $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), $payload)->assertSessionHasNoErrors();

            $invoice->refresh();
            $this->assertSame('Updated service invoice', $invoice->title);
            $this->assertNull($invoice->warehouse_id);
            $this->assertTrue($invoice->status->isApproved());
            $buy ??= $invoice;
        }

        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_buy_updates_selected_warehouse_quantity_before_a_transfer(): void
    {
        $this->product->update(['quantity' => 10, 'average_cost' => 100]);
        $this->setStock($this->mainWarehouse, 10);

        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true, null, 200);

        $mainStock = WarehouseProductStock::query()
            ->where('warehouse_id', $this->mainWarehouse->id)
            ->where('product_id', $this->product->id)
            ->firstOrFail();
        $this->assertEquals(20, $mainStock->quantity);

        $transfer = app(WarehouseService::class)->transfer(
            $this->product->fresh(),
            $this->mainWarehouse,
            $this->emptyWarehouse,
            5
        );

        $destinationStock = WarehouseProductStock::query()
            ->where('warehouse_id', $this->emptyWarehouse->id)
            ->where('product_id', $this->product->id)
            ->firstOrFail();
        $this->assertEquals(5, $transfer->quantity);
        $this->assertEquals(5, $destinationStock->quantity);
    }

    public function test_buy_increases_selected_warehouse_quantity(): void
    {
        $this->product->update(['quantity' => 10, 'average_cost' => 150]);
        $this->setStock($this->emptyWarehouse, 10);

        $this->createInvoice(InvoiceType::BUY, 10, $this->emptyWarehouse, true, null, 300);

        $stock = WarehouseProductStock::query()
            ->where('warehouse_id', $this->emptyWarehouse->id)
            ->where('product_id', $this->product->id)
            ->firstOrFail();

        $this->assertEquals(20, $stock->quantity);
    }

    public function test_approving_ancillary_cost_updates_the_product_cost(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);

        $this->createAncillaryCost($buy, true);

        $transfer = app(WarehouseService::class)->transfer(
            $this->product->fresh(),
            $this->mainWarehouse,
            $this->emptyWarehouse,
            1
        );

        $this->assertEquals(1, $transfer->quantity);
        $this->assertEqualsWithDelta(110, (float) $this->product->fresh()->average_cost, 0.01);
    }

    public function test_unapproving_ancillary_cost_reverses_the_product_cost(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $ancillaryCost = $this->createAncillaryCost($buy, true);

        (new AncillaryCostService)->changeAncillaryCostStatus($ancillaryCost->fresh(), 'unapprove');

        $transfer = app(WarehouseService::class)->transfer(
            $this->product->fresh(),
            $this->mainWarehouse,
            $this->emptyWarehouse,
            1
        );

        $this->assertEquals(1, $transfer->quantity);
        $this->assertEqualsWithDelta(100, (float) $this->product->fresh()->average_cost, 0.01);
    }

    public function test_reapproving_ancillary_cost_restores_the_product_cost(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $ancillaryCost = $this->createAncillaryCost($buy, true);
        $service = new AncillaryCostService;

        $service->changeAncillaryCostStatus($ancillaryCost->fresh(), 'unapprove');
        $service->changeAncillaryCostStatus($ancillaryCost->fresh(), 'approve');

        $transfer = app(WarehouseService::class)->transfer(
            $this->product->fresh(),
            $this->mainWarehouse,
            $this->emptyWarehouse,
            1
        );

        $this->assertEquals(1, $transfer->quantity);
        $this->assertEqualsWithDelta(110, (float) $this->product->fresh()->average_cost, 0.01);
    }

    public function test_deleting_approved_ancillary_cost_reverses_the_product_cost(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $ancillaryCost = $this->createAncillaryCost($buy, true);

        AncillaryCostService::deleteAncillaryCost($ancillaryCost->fresh());

        $transfer = app(WarehouseService::class)->transfer(
            $this->product->fresh(),
            $this->mainWarehouse,
            $this->emptyWarehouse,
            1
        );

        $this->assertEquals(1, $transfer->quantity);
        $this->assertEqualsWithDelta(100, (float) $this->product->fresh()->average_cost, 0.01);
    }

    private function createInvoice(
        InvoiceType $type,
        float $quantity,
        Warehouse $warehouse,
        bool $approved,
        ?Invoice $returnedInvoice = null,
        float $unit = 100,
        ?string $date = null
    ): Invoice {
        $result = InvoiceService::createInvoice(
            $this->user,
            $this->invoiceData($type, $warehouse, $returnedInvoice, $date),
            [$this->item($quantity, $unit)],
            $approved
        );

        return Invoice::withoutGlobalScopes()->with('items')->findOrFail($result['invoice']->id);
    }

    private function createBeginningInventory(
        Product $product,
        float $quantity,
        Warehouse $warehouse,
        float $unit,
        ?string $date = null
    ): Invoice {
        $result = InvoiceService::createInvoice(
            $this->user,
            $this->beginningInventoryData($warehouse, date: $date),
            [[
                'itemable_type' => 'product',
                'itemable_id' => $product->id,
                'quantity' => $quantity,
                'unit' => $unit,
                'discount' => 0,
                'vat' => 0,
            ]],
            true
        );

        return Invoice::withoutGlobalScopes()->with('items')->findOrFail($result['invoice']->id);
    }

    private function beginningInventoryData(Warehouse $warehouse, ?int $number = null, ?string $date = null): array
    {
        return [
            'title' => 'Beginning inventory',
            'date' => $date ?? now()->toDateString(),
            'invoice_type' => InvoiceType::BEGINNING_INVENTORY,
            'customer_id' => null,
            'warehouse_id' => $warehouse->id,
            'document_number' => null,
            'number' => $number ?? ++$this->nextInvoiceNumber,
            'description' => 'Initial stock',
        ];
    }

    private function invoiceData(
        InvoiceType $type,
        Warehouse $warehouse,
        ?Invoice $returnedInvoice = null,
        ?string $date = null
    ): array {
        $number = ++$this->nextInvoiceNumber;

        return [
            'title' => $type->valueName(),
            'date' => $date ?? now()->toDateString(),
            'invoice_type' => $type,
            'customer_id' => $this->customer->id,
            'warehouse_id' => $warehouse->id,
            'document_number' => $number,
            'number' => $number,
            'returned_invoice_id' => $returnedInvoice?->id,
        ];
    }

    private function item(float $quantity, float $unit = 100): array
    {
        return [
            'itemable_type' => 'product',
            'itemable_id' => $this->product->id,
            'quantity' => $quantity,
            'unit' => $unit,
            'discount' => 0,
            'vat' => 0,
        ];
    }

    private function formPayload(
        InvoiceType $type,
        float $quantity,
        Warehouse $warehouse,
        bool $approve,
        ?Invoice $returnedInvoice = null
    ): array {
        $number = ++$this->nextInvoiceNumber;

        return [
            'title' => $type->valueName(),
            'description' => null,
            'date' => now()->toDateString(),
            'invoice_type' => $type->valueName(),
            'customer_id' => $this->customer->id,
            'document_number' => $number,
            'invoice_number' => $number,
            'returned_invoice_id' => $returnedInvoice?->id,
            ...($approve ? ['approve' => '1'] : []),
            'warehouse_id' => $warehouse->id,
            'transactions' => [[
                'item_id' => 'product-'.$this->product->id,
                'quantity' => $quantity,
                'unit' => 100,
                'off' => 0,
                'vat' => 0,
                'total' => $quantity * 100,
            ]],
        ];
    }

    private function validateForm(array $payload, ?Invoice $invoice = null): array
    {
        $request = StoreInvoiceRequest::create('/invoices', $invoice ? 'PUT' : 'POST', $payload);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));

        if ($invoice) {
            $request->setRouteResolver(fn () => new class($invoice)
            {
                public function __construct(private readonly Invoice $invoice) {}

                public function parameter(string $key): ?Invoice
                {
                    return $key === 'invoice' ? $this->invoice : null;
                }
            });
        }

        try {
            $request->validateResolved();
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    }

    private function approve(Invoice $invoice): void
    {
        (new InvoiceService)->changeInvoiceStatus($invoice->fresh(), 'approved');
    }

    private function unapprove(Invoice $invoice): void
    {
        (new InvoiceService)->changeInvoiceStatus($invoice->fresh(), 'unapproved');
    }

    private function warehouse(string $name): Warehouse
    {
        return Warehouse::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => $name,
            'code' => strtoupper($name),
        ]);
    }

    private function setStock(Warehouse $warehouse, float $quantity, ?Product $product = null): void
    {
        $product ??= $this->product;

        WarehouseProductStock::updateOrCreate(
            ['warehouse_id' => $warehouse->id, 'product_id' => $product->id],
            ['quantity' => $quantity]
        );
    }

    private function createAncillaryCost(Invoice $invoice, bool $approved)
    {
        return AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $invoice->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => now()->toDateString(),
            'type' => 'Shipping',
            'amount' => 100,
            'vatPrice' => 0,
            'ancillaryCosts' => [
                ['product_id' => $this->product->id, 'amount' => 100],
            ],
        ], $approved)['ancillaryCost'];
    }

    private function assertStock(Warehouse $warehouse, float $quantity): void
    {
        $actual = WarehouseProductStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $this->product->id)
            ->value('quantity');

        $this->assertEqualsWithDelta($quantity, (float) $actual, 0.001);
    }

    private function assertStockForProduct(Warehouse $warehouse, Product $product, float $quantity): void
    {
        $actual = WarehouseProductStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->value('quantity');

        $this->assertEqualsWithDelta($quantity, (float) $actual, 0.001);
    }
}
