<?php

namespace Tests\Feature;

use App\Enums\FiscalYearSection;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Requests\StoreInvoiceRequest;
use App\Models\AncillaryCost;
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
use App\Models\WarehouseTransfer;
use App\Services\AncillaryCostService;
use App\Services\FiscalYearService;
use App\Services\GroupActionService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\TransferConflictService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public static function reactivationDelays(): array
    {
        return ['same second' => [0], 'later' => [60]];
    }

    #[DataProvider('reactivationDelays')]
    public function test_bulk_activation_restores_purchase_before_transfer_and_sale(int $seconds): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $service = app(WarehouseService::class);
        $transfer = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->emptyWarehouse, false);
        $this->approve($sale);
        app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');
        $service->deleteTransfer($transfer, deactivate: true);
        app(InvoiceService::class)->changeInvoiceStatus($buy->refresh(), 'approved_inactive');
        $this->assertStock($this->mainWarehouse, 0);

        $this->travel($seconds)->seconds();
        app(GroupActionService::class)->approveInactiveInvoices();

        $this->assertTrue($transfer->refresh()->is_active);
        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 0);

        $this->user->givePermissionTo(Permission::findOrCreate('invoices.group-action'));
        $conflicts = app(TransferConflictService::class);
        $this->assertSame([$sale->id], $conflicts->ordered($transfer)->pluck('id')->all());
        $conflicts->resolve($transfer, $service, $conflicts->snapshot($transfer->refresh(), $conflicts->ordered($transfer)));

        $this->assertModelMissing($transfer);
        $this->assertTrue($buy->refresh()->status->isApproved());
        $this->assertTrue($sale->refresh()->status->isApprovedInactive());
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public static function saleDelays(): array
    {
        return ['same day' => [0], 'next day' => [1]];
    }

    #[DataProvider('saleDelays')]
    public function test_bulk_activation_preserves_sale_and_allows_discarding_unrestorable_transfer(int $days): void
    {
        $this->freezeTime();
        foreach (['invoices.inactive', 'invoices.inactive.approve', 'warehouses.transfer-activate', 'warehouses.transfer-destroy', 'warehouses.transfer-history'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $date = today()->subDays($days)->toDateString();
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true, date: $date);
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->mainWarehouse, false);
        $this->approve($sale);
        app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5, date: $date);
        $warehouse->deleteTransfer($transfer, deactivate: true);

        $this->post(route('invoices.inactive.approve'), ['transfer_ids' => (string) $transfer->id])
            ->assertRedirect(route('invoices.inactive'))->assertSessionHas('warning');
        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertFalse($transfer->refresh()->is_active);
        $this->assertStock($this->mainWarehouse, 0);
        $this->get(route('warehouses.transfer-history'))->assertSee(route('warehouses.transfer-destroy', $transfer));
        $this->delete(route('warehouses.transfer-destroy', $transfer))->assertSessionHasNoErrors();
        $this->assertModelMissing($transfer);
        $this->assertStock($this->mainWarehouse, 0);
    }

    public static function insufficientTransferSupply(): array
    {
        return ['insufficient current stock' => [false], 'stock arrives after the sale' => [true]];
    }

    #[DataProvider('insufficientTransferSupply')]
    public function test_bulk_activation_fails_without_exploring_transfer_permutations_when_one_unit_short(bool $laterReceipt): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $warehouse = app(WarehouseService::class);
        $this->createInvoice(InvoiceType::BUY, 9, $this->mainWarehouse, true);
        $transfers = collect();
        for ($i = 0; $i < 9; $i++) {
            $transfers->push($warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 1));
        }
        $sale = $this->createInvoice(InvoiceType::SELL, 9, $this->emptyWarehouse, false);
        $this->approve($sale);
        app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');
        foreach ($transfers->reverse() as $transfer) {
            $warehouse->deleteTransfer($transfer, deactivate: true);
        }
        $warehouse->deleteTransfer($transfers->pop());
        if ($laterReceipt) {
            $this->travel(1)->days();
            $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 1);
        }
        $documents = Document::count();
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            app(GroupActionService::class)->approveInactiveInvoices();
            $this->fail('Eight transfers cannot supply a nine-unit sale.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($laterReceipt ? 'transfers' : 'invoice', $exception->errors());
            $this->assertLessThan($laterReceipt ? 6000 : 200, count($connection->getQueryLog()));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertTrue($sale->refresh()->status->isApprovedInactive());
        $this->assertNull($sale->document_id);
        $this->assertSame($documents, Document::count());
        $this->assertSame(8, WarehouseTransfer::where('is_active', false)->count());
        $this->assertStock($this->mainWarehouse, $laterReceipt ? 8 : 9);
        $this->assertStock($this->emptyWarehouse, $laterReceipt ? 1 : 0);
    }

    public function test_bulk_activation_only_restores_transfers_supplying_the_blocked_sale_first(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $third = $this->warehouse('Third');
        $warehouse = app(WarehouseService::class);
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $optional = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $warehouse->deleteTransfer($optional, deactivate: true);
        $required = $warehouse->transfer($this->product, $this->mainWarehouse, $third, 5);
        $this->travel(1)->days();
        $first = $this->createInvoice(InvoiceType::SELL, 5, $third, false);
        $second = $this->createInvoice(InvoiceType::SELL, 5, $this->mainWarehouse, false);
        $this->approve($first);
        $this->approve($second);
        foreach ([$second, $first] as $sale) {
            app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');
        }
        $warehouse->deleteTransfer($required, deactivate: true);

        $remaining = app(GroupActionService::class)->approveInactiveInvoices();

        $this->assertSame([$optional->id], $remaining->pluck('id')->all());
        $this->assertTrue($required->refresh()->is_active);
        $this->assertTrue($first->refresh()->status->isApproved());
        $this->assertTrue($second->refresh()->status->isApproved());
        $this->assertStock($this->mainWarehouse, 0);
    }

    public function test_bulk_activation_uses_an_alternative_source_to_preserve_stock_for_a_later_sale(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $third = $this->warehouse('Third');
        $warehouse = app(WarehouseService::class);
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);
        $this->createInvoice(InvoiceType::BUY, 5, $third, true);
        $competing = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $warehouse->deleteTransfer($competing, deactivate: true);
        $alternative = $warehouse->transfer($this->product, $third, $this->emptyWarehouse, 5);

        $this->travel(1)->days();
        $destinationSale = $this->createInvoice(InvoiceType::SELL, 5, $this->emptyWarehouse, false);
        $sourceSale = $this->createInvoice(InvoiceType::SELL, 5, $this->mainWarehouse, false);
        $this->approve($destinationSale);
        $this->approve($sourceSale);
        foreach ([$sourceSale, $destinationSale] as $sale) {
            app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');
        }
        $warehouse->deleteTransfer($alternative, deactivate: true);
        $documents = Document::count();

        $remaining = app(GroupActionService::class)->approveInactiveInvoices();

        $this->assertSame([$competing->id], $remaining->pluck('id')->all());
        $this->assertFalse($competing->refresh()->is_active);
        $this->assertTrue($alternative->refresh()->is_active);
        $this->assertTrue($destinationSale->refresh()->status->isApproved());
        $this->assertTrue($sourceSale->refresh()->status->isApproved());
        $this->assertSame($documents + 2, Document::count());
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertStock($third, 0);
    }

    public function test_unrestorable_transfer_after_conflict_resolution_does_not_block_unrelated_sale(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.group-action'));
        $third = $this->warehouse('Third');
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $root = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 10);
        $dependent = $warehouse->transfer($this->product, $this->emptyWarehouse, $third, 5);
        $conflicts = app(TransferConflictService::class);
        $conflicts->resolve($root, $warehouse, $conflicts->snapshot($root->refresh(), $conflicts->ordered($root)));
        $sale = $this->createInvoice(InvoiceType::SELL, 2, $this->mainWarehouse, false);
        $this->approve($sale);
        app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');

        $remaining = app(GroupActionService::class)->approveInactiveInvoices();

        $this->assertSame([$dependent->id], $remaining->pluck('id')->all());
        $this->assertFalse($dependent->refresh()->is_active);
        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertStock($this->mainWarehouse, 8);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertStock($third, 0);
    }

    public function test_bulk_activation_without_transfer_permission_leaves_transfers_inactive(): void
    {
        foreach (['invoices.inactive', 'invoices.inactive.approve'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $warehouse->deleteTransfer($transfer, deactivate: true);
        $sale = $this->createInvoice(InvoiceType::SELL, 2, $this->mainWarehouse, false);
        $this->approve($sale);
        app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');

        $this->get(route('invoices.inactive'))->assertOk()->assertDontSee('name="transfer_ids"', false);
        $this->post(route('invoices.inactive.approve'))->assertSessionHasNoErrors();
        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertFalse($transfer->refresh()->is_active);
    }

    public static function outgoingInvoiceTypes(): array
    {
        return ['sale' => [InvoiceType::SELL], 'purchase return' => [InvoiceType::RETURN_BUY]];
    }

    #[DataProvider('outgoingInvoiceTypes')]
    public function test_outgoing_invoice_cannot_spend_a_future_transfer_before_its_receipt_date(InvoiceType $type): void
    {
        $this->travelTo($this->fiscalYear->range()[0]->copy()->addDays(10));
        $buy = $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);
        $receiptDate = today()->addDay()->toDateString();
        app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5, date: $receiptDate);
        $invoice = $this->createInvoice($type, 5, $this->emptyWarehouse, false, $type === InvoiceType::RETURN_BUY ? $buy : null);
        $status = $invoice->status;
        $documents = Document::count();

        try {
            $this->approve($invoice);
            $this->fail('An outgoing invoice cannot spend a transfer before its effective date.');
        } catch (ValidationException $exception) {
            $this->assertContains(__('The invoice has subsequent warehouse transfers.'), $exception->errors()['invoice']);
        }

        $this->assertSame($status, $invoice->refresh()->status);
        $this->assertNull($invoice->document_id);
        $this->assertSame($documents, Document::count());
        $this->assertStock($this->emptyWarehouse, 5);

        $invoice->update(['date' => $receiptDate]);
        $this->approve($invoice);
        $this->assertTrue($invoice->refresh()->status->isApproved());
        $this->assertStock($this->emptyWarehouse, 0);
        ProductService::recalculateQuantity($this->product, validateOnly: true);
    }

    #[DataProvider('outgoingInvoiceTypes')]
    public function test_reactivating_an_outgoing_invoice_cannot_use_a_later_replacement_transfer(InvoiceType $type): void
    {
        $this->freezeTime();
        $buy = $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $original = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $invoice = $this->createInvoice($type, 5, $this->emptyWarehouse, false, $type === InvoiceType::RETURN_BUY ? $buy : null);
        $this->approve($invoice);
        app(InvoiceService::class)->changeInvoiceStatus($invoice->refresh(), 'approved_inactive');
        $warehouse->deleteTransfer($original);
        $this->travel(1)->days();
        $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);

        try {
            $this->approve($invoice);
            $this->fail('The replacement transfer arrived after the invoice.');
        } catch (ValidationException $exception) {
            $this->assertContains(__('The invoice has subsequent warehouse transfers.'), $exception->errors()['invoice']);
        }

        $this->assertTrue($invoice->refresh()->status->isApprovedInactive());
        $this->assertNull($invoice->document_id);
        $this->assertStock($this->emptyWarehouse, 5);
    }

    public static function historicalTransferAvailability(): array
    {
        return [
            'sale with enough earlier stock' => [InvoiceType::SELL, true],
            'sale with insufficient earlier stock' => [InvoiceType::SELL, false],
            'purchase return with enough earlier stock' => [InvoiceType::RETURN_BUY, true],
            'purchase return with insufficient earlier stock' => [InvoiceType::RETURN_BUY, false],
        ];
    }

    #[DataProvider('historicalTransferAvailability')]
    public function test_bulk_activation_restores_earlier_receipts_even_when_later_stock_is_available(InvoiceType $type, bool $enough): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $first = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 2);
        $second = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 3);
        $invoice = $this->createInvoice($type, 5, $this->emptyWarehouse, false, $type === InvoiceType::RETURN_BUY ? $buy : null);
        $this->approve($invoice);
        app(InvoiceService::class)->changeInvoiceStatus($invoice->refresh(), 'approved_inactive');
        $warehouse->deleteTransfer($second, deactivate: $enough);
        $warehouse->deleteTransfer($first, deactivate: true);
        $this->travel(1)->days();
        $later = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $documents = Document::count();

        try {
            app(GroupActionService::class)->approveInactiveInvoices();
            $this->fail('A later active transfer must be reversed before earlier approval.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(__('The invoice has subsequent warehouse transfers.'), $exception->errors()['invoice'][0]);
        }
        $this->assertSame($documents, Document::count());
        $this->assertTrue($invoice->fresh()->status->isApprovedInactive());
        $this->assertTrue($later->fresh()->is_active);
        $warehouse->deleteTransfer($later, deactivate: true);

        if ($enough) {
            $remaining = app(GroupActionService::class)->approveInactiveInvoices();

            $this->assertTrue($remaining->isEmpty());
            $this->assertTrue($invoice->refresh()->status->isApproved());
            $this->assertTrue($first->refresh()->is_active);
            $this->assertTrue($second->refresh()->is_active);
            $this->assertSame($documents + 1, Document::count());
            $this->assertStock($this->mainWarehouse, 0);
            ProductService::recalculateQuantity($this->product, validateOnly: true);
        } else {
            try {
                app(GroupActionService::class)->approveInactiveInvoices();
                $this->fail('The remaining earlier transfer cannot supply the entire outgoing invoice.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString(__('insufficient_quantity_for_product'), $exception->errors()['invoice'][0]);
            }

            $this->assertTrue($invoice->refresh()->status->isApprovedInactive());
            $this->assertNull($invoice->document_id);
            $this->assertFalse($first->refresh()->is_active);
            $this->assertSame($documents, Document::count());
            $this->assertStock($this->mainWarehouse, 10);
        }

        $this->assertSame($enough, $later->refresh()->is_active);
        $this->assertStock($this->emptyWarehouse, $enough ? 5 : 0);
    }

    public function test_transfer_cannot_spend_a_later_transfer_receipt(): void
    {
        $this->freezeTime();
        $third = $this->warehouse('Third');
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $receipt = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5, date: today()->addDays(2)->toDateString());

        foreach ([null, today()->toDateString(), today()->addDay()->toDateString()] as $date) {
            try {
                $warehouse->transfer($this->product, $this->emptyWarehouse, $third, 5, date: $date);
                $this->fail('A transfer cannot spend stock before its receipt.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('quantity', $exception->errors());
            }
            $this->assertTrue(WarehouseTransfer::sole()->is($receipt));
            $this->assertStock($this->emptyWarehouse, 5);
            $this->assertStock($third, 0);
        }

        ProductService::recalculateQuantity($this->product);
        $this->assertStock($this->emptyWarehouse, 5);
    }

    public function test_transfer_cannot_spend_a_future_purchase_today(): void
    {
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true, date: today()->addDay()->toDateString());
        $this->assertStock($this->mainWarehouse, 5);

        try {
            app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
            $this->fail('A future purchase cannot fund a transfer today.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        $this->assertDatabaseCount('warehouse_transfers', 0);
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public static function transferAttempts(): array
    {
        return ['creation' => [false], 'reactivation' => [true]];
    }

    #[DataProvider('transferAttempts')]
    public function test_transfer_cannot_leave_an_existing_sale_short_before_replenishment(bool $reactivate): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $warehouse = app(WarehouseService::class);
        $date = today()->subDays(3)->toDateString();
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true, date: $date);
        if ($reactivate) {
            $transfer = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5, date: $date);
            $warehouse->deleteTransfer($transfer, deactivate: true);
        }
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->mainWarehouse, false, date: today()->subDays(2)->toDateString());
        $this->approve($sale);
        $this->assertSame(InvoiceStatus::APPROVED, $sale->refresh()->status);
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true, date: today()->subDay()->toDateString());

        try {
            if ($reactivate) {
                $warehouse->activateTransfer($transfer);
            } else {
                $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5, date: $date);
            }
            $this->fail('A later receipt cannot fund the intervening sale.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        if ($reactivate) {
            $this->assertFalse($transfer->refresh()->is_active);
        } else {
            $this->assertDatabaseCount('warehouse_transfers', 0);
        }
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public static function transferActivationModes(): array
    {
        return [
            'individual with overselling enabled' => [false, true],
            'bulk with overselling enabled' => [true, true],
            'individual after disabling overselling' => [false, false],
            'bulk after disabling overselling' => [true, false],
        ];
    }

    #[DataProvider('transferActivationModes')]
    public function test_transfer_activation_allows_replenished_oversold_stock(bool $bulk, bool $oversell): void
    {
        $this->freezeTime();
        $this->product->update(['oversell' => true]);
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->mainWarehouse, false);
        $this->approve($sale);
        $this->assertStock($this->mainWarehouse, -5);

        $this->travel(1)->days();
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $warehouse->deleteTransfer($transfer, deactivate: true);
        $this->product->update(['oversell' => $oversell]);

        if ($bulk) {
            $this->assertTrue(app(GroupActionService::class)->approveInactiveInvoices()->isEmpty());
        } else {
            $warehouse->activateTransfer($transfer);
        }

        $this->assertTrue($transfer->refresh()->is_active);
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertStock($this->emptyWarehouse, 5);
        ProductService::recalculateQuantity($this->product);
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertStock($this->emptyWarehouse, 5);
    }

    public static function oversellSettings(): array
    {
        return ['oversell disabled' => [false], 'oversell enabled' => [true]];
    }

    #[DataProvider('oversellSettings')]
    public function test_activation_and_backdated_creation_reject_stock_received_after_transfer_date(bool $oversell): void
    {
        $this->freezeTime();
        $this->product->update(['oversell' => $oversell]);
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $third = $this->warehouse('Third');
        $this->createInvoice(InvoiceType::BUY, 5, $third, true);
        $warehouse = app(WarehouseService::class);
        $original = $warehouse->transfer($this->product, $third, $this->mainWarehouse, 5);
        $transfer = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $warehouse->deleteTransfer($transfer, deactivate: true);
        $warehouse->deleteTransfer($original);
        $this->travel(1)->days();
        $warehouse->transfer($this->product, $third, $this->mainWarehouse, 5);

        try {
            $warehouse->activateTransfer($transfer);
            $this->fail('Activation must reject a transfer before its source stock arrived.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }
        $this->assertFalse($transfer->refresh()->is_active);
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 0);

        try {
            $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5, date: $transfer->transferred_at->toDateString());
            $this->fail('Creation must reject a backdated transfer before its source stock arrived.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertCount(2, WarehouseTransfer::all());
    }

    public function test_bulk_activation_previews_transfers_even_without_inactive_invoices(): void
    {
        foreach (['invoices.inactive', 'invoices.inactive.approve', 'warehouses.transfer-activate'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $service = app(WarehouseService::class);
        $transfer = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $service->deleteTransfer($transfer, deactivate: true);

        $this->post(route('invoices.inactive.approve'))->assertSessionHasErrors('transfers');
        $this->assertStock($this->mainWarehouse, 10);
        $this->get(route('invoices.inactive'))->assertOk()
            ->assertSeeTextInOrder([__('Warehouse transfers'), $this->product->name, formatNumber(5), 'Main', 'Empty', __('Approve All')])
            ->assertSee('name="transfer_ids" value="'.$transfer->id.'"', false);

        $this->post(route('invoices.inactive.approve'), ['transfer_ids' => (string) $transfer->id])->assertSessionHasNoErrors();
        $this->assertTrue($transfer->refresh()->is_active);
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 5);
        $this->get(route('invoices.inactive'))->assertDontSeeText(__('Warehouse transfers'));
    }

    public function test_bulk_activation_restores_sale_and_later_purchase_before_same_day_transfer(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $this->createInvoice(InvoiceType::BUY, 1, $this->mainWarehouse, true);
        $sale = $this->createInvoice(InvoiceType::SELL, 1, $this->mainWarehouse, false);
        $this->approve($sale);
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $warehouse->deleteTransfer($transfer, deactivate: true);
        app(InvoiceService::class)->changeInvoiceStatus($buy->refresh(), 'approved_inactive');
        app(InvoiceService::class)->changeInvoiceStatus($sale->refresh(), 'approved_inactive');

        app(GroupActionService::class)->approveInactiveInvoices();

        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertTrue($buy->refresh()->status->isApproved());
        $this->assertTrue($transfer->refresh()->is_active);
        $this->assertStock($this->mainWarehouse, 5);
        $this->assertStock($this->emptyWarehouse, 5);
    }

    public function test_reactivated_older_transfer_is_a_dependency_of_newer_same_second_transfer(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $older = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $warehouse->deleteTransfer($older, deactivate: true);
        $this->travel(60)->seconds();
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->mainWarehouse, false);
        $this->approve($sale);
        $third = $this->warehouse('Third');
        $this->createInvoice(InvoiceType::BUY, 5, $third, true);
        $newer = $warehouse->transfer($this->product, $third, $this->mainWarehouse, 5);
        $warehouse->activateTransfer($older);

        $conflicts = app(TransferConflictService::class);
        $this->assertSame([$older->id], $conflicts->ordered($newer)->pluck('id')->all());
        $conflicts->resolve($newer, $warehouse, $conflicts->snapshot($newer->refresh(), $conflicts->ordered($newer)));
        $this->assertModelMissing($newer);
        $this->assertFalse($older->refresh()->is_active);
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertStock($third, 5);
    }

    public function test_bulk_activation_restores_a_supplying_transfer_before_an_older_transfer(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.transfer-activate'));
        $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);
        $service = app(WarehouseService::class);
        $older = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $service->deleteTransfer($older, deactivate: true);
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->mainWarehouse, false);
        $this->approve($sale);
        $third = $this->warehouse('Third');
        $this->createInvoice(InvoiceType::BUY, 5, $third, true);
        $supplier = $service->transfer($this->product, $third, $this->mainWarehouse, 5);
        $service->activateTransfer($older);
        $service->deleteTransfer($older, deactivate: true);
        $service->deleteTransfer($supplier, deactivate: true);

        app(GroupActionService::class)->approveInactiveInvoices();

        $this->assertTrue($supplier->refresh()->is_active);
        $this->assertTrue($older->refresh()->is_active);
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertStock($this->emptyWarehouse, 5);
        $this->assertStock($third, 0);

        $data = FiscalYearService::exportData($this->fiscalYearId, [
            'subjects', 'customers', 'products', 'documents', 'invoices',
        ]);
        $target = FiscalYearService::importData($data, ['name' => 'Restored transfer order', 'fiscal_year' => 1406]);
        config(['active-fiscal-year-id' => $target->id]);
        $importedSupplier = WarehouseTransfer::whereHas('fromWarehouse', fn ($query) => $query->where('name', 'Third'))->firstOrFail();
        $importedOlder = WarehouseTransfer::whereHas('toWarehouse', fn ($query) => $query->where('name', 'Empty'))->firstOrFail();
        $this->assertTrue(app(TransferConflictService::class)->direct($importedSupplier)
            ->contains(fn ($entry) => $entry instanceof WarehouseTransfer && $entry->is($importedOlder)));
    }

    public function test_transfer_without_document_cutoff_shows_same_second_sale(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.group-action'));
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $this->travel(1)->seconds();
        $service = app(WarehouseService::class);
        $transfer = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $transfer->update(['last_document_id' => null]);
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->emptyWarehouse, false);
        $this->approve($sale);

        $conflicts = app(TransferConflictService::class);
        $this->assertTrue($conflicts->direct($transfer)->contains(fn ($entry) => $entry instanceof Invoice && $entry->is($sale)));
        $conflicts->resolve($transfer, $service, $conflicts->snapshot($transfer->refresh(), $conflicts->ordered($transfer)));
        $this->assertModelMissing($transfer);
        $this->assertTrue($sale->refresh()->status->isApprovedInactive());
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_imported_transfer_preserves_document_cutoff_for_same_second_conflicts(): void
    {
        $this->freezeTime();
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $service = app(WarehouseService::class);
        $transfer = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $this->emptyWarehouse, false);
        $this->approve($sale);

        $data = FiscalYearService::exportData($this->fiscalYearId, [
            'subjects', 'customers', 'products', 'documents', 'invoices',
        ]);
        $target = FiscalYearService::importData($data, ['name' => 'Restored transfers', 'fiscal_year' => 1406]);
        config(['active-fiscal-year-id' => $target->id]);
        $imported = WarehouseTransfer::where('fiscal_year_id', $target->id)->firstOrFail();
        $importedSale = Invoice::where('invoice_type', InvoiceType::SELL)->where('number', $sale->number)->firstOrFail();
        $this->assertNotSame((int) $transfer->last_document_id, (int) $imported->last_document_id);
        $this->assertNotNull($imported->last_document_id);
        $this->assertTrue(app(TransferConflictService::class)->direct($imported)
            ->contains(fn ($entry) => $entry instanceof Invoice && $entry->is($importedSale)));
    }

    public function test_transfer_deletion_preserves_later_ancillary_cost_on_earlier_purchase(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'));
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $cost = $this->createAncillaryCost($buy, true);

        $service = app(TransferConflictService::class);
        $this->assertEmpty($service->direct($transfer));
        $this->assertEmpty($service->conflictingIds(collect([$transfer])));
        $this->delete(route('warehouses.transfer-destroy', $transfer))->assertSessionHasNoErrors();

        $this->assertModelMissing($transfer);
        $this->assertTrue($cost->refresh()->status->isApproved());
        $this->assertTrue($buy->refresh()->status->isApproved());
        $this->assertEquals(110, $this->product->refresh()->average_cost);
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_transfer_deletion_ignores_metadata_update_of_same_day_earlier_ancillary_cost(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'));
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $cost = $this->createAncillaryCost($buy, true);
        $warehouse = app(WarehouseService::class);
        $transfer = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);

        $this->travel(1)->days();
        DB::table('documents')->where('id', $cost->document_id)->update(['updated_at' => now()]);

        $service = app(TransferConflictService::class);
        $this->assertEmpty($service->direct($transfer));
        $this->assertEmpty($service->conflictingIds(collect([$transfer])));
        $warehouse->deleteTransfer($transfer);

        $this->assertModelMissing($transfer);
        $this->assertTrue($cost->refresh()->status->isApproved());
        $this->assertEquals(110, $this->product->refresh()->average_cost);
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
    }

    public function test_transfer_confirmation_requires_review_of_a_new_moadian_warning(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.group-action'));
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $sale = $this->createInvoice(InvoiceType::SELL, 1, $this->emptyWarehouse, false);
        $this->approve($sale);
        $url = route('warehouses.transfer-conflicts', $transfer);
        $preview = $this->get($url)->assertOk()->assertSee(route('invoices.show', $sale));

        $sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->post(route('warehouses.transfer-resolve', $transfer), ['snapshot' => $preview->viewData('snapshot')])
            ->assertRedirect($url)->assertSessionHasErrors('snapshot');

        $this->assertTrue($transfer->refresh()->is_active);
        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertSame([$sale->id], $this->get($url)->viewData('sent')->pluck('id')->all());
    }

    public function test_stale_transfer_confirmation_preserves_both_sales_and_transfers(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.group-action'));
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $third = $this->warehouse('Third');
        $service = app(WarehouseService::class);
        $first = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 10);
        $second = $service->transfer($this->product, $this->emptyWarehouse, $third, 5);
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $third, false);
        $this->approve($sale);
        $url = route('warehouses.transfer-conflicts', $first);
        $this->delete(route('warehouses.transfer-destroy', $first))->assertRedirect($url);
        $preview = $this->get($url)->assertOk()->assertSee(route('invoices.show', $sale));
        $preview->assertSee('name="snapshot" value="'.$preview->viewData('snapshot').'"', false);
        $later = $this->createInvoice(InvoiceType::SELL, 1, $this->emptyWarehouse, false);
        $this->approve($later);

        $this->post(route('warehouses.transfer-resolve', $first), ['snapshot' => $preview->viewData('snapshot')])
            ->assertRedirect($url)->assertSessionHasErrors('snapshot');

        $this->assertTrue($first->refresh()->is_active);
        $this->assertTrue($second->refresh()->is_active);
        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertTrue($later->refresh()->status->isApproved());
        $this->assertStock($this->emptyWarehouse, 4);
        $this->assertStock($third, 0);
        $this->get($url)->assertOk()->assertSee(route('invoices.show', $sale))->assertSee(route('invoices.show', $later));
    }

    public function test_transfer_conflicts_reverse_downstream_sale_and_transfer_atomically(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'), Permission::findOrCreate('invoices.group-action'));
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $third = $this->warehouse('Third');
        $service = app(WarehouseService::class);
        $first = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 10);
        $second = $service->transfer($this->product, $this->emptyWarehouse, $third, 5);
        $sale = $this->createInvoice(InvoiceType::SELL, 5, $third, false);
        $this->approve($sale);
        $url = route('warehouses.transfer-conflicts', $first);
        $this->delete(route('warehouses.transfer-destroy', $first))->assertRedirect($url);
        $preview = $this->get($url)->assertOk()->assertSee(route('invoices.show', $sale))
            ->assertSee(route('warehouses.transfer-history', ['transfer_id' => $second->id]))
            ->assertSee('<table class="table table-sm w-full">', false)
            ->assertSee('<bdi dir="ltr">#'.localizeNumber($first->id).'</bdi>', false)
            ->assertSee(__('No records found.'))
            ->assertSee('alert alert-warning', false)
            ->assertSee(__('Dependent records will be deactivated. Only the original transfer will be deleted.'));
        $this->user->revokePermissionTo('invoices.group-action');
        $this->post(route('warehouses.transfer-resolve', $first), ['snapshot' => $preview->viewData('snapshot')])->assertForbidden();
        $this->user->givePermissionTo('invoices.group-action');
        $first->update(['quantity' => 11]);
        $this->post(route('warehouses.transfer-resolve', $first), ['snapshot' => $preview->viewData('snapshot')])
            ->assertSessionHasErrors('snapshot');
        $this->assertTrue($sale->refresh()->status->isApproved());
        $this->assertTrue($second->refresh()->is_active);
        $this->assertStock($third, 0);
        $this->post(route('warehouses.transfer-resolve', $first), ['snapshot' => $this->get($url)->viewData('snapshot')])->assertSessionHasNoErrors()->assertRedirect(route('warehouses.transfer-history'));
        $this->assertModelMissing($first);
        $this->assertFalse($second->refresh()->is_active);
        $this->assertTrue($sale->refresh()->status->isApprovedInactive());
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertStock($third, 0);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
    }

    public function test_all_invoices_can_be_filtered_to_invoices_without_a_warehouse(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.all'));
        $main = $this->createInvoice(InvoiceType::BUY, 1, $this->mainWarehouse, false);
        $empty = $this->createInvoice(InvoiceType::BUY, 1, $this->emptyWarehouse, false);
        $withoutWarehouse = $this->createInvoice(InvoiceType::BUY, 1, $this->mainWarehouse, false);
        $withoutWarehouse->update(['warehouse_id' => null]);

        $all = $this->get(route('invoices.all'))->assertOk();
        $this->assertEqualsCanonicalizing([$main->id, $empty->id, $withoutWarehouse->id], $all->viewData('invoices')->pluck('id')->all());

        $all->assertSee('name="without_warehouse"', false);

        $filtered = $this->get(route('invoices.all', ['without_warehouse' => 1]))->assertOk();
        $this->assertSame([$withoutWarehouse->id], $filtered->viewData('invoices')->pluck('id')->all());

        $unfiltered = $this->get(route('invoices.all', ['without_warehouse' => 0]))->assertOk();
        $this->assertEqualsCanonicalizing([$main->id, $empty->id, $withoutWarehouse->id], $unfiltered->viewData('invoices')->pluck('id')->all());
    }

    public function test_transfer_conflicts_paginate_like_invoice_conflicts_and_detect_sent_invoice_beyond_page_one(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(
            Permission::findOrCreate('warehouses.transfer-conflicts'),
            Permission::findOrCreate('invoices.group-action'),
        );
        $this->createInvoice(InvoiceType::BUY, 1000, $this->mainWarehouse, true);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 500);
        $this->travel(1)->seconds();

        $baseDate = now()->toDateString();
        $createdAt = now();
        for ($i = 1; $i <= 205; $i++) {
            $documentId = DB::table('documents')->insertGetId([
                'number' => 1000 + $i,
                'date' => $baseDate,
                'creator_id' => $this->user->id,
                'title' => "Sale Doc {$i}",
                'fiscal_year_id' => $this->fiscalYearId,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            $invoiceId = DB::table('invoices')->insertGetId([
                'number' => 1000 + $i,
                'date' => $baseDate,
                'invoice_type' => InvoiceType::SELL->value,
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->emptyWarehouse->id,
                'creator_id' => $this->user->id,
                'document_id' => $documentId,
                'fiscal_year_id' => $this->fiscalYearId,
                'status' => InvoiceStatus::APPROVED->value,
                'amount' => 100,
                'vat' => 0,
                'subtraction' => 0,
                'title' => "Sale {$i}",
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            DB::table('invoice_items')->insert([
                'invoice_id' => $invoiceId,
                'itemable_type' => Product::class,
                'itemable_id' => $this->product->id,
                'quantity' => 1,
                'unit_price' => 100,
                'discount' => 0,
                'vat' => 0,
                'amount' => 100,
                'quantity_at' => 0,
                'cog_after' => 100,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $entries = app(TransferConflictService::class)->ordered($transfer);
        $this->assertCount(205, $entries);
        $sentInvoice = Invoice::findOrFail($entries->last()->id);
        $sentInvoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);

        $summaryUrl = route('warehouses.transfer-conflicts', $transfer);
        $moreUrl = route('warehouses.transfer-conflicts.more', ['transfer' => $transfer, 'type' => 'invoices']);

        $summary = $this->get($summaryUrl)->assertOk();

        $pageOneEntries = $summary->viewData('invoices');
        $this->assertSame(205, $pageOneEntries->total());
        $this->assertCount(TransferConflictService::PREVIEW_PER_PAGE, $pageOneEntries);
        $this->assertFalse($pageOneEntries->pluck('id')->contains($sentInvoice->id));
        $this->assertSame([$sentInvoice->id], $summary->viewData('sent')->pluck('id')->all());
        $summary->assertSee('href="'.$moreUrl.'"', false)
            ->assertSee(__('Show All Invoices').' ('.localizeNumber(205).')')
            ->assertSee('<span class="badge badge-ghost">'.localizeNumber(205).'</span>', false)
            ->assertSee((string) $sentInvoice->number)
            ->assertSee('name="snapshot" value="'.$summary->viewData('snapshot').'"', false);
        $this->assertSame(
            TransferConflictService::PREVIEW_PER_PAGE,
            substr_count($summary->getContent(), 'href="'.url('/invoices/'))
        );

        $morePageOne = $this->get($moreUrl)->assertOk()
            ->assertSee('href="'.$summaryUrl.'"', false)
            ->assertSee(__('Back to All Conflicts'))
            ->assertSee('?page=2', false);
        $morePageOneIds = $morePageOne->viewData('entries')->pluck('id')->all();
        $this->assertCount(TransferConflictService::PREVIEW_PER_PAGE, $morePageOneIds);

        $morePageTwo = $this->get($moreUrl.'?page=2')->assertOk();
        $morePageTwoIds = $morePageTwo->viewData('entries')->pluck('id')->all();
        $this->assertCount(TransferConflictService::PREVIEW_PER_PAGE, $morePageTwoIds);
        $this->assertEmpty(array_intersect($morePageOneIds, $morePageTwoIds));

        $this->get(route('warehouses.transfer-conflicts.more', ['transfer' => $transfer, 'type' => 'transfers']))->assertOk();
        $this->get(route('warehouses.transfer-conflicts.more', ['transfer' => $transfer, 'type' => 'adjustments']))->assertOk();
        $this->get(route('warehouses.transfer-conflicts.more', ['transfer' => $transfer, 'type' => 'costs']))->assertOk();
        $this->get(route('warehouses.transfer-conflicts.more', ['transfer' => $transfer, 'type' => 'invalid']))->assertNotFound();

        $this->user->revokePermissionTo('warehouses.transfer-conflicts');
        $this->get($moreUrl)->assertForbidden();
    }

    public function test_transfer_conflicts_ordered_hydrates_each_same_day_sale_once_in_postorder(): void
    {
        $this->freezeTime();
        $this->createInvoice(InvoiceType::BUY, 100, $this->mainWarehouse, true);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 50);
        $this->travel(1)->seconds();

        $sales = [];
        for ($i = 0; $i < 5; $i++) {
            $sale = $this->createInvoice(InvoiceType::SELL, 1, $this->emptyWarehouse, false);
            $this->approve($sale);
            $this->assertTrue($sale->refresh()->status->isApproved());
            $sales[] = $sale;
        }
        $expectedOrder = array_reverse(array_map(fn (Invoice $sale) => $sale->id, $sales));

        $retrieved = 0;
        Event::listen('eloquent.retrieved: '.Invoice::class, function () use (&$retrieved): void {
            $retrieved++;
        });

        $entries = app(TransferConflictService::class)->ordered($transfer);
        $this->assertSame($expectedOrder, $entries->pluck('id')->all());
        $this->assertSame(5, $retrieved);

        $retrieved = 0;
        $lockedEntries = DB::transaction(fn () => app(TransferConflictService::class)->ordered($transfer, lock: true));
        $this->assertSame($expectedOrder, $lockedEntries->pluck('id')->all());
        $this->assertSame(5, $retrieved);
    }

    public function test_transfer_conflicts_paginate_transfers_and_costs_with_more_links(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(
            Permission::findOrCreate('warehouses.*'),
            Permission::findOrCreate('invoices.group-action'),
        );
        $this->createInvoice(InvoiceType::BUY, 100, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $root = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 50);
        $this->travel(1)->seconds();

        $laterBuy = $this->createInvoice(InvoiceType::BUY, 10, $this->emptyWarehouse, true);
        for ($i = 0; $i < 6; $i++) {
            $warehouse->transfer($this->product, $this->emptyWarehouse, $this->mainWarehouse, 1);
            $this->createAncillaryCost($laterBuy, true);
        }

        $summary = $this->get(route('warehouses.transfer-conflicts', $root))->assertOk();
        $this->assertSame(6, $summary->viewData('transfers')->total());
        $this->assertCount(5, $summary->viewData('transfers'));
        $this->assertSame(6, $summary->viewData('costs')->total());
        $this->assertCount(5, $summary->viewData('costs'));

        $transfersMore = route('warehouses.transfer-conflicts.more', ['transfer' => $root, 'type' => 'transfers']);
        $costsMore = route('warehouses.transfer-conflicts.more', ['transfer' => $root, 'type' => 'costs']);

        $summary->assertSee('href="'.$transfersMore.'"', false)
            ->assertSee(__('Show All Warehouse Transfers').' ('.localizeNumber(6).')')
            ->assertSee('href="'.$costsMore.'"', false)
            ->assertSee(__('Show All Ancillary Costs').' ('.localizeNumber(6).')');

        $this->assertCount(1, $this->get($transfersMore.'?page=2')->assertOk()->viewData('entries'));
        $this->assertCount(1, $this->get($costsMore.'?page=2')->assertOk()->viewData('entries'));
    }

    public function test_transfer_resolution_deactivates_dependent_purchase_invoice_and_its_ancillary_cost(): void
    {
        $this->freezeTime();
        $this->user->givePermissionTo(
            Permission::findOrCreate('warehouses.*'),
            Permission::findOrCreate('invoices.group-action'),
        );
        $earlierBuy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);
        $this->travel(1)->seconds();

        $laterBuy = $this->createInvoice(InvoiceType::BUY, 5, $this->emptyWarehouse, false);
        $laterBuy->items()->update(['unit_price' => 120, 'amount' => 600]);
        $laterBuy->update(['amount' => 600]);
        $this->approve($laterBuy);
        $cost = $this->createAncillaryCost($laterBuy, true);
        $laterSell = $this->createInvoice(InvoiceType::SELL, 2, $this->emptyWarehouse, false);
        $this->approve($laterSell);

        $preview = $this->get(route('warehouses.transfer-conflicts', $transfer))->assertOk()
            ->assertSee(route('invoices.show', $laterBuy))
            ->assertSee(route('invoices.ancillary-costs.show', [$laterBuy, $cost]))
            ->assertSee(route('invoices.show', $laterSell));

        $this->post(route('warehouses.transfer-resolve', $transfer), ['snapshot' => $preview->viewData('snapshot')])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('warehouses.transfer-history'));

        $this->assertModelMissing($transfer);
        $this->assertTrue($earlierBuy->refresh()->status->isApproved());
        $this->assertTrue($laterBuy->refresh()->status->isApprovedInactive());
        $this->assertNull($laterBuy->document_id);
        $this->assertTrue($cost->refresh()->status->isApprovedInactive());
        $this->assertNull($cost->document_id);
        $this->assertTrue($laterSell->refresh()->status->isApprovedInactive());
        $this->assertNull($laterSell->document_id);
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
    }

    public function test_transfer_resolution_preserves_earlier_ancillary_cost_after_document_metadata_update(): void
    {
        $this->user->givePermissionTo(
            Permission::findOrCreate('warehouses.*'),
            Permission::findOrCreate('invoices.group-action'),
        );
        $third = $this->warehouse('Third');
        $service = app(WarehouseService::class);

        $this->travelTo(now()->startOfDay()->addDays(1));
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $cost = $this->createAncillaryCost($buy, true);
        $this->assertTrue($cost->refresh()->status->isApproved());

        $this->travelTo(now()->startOfDay()->addDay());
        $root = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);

        $this->travelTo(now()->startOfDay()->addDay());
        $sale = $this->createInvoice(InvoiceType::SELL, 2, $this->emptyWarehouse, false);
        $this->approve($sale);

        $this->travelTo(now()->startOfDay()->addDay());
        $laterTransfer = $service->transfer($this->product, $this->emptyWarehouse, $third, 1);

        $this->travelTo(now()->startOfDay()->addDay());
        DB::table('documents')->where('id', $cost->document_id)->update(['updated_at' => now()]);

        // Standalone validation still blocks while the later sale is approved.
        $this->assertFalse(AncillaryCostService::getChangeStatusValidation($cost->refresh())['allowed']);

        $entries = app(TransferConflictService::class)->ordered($root);
        $this->assertTrue($entries->contains(fn ($entry) => $entry instanceof Invoice && $entry->is($sale)));
        $this->assertTrue($entries->contains(fn ($entry) => $entry instanceof WarehouseTransfer && $entry->is($laterTransfer)));
        $this->assertFalse($entries->contains(fn ($entry) => $entry instanceof AncillaryCost && $entry->is($cost)));

        $preview = $this->get(route('warehouses.transfer-conflicts', $root))->assertOk();
        $this->post(route('warehouses.transfer-resolve', $root), ['snapshot' => $preview->viewData('snapshot')])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('warehouses.transfer-history'));

        $this->assertModelMissing($root);
        $this->assertFalse($laterTransfer->refresh()->is_active);
        $this->assertTrue($sale->refresh()->status->isApprovedInactive());
        $this->assertTrue($cost->refresh()->status->isApproved());
        $this->assertNotNull($cost->document_id);
        $this->assertTrue($buy->refresh()->status->isApproved());
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertStock($third, 0);
        $this->assertEquals(110, $this->product->refresh()->average_cost);
    }

    public function test_transfer_resolution_handles_backdated_sale_and_transient_shortage_without_oversell(): void
    {
        $this->product->update(['oversell' => false]);
        $this->user->givePermissionTo(
            Permission::findOrCreate('warehouses.*'),
            Permission::findOrCreate('invoices.group-action'),
        );
        $service = app(WarehouseService::class);
        $day1 = now()->startOfDay()->toDateString();
        $day3 = now()->startOfDay()->addDays(2)->toDateString();
        $day5 = now()->startOfDay()->addDays(4)->toDateString();

        $this->travelTo(now()->startOfDay());
        $opening = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true, date: $day1);

        $this->travelTo(now()->startOfDay()->addDay());
        $root = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);

        $this->travelTo(now()->startOfDay()->addDays(2));
        $laterBuy = $this->createInvoice(InvoiceType::BUY, 10, $this->emptyWarehouse, false, date: $day5);
        $laterBuy->items()->update(['unit_price' => 120, 'amount' => 1200]);
        $laterBuy->update(['amount' => 1200]);
        $this->approve($laterBuy);

        $this->travelTo(now()->startOfDay()->addDays(3));
        // Simulate a legacy backdated sale posted against a later purchase.
        $backdatedSale = $this->createInvoice(InvoiceType::SELL, 12, $this->emptyWarehouse, false, date: $day5);
        $this->approve($backdatedSale);
        $backdatedSale->update(['date' => $day3]);

        // Removing the later buy first would drop emptyWarehouse from 3 to -7.
        $this->assertStock($this->emptyWarehouse, 3);

        $preview = $this->get(route('warehouses.transfer-conflicts', $root))->assertOk();
        $this->post(route('warehouses.transfer-resolve', $root), ['snapshot' => $preview->viewData('snapshot')])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('warehouses.transfer-history'));

        $this->assertModelMissing($root);
        $this->assertTrue($opening->refresh()->status->isApproved());
        $this->assertTrue($laterBuy->refresh()->status->isApprovedInactive());
        $this->assertNull($laterBuy->document_id);
        $this->assertTrue($backdatedSale->refresh()->status->isApprovedInactive());
        $this->assertNull($backdatedSale->document_id);
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
    }

    public function test_invoice_resolution_follows_inverted_ancillary_dates_with_a_funded_transfer(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $first = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $firstCost = $this->createAncillaryCost($first, true);
        $this->travel(1)->days();
        $second = $this->createInvoice(InvoiceType::BUY, 5, $this->mainWarehouse, true);
        $secondCost = $this->createAncillaryCost($second, true);
        $firstCost->update(['date' => now()->addDays(3)->toDateString()]);
        $this->travel(1)->days();
        $transfer = app(WarehouseService::class)->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);

        $this->get(route('invoices.conflicts', $second))->assertOk()
            ->assertSee(route('documents.show', $firstCost->document));
        app(GroupActionService::class)->inactivateDependentInvoices($second);

        $this->assertTrue($transfer->fresh()->is_active);
        $this->assertSame(InvoiceStatus::APPROVED, $first->fresh()->status);
        foreach ([$firstCost, $secondCost, $second] as $entry) {
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $entry->fresh()->status);
        }
        $this->assertEquals(100, $this->product->fresh()->average_cost);
    }

    public function test_transfer_resolution_handles_deadlock_between_ancillary_costs_with_inverted_dates(): void
    {
        $this->user->givePermissionTo(
            Permission::findOrCreate('warehouses.*'),
            Permission::findOrCreate('invoices.group-action'),
        );
        $service = app(WarehouseService::class);
        $day1 = now()->startOfDay()->toDateString();
        $day4 = now()->startOfDay()->addDays(3)->toDateString();
        $day5 = now()->startOfDay()->addDays(4)->toDateString();

        $this->travelTo(now()->startOfDay());
        $buyA = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true, date: $day1);
        $earlierPurchaseLaterCost = AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $buyA->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => $day1,
            'type' => 'Shipping',
            'amount' => 100,
            'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $this->product->id, 'amount' => 100]],
        ], true)['ancillaryCost'];
        $this->assertTrue($earlierPurchaseLaterCost->refresh()->status->isApproved());

        $this->travelTo(now()->startOfDay()->addDay());
        $root = $service->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 5);

        $this->travelTo(now()->startOfDay()->addDays(2));
        $laterBuy = $this->createInvoice(InvoiceType::BUY, 5, $this->emptyWarehouse, false, date: $day4);
        $laterBuy->items()->update(['unit_price' => 120, 'amount' => 600]);
        $laterBuy->update(['amount' => 600]);
        $this->approve($laterBuy);
        $laterCost = AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $laterBuy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => $day4,
            'type' => 'Shipping',
            'amount' => 50,
            'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $this->product->id, 'amount' => 50]],
        ], true)['ancillaryCost'];
        $this->assertTrue($laterCost->refresh()->status->isApproved());

        $this->travelTo(now()->startOfDay()->addDays(3));
        DB::table('ancillary_costs')->where('id', $earlierPurchaseLaterCost->id)->update(['date' => $day5]);

        // Confirm mutual standalone deadlock before resolution.
        $this->assertFalse(AncillaryCostService::getChangeStatusValidation($laterCost->refresh())['allowed']);
        $this->assertFalse(AncillaryCostService::getChangeStatusValidation($earlierPurchaseLaterCost->refresh())['allowed']);

        $preview = $this->get(route('warehouses.transfer-conflicts', $root))->assertOk();
        $this->post(route('warehouses.transfer-resolve', $root), ['snapshot' => $preview->viewData('snapshot')])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('warehouses.transfer-history'));

        $this->assertModelMissing($root);
        $this->assertTrue($buyA->refresh()->status->isApproved());
        $this->assertTrue($laterBuy->refresh()->status->isApprovedInactive());
        $this->assertTrue($laterCost->refresh()->status->isApprovedInactive());
        $this->assertTrue($earlierPurchaseLaterCost->refresh()->status->isApprovedInactive());
        $this->assertStock($this->mainWarehouse, 10);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertEquals(100, $this->product->refresh()->average_cost);
    }

    public function test_transfers_can_be_deleted_one_by_one_after_all_invoices_are_inactive(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('warehouses.*'));
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $warehouse = app(WarehouseService::class);
        $first = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 4);
        $second = $warehouse->transfer($this->product, $this->mainWarehouse, $this->emptyWarehouse, 3);

        $this->product->update(['oversell' => true]);
        try {
            app(InvoiceService::class)->changeInvoiceStatus($buy, 'approved_inactive');
            $this->fail('An invoice with later active transfers cannot be deactivated.');
        } catch (ValidationException $exception) {
            $this->assertContains(__('The invoice has subsequent warehouse transfers.'), $exception->errors()['invoice']);
        }
        // Recreate a legacy history left by deactivation before the chronology guard existed.
        $document = $buy->document;
        $buy->update(['status' => InvoiceStatus::APPROVED_INACTIVE, 'document_id' => null]);
        $document->delete();
        ProductService::recalculateQuantity($this->product, allowExistingTransferShortages: true);
        $this->product->update(['oversell' => false]);
        $this->assertStock($this->mainWarehouse, -7);
        $this->assertStock($this->emptyWarehouse, 7);

        $this->delete(route('warehouses.transfer-destroy', $second))->assertSessionHasNoErrors();
        $this->assertModelMissing($second);
        $this->assertModelExists($first);
        $this->assertStock($this->mainWarehouse, -4);
        $this->assertStock($this->emptyWarehouse, 4);

        $this->delete(route('warehouses.transfer-destroy', $first))->assertSessionHasNoErrors();
        $this->assertModelMissing($first);
        $this->assertStock($this->mainWarehouse, 0);
        $this->assertStock($this->emptyWarehouse, 0);
        $this->assertTrue($buy->refresh()->status->isApprovedInactive());
        $this->assertEquals(0, $this->product->fresh()->quantity);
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

    public function test_same_day_rebuild_uses_document_order_when_invoice_ids_differ(): void
    {
        $sell = $this->createInvoice(InvoiceType::SELL, 4, $this->mainWarehouse, false, date: now()->addDay()->toDateString());
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $this->approve($sell);
        $sell->refresh();
        $sell->updateQuietly(['date' => $buy->date]);

        $this->assertLessThan($buy->id, $sell->id);
        $this->assertLessThan($sell->document_id, $buy->document_id);

        $ambiguous = false;
        $this->assertEquals(6, ProductService::recalculateQuantity($this->product, ambiguous: $ambiguous));
        $this->assertTrue($ambiguous);
        $this->assertEquals(0, $buy->items()->sole()->quantity_at);
        $this->assertEquals(10, $sell->items()->sole()->quantity_at);
        $this->assertEquals(100, $this->product->fresh()->average_cost);
    }

    public function test_later_transfer_blocks_approval_and_financial_edit_but_allows_description_edit(): void
    {
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        $draft = $this->createInvoice(InvoiceType::BUY, 2, $this->mainWarehouse, false);
        app(WarehouseService::class)->transfer($this->product->fresh(), $this->mainWarehouse, $this->emptyWarehouse, 4, date: now()->addDay()->toDateString());

        $this->assertFalse(InvoiceService::getChangeStatusValidation($draft)->canProceed);
        try {
            (new InvoiceService)->changeInvoiceStatus($draft, 'approved');
            $this->fail('An earlier approval must be blocked by the later transfer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }
        $this->assertNull($draft->fresh()->document_id);
        $data = $this->invoiceData(InvoiceType::BUY, $this->mainWarehouse);
        $data['number'] = $buy->number;
        $data['document_number'] = $buy->document->number;
        $data['description'] = 'Updated notes';
        InvoiceService::updateInvoice($buy->id, $data, [$this->item(10)]);
        $this->assertSame('Updated notes', $buy->fresh()->description);

        try {
            InvoiceService::updateInvoice($buy->id, $data, [$this->item(10, 200)]);
            $this->fail('A financial edit must be blocked by the later transfer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }

        $this->assertEquals(100, $this->product->fresh()->average_cost);
        $this->assertStock($this->mainWarehouse, 6);
        $this->assertStock($this->emptyWarehouse, 4);
    }

    public function test_financial_edit_cannot_move_a_purchase_before_an_existing_transfer(): void
    {
        $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true);
        app(WarehouseService::class)->transfer($this->product->fresh(), $this->mainWarehouse, $this->emptyWarehouse, 4);
        $buy = $this->createInvoice(InvoiceType::BUY, 2, $this->mainWarehouse, true, date: now()->addDay()->toDateString());
        $data = $this->invoiceData(InvoiceType::BUY, $this->mainWarehouse, date: now()->subDay()->toDateString());
        $data['number'] = $buy->number;
        $data['document_number'] = $buy->document->number;

        try {
            InvoiceService::updateInvoice($buy->id, $data, [$this->item(2)]);
            $this->fail('A purchase cannot be moved before a subsequent transfer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
            $this->assertContains(__('The invoice has subsequent warehouse transfers.'), $exception->errors()['invoice']);
        }
        $this->assertEquals($buy->date, $buy->fresh()->date);
        $this->assertStock($this->mainWarehouse, 8);
        $this->assertStock($this->emptyWarehouse, 4);
    }

    public function test_transfer_posted_after_future_dated_purchase_blocks_reversal_and_financial_edit(): void
    {
        $this->product->update(['oversell' => true]);
        $at = now()->startOfDay()->addHours(12);
        $this->travelTo($at);
        $date = $at->copy()->addDay()->toDateString();
        $buy = $this->createInvoice(InvoiceType::BUY, 10, $this->mainWarehouse, true, date: $date);
        $documentId = $buy->document_id;

        $this->travelTo($at->copy()->addSecond());
        $transfer = app(WarehouseService::class)->transfer($this->product->fresh(), $this->mainWarehouse, $this->emptyWarehouse, 4, date: $date);
        // Older versions allowed transfers with an effective date before their supplying purchase.
        $transfer->update(['transferred_at' => $at->toDateString()]);

        $this->assertFalse(InvoiceService::getChangeStatusValidation($buy)->canProceed);
        try {
            (new InvoiceService)->changeInvoiceStatus($buy, 'unapproved');
            $this->fail('A purchase cannot be reversed after a transfer uses its stock.');
        } catch (ValidationException $exception) {
            $this->assertContains(__('The invoice has subsequent warehouse transfers.'), $exception->errors()['invoice']);
        }

        $data = $this->invoiceData(InvoiceType::BUY, $this->mainWarehouse, date: $date);
        $data['number'] = $buy->number;
        $data['document_number'] = $buy->document->number;
        try {
            InvoiceService::updateInvoice($buy->id, $data, [$this->item(2)]);
            $this->fail('A financial edit cannot remove stock already used by a transfer.');
        } catch (ValidationException $exception) {
            $this->assertContains(__('The invoice has subsequent warehouse transfers.'), $exception->errors()['invoice']);
        }

        $this->assertSame(InvoiceStatus::APPROVED, $buy->fresh()->status);
        $this->assertSame($documentId, $buy->fresh()->document_id);
        $this->assertDatabaseHas('documents', ['id' => $documentId]);
        $this->assertEquals(10, $this->product->fresh()->quantity);
        $this->assertEquals(100, $this->product->fresh()->average_cost);
        $this->assertStock($this->mainWarehouse, 6);
        $this->assertStock($this->emptyWarehouse, 4);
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

    public function test_web_store_rejects_duplicate_active_external_references(): void
    {
        $this->app->setLocale('en');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.store'));
        $payload = $this->formPayload(InvoiceType::BUY, 1, $this->mainWarehouse, false);
        $payload['external_reference_id'] = 'web:123';
        $this->post(route('invoices.store'), $payload)->assertSessionHasNoErrors();

        $duplicate = $this->formPayload(InvoiceType::BUY, 2, $this->mainWarehouse, false);
        $duplicate['external_reference_id'] = ' web:123 ';
        $this->post(route('invoices.store'), $duplicate)->assertSessionHasErrors('external_reference_id');
        $this->assertSame(1, Invoice::where('external_reference_id', 'web:123')->count());
    }

    public function test_web_draft_edit_cannot_change_external_reference(): void
    {
        $this->app->setLocale('en');
        foreach (['invoices.store', 'invoices.update'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $payload = $this->formPayload(InvoiceType::BUY, 1, $this->mainWarehouse, false);
        $payload['external_reference_id'] = 'web:123';
        $this->post(route('invoices.store'), $payload)->assertSessionHasNoErrors();

        $draft = $this->formPayload(InvoiceType::BUY, 2, $this->mainWarehouse, false);
        $draft['external_reference_id'] = 'web:456';
        $this->post(route('invoices.store'), $draft)->assertSessionHasNoErrors();
        $invoice = Invoice::where('external_reference_id', 'web:456')->sole();

        $draft['edit_version'] = InvoiceService::editVersion($invoice);
        $draft['invoice_id'] = $invoice->id;
        $draft['external_reference_id'] = 'web:123';
        $this->put(route('invoices.update', $invoice), $draft)->assertSessionHasErrors('external_reference_id');
        $this->assertSame('web:456', $invoice->fresh()->external_reference_id);
        $this->assertSame(1, Invoice::where('external_reference_id', 'web:123')->count());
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
                ->assertSee(__('Select Supplier'))
                ->assertDontSee('name="warehouse_id"', false);

            $payload = $this->formPayload($type, $buy ? 1 : 2, $this->mainWarehouse, true, $buy);
            if ($buy) {
                $payload['date'] = $buy->date->copy()->addDay()->toDateString();
            }
            unset($payload['warehouse_id']);
            $payload['transactions'][0]['item_id'] = 'service-'.$service->id;

            $this->post(route('invoices.store'), $payload)->assertSessionHasNoErrors();
            $invoice = Invoice::where('invoice_type', $type)->where('number', $payload['invoice_number'])->firstOrFail();
            $this->assertNull($invoice->warehouse_id);

            $editHtml = $this->get(route('invoices.edit', $invoice))->assertOk()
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
            $this->put(route('invoices.update', $invoice), ['edit_version' => InvoiceService::editVersion($invoice->fresh())] + $payload)->assertSessionHasNoErrors();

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
        $globalCost = $this->product->fresh()->average_cost;
        $globalQuantity = $this->product->fresh()->quantity;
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
        $this->assertSame($globalCost, $this->product->fresh()->average_cost);
        $this->assertSame($globalQuantity, $this->product->fresh()->quantity);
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
