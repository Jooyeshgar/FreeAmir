<?php

// tests/Feature/ReturnInvoiceValidationTest.php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\ProductGroup;
use App\Models\User;
use App\Services\AncillaryCostService;
use App\Services\CostOfGoodsService;
use App\Services\InvoiceService;
use Cookie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class ReturnInvoiceValidationTest extends TestCase
{
    use InvoiceTestHelper, RefreshDatabase, SeederHelper;

    protected User $user;

    protected Customer $customer;

    protected int $fiscalYearId;

    protected int $nextInvoiceNumber = 6000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;

        Cache::forever('active_fiscal_year_id', $this->fiscalYearId);
        Cookie::queue('active-fiscal-year-id', (string) $this->fiscalYearId);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->fiscalYearId;

        $this->user = User::factory()->create();
        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'invoices.store']),
        ]);
        $this->actingAs($this->user);

        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);

        ProductGroup::factory()->withSubjects()->create(['name' => 'عمومی', 'vat' => 10, 'fiscal_year_id' => $this->fiscalYearId]);

        $customerGroup = CustomerGroup::factory()->withSubject()->create(['name' => 'عمومی', 'description' => 'گروه مشتریان عمومی', 'fiscal_year_id' => $this->fiscalYearId]);

        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    // -------------------------------------------------------------------------
    // RETURN BUY — quantity validation
    // -------------------------------------------------------------------------

    /**
     * برگشت از خرید نمی‌تواند بیشتر از مقدار فاکتور خرید اصلی باشد.
     */
    public function test_return_buy_cannot_exceed_original_buy_quantity(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 5, 100)], true, 6001, '2026-06-01')['invoice'];

        $this->expectException(\Exception::class);

        // تلاش برای برگشت ۶ عدد از خریدی که ۵ عدد بوده
        $this->returnBuy([$this->productItem($product, 6, 100)], $buy->id, true, 6002, '2026-06-02');
    }

    /**
     * برگشت از خرید در چند مرحله نباید از جمع مقدار اصلی تجاوز کند.
     */
    public function test_return_buy_cumulative_cannot_exceed_original_quantity(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 5, 100)], true, 6011, '2026-06-01')['invoice'];

        // برگشت ۳ عدد — باید موفق باشد
        $this->returnBuy([$this->productItem($product, 3, 100)], $buy->id, true, 6012, '2026-06-02');

        $this->expectException(\Exception::class);

        // برگشت ۳ عدد دیگر — جمعاً ۶ عدد، بیشتر از ۵ عدد اصلی
        $this->returnBuy([$this->productItem($product, 3, 100)], $buy->id, true, 6013, '2026-06-03');
    }

    /**
     * برگشت از خرید دقیقاً به اندازه مقدار اصلی باید موفق باشد.
     */
    public function test_return_buy_exact_original_quantity_is_allowed(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 5, 100)], true, 6021, '2026-06-01')['invoice'];

        $return = $this->returnBuy([$this->productItem($product, 5, 100)], $buy->id, true, 6022, '2026-06-02')['invoice'];

        //  توی انبار موجودی به مبلغ 100 نداریم چون به تعداد ۵ تا با ارزش ۱۰۰ برگشت از خرید دادیم.
        //  (۵ * ۱۰۰ - ۵ * ۱۰۰) / 0 = 0 تقسیم به صفر نداریم پس صفر در نظر میگیریم
        $product = $this->findProduct($product->id);

        $this->assertEquals(0, $product->quantity);
        $this->assertEqualsWithDelta(0, $product->average_cost, 0.0001);
    }

    // -------------------------------------------------------------------------
    // RETURN SELL — quantity validation
    // -------------------------------------------------------------------------

    /**
     * برگشت از فروش نمی‌تواند بیشتر از مقدار فاکتور فروش اصلی باشد.
     */
    public function test_return_sell_cannot_exceed_original_sell_quantity(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 6031, '2026-06-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 6032, '2026-06-02')['invoice'];

        $this->expectException(\Exception::class);

        // تلاش برای برگشت ۶ عدد از فروشی که ۵ عدد بوده
        $this->returnSell([$this->productItem($product, 6, 100)], $sell->id, true, 6033, '2026-06-03');
    }

    /**
     * برگشت از فروش در چند مرحله نباید از جمع مقدار اصلی تجاوز کند.
     */
    public function test_return_sell_cumulative_cannot_exceed_original_quantity(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 6041, '2026-06-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 6042, '2026-06-02')['invoice'];

        // برگشت ۳ عدد — باید موفق باشد
        $this->returnSell([$this->productItem($product, 3, 100)], $sell->id, true, 6043, '2026-06-03');

        $this->expectException(\Exception::class);

        // برگشت ۳ عدد دیگر — جمعاً ۶ عدد، بیشتر از ۵ عدد اصلی
        $this->returnSell([$this->productItem($product, 3, 100)], $sell->id, true, 6044, '2026-06-04');
    }

    /**
     * برگشت از فروش دقیقاً به اندازه مقدار اصلی باید موفق باشد.
     */
    public function test_return_sell_exact_original_quantity_is_allowed(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 6051, '2026-06-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 6052, '2026-06-02')['invoice'];

        $return = $this->returnSell([$this->productItem($product, 5, 100)], $sell->id, true, 6053, '2026-06-03')['invoice'];

        $product = $this->findProduct($product->id);

        // موجودی باید به ۱۰ برگردد
        $this->assertEquals(10, $product->quantity);
    }

    public function test_return_sell_creation_returns_pending_invoice_if_original_sale_is_deactivated_after_validation(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 6059, '2026-06-01');
        $sell = $this->sell([$this->productItem($product, 5, 180)], true, 6060, '2026-06-02')['invoice'];
        $deactivationWasScheduled = false;
        $originalSaleWasDeactivated = false;

        Invoice::retrieved(function (Invoice $invoice) use ($sell, &$deactivationWasScheduled, &$originalSaleWasDeactivated): void {
            if ($deactivationWasScheduled || ! $invoice->is($sell)) {
                return;
            }

            $deactivationWasScheduled = true;
            DB::connection()->beforeStartingTransaction(function () use ($sell, &$originalSaleWasDeactivated): void {
                if ($originalSaleWasDeactivated) {
                    return;
                }

                $originalSaleWasDeactivated = true;
                DB::table('invoices')->where('id', $sell->id)->update([
                    'status' => InvoiceStatus::APPROVED_INACTIVE->value,
                    'document_id' => null,
                ]);
            });
        });

        $result = InvoiceService::createInvoice(
            $this->user,
            [
                'title' => 'Return sell invoice',
                'date' => '2026-06-03',
                'invoice_type' => InvoiceType::RETURN_SELL,
                'customer_id' => $sell->customer_id,
                'warehouse_id' => $product->warehouseStocks()->firstOrFail()->warehouse_id,
                'document_number' => 6061,
                'number' => 6061,
                'returned_invoice_id' => $sell->id,
            ],
            [$this->productItem($product, 1, 180)],
            true,
        );

        $returnInvoice = $result['invoice']->fresh();

        $this->assertTrue($originalSaleWasDeactivated);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $sell->fresh()->status);
        $this->assertNull($sell->fresh()->document_id);
        $this->assertNull($result['document']);
        $this->assertSame(InvoiceStatus::PENDING, $returnInvoice->status);
        $this->assertNull($returnInvoice->document_id);
        $this->assertSame(1, Invoice::where('returned_invoice_id', $sell->id)->count());
    }

    public function test_return_sell_store_validation_blocks_full_invoice_return(): void
    {
        $productA = $this->createProduct(['name' => 'Product A']);
        $productB = $this->createProduct(['name' => 'Product B']);

        $this->buy([
            $this->productItem($productA, 10, 100),
            $this->productItem($productB, 10, 120),
        ], true, 6054, '2026-06-01');

        $sell = $this->sell([
            $this->productItem($productA, 3, 180),
            $this->productItem($productB, 2, 200),
        ], true, 6055, '2026-06-02')['invoice'];

        $response = $this->from(route('invoices.create', ['invoice_type' => 'return_sell']))
            ->post(route('invoices.store', ['invoice_type' => 'return_sell']), [
                'title' => 'Return sell invoice',
                'date' => convertToJalali('2026-06-03', true),
                'invoice_type' => InvoiceType::RETURN_SELL->valueName(),
                'customer_id' => $sell->customer_id,
                'returned_invoice_id' => $sell->id,
                'document_number' => 6056,
                'invoice_number' => 6056,
                'transactions' => [
                    [
                        'item_id' => 'product-'.$productA->id,
                        'quantity' => 3,
                        'unit' => 180,
                        'total' => 540,
                        'off' => 0,
                        'vat' => 0,
                    ],
                    [
                        'item_id' => 'product-'.$productB->id,
                        'quantity' => 2,
                        'unit' => 200,
                        'total' => 400,
                        'off' => 0,
                        'vat' => 0,
                    ],
                ],
            ]);

        $response->assertRedirect(route('invoices.create', ['invoice_type' => 'return_sell']));
        $response->assertSessionHasErrors(['transactions']);
        $response->assertSessionHasErrors([
            'transactions' => __('To return a sales invoice, reduce the quantity of at least one item or remove an item. Returning all items with their original quantities is equivalent to voiding the sales invoice, so you must void it.'),
        ]);
        $this->assertDatabaseMissing('invoices', [
            'invoice_type' => InvoiceType::RETURN_SELL->value,
            'returned_invoice_id' => $sell->id,
            'number' => 6056,
        ]);
    }

    public function test_last_years_return_invoices_do_not_require_a_linked_invoice(): void
    {
        $product = $this->createProduct();

        foreach ([
            [InvoiceType::RETURN_BUY, 6057],
            [InvoiceType::RETURN_SELL, 6058],
        ] as [$invoiceType, $number]) {
            $response = $this->from(route('invoices.create', ['invoice_type' => $invoiceType->valueName()]))
                ->post(route('invoices.store', ['invoice_type' => $invoiceType->valueName()]), [
                    'title' => 'Last years return invoice',
                    'date' => '1405/03/13',
                    'invoice_type' => $invoiceType->valueName(),
                    'customer_id' => $this->customer->id,
                    'warehouse_id' => $product->warehouseStocks()->orderBy('warehouse_id')->value('warehouse_id'),
                    'include_last_years_invoices' => '1',
                    'document_number' => $number,
                    'invoice_number' => $number,
                    'transactions' => [[
                        'item_id' => 'product-'.$product->id,
                        'quantity' => 1,
                        'unit' => 100,
                        'total' => 100,
                        'off' => 0,
                        'vat' => 0,
                    ]],
                ]);

            $response->assertSessionHasNoErrors();
            $this->assertDatabaseHas('invoices', [
                'invoice_type' => $invoiceType->value,
                'number' => $number,
                'returned_invoice_id' => null,
            ]);
        }
    }

    public function test_last_years_return_ignores_a_submitted_returned_invoice(): void
    {
        $product = $this->createProduct();
        $buy = $this->buy([$this->productItem($product, 5, 100)], true, 6059, '2026-06-01')['invoice'];

        $response = $this->from(route('invoices.create', ['invoice_type' => 'return_sell']))
            ->post(route('invoices.store', ['invoice_type' => 'return_sell']), [
                'title' => 'Last years return sell invoice',
                'date' => '1405/03/12',
                'invoice_type' => InvoiceType::RETURN_SELL->valueName(),
                'customer_id' => $this->customer->id,
                'warehouse_id' => $product->warehouseStocks()->orderBy('warehouse_id')->value('warehouse_id'),
                'include_last_years_invoices' => '1',
                'returned_invoice_id' => $buy->id,
                'document_number' => 6060,
                'invoice_number' => 6060,
                'transactions' => [[
                    'item_id' => 'product-'.$product->id,
                    'quantity' => 1,
                    'unit' => 100,
                    'total' => 100,
                    'off' => 0,
                    'vat' => 0,
                ]],
            ]);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('invoices', [
            'invoice_type' => InvoiceType::RETURN_SELL->value,
            'number' => 6060,
            'returned_invoice_id' => null,
        ]);
        $this->assertDatabaseHas('invoices', ['id' => $buy->id]);
        $this->assertDatabaseMissing('invoices', ['returned_invoice_id' => $buy->id]);
    }

    public function test_return_invoice_without_last_years_option_requires_a_linked_invoice(): void
    {
        $product = $this->createProduct();

        $response = $this->from(route('invoices.create', ['invoice_type' => 'return_buy']))
            ->post(route('invoices.store', ['invoice_type' => 'return_buy']), [
                'title' => 'Return buy invoice',
                'date' => '1405/03/13',
                'invoice_type' => InvoiceType::RETURN_BUY->valueName(),
                'customer_id' => $this->customer->id,
                'document_number' => 6061,
                'invoice_number' => 6061,
                'transactions' => [[
                    'item_id' => 'product-'.$product->id,
                    'quantity' => 1,
                    'unit' => 100,
                    'total' => 100,
                    'off' => 0,
                    'vat' => 0,
                ]],
            ]);

        $response->assertRedirect(route('invoices.create', ['invoice_type' => 'return_buy']));
        $response->assertSessionHasErrors('returned_invoice_id');
    }

    // -------------------------------------------------------------------------
    // RETURN BUY — COG و میانگین
    // -------------------------------------------------------------------------

    /**
     * برگشت از خرید باید cog_after برابر با cog_after فاکتور خرید اصلی داشته باشد
     * و میانگین موزون تغییر نکند.
     */
    public function test_return_buy_cog_after_equals_original_buy_cog_and_average_unchanged(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 10, 120)], true, 6061, '2026-06-01')['invoice'];
        $buyItem = $this->findInvoiceItem($buy, $product);

        $return = $this->returnBuy([$this->productItem($product, 4, 120)], $buy->id, true, 6062, '2026-06-02')['invoice'];

        $product = $this->findProduct($product->id);
        $returnItem = $this->findInvoiceItem($return, $product);

        $this->assertEquals(6, $product->quantity);
        // میانگین نباید تغییر کند
        $this->assertEqualsWithDelta(120, $product->average_cost, 0.0001);
        // cog_after برگشت باید برابر cog_after خرید اصلی باشد
        $this->assertEqualsWithDelta($buyItem->cog_after, $returnItem->cog_after, 0.0001);
    }

    /**
     * برگشت از خرید وقتی دو خرید با قیمت‌های مختلف داریم:
     * میانگین باید بازمحاسبه شود چون ترکیب موجودی تغییر کرده.
     */
    public function test_return_buy_after_two_purchases_recalculates_average(): void
    {
        $product = $this->createProduct();

        // خرید اول: ۱۰ عدد × ۱۰
        $buy1 = $this->buy([$this->productItem($product, 10, 100)], true, 6071, '2026-06-01')['invoice'];
        // خرید دوم: ۱۰ عدد × ۱۴۰
        $buy2 = $this->buy([$this->productItem($product, 10, 140)], true, 6072, '2026-06-02')['invoice'];

        $product = $this->findProduct($product->id);
        // میانگین = (10×100 + 10×140) / 20 = 120
        $this->assertEqualsWithDelta(120, $product->average_cost, 0.01);

        // برگشت ۵ عدد از خرید دوم (قیمت اصلی ۱۴۰)
        $buy2Item = $this->findInvoiceItem($buy2, $product);
        $return = $this->returnBuy([$this->productItem($product, 5, 140)], $buy2->id, true, 6073, '2026-06-03')['invoice'];

        $product = $this->findProduct($product->id);
        $returnItem = $this->findInvoiceItem($return, $product);

        // موجودی: ۱۵ عدد
        $this->assertEquals(15, $product->quantity);
        // میانگین جدید = (10×100 + 5×140) / 15 = 1700/15 ≈ 113.33
        $expectedAvg = (10 * 100 + 5 * 140) / 15;
        // cog_after برگشت از خرید با میانگین بازمحاسبه‌شده همگام می‌شود
        $this->assertEqualsWithDelta($expectedAvg, $returnItem->cog_after, 0.01);
        $this->assertEqualsWithDelta($expectedAvg, $product->average_cost, 0.01);
    }

    // -------------------------------------------------------------------------
    // RETURN BUY + هزینه جانبی
    // -------------------------------------------------------------------------

    /**
     * وقتی روی خرید هزینه جانبی زده شده، برگشت از خرید باید
     * با cog_after نهایی (شامل هزینه جانبی) محاسبه شود.
     */
    public function test_return_buy_after_ancillary_cost_uses_final_cog_after(): void
    {
        $product = $this->createProduct();

        // خرید: ۱۰ عدد × ۱۰۰ = ۱۰۰۰
        $buy = $this->buy([$this->productItem($product, 10, 100)], true, 6081, '2026-06-01')['invoice'];

        // هزینه جانبی ۲۰۰ تومان روی این خرید
        AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $buy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => '2026-06-02',
            'type' => 'Shipping',
            'amount' => 200,
            'vatPrice' => 0,
            'ancillaryCosts' => [
                ['product_id' => $product->id, 'amount' => 200],
            ],
        ], true);

        // میانگین بعد از هزینه جانبی = (1000 + 200) / 10 = 120
        $product = $this->findProduct($product->id);
        $this->assertEqualsWithDelta(120, $product->average_cost, 0.01);

        $buyItem = $this->findInvoiceItem($buy, $product);

        // برگشت ۳ عدد از این خرید
        $return = $this->returnBuy([$this->productItem($product, 3, 100)], $buy->id, true, 6082, '2026-06-03')['invoice'];

        $product = $this->findProduct($product->id);
        $returnItem = $this->findInvoiceItem($return, $product);

        $this->assertEquals(7, $product->quantity);
        // cog_after برگشت باید برابر cog_after خرید (که شامل هزینه جانبی شده) باشد
        $this->assertEqualsWithDelta($buyItem->cog_after, $returnItem->cog_after, 0.01);
        // میانگین نباید تغییر کند چون با همان cog_after خارج شده
        $this->assertEqualsWithDelta(120, $product->average_cost, 0.01);
    }

    /**
     * برگشت از خرید بعد از هزینه جانبی و سپس فروش:
     * ارزش موجودی باید با quantity × average_cost برابر باشد.
     */
    public function test_return_buy_with_ancillary_cost_inventory_value_stays_consistent(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 10, 100)], true, 6091, '2026-06-01')['invoice'];

        AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $buy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => '2026-06-02',
            'type' => 'Other',
            'amount' => 100,
            'vatPrice' => 0,
            'ancillaryCosts' => [
                ['product_id' => $product->id, 'amount' => 100],
            ],
        ], true);

        // میانگین = 110
        $this->sell([$this->productItem($product, 3, 200)], true, 6092, '2026-06-03');

        $this->returnBuy([$this->productItem($product, 2, 100)], $buy->id, true, 6093, '2026-06-04');

        $product = $this->findProduct($product->id);

        // موجودی: 10 - 3 - 2 = 5
        $this->assertEquals(5, $product->quantity);
        $this->assertEqualsWithDelta(5 * $product->average_cost, CostOfGoodsService::getInventoryValue($product), 0.01);
    }

    // -------------------------------------------------------------------------
    // RETURN SELL — COG و میانگین
    // -------------------------------------------------------------------------

    /**
     * برگشت از فروش باید cog_after برابر با cog_after فاکتور فروش اصلی داشته باشد
     * و میانگین موزون مثل یک ورودی جدید محاسبه شود.
     */
    public function test_return_sell_cog_after_equals_original_sell_cog_and_average_recalculated(): void
    {
        $product = $this->createProduct();

        $this->buy([$this->productItem($product, 10, 100)], true, 6101, '2026-06-01');
        $sell = $this->sell([$this->productItem($product, 4, 200)], true, 6102, '2026-06-02')['invoice'];
        $sellItem = $this->findInvoiceItem($sell, $product);

        // موجودی: ۶ عدد، میانگین: ۱۰۰
        $product = $this->findProduct($product->id);
        $this->assertEqualsWithDelta(100, $product->average_cost, 0.0001);

        // برگشت ۲ عدد از این فروش
        $return = $this->returnSell([$this->productItem($product, 2, 100)], $sell->id, true, 6103, '2026-06-03')['invoice'];

        $product = $this->findProduct($product->id);
        $returnItem = $this->findInvoiceItem($return, $product);

        $this->assertEquals(8, $product->quantity);
        // cog_after برگشت باید برابر cog_after فروش اصلی باشد
        $this->assertEqualsWithDelta($sellItem->cog_after, $returnItem->cog_after, 0.0001);
        // میانگین جدید = (6×100 + 2×100) / 8 = 100 (در این مثال تغییر نمی‌کند)
        $this->assertEqualsWithDelta(100, $product->average_cost, 0.0001);
    }

    /**
     * برگشت از فروش وقتی قیمت بازگشتی با میانگین فعلی فرق دارد،
     * میانگین باید تغییر کند.
     */
    public function test_return_sell_with_different_price_changes_average(): void
    {
        $product = $this->createProduct();

        // خرید اول: ۱۰ عدد × ۱۰۰
        $this->buy([$this->productItem($product, 10, 100)], true, 6111, '2026-06-01');
        // فروش: ۴ عدد
        $sell = $this->sell([$this->productItem($product, 4, 200)], true, 6112, '2026-06-02')['invoice'];
        $sellItem = $this->findInvoiceItem($sell, $product);

        // خرید دوم: ۵ عدد × ۱۵۰ → میانگین تغییر می‌کند
        $this->buy([$this->productItem($product, 5, 150)], true, 6113, '2026-06-03');

        $product = $this->findProduct($product->id);
        // موجودی: 6 + 5 = 11، میانگین = (6×100 + 5×150) / 11 ≈ 122.73
        $avgBeforeReturn = $product->average_cost;

        // برگشت ۲ عدد از فروش اولیه (cog_after فروش = ۱۰۰)
        $return = $this->returnSell([$this->productItem($product, 2, 100)], $sell->id, true, 6114, '2026-06-04')['invoice'];

        $product = $this->findProduct($product->id);
        $returnItem = $this->findInvoiceItem($return, $product);

        $this->assertEquals(13, $product->quantity);
        // cog_after برگشت = cog_after فروش اصلی
        $this->assertEqualsWithDelta($sellItem->cog_after, $returnItem->cog_after, 0.0001);
        // میانگین جدید = (11 × avgBeforeReturn + 2 × sellItem->cog_after) / 13
        $expectedAvg = (11 * $avgBeforeReturn + 2 * $sellItem->cog_after) / 13;
        $this->assertEqualsWithDelta($expectedAvg, $product->average_cost, 0.01);
    }

    // -------------------------------------------------------------------------
    // RETURN SELL + هزینه جانبی
    // -------------------------------------------------------------------------

    /**
     * وقتی روی خرید اصلی هزینه جانبی زده شده و بعد فروش و برگشت از فروش داریم،
     * cog_after برگشت از فروش باید برابر cog_after فروش اصلی باشد (که خودش از میانگین
     * شامل هزینه جانبی محاسبه شده).
     */
    public function test_return_sell_after_ancillary_cost_uses_sell_cog_after(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 10, 100)], true, 6121, '2026-06-01')['invoice'];

        // هزینه جانبی ۱۰۰ تومان → میانگین = 110
        AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $buy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => '2026-06-02',
            'type' => 'Shipping',
            'amount' => 100,
            'vatPrice' => 0,
            'ancillaryCosts' => [
                ['product_id' => $product->id, 'amount' => 100],
            ],
        ], true);

        // فروش: ۴ عدد با میانگین ۱۱۰
        $sell = $this->sell([$this->productItem($product, 4, 220)], true, 6122, '2026-06-03')['invoice'];
        $sellItem = $this->findInvoiceItem($sell, $product);

        // cog_after فروش باید ۱۱۰ باشد
        $this->assertEqualsWithDelta(110, $sellItem->cog_after, 0.01);

        // برگشت ۲ عدد از این فروش
        $return = $this->returnSell([$this->productItem($product, 2, 110)], $sell->id, true, 6123, '2026-06-04')['invoice'];

        $product = $this->findProduct($product->id);
        $returnItem = $this->findInvoiceItem($return, $product);

        $this->assertEquals(8, $product->quantity);
        // cog_after برگشت = cog_after فروش = 110
        $this->assertEqualsWithDelta($sellItem->cog_after, $returnItem->cog_after, 0.01);
        // میانگین = (6×110 + 2×110) / 8 = 110
        $this->assertEqualsWithDelta(110, $product->average_cost, 0.01);
    }

    /**
     * برگشت از فروش بعد از هزینه جانبی: ارزش موجودی باید consistent بماند.
     */
    public function test_return_sell_with_ancillary_cost_inventory_value_stays_consistent(): void
    {
        $product = $this->createProduct();

        $buy = $this->buy([$this->productItem($product, 10, 100)], true, 6131, '2026-06-01')['invoice'];

        AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $buy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => '2026-06-02',
            'type' => 'Other',
            'amount' => 150,
            'vatPrice' => 0,
            'ancillaryCosts' => [
                ['product_id' => $product->id, 'amount' => 150],
            ],
        ], true);

        // میانگین = 115
        $sell = $this->sell([$this->productItem($product, 5, 230)], true, 6132, '2026-06-03')['invoice'];

        $this->returnSell([$this->productItem($product, 3, 115)], $sell->id, true, 6133, '2026-06-04');

        $product = $this->findProduct($product->id);

        // موجودی: 10 - 5 + 3 = 8
        $this->assertEquals(8, $product->quantity);
        $this->assertEqualsWithDelta(8 * 115, CostOfGoodsService::getInventoryValue($product), 0.01);
    }

    // -------------------------------------------------------------------------
    // ترکیبی: برگشت از خرید + برگشت از فروش در یک سناریو
    // -------------------------------------------------------------------------

    /**
     * سناریوی ترکیبی کامل:
     * خرید → فروش → برگشت از فروش → خرید دوم → برگشت از خرید
     * بررسی صحت میانگین و cog_after در هر مرحله
     */
    public function test_combined_return_buy_and_return_sell_scenario(): void
    {
        $product = $this->createProduct();

        // مرحله ۱: خرید ۱۰ عدد × ۱۰۰
        $buy1 = $this->buy([$this->productItem($product, 10, 100)], true, 6141, '2026-06-01')['invoice'];

        $product = $this->findProduct($product->id);
        $this->assertEquals(10, $product->quantity);
        $this->assertEqualsWithDelta(100, $product->average_cost, 0.0001);

        // مرحله ۲: فروش ۴ عدد
        $sell = $this->sell([$this->productItem($product, 4, 200)], true, 6142, '2026-06-02')['invoice'];
        $sellItem = $this->findInvoiceItem($sell, $product);
        $this->assertEqualsWithDelta(100, $sellItem->cog_after, 0.0001);

        $product = $this->findProduct($product->id);
        $this->assertEquals(6, $product->quantity);

        // مرحله ۳: برگشت از فروش ۲ عدد
        $returnSell = $this->returnSell([$this->productItem($product, 2, 100)], $sell->id, true, 6143, '2026-06-03')['invoice'];
        $returnSellItem = $this->findInvoiceItem($returnSell, $product);

        $product = $this->findProduct($product->id);
        $this->assertEquals(8, $product->quantity);
        // cog_after برگشت از فروش = cog_after فروش اصلی
        $this->assertEqualsWithDelta($sellItem->cog_after, $returnSellItem->cog_after, 0.0001);
        // میانگین = (6×100 + 2×100) / 8 = 100
        $this->assertEqualsWithDelta(100, $product->average_cost, 0.0001);

        // مرحله ۴: خرید دوم ۶ عدد × ۱۴۰
        $buy2 = $this->buy([$this->productItem($product, 6, 140)], true, 6144, '2026-06-04')['invoice'];
        $buy2Item = $this->findInvoiceItem($buy2, $product);

        $product = $this->findProduct($product->id);
        $this->assertEquals(14, $product->quantity);
        // میانگین = (8×100 + 6×140) / 14 = (800 + 840) / 14 = 1640 / 14 ≈ 117.14
        $expectedAvgAfterBuy2 = (8 * 100 + 6 * 140) / 14;
        $this->assertEqualsWithDelta($expectedAvgAfterBuy2, $product->average_cost, 0.01);
        $this->assertEqualsWithDelta($expectedAvgAfterBuy2, $buy2Item->cog_after, 0.01);

        // مرحله ۵: برگشت از خرید دوم ۳ عدد
        $returnBuy = $this->returnBuy([$this->productItem($product, 3, 140)], $buy2->id, true, 6145, '2026-06-05')['invoice'];
        $returnBuyItem = $this->findInvoiceItem($returnBuy, $product);

        $product = $this->findProduct($product->id);
        $this->assertEquals(11, $product->quantity);
        // میانگین جدید = (8×100 + 3×140) / 11 = (800 + 420) / 11 = 1220 / 11 ≈ 110.91
        $expectedAvgAfterReturnBuy = (8 * 100 + 3 * 140) / 11;
        // cog_after برگشت از خرید با میانگین جدید همگام می‌شود
        $this->assertEqualsWithDelta($expectedAvgAfterReturnBuy, $returnBuyItem->cog_after, 0.01);
        $this->assertEqualsWithDelta($expectedAvgAfterReturnBuy, $product->average_cost, 0.01);

        // مرحله ۶: بررسی نهایی ارزش موجودی
        $this->assertEqualsWithDelta(11 * 110.91, CostOfGoodsService::getInventoryValue($product), 0.01);
    }
}
