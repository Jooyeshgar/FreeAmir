<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\MoadianHistory;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Services\GroupActionService;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

/**
 * Approved stock movements must follow effective date and invoice ID order.
 */
class BackdatedSellApprovalTest extends TestCase
{
    use InvoiceTestHelper, RefreshDatabase, SeederHelper;

    protected User $user;

    protected Customer $customer;

    protected int $fiscalYearId;

    protected int $nextInvoiceNumber = 7000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setLocale('en');
        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;
        config(['active-fiscal-year-id' => $this->fiscalYearId]);
        Cache::forever('active_fiscal_year_id', $this->fiscalYearId);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->fiscalYearId);
        $this->actingAs($this->user);
        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);
        ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $group = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->customer = Customer::factory()->withGroup($group)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    public function test_later_approved_sales_block_an_earlier_sale_until_reversed(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)], date: '2026-10-01');
        $earlier = $this->sell([$this->productItem($product, 1, 300)], approved: false, date: '2026-10-05')['invoice'];
        $later = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-10')['invoice'];
        $latest = $this->sell([$this->productItem($product, 2, 300)], date: '2026-10-12')['invoice'];

        $this->assertSnapshots($later, $latest, $product, 10, 9);

        $decision = InvoiceService::getChangeStatusValidation($this->findInvoice($earlier->id));
        $this->assertFalse($decision->canProceed);
        $this->assertThrows(fn () => $this->approveInvoice($earlier), ValidationException::class);
        $this->assertNull($earlier->fresh()->document_id);
        $this->assertSnapshots($later, $latest, $product, 10, 9);
        $this->assertEqualsWithDelta(7, $this->findProduct($product->id)->quantity, 0.001);

        $this->unapproveInvoice($latest);
        $this->unapproveInvoice($later);
        $this->approveInvoice($earlier);
        $this->approveInvoice($later);
        $this->approveInvoice($latest);

        $earlierItem = $this->findInvoiceItem($this->findInvoice($earlier->id), $product);
        $this->assertEqualsWithDelta(100, $earlierItem->cog_after, 0.001);
        $this->assertEqualsWithDelta(10, $earlierItem->quantity_at, 0.001);
        $this->assertSnapshots($later, $latest, $product, 9, 8);
        $this->assertEqualsWithDelta(6, $this->findProduct($product->id)->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $this->findProduct($product->id)->average_cost, 0.001);

        $decision = InvoiceService::getChangeStatusValidation($this->findInvoice($earlier->id));
        $this->assertFalse($decision->canProceed);
        $this->assertThrows(fn () => $this->unapproveInvoice($earlier), ValidationException::class);
        $this->assertEqualsWithDelta(6, $this->findProduct($product->id)->quantity, 0.001);

        $this->unapproveInvoice($latest);
        $this->unapproveInvoice($later);
        $this->unapproveInvoice($earlier);
        $this->approveInvoice($later);
        $this->approveInvoice($latest);

        $this->assertSnapshots($later, $latest, $product, 10, 9);
        $this->assertEqualsWithDelta(7, $this->findProduct($product->id)->quantity, 0.001);
    }

    public function test_later_approved_purchase_still_blocks_an_earlier_sale(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)], date: '2026-10-01');
        $earlier = $this->sell([$this->productItem($product, 1, 300)], approved: false, date: '2026-10-05')['invoice'];
        $this->buy([$this->productItem($product, 10, 200)], date: '2026-10-10');

        $decision = InvoiceService::getChangeStatusValidation($this->findInvoice($earlier->id));

        $this->assertFalse($decision->canProceed);
        $this->assertTrue($decision->messages->contains(fn ($m) => $m->text === __('invoices.status_change.blocked_by_subsequent')));
    }

    public function test_later_approved_sale_still_blocks_an_earlier_purchase(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)], date: '2026-10-01');
        $earlierBuy = $this->buy([$this->productItem($product, 10, 200)], approved: false, date: '2026-10-05')['invoice'];
        $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-10');

        $decision = InvoiceService::getChangeStatusValidation($this->findInvoice($earlierBuy->id));

        $this->assertFalse($decision->canProceed);
    }

    public function test_later_approved_sales_that_leave_too_little_stock_still_block_an_earlier_sale(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0, 'oversell' => false]);
        $this->buy([$this->productItem($product, 10, 100)], date: '2026-10-01');
        $earlier = $this->sell([$this->productItem($product, 3, 300)], approved: false, date: '2026-10-05')['invoice'];
        $this->sell([$this->productItem($product, 8, 300)], date: '2026-10-10');

        $decision = InvoiceService::getChangeStatusValidation($this->findInvoice($earlier->id));

        $this->assertFalse($decision->canProceed);
        $this->assertTrue($decision->messages->contains(fn ($m) => $m->text === __('insufficient_quantity_for_product')));
        $this->assertTrue($decision->messages->contains(fn ($m) => $m->text === __('invoices.status_change.blocked_by_subsequent')));
    }

    public function test_same_day_sales_must_be_posted_in_id_order(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)], date: '2026-10-01');
        $before = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-05')['invoice'];
        $target = $this->sell([$this->productItem($product, 2, 300)], approved: false, date: '2026-10-05')['invoice'];
        $after = $this->sell([$this->productItem($product, 3, 300)], date: '2026-10-05')['invoice'];

        $this->assertSnapshots($before, $after, $product, 10, 9);

        $this->assertThrows(fn () => $this->approveInvoice($target), ValidationException::class);
        $this->assertSnapshots($before, $after, $product, 10, 9);
        $this->unapproveInvoice($after);
        $this->approveInvoice($target);
        $this->approveInvoice($after);

        // The same-day sale with a lower id comes first and keeps its snapshot.
        $this->assertSnapshots($before, $after, $product, 10, 7);
        $this->assertEqualsWithDelta(9, $this->findInvoiceItem($this->findInvoice($target->id), $product)->quantity_at, 0.001);

        $this->assertThrows(fn () => $this->unapproveInvoice($target), ValidationException::class);
        $this->unapproveInvoice($after);
        $this->unapproveInvoice($target);
        $this->approveInvoice($after);

        $this->assertSnapshots($before, $after, $product, 10, 9);
    }

    public function test_snapshots_shift_outside_the_active_fiscal_year_context(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)], date: '2026-10-01');
        $earlier = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-05')['invoice'];
        $later = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-10')['invoice'];
        $latest = $this->sell([$this->productItem($product, 2, 300)], date: '2026-10-12')['invoice'];

        $this->assertSnapshots($later, $latest, $product, 9, 8);

        $otherYearId = FiscalYear::factory()->create(['year' => 1406])->id;
        config(['active-fiscal-year-id' => $otherYearId]);

        $shift = new \ReflectionMethod(InvoiceService::class, 'shiftLaterSellSnapshots');
        $shift->invoke(null, Invoice::withoutGlobalScopes()->with('items')->findOrFail($earlier->id), false);

        config(['active-fiscal-year-id' => $this->fiscalYearId]);
        $this->assertSnapshots($later, $latest, $product, 10, 9);
    }

    public function test_intermediate_sale_is_a_dependent_of_an_earlier_sale(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 20, 100)], date: '2026-10-01');
        $target = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-05')['invoice'];
        $intermediate = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-08')['invoice'];
        $laterBuy = $this->buy([$this->productItem($product, 5, 200)], date: '2026-10-10')['invoice'];
        $saleAfterBuy = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-12')['invoice'];
        MoadianHistory::create(['invoice_id' => $intermediate->id, 'data' => ['status' => 'success']]);

        $service = app(GroupActionService::class);
        $this->assertTrue($service->sentDependentInvoices($this->findInvoice($target->id))->contains('id', $intermediate->id));

        $service->inactivateDependentInvoices($this->findInvoice($target->id));

        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $this->findInvoice($intermediate->id)->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $this->findInvoice($target->id)->status);
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $this->findInvoice($laterBuy->id)->status);
        // A sale after the later purchase still depends on it and is caught through it.
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $this->findInvoice($saleAfterBuy->id)->status);
    }

    private function assertSnapshots(Invoice $later, Invoice $latest, Product $product, float $laterAt, float $latestAt): void
    {
        $this->assertEqualsWithDelta($laterAt, $this->findInvoiceItem($this->findInvoice($later->id), $product)->quantity_at, 0.001);
        $this->assertEqualsWithDelta($latestAt, $this->findInvoiceItem($this->findInvoice($latest->id), $product)->quantity_at, 0.001);
    }
}
