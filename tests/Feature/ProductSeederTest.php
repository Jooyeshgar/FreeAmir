<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use Database\Seeders\DemoSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\WarehouseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Assert;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class ProductSeederTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private FiscalYear $fiscalYear;

    private User $user;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fiscalYear = FiscalYear::factory()->create();
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->importSubjects($this->fiscalYear->id);
        $this->importConfigs($this->fiscalYear->id);
        (new WarehouseSeeder)->run($this->fiscalYear->id);

        ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYear->id]);
        $this->warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
    }

    public function test_seeded_stock_is_recorded_on_approved_beginning_inventory_invoices(): void
    {
        (new ProductSeeder)->run();

        $products = Product::query()->get();
        $openingInvoices = Invoice::query()
            ->where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
            ->where('status', InvoiceStatus::APPROVED)
            ->with('items')
            ->get();

        $this->assertCount(3, $openingInvoices);
        $this->assertCount(10, $products);

        foreach ($products as $product) {
            $quantityFromInvoices = $openingInvoices
                ->flatMap(fn (Invoice $invoice) => $invoice->items)
                ->where('itemable_type', Product::class)
                ->where('itemable_id', $product->id)
                ->sum('quantity');

            $warehouseQuantity = (float) WarehouseProductStock::query()
                ->where('product_id', $product->id)
                ->sum('quantity');

            $this->assertSame(3_000.0, (float) $quantityFromInvoices);
            $this->assertSame(3_000.0, $warehouseQuantity);
            $this->assertSame(3_000.0, (float) $product->fresh()->quantity);
        }
    }

    public function test_invoice_factory_does_not_invent_stock_to_approve_a_sale(): void
    {
        $group = ProductGroup::query()->firstOrFail();
        $product = Product::factory()->withGroup($group)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'quantity' => 0,
        ]);
        WarehouseProductStock::create([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity' => 0,
            'average_cost' => 0,
        ]);

        $invoice = Invoice::factory()->approved()->create([
            'invoice_type' => InvoiceType::SELL,
            'warehouse_id' => $this->warehouse->id,
        ]);

        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->assertSame(0.0, (float) $product->fresh()->quantity);
        $this->assertSame(0.0, (float) WarehouseProductStock::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->value('quantity'));
    }

    public function test_seeding_again_uses_purchases_when_opening_invoices_already_exist(): void
    {
        (new ProductSeeder)->run();
        (new ProductSeeder)->run();

        $purchases = Invoice::query()->where('invoice_type', InvoiceType::BUY)
            ->where('status', InvoiceStatus::APPROVED)->with('items')->get();

        $this->assertCount(3, $purchases);
        $this->assertCount(20, Product::all());

        foreach (Product::all() as $product) {
            $this->assertEquals(3000, $product->quantity);
            $this->assertEquals(3000, $product->warehouseStocks()->sum('quantity'));
        }
    }

    public function test_demo_seeder_loads_accounting_configuration_before_product_seeder(): void
    {
        config(['amir' => []]);

        $seeder = new class extends DemoSeeder
        {
            public function call($class, $silent = false, array $parameters = [])
            {
                Assert::assertContains(ProductSeeder::class, $class);
                (new ProductSeeder)->run();

                return $this;
            }
        };

        $seeder->run($this->fiscalYear->id);

        $this->assertCount(3, Invoice::where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
            ->where('status', InvoiceStatus::APPROVED)->get());
        $this->assertSame([], config('amir'));
    }
}
