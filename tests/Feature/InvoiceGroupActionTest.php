<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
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
use App\Services\GroupActionService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Cookie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class InvoiceGroupActionTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    protected User $user;

    protected Customer $customer;

    protected int $fiscalYearId;

    protected int $nextInvoiceNumber = 2000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;

        Cache::forever('active_fiscal_year_id', $this->fiscalYearId);
        Cookie::queue('active-fiscal-year-id', (string) $this->fiscalYearId);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->fiscalYearId;

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);

        ProductGroup::factory()->withSubjects()->create(['name' => 'عمومی', 'vat' => 10, 'fiscal_year_id' => $this->fiscalYearId]);
        $customerGroup = CustomerGroup::factory()->withSubject()->create(['name' => 'عمومی', 'description' => 'گروه مشتریان عمومی', 'fiscal_year_id' => $this->fiscalYearId]);

        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    private function createProduct(array $overrides = []): Product
    {
        $group = ProductGroup::withoutGlobalScopes()->where('fiscal_year_id', $this->fiscalYearId)->firstOrFail();

        $warehouse = Warehouse::withoutGlobalScopes()->firstOrCreate(
            ['fiscal_year_id' => $this->fiscalYearId, 'code' => 'MAIN'],
            ['name' => 'انبار اصلی']
        );
        $product = Product::factory()->withGroup($group)->withSubjects()->create(array_merge([
            'fiscal_year_id' => $this->fiscalYearId,
        ], $overrides));
        WarehouseProductStock::firstOrCreate(
            ['warehouse_id' => $warehouse->id, 'product_id' => $product->id],
            ['quantity' => (float) $product->quantity, 'average_cost' => (float) $product->average_cost]
        );

        return $product;
    }

    private function createInvoice(
        InvoiceType $type,
        array $items,
        bool $approved = true,
        ?int $number = null,
        ?string $date = null,
        ?int $returnedInvoiceId = null
    ): array {
        $number ??= ++$this->nextInvoiceNumber;
        $productItem = collect($items)->firstWhere('itemable_type', 'product');
        $warehouseId = $productItem['warehouse_id'] ?? null;

        $result = InvoiceService::createInvoice(
            $this->user,
            [
                'title' => strtoupper($type->value).' Invoice',
                'date' => $date ?? now()->toDateString(),
                'invoice_type' => $type,
                'customer_id' => $this->customer->id,
                'warehouse_id' => $warehouseId,
                'document_number' => $number,
                'number' => $number,
                'returned_invoice_id' => $returnedInvoiceId,
            ],
            $items,
            $approved
        );

        $invoice = $this->findInvoice($result['invoice']->id);

        if ($approved && ! $invoice->status->isApproved()) {
            $this->changeInvoiceStatus($invoice, 'approved');
            $invoice = $this->findInvoice($invoice->id);
        }

        return [
            'document' => $result['document'],
            'invoice' => $invoice,
        ];
    }

    private function buy(array $items, bool $approved = true, ?int $number = null, ?string $date = null): array
    {
        return $this->createInvoice(InvoiceType::BUY, $items, $approved, $number, $date);
    }

    private function sell(array $items, bool $approved = true, ?int $number = null, ?string $date = null): array
    {
        return $this->createInvoice(InvoiceType::SELL, $items, $approved, $number, $date);
    }

    private function returnSell(array $items, int $returnedInvoiceId, bool $approved = true, ?int $number = null, ?string $date = null): array
    {
        return $this->createInvoice(InvoiceType::RETURN_SELL, $items, $approved, $number, $date, $returnedInvoiceId);
    }

    private function returnBuy(array $items, int $returnedInvoiceId, bool $approved = true, ?int $number = null, ?string $date = null): array
    {
        return $this->createInvoice(InvoiceType::RETURN_BUY, $items, $approved, $number, $date, $returnedInvoiceId);
    }

    private function productItem(Product $product, int $qty, float $unit): array
    {
        return [
            'itemable_type' => 'product',
            'itemable_id' => $product->id,
            'warehouse_id' => $product->warehouseStocks()->orderBy('warehouse_id')->value('warehouse_id'),
            'quantity' => $qty,
            'unit' => $unit,
            'discount' => 0,
            'vat' => 0,
        ];
    }

    protected function editInvoice(Invoice $invoice, array $newItems, bool $approved = true): array
    {
        $data = [
            'title' => $invoice->title,
            'date' => $invoice->date instanceof Carbon ? $invoice->date->toDateString() : (string) $invoice->date,
            'invoice_type' => $invoice->invoice_type,
            'customer_id' => $invoice->customer_id,
            'document_number' => $invoice->document?->number,
            'number' => $invoice->number,
            'returned_invoice_id' => $invoice->returned_invoice_id,
            'warehouse_id' => $invoice->warehouse_id,
        ];

        return $this->updateInvoice($invoice, $data, $newItems, $approved);
    }

    protected function updateInvoice(Invoice $invoice, array $data, array $items = [], bool $approved = false): array
    {
        return InvoiceService::updateInvoice($invoice->id, $data, $items, $approved);
    }

    protected function unapproveInvoice(Invoice $invoice): void
    {
        $invoice = $this->findInvoice($invoice->id);
        $svc = new InvoiceService;
        $svc->changeInvoiceStatus($invoice, 'unapproved');
        $invoice->refresh();
    }

    private function changeInvoiceStatus(Invoice $invoice, string $status): void
    {
        $invoice = $this->findInvoice($invoice->id);
        (new InvoiceService)->changeInvoiceStatus($invoice, $status);
    }

    private function findInvoice(int $invoiceId): Invoice
    {
        return Invoice::withoutGlobalScopes()->with('items')->findOrFail($invoiceId);
    }

    private function assertInvoiceStatus(int $invoiceId, InvoiceStatus $status): void
    {
        $this->assertSame($status, $this->findInvoice($invoiceId)->status);
    }

    public function test_group_action_and_approve_inactive_cover_return_invoices_and_approved_inactive_status(): void
    {
        $product = $this->createProduct(['quantity' => 500]);
        $baseDate = now()->startOfDay();

        $buyInv1 = $this->buy([$this->productItem($product, 100, 100)], true, 2101, $baseDate->toDateString())['invoice'];
        $buyInv2 = $this->buy([$this->productItem($product, 80, 100)], true, 2102, $baseDate->copy()->addDay()->toDateString())['invoice'];
        $sellInv = $this->sell([$this->productItem($product, 25, 120)], true, 2103, $baseDate->copy()->addDays(2)->toDateString())['invoice'];

        $returnBuyInv = $this->returnBuy([$this->productItem($product, 10, 100)], $buyInv2->id, true, 2104, $baseDate->copy()->addDays(3)->toDateString())['invoice'];
        $returnSellInv = $this->returnSell([$this->productItem($product, 5, 120)], $sellInv->id, true, 2105, $baseDate->copy()->addDays(4)->toDateString())['invoice'];

        $cashBook = Subject::withoutGlobalScopes()->findOrFail((int) config('amir.cash_book'));
        $cashSubjectId = (int) Subject::factory()->withParent($cashBook)->create(['name' => 'صندوق', 'fiscal_year_id' => $this->fiscalYearId])->id;
        $paymentDecision = app(PaymentService::class)->createPayment($this->user, $sellInv, [
            'amount' => (float) $sellInv->amount,
            'subject_id' => $cashSubjectId,
        ]);

        $this->assertFalse($paymentDecision->hasErrors());
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $sellInv->payments()->latest('id')->firstOrFail())->hasErrors());
        $this->assertInvoiceStatus($sellInv->id, InvoiceStatus::APPROVED);

        $payment = $sellInv->payments()->sole();
        $this->assertNotNull($payment->document_id);

        $this->withoutVite();
        $this->user->givePermissionTo([
            Permission::findOrCreate('invoices.conflicts'),
            Permission::findOrCreate('invoices.group-action'),
            Permission::findOrCreate('payments.store'),
            Permission::findOrCreate('payments.update'),
        ]);
        $this->get(route('invoices.conflicts', $buyInv2))->assertOk()
            ->assertSeeText(__('Resolve conflicts and deactivate invoice'));
        $this->post(route('invoices.group-action', $buyInv2))
            ->assertRedirect(route('invoices.show', [$buyInv2->invoice_type->valueName(), $buyInv2]))->assertSessionMissing('warning');

        $this->assertInvoiceStatus($buyInv1->id, InvoiceStatus::APPROVED);
        $this->assertInvoiceStatus($buyInv2->id, InvoiceStatus::APPROVED_INACTIVE);
        $this->assertInvoiceStatus($sellInv->id, InvoiceStatus::APPROVED_INACTIVE);
        $this->assertInvoiceStatus($returnBuyInv->id, InvoiceStatus::APPROVED_INACTIVE);
        $this->assertInvoiceStatus($returnSellInv->id, InvoiceStatus::APPROVED_INACTIVE);

        $this->assertSame(PaymentStatus::APPROVED, $payment->fresh()->status);
        $this->assertSame($payment->document_id, $payment->fresh()->document_id);
        $this->assertDatabaseHas('documents', ['id' => $payment->document_id]);

        $show = route('invoices.show', [$sellInv->invoice_type->valueName(), $sellInv]);
        $paymentData = ['amount' => 60, 'subject_id' => $cashSubjectId];
        $this->from($show)->put(route('payments.update', [$sellInv, $payment]), $paymentData)
            ->assertRedirect($show)->assertSessionHas('success')->assertSessionMissing('error');

        $updatedPayment = $payment->fresh();
        $this->assertSame('60.00', $updatedPayment->amount);
        $this->assertSame(PaymentStatus::APPROVED, $updatedPayment->status);
        $this->assertSame($payment->document_id, $updatedPayment->document_id);
        $transactions = $updatedPayment->document->transactions;
        $this->assertEquals(60, $transactions->where('subject_id', $this->customer->subject_id)->sum('value'));
        $this->assertEquals(-60, $transactions->where('subject_id', $cashSubjectId)->sum('value'));
        $this->assertEquals(0, $transactions->sum('value'));
        $this->assertInvoiceStatus($sellInv->id, InvoiceStatus::APPROVED_INACTIVE);

        $this->from($show)->post(route('payments.store', $sellInv), $paymentData)
            ->assertRedirect($show)->assertSessionHas('error', [__('The invoice must be approved before recording a payment.')]);
        $this->assertSame(1, $sellInv->payments()->count());

        app(GroupActionService::class)->approveInactiveInvoices();

        $this->assertInvoiceStatus($buyInv1->id, InvoiceStatus::APPROVED);
        $this->assertInvoiceStatus($buyInv2->id, InvoiceStatus::APPROVED);
        $this->assertInvoiceStatus($sellInv->id, InvoiceStatus::APPROVED);
        $this->assertInvoiceStatus($returnBuyInv->id, InvoiceStatus::APPROVED);
        $this->assertInvoiceStatus($returnSellInv->id, InvoiceStatus::APPROVED);
        $this->assertSame(PaymentStatus::APPROVED, $payment->fresh()->status);
        $this->assertSame($payment->document_id, $payment->fresh()->document_id);
    }

    public function test_approve_inactive_invoices_uses_date_then_id_when_same_day_numbers_are_reversed(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $date = now()->toDateString();
        $buy = $this->buy([$this->productItem($product, 20, 100)], true, 2000, now()->subDay()->toDateString())['invoice'];
        $firstSell = $this->sell([$this->productItem($product, 3, 150)], true, 1273, $date)['invoice'];
        $secondSell = $this->sell([$this->productItem($product, 2, 150)], true, 1272, $date)['invoice'];

        foreach ([$secondSell, $firstSell, $buy] as $invoice) {
            $this->unapproveInvoice($invoice);
            $invoice->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);
        }

        app(GroupActionService::class)->approveInactiveInvoices();

        foreach ([$buy, $firstSell, $secondSell] as $invoice) {
            $invoice->refresh();
            $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
            $this->assertNotNull($invoice->document_id);
            $this->assertEqualsWithDelta(0, $invoice->document->transactions()->sum('value'), 0.01);
        }

        $this->assertEqualsWithDelta(15, $product->fresh()->quantity, 0.01);
        $this->assertEqualsWithDelta(100, $product->fresh()->average_cost, 0.01);
        $this->assertEqualsWithDelta(20, $firstSell->items()->firstOrFail()->quantity_at, 0.01);
        $this->assertEqualsWithDelta(17, $secondSell->items()->firstOrFail()->quantity_at, 0.01);
    }

    public function test_inactivate_dependencies_uses_reverse_date_and_id_order_for_same_day_invoices(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $date = now()->toDateString();
        $firstBuy = $this->buy([$this->productItem($product, 10, 100)], true, 1273, $date)['invoice'];
        $secondBuy = $this->buy([$this->productItem($product, 10, 200)], true, 1271, $date)['invoice'];
        $thirdBuy = $this->buy([$this->productItem($product, 10, 300)], true, 1272, $date)['invoice'];

        $service = app(GroupActionService::class);
        $service->inactivateDependentInvoices($firstBuy);

        foreach ([$firstBuy, $secondBuy, $thirdBuy] as $invoice) {
            $this->assertInvoiceStatus($invoice->id, InvoiceStatus::APPROVED_INACTIVE);
            $this->assertNull($invoice->fresh()->document_id);
        }
        $this->assertEqualsWithDelta(0, $product->fresh()->quantity, 0.01);
        $this->assertEqualsWithDelta(0, $product->fresh()->average_cost, 0.01);

        $service->approveInactiveInvoices();

        foreach ([$firstBuy, $secondBuy, $thirdBuy] as $invoice) {
            $this->assertInvoiceStatus($invoice->id, InvoiceStatus::APPROVED);
        }
        $this->assertEqualsWithDelta(30, $product->fresh()->quantity, 0.01);
        $this->assertEqualsWithDelta(100, $firstBuy->items()->firstOrFail()->cog_after, 0.01);
        $this->assertEqualsWithDelta(150, $secondBuy->items()->firstOrFail()->cog_after, 0.01);
        $this->assertEqualsWithDelta(200, $thirdBuy->items()->firstOrFail()->cog_after, 0.01);
        $this->assertEqualsWithDelta(200, $product->fresh()->average_cost, 0.01);
    }

    public function test_single_status_changes_cover_pending_ready_rejected_approve_and_unapprove(): void
    {
        $product = $this->createProduct(['quantity' => 200]);

        $pendingBuy = $this->buy([$this->productItem($product, 20, 100)], false, 2201, now()->toDateString())['invoice'];
        $this->assertInvoiceStatus($pendingBuy->id, InvoiceStatus::PENDING);

        $this->changeInvoiceStatus($pendingBuy, 'approved');
        $this->assertInvoiceStatus($pendingBuy->id, InvoiceStatus::APPROVED);

        $this->changeInvoiceStatus($pendingBuy, 'unapproved');
        $this->assertInvoiceStatus($pendingBuy->id, InvoiceStatus::UNAPPROVED);

        $sellInvoice = $this->sell([$this->productItem($product, 5, 130)], false, 2202, now()->addDay()->toDateString())['invoice'];
        $this->assertInvoiceStatus($sellInvoice->id, InvoiceStatus::PRE_INVOICE);

        $this->changeInvoiceStatus($sellInvoice, 'ready_to_approve');
        $this->assertInvoiceStatus($sellInvoice->id, InvoiceStatus::READY_TO_APPROVE);

        $this->changeInvoiceStatus($sellInvoice, 'rejected');
        $this->assertInvoiceStatus($sellInvoice->id, InvoiceStatus::REJECTED);

        $this->changeInvoiceStatus($sellInvoice, 'approved');
        $this->assertInvoiceStatus($sellInvoice->id, InvoiceStatus::APPROVED);
    }

    public function test_single_status_changes_deactivate_to_approved_inactive_and_reactivate(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)], true, 2204)['invoice'];
        $approvedDocumentId = $invoice->document_id;

        $decision = InvoiceService::getChangeStatusDecision($invoice, 'approved_inactive');
        $this->assertFalse($decision->hasErrors(), $decision->toText());

        $service = new InvoiceService;
        $service->changeInvoiceStatus($invoice, 'approved_inactive');

        $this->assertInvoiceStatus($invoice->id, InvoiceStatus::APPROVED_INACTIVE);
        $this->assertNull($invoice->fresh()->document_id);
        $this->assertSame(0.0, (float) $product->fresh()->quantity);
        $this->assertDatabaseMissing('documents', ['id' => $approvedDocumentId]);

        $service->changeInvoiceStatus($invoice->fresh('items'), 'approved');

        $this->assertInvoiceStatus($invoice->id, InvoiceStatus::APPROVED);
        $this->assertNotNull($invoice->fresh()->document_id);
        $this->assertSame(20.0, (float) $product->fresh()->quantity);
    }

    public function test_invoice_approval_uses_the_customer_subject_relation_when_subject_id_is_missing(): void
    {
        $product = $this->createProduct(['quantity' => 200]);
        $customerSubject = $this->customer->subject;
        $this->customer->updateQuietly(['subject_id' => null]);

        $invoice = $this->buy(
            [$this->productItem($product, 20, 100)],
            false,
            2203,
            now()->toDateString()
        )['invoice'];

        $this->changeInvoiceStatus($invoice, 'approved');

        $invoice = $this->findInvoice($invoice->id);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertTrue($invoice->document->transactions->contains('subject_id', $customerSubject->id));
    }

    public function test_status_change_is_blocked_for_original_buy_when_posted_return_invoice_exists(): void
    {
        $product = $this->createProduct(['quantity' => 200]);
        $baseDate = now()->startOfDay();

        $buyInvoice = $this->buy([$this->productItem($product, 40, 100)], true, 2301, $baseDate->toDateString())['invoice'];

        $returnBuyInvoice = $this->returnBuy(
            [$this->productItem($product, 5, 100)],
            $buyInvoice->id,
            true,
            2302,
            $baseDate->copy()->addDay()->toDateString()
        )['invoice'];

        $decision = InvoiceService::getChangeStatusDecision($this->findInvoice($buyInvoice->id), 'unapproved');

        $this->assertTrue($decision->hasErrors());
        $this->assertFalse($decision->canProceed);
        $this->assertSame(
            __('invoices.status_change.blocked_by_return_invoice', ['invoice' => $returnBuyInvoice->number]),
            $decision->messages->first(fn ($m) => $m->type === 'error')?->text
        );
    }

    public function test_status_change_allows_original_buy_when_return_invoice_is_unapproved(): void
    {
        $product = $this->createProduct(['quantity' => 200]);
        $baseDate = now()->startOfDay();

        $buyInvoice = $this->buy([$this->productItem($product, 40, 100)], true, 2303, $baseDate->toDateString())['invoice'];
        $this->returnBuy(
            [$this->productItem($product, 5, 100)],
            $buyInvoice->id,
            false,
            2304,
            $baseDate->copy()->addDay()->toDateString()
        );

        $decision = InvoiceService::getChangeStatusDecision($this->findInvoice($buyInvoice->id), 'unapproved');

        $this->assertFalse($decision->hasErrors());
        $this->assertTrue($decision->canProceed);

        $this->changeInvoiceStatus($buyInvoice, 'unapproved');
        $this->assertInvoiceStatus($buyInvoice->id, InvoiceStatus::UNAPPROVED);
    }

    public function test_status_change_blocks_for_return_buy_when_original_invoice_date_is_later(): void
    {
        $product = $this->createProduct(['quantity' => 200]);
        $baseDate = now()->startOfDay();

        $buyInvoice = $this->buy(
            [$this->productItem($product, 40, 100)],
            true,
            2311,
            $baseDate->copy()->addDays(3)->toDateString()
        )['invoice'];

        $returnBuyInvoice = $this->returnBuy(
            [$this->productItem($product, 4, 100)],
            $buyInvoice->id,
            false,
            2312,
            $baseDate->copy()->addDay()->toDateString()
        )['invoice'];

        $decision = InvoiceService::getChangeStatusDecision($this->findInvoice($returnBuyInvoice->id), 'approved');

        $this->assertTrue($decision->hasErrors());
        $this->assertFalse($decision->canProceed);
        $this->assertSame(
            __('Original invoice (:invoice) date is after return invoice date. Return invoice cannot be before its original invoice.', ['invoice' => $buyInvoice->number]),
            $decision->messages->first(fn ($m) => $m->type === 'error')?->text
        );
    }
}
