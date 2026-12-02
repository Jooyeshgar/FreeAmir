<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

/**
 * A SELL does not change average cost, so later approved sales must not block
 * approving or unapproving an earlier sale; later cost-changing invoices still do.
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

    public function test_later_approved_sales_do_not_block_an_earlier_sale(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)], date: '2026-10-01');
        $earlier = $this->sell([$this->productItem($product, 1, 300)], approved: false, date: '2026-10-05')['invoice'];
        $later = $this->sell([$this->productItem($product, 1, 300)], date: '2026-10-10')['invoice'];
        $latest = $this->sell([$this->productItem($product, 2, 300)], date: '2026-10-12')['invoice'];

        $this->assertSnapshots($later, $latest, $product, 10, 9);

        $decision = InvoiceService::getChangeStatusValidation($this->findInvoice($earlier->id));
        $this->assertTrue($decision->canProceed, $decision->messages->pluck('text')->implode(' | '));

        $this->approveInvoice($earlier);

        $earlierItem = $this->findInvoiceItem($this->findInvoice($earlier->id), $product);
        $this->assertEqualsWithDelta(100, $earlierItem->cog_after, 0.001);
        $this->assertEqualsWithDelta(10, $earlierItem->quantity_at, 0.001);
        $this->assertSnapshots($later, $latest, $product, 9, 8);
        $this->assertEqualsWithDelta(6, $this->findProduct($product->id)->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $this->findProduct($product->id)->average_cost, 0.001);

        $decision = InvoiceService::getChangeStatusValidation($this->findInvoice($earlier->id));
        $this->assertTrue($decision->canProceed, $decision->messages->pluck('text')->implode(' | '));

        $this->unapproveInvoice($earlier);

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

    private function assertSnapshots(Invoice $later, Invoice $latest, Product $product, float $laterAt, float $latestAt): void
    {
        $this->assertEqualsWithDelta($laterAt, $this->findInvoiceItem($this->findInvoice($later->id), $product)->quantity_at, 0.001);
        $this->assertEqualsWithDelta($latestAt, $this->findInvoiceItem($this->findInvoice($latest->id), $product)->quantity_at, 0.001);
    }
}
