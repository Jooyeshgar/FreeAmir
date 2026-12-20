<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Company;
use App\Models\Config;
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class McpProductMovementsToolTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private FiscalYear $year;

    private string $token;

    private Product $product;

    private Customer $customer;

    private int $number = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $company = Company::factory()->create(['currency' => 'Toman']);
        $this->year = FiscalYear::factory()->for($company)->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->sync([$this->year->id]);
        foreach (['api.access', 'invoices.show'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->token = $this->user->createToken('Movements', ['invoices.show'])->plainTextToken;

        // Fixed "today" after the dates used by the stock-day assertions.
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(12, 0));

        config(['active-fiscal-year-id' => $this->year->id]);
        $group = ProductGroup::factory()->create(['fiscal_year_id' => $this->year->id]);
        $this->product = Product::factory()->create(['fiscal_year_id' => $this->year->id, 'group' => $group->id, 'code' => '5501', 'quantity' => 0]);
        $this->customer = Customer::create(['name' => 'Customer', 'fiscal_year_id' => $this->year->id]);
        config(['active-fiscal-year-id' => null]);
    }

    private function callTool(array $arguments, bool $expectError = false): array
    {
        $response = $this->withToken($this->token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_product_movements', 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertOk();
        $result = $response->json('result');
        self::assertSame($expectError, $result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $expectError ? ['error' => $result['content'][0]['text']] : json_decode($result['content'][0]['text'], true);
    }

    /** Gregorian dates inside 1405: 1405/01/01 = 2026-03-21, 1405/02/01 = 2026-04-21, 1405/03/01 = 2026-05-22. */
    private function invoice(string $date, InvoiceType $type, float $quantity, ?float $quantityAt, array $overrides = [], float $unitPrice = 1000, float $discount = 0): Invoice
    {
        config(['active-fiscal-year-id' => $this->year->id]);
        $invoice = Invoice::create($overrides + [
            'number' => $this->number++,
            'date' => $date,
            'invoice_type' => $type,
            'status' => InvoiceStatus::APPROVED,
            'customer_id' => $this->customer->id,
            'creator_id' => $this->user->id,
            'amount' => 0,
            'vat' => 0,
            'subtraction' => 0,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_id' => $this->product->id,
            'itemable_type' => Product::class,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'discount' => $discount,
            'vat' => 0,
            'amount' => $quantity * $unitPrice - $discount,
            'cog_after' => 900,
            'quantity_at' => $quantityAt ?? 0,
        ]);
        config(['active-fiscal-year-id' => null]);

        return $invoice;
    }

    public function test_lists_movements_with_stock_before_after_and_only_counted_statuses(): void
    {
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0, ['number' => '1000.25'], unitPrice: 800);
        $this->invoice('2026-03-28', InvoiceType::SELL, 4, 10, unitPrice: 1000, discount: 50);
        $this->invoice('2026-03-29', InvoiceType::SELL, 1, 6, ['status' => InvoiceStatus::PRE_INVOICE]);
        $this->invoice('2026-03-30', InvoiceType::SELL, 1, 6, ['status' => InvoiceStatus::REJECTED]);
        $this->invoice('2026-04-01', InvoiceType::SELL, 1, 6, ['status' => InvoiceStatus::APPROVED]);

        $data = $this->callTool(['product_id' => $this->product->id]);

        self::assertCount(3, $data['movements']);
        self::assertSame('Toman', $data['currency']);
        [$first, $second, $third] = $data['movements'];
        self::assertSame('2026-03-25', $first['date']);
        self::assertSame('1000.25', $first['invoice_number']);
        self::assertSame('1001.00', $second['invoice_number']);
        self::assertSame('buy', $first['type_code']);
        self::assertEquals([10.0, 800.0, 0.0, 8000.0, 0.0, 10.0, 900.0], [$first['quantity'], $first['unit_price'], $first['discount'], $first['amount'], $first['stock_before'], $first['stock_after'], $first['cog_after']]);
        self::assertSame('sell', $second['type_code']);
        self::assertEquals([4.0, 1000.0, 50.0, 3950.0, 10.0, 6.0], [$second['quantity'], $second['unit_price'], $second['discount'], $second['amount'], $second['stock_before'], $second['stock_after']]);
        self::assertEquals(5.0, $third['stock_after']);
        self::assertFalse($data['stock_reconstructed']);
        self::assertSame('zero_snapshot', $first['stock_source']);
        self::assertSame('recorded', $second['stock_source']);
        self::assertSame(['approved'], $data['filter_applied']['status_codes']);
    }

    public function test_looks_up_by_code_and_filters_types_and_range(): void
    {
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0);
        $this->invoice('2026-03-28', InvoiceType::SELL, 4, 10);
        $this->invoice('2026-04-25', InvoiceType::RETURN_SELL, 1, 6);

        $sellOnly = $this->callTool(['code' => '5501', 'types' => ['sell']]);
        self::assertSame(['sell'], array_column($sellOnly['movements'], 'type_code'));
        self::assertSame($this->product->id, $sellOnly['product']['id']);

        $range = $this->callTool(['code' => '5501', 'jalali_from' => '1405/02/01', 'jalali_to' => '1405/02/31']);
        self::assertSame(['return_sell'], array_column($range['movements'], 'type_code'));
        self::assertEquals(6.0, $range['movements'][0]['stock_before']);
        self::assertEquals(7.0, $range['movements'][0]['stock_after']);
        self::assertNull($range['movements'][0]['cog_after']);

        $month = $this->callTool(['code' => '5501', 'month' => 1]);
        self::assertSame(['buy', 'sell'], array_column($month['movements'], 'type_code'));

        $this->callTool(['code' => '9999'], true);
    }

    public function test_monthly_grouping_counts_days_in_stock_and_normalizes_sales(): void
    {
        // Farvardin 1405: 2026-03-21 .. 2026-04-20 (31 days). Stock 0 until the 25th, sold out on 2026-04-04.
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0);
        $this->invoice('2026-04-01', InvoiceType::SELL, 4, 10, unitPrice: 1000);
        $this->invoice('2026-04-04', InvoiceType::SELL, 6, 6, unitPrice: 1000);
        $this->invoice('2026-04-10', InvoiceType::RETURN_SELL, 1, 0, unitPrice: 1000);

        $data = $this->callTool(['product_id' => $this->product->id, 'group_by' => 'month']);
        $months = collect($data['monthly'])->keyBy('month_number');
        self::assertCount(12, $data['monthly']);

        $farvardin = $months[1];
        // In stock 03-25..04-04 (sell-out day counts) = 11 days, then 04-10..04-20 = 11 days.
        self::assertSame(31, $farvardin['days_counted']);
        self::assertSame(22, $farvardin['days_in_stock']);
        self::assertEquals(10.0, $farvardin['purchases_quantity']);
        self::assertEquals(10.0, $farvardin['sales_quantity']);
        self::assertEquals(1.0, $farvardin['sales_returns_quantity']);
        self::assertEquals(9.0, $farvardin['net_sales_quantity']);
        self::assertEquals(round(9 / 22, 4), $farvardin['sales_quantity_per_day_in_stock']);

        $ordibehesht = $months[2];
        self::assertSame(31, $ordibehesht['days_in_stock']); // 1 unit left through the rest of the year
        self::assertEquals(0.0, $ordibehesht['sales_quantity']);
        self::assertEquals(0.0, $ordibehesht['sales_quantity_per_day_in_stock']);
    }

    public function test_monthly_sales_rates_use_the_same_cutoff_as_stock_days(): void
    {
        $this->travelTo(now()->setDate(2026, 3, 26)->setTime(12, 0));
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0);
        $this->invoice('2026-03-26', InvoiceType::SELL, 4, 10);
        $this->invoice('2026-03-26', InvoiceType::RETURN_SELL, 1, 6);
        $this->invoice('2026-03-28', InvoiceType::SELL, 4, 7);
        $this->invoice('2026-03-29', InvoiceType::RETURN_SELL, 2, 3);

        $data = $this->callTool(['product_id' => $this->product->id, 'group_by' => 'month']);

        $month = $data['monthly'][0];
        self::assertSame(2, $month['days_in_stock']);
        self::assertEquals(8.0, $month['sales_quantity']);
        self::assertEquals(3.0, $month['sales_returns_quantity']);
        self::assertEquals(5.0, $month['net_sales_quantity']);
        self::assertEquals(1.5, $month['sales_quantity_per_day_in_stock']);
        self::assertEquals(1500.0, $month['sales_amount_per_day_in_stock']);
    }

    #[TestWith(['en', 'The date range must overlap the selected fiscal year.'])]
    #[TestWith(['fa', 'بازهٔ تاریخ باید با سال مالی انتخاب‌شده هم‌پوشانی داشته باشد.'])]
    public function test_custom_date_range_must_overlap_the_selected_fiscal_year(string $locale, string $message): void
    {
        Config::create(['key' => 'app_locale', 'value' => $locale, 'type' => 1, 'category' => 1, 'fiscal_year_id' => $this->year->id]);
        $arguments = ['product_id' => $this->product->id];

        foreach (['1404', '1406'] as $year) {
            $data = $this->callTool($arguments + [
                'jalali_from' => $year.'/01/01',
                'jalali_to' => $year.'/01/10',
            ], true);
            self::assertSame($message, $data['error']);
        }

        $data = $this->callTool($arguments + ['jalali_from' => '1404/12/01', 'jalali_to' => '1406/01/01']);
        $fiscalYearPeriod = $this->callTool($arguments)['period'];
        self::assertSame([
            'mode' => 'custom',
            'start_date' => $fiscalYearPeriod['start_date'],
            'end_date' => $fiscalYearPeriod['end_date'],
        ], $data['period']);
    }

    public function test_void_movements_show_the_original_invoice_and_preserve_stock_when_filtered(): void
    {
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0);
        $sale = $this->invoice('2026-03-26', InvoiceType::SELL, 4, 10, ['number' => '1050.25']);
        $void = $this->invoice('2026-03-27', InvoiceType::VOID, 4, 6, ['number' => '1051.00', 'returned_invoice_id' => $sale->id]);
        $this->invoice('2026-03-28', InvoiceType::VOID, 1, 10, ['status' => InvoiceStatus::PRE_INVOICE]);
        $this->invoice('2026-03-29', InvoiceType::SELL, 1, null);

        $all = $this->callTool(['product_id' => $this->product->id]);

        self::assertSame(['buy', 'sell', 'return_buy', 'return_sell', 'void', 'inventory_adjustment'], $all['filter_applied']['types']);
        self::assertSame(['buy', 'sell', 'void', 'sell'], array_column($all['movements'], 'type_code'));
        self::assertSame([10, 6, 10], array_column(array_slice($all['movements'], 1), 'stock_before'));
        self::assertSame([10, 6, 10, 9], array_column($all['movements'], 'stock_after'));
        $movement = $all['movements'][2];
        self::assertSame($void->id, $movement['invoice_id']);
        self::assertSame('1051.00', $movement['invoice_number']);
        self::assertSame('1050.25', $movement['returned_invoice_number']);
        self::assertSame('2026-03-27', $movement['date']);
        self::assertEquals(4.0, $movement['quantity']);
        self::assertEquals(4000.0, $movement['amount']);
        self::assertNull($movement['cog_after']);

        $voids = $this->callTool(['product_id' => $this->product->id, 'types' => ['void']]);
        self::assertSame([$movement], $voids['movements']);

        $sales = $this->callTool(['product_id' => $this->product->id, 'types' => ['sell']]);
        self::assertSame([$all['movements'][1], $all['movements'][3]], $sales['movements']);
    }

    #[TestWith(['en', 'Invalid Jalali date: 1405/07/31'])]
    #[TestWith(['fa', 'تاریخ شمسی نامعتبر است: 1405/07/31'])]
    public function test_invalid_jalali_date_is_localized(string $locale, string $message): void
    {
        Config::create(['key' => 'app_locale', 'value' => $locale, 'type' => 1, 'category' => 1, 'fiscal_year_id' => $this->year->id]);

        $data = $this->callTool([
            'product_id' => $this->product->id,
            'jalali_from' => '1405/07/31',
            'jalali_to' => '1405/08/01',
        ], true);

        self::assertSame($message, $data['error']);
    }

    public function test_approved_void_reverses_net_sales_on_its_own_date(): void
    {
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0);
        $this->invoice('2026-03-26', InvoiceType::SELL, 4, 10);
        $this->invoice('2026-03-27', InvoiceType::VOID, 4, 6);

        $data = $this->callTool(['product_id' => $this->product->id, 'types' => ['sell'], 'group_by' => 'month', 'month' => 1]);

        self::assertCount(1, $data['movements']);
        $month = $data['monthly'][0];
        self::assertEquals(4.0, $month['sales_quantity']);
        self::assertEquals(4.0, $month['sales_voids_quantity']);
        self::assertEquals(0.0, $month['net_sales_quantity']);
        self::assertEquals(0.0, $month['net_sales_amount']);
        self::assertEquals(0.0, $month['sales_quantity_per_day_in_stock']);
        self::assertEquals(0.0, $month['sales_amount_per_day_in_stock']);
    }

    public function test_net_sales_ignore_the_types_filter(): void
    {
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0);
        $this->invoice('2026-03-26', InvoiceType::SELL, 4, 10);
        $this->invoice('2026-03-27', InvoiceType::VOID, 1, 6);

        $data = $this->callTool(['product_id' => $this->product->id, 'types' => ['buy'], 'group_by' => 'month', 'month' => 1]);

        $month = $data['monthly'][0];
        self::assertEquals(0.0, $month['sales_quantity']);
        self::assertEquals(3.0, $month['net_sales_quantity']);
        self::assertEquals(3000.0, $month['net_sales_amount']);
        self::assertGreaterThan(0, $month['sales_quantity_per_day_in_stock']);
    }

    public function test_cross_month_void_is_deducted_in_the_month_of_the_void(): void
    {
        $this->invoice('2026-04-10', InvoiceType::BUY, 10, 0);
        $this->invoice('2026-04-15', InvoiceType::SELL, 4, 10);
        $this->invoice('2026-04-25', InvoiceType::VOID, 4, 6);

        $data = $this->callTool(['product_id' => $this->product->id, 'group_by' => 'month']);

        self::assertSame('void', $data['movements'][2]['type_code']);
        self::assertArrayHasKey('returned_invoice_number', $data['movements'][2]);
        self::assertNull($data['movements'][2]['returned_invoice_number']);
        $months = collect($data['monthly'])->keyBy('month_number');
        self::assertEquals(4.0, $months[1]['net_sales_quantity']);
        self::assertEquals(4000.0, $months[1]['net_sales_amount']);
        self::assertEquals(-4.0, $months[2]['net_sales_quantity']);
        self::assertEquals(-4000.0, $months[2]['net_sales_amount']);
    }

    public function test_month_without_stock_has_null_rate(): void
    {
        $data = $this->callTool(['product_id' => $this->product->id, 'group_by' => 'month', 'month' => 3]);

        self::assertCount(1, $data['monthly']);
        self::assertSame(0, $data['monthly'][0]['days_in_stock']);
        self::assertNull($data['monthly'][0]['sales_quantity_per_day_in_stock']);
    }

    public function test_same_day_purchase_and_sellout_count_as_one_stock_day(): void
    {
        $this->invoice('2026-04-01', InvoiceType::BUY, 4, 0);
        $this->invoice('2026-04-01', InvoiceType::SELL, 4, 4);

        $data = $this->callTool(['product_id' => $this->product->id, 'group_by' => 'month', 'month' => 1]);

        self::assertSame(1, $data['monthly'][0]['days_in_stock']);
        self::assertEquals(4.0, $data['monthly'][0]['sales_quantity_per_day_in_stock']);
    }

    public function test_fractional_sellout_clears_reconstructed_stock(): void
    {
        $this->invoice('2026-03-25', InvoiceType::BUY, 0.10, 0);
        $this->invoice('2026-03-26', InvoiceType::BUY, 0.20, 0.10);
        $this->invoice('2026-03-27', InvoiceType::SELL, 0.30, null);

        $data = $this->callTool(['product_id' => $this->product->id, 'group_by' => 'month', 'month' => 1]);

        self::assertEquals(0.0, $data['movements'][2]['stock_after']);
        self::assertSame('reconstructed', $data['movements'][2]['stock_source']);
        self::assertSame(3, $data['monthly'][0]['days_in_stock']);
        self::assertEquals(0.1, $data['monthly'][0]['sales_quantity_per_day_in_stock']);
    }

    public function test_historical_tehran_clock_change_counts_each_calendar_date_once(): void
    {
        $this->year->update(['year' => 1400]);
        $this->invoice('2021-09-21', InvoiceType::BUY, 4, 0);
        $this->invoice('2021-09-21', InvoiceType::SELL, 4, 4);

        $data = $this->callTool([
            'product_id' => $this->product->id,
            'group_by' => 'month',
            'jalali_from' => gregorian_to_jalali_date('2021-09-20', '/', '-'),
            'jalali_to' => gregorian_to_jalali_date('2021-09-25', '/', '-'),
        ]);

        self::assertSame([3, 3], array_column($data['monthly'], 'days_counted'));
        self::assertSame([1, 0], array_column($data['monthly'], 'days_in_stock'));
    }

    public function test_reconstructs_stock_when_quantity_at_is_empty(): void
    {
        $this->invoice('2026-03-25', InvoiceType::BUY, 10, null); // Legacy default with a zero running balance.
        $this->invoice('2026-03-28', InvoiceType::SELL, 4, null); // Legacy default with a positive running balance.
        $this->invoice('2026-04-02', InvoiceType::SELL, 2, null);

        $data = $this->callTool(['product_id' => $this->product->id]);

        self::assertTrue($data['stock_reconstructed']);
        self::assertSame('zero_snapshot', $data['movements'][0]['stock_source']);
        self::assertEquals(0.0, $data['movements'][0]['stock_before']);
        self::assertSame('reconstructed', $data['movements'][1]['stock_source']);
        self::assertEquals([10.0, 6.0], [$data['movements'][1]['stock_before'], $data['movements'][1]['stock_after']]);
        self::assertEquals([6.0, 4.0], [$data['movements'][2]['stock_before'], $data['movements'][2]['stock_after']]);
    }

    public function test_warehouse_filter_rebuilds_stock_per_warehouse_with_transfers(): void
    {
        config(['active-fiscal-year-id' => $this->year->id]);
        $main = Warehouse::create(['fiscal_year_id' => $this->year->id, 'name' => 'W'.++$this->number, 'code' => (string) $this->number]);
        $other = Warehouse::create(['fiscal_year_id' => $this->year->id, 'name' => 'W'.++$this->number, 'code' => (string) $this->number]);
        config(['active-fiscal-year-id' => null]);

        $this->invoice('2026-03-25', InvoiceType::BUY, 10, 0, ['warehouse_id' => $main->id]);
        $this->invoice('2026-03-26', InvoiceType::BUY, 5, 10, ['warehouse_id' => $other->id]);
        config(['active-fiscal-year-id' => $this->year->id]);
        WarehouseTransfer::create([
            'product_id' => $this->product->id, 'from_warehouse_id' => $main->id, 'to_warehouse_id' => $other->id,
            'quantity' => 3, 'unit_cost' => 800, 'transferred_at' => '2026-03-27',
        ]);
        config(['active-fiscal-year-id' => null]);
        $this->invoice('2026-03-28', InvoiceType::SELL, 2, 15, ['warehouse_id' => $main->id]);

        $all = $this->callTool(['product_id' => $this->product->id]);
        self::assertCount(3, $all['movements']);
        self::assertFalse($all['stock_reconstructed']);

        $filtered = $this->callTool(['product_id' => $this->product->id, 'warehouse_id' => $main->id]);
        self::assertSame($main->id, $filtered['warehouse_id']);
        self::assertCount(2, $filtered['movements']);
        self::assertTrue($filtered['stock_reconstructed']);
        $sell = $filtered['movements'][1];
        self::assertEquals([7.0, 5.0], [$sell['stock_before'], $sell['stock_after']]);

        $this->callTool(['product_id' => $this->product->id, 'warehouse_id' => 999999], true);
    }

    public function test_same_day_warehouse_events_use_posting_times_and_report_ties(): void
    {
        config(['active-fiscal-year-id' => $this->year->id]);
        $source = Warehouse::create(['name' => 'Source', 'code' => '01']);
        $destination = Warehouse::create(['name' => 'Destination', 'code' => '02']);
        $this->travelTo(now()->setDate(2026, 4, 1)->setTime(9, 0));
        $document = Document::factory()->create(['fiscal_year_id' => $this->year->id]);
        $this->invoice('2026-04-01', InvoiceType::BUY, 10, 0, ['warehouse_id' => $source->id, 'document_id' => $document->id]);

        config(['active-fiscal-year-id' => $this->year->id]);
        $this->travelTo(now()->setTime(10, 0));
        $transfer = WarehouseTransfer::create([
            'product_id' => $this->product->id, 'from_warehouse_id' => $source->id, 'to_warehouse_id' => $destination->id,
            'quantity' => 10, 'unit_cost' => 800, 'transferred_at' => '2026-04-01',
        ]);
        config(['active-fiscal-year-id' => null]);
        $this->invoice('2026-04-02', InvoiceType::BUY, 5, 10, ['warehouse_id' => $source->id]);
        $this->travelTo(now()->setDate(2026, 4, 3));

        $arguments = ['product_id' => $this->product->id, 'warehouse_id' => $source->id, 'group_by' => 'month', 'month' => 1];
        $data = $this->callTool($arguments);
        self::assertEquals([0, 10], [$data['movements'][0]['stock_before'], $data['movements'][0]['stock_after']]);
        self::assertSame(3, $data['monthly'][0]['days_in_stock']);

        $transfer->created_at = $document->created_at;
        $transfer->save();
        $data = $this->callTool($arguments);
        self::assertSame('ambiguous', $data['movements'][0]['stock_source']);
        self::assertNull($data['movements'][0]['stock_before']);
        self::assertNull($data['movements'][0]['stock_after']);
        self::assertEquals([0, 5], [$data['movements'][1]['stock_before'], $data['movements'][1]['stock_after']]);
        self::assertNull($data['monthly'][0]['days_in_stock']);
        self::assertNull($data['monthly'][0]['sales_quantity_per_day_in_stock']);
    }

    public function test_fractional_transfer_can_empty_a_warehouse(): void
    {
        config(['active-fiscal-year-id' => $this->year->id]);
        $source = Warehouse::create(['name' => 'Source', 'code' => '01']);
        $destination = Warehouse::create(['name' => 'Destination', 'code' => '02']);

        $this->invoice('2026-03-25', InvoiceType::BUY, 0.10, 0, ['warehouse_id' => $source->id]);
        $this->invoice('2026-03-25', InvoiceType::BUY, 0.20, 0.10, ['warehouse_id' => $destination->id]);
        config(['active-fiscal-year-id' => $this->year->id]);
        WarehouseTransfer::create([
            'product_id' => $this->product->id, 'from_warehouse_id' => $destination->id, 'to_warehouse_id' => $source->id,
            'quantity' => 0.20, 'unit_cost' => 800, 'transferred_at' => '2026-03-26',
        ]);
        WarehouseTransfer::create([
            'product_id' => $this->product->id, 'from_warehouse_id' => $source->id, 'to_warehouse_id' => $destination->id,
            'quantity' => 0.30, 'unit_cost' => 800, 'transferred_at' => '2026-03-27',
        ]);
        config(['active-fiscal-year-id' => null]);

        $data = $this->callTool([
            'product_id' => $this->product->id, 'warehouse_id' => $source->id, 'group_by' => 'month', 'month' => 1,
        ]);

        self::assertSame(3, $data['monthly'][0]['days_in_stock']);
    }

    public function test_tool_requires_invoices_show_permission(): void
    {
        $this->user->revokePermissionTo('invoices.show');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $tools = $this->withToken($this->token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools');
        self::assertNotContains('get_product_movements', array_column($tools, 'name'));

        $this->withToken($this->token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_product_movements', 'arguments' => ['product_id' => $this->product->id]],
        ])->assertStatus(400);
    }

    public function test_tool_is_listed_with_invoices_show(): void
    {
        $tools = $this->withToken($this->token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools');
        $toolsByName = array_column($tools, null, 'name');
        self::assertArrayHasKey('get_product_movements', $toolsByName);
        self::assertContains('void', $toolsByName['get_product_movements']['inputSchema']['properties']['types']['items']['enum']);
    }
}
