<?php

namespace Tests\Feature;

use App\Enums\InvoicePaymentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\MoadianHistory;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\Subject;
use App\Models\User;
use App\Services\AncillaryCostService;
use App\Services\GroupActionService;
use App\Services\InvoiceService;
use App\Services\MoadianService;
use App\Services\PaymentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class InvoiceActivationTest extends TestCase
{
    use InvoiceTestHelper, RefreshDatabase, SeederHelper;

    protected User $user;

    protected Customer $customer;

    protected int $fiscalYearId;

    protected int $nextInvoiceNumber = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->app->setLocale('en');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;
        config(['active-fiscal-year-id' => $this->fiscalYearId]);
        Cache::forever('active_fiscal_year_id', $this->fiscalYearId);
        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYearId]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->fiscalYearId);
        foreach (['invoices.show', 'invoices.change-status', 'invoices.approve', 'invoices.edit', 'invoices.update'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->actingAs($this->user);
        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);
        ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $group = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->customer = Customer::factory()->withGroup($group)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    public function test_delete_route_requires_matching_invoice_type_and_permission(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $sell = $this->sell([$this->productItem($product, 1, 150)], false)['invoice'];
        $buy = $this->buy([$this->productItem($product, 1, 150)], false)['invoice'];

        $this->delete("/invoices/sell/{$sell->id}")->assertForbidden();
        $this->assertModelExists($sell);

        $this->user->givePermissionTo(Permission::findOrCreate('invoices.destroy'));
        $this->delete("/invoices/{$sell->id}")->assertNotFound();
        $this->delete("/invoices/buy/{$sell->id}", ['confirm' => true])->assertNotFound();
        $this->delete("/invoices/invalid/{$sell->id}")->assertNotFound();
        $this->assertModelExists($sell);

        $this->delete("/invoices/sell/{$sell->id}")
            ->assertRedirect(route('invoices.index', ['invoice_type' => 'sell']));
        $this->assertModelMissing($sell);

        $this->user->revokePermissionTo('invoices.destroy');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $this->delete("/invoices/sell/{$buy->id}")->assertNotFound();
        $this->assertModelExists($buy);
        $this->delete("/invoices/buy/{$buy->id}")
            ->assertRedirect(route('invoices.index', ['invoice_type' => 'buy']));
        $this->assertModelMissing($buy);
    }

    public function test_detail_actions_round_trip_accounting_and_inventory_buy(): void
    {
        $this->detailActionsRoundTripAccountingAndInventory(InvoiceType::BUY);
    }

    public function test_detail_actions_round_trip_accounting_and_inventory_sell(): void
    {
        $this->detailActionsRoundTripAccountingAndInventory(InvoiceType::SELL);
    }

    public function test_detail_actions_round_trip_accounting_and_inventory_return_buy(): void
    {
        $this->detailActionsRoundTripAccountingAndInventory(InvoiceType::RETURN_BUY);
    }

    public function test_detail_actions_round_trip_accounting_and_inventory_return_sell(): void
    {
        $this->detailActionsRoundTripAccountingAndInventory(InvoiceType::RETURN_SELL);
    }

    public function test_typed_update_routes_accept_put_and_patch_with_existing_permissions(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $buy = $this->buy([$this->productItem($product, 1, 100)], false)['invoice'];
        $sell = $this->sell([$this->productItem($product, 1, 150)], false)['invoice'];

        foreach ([$buy, $sell] as $invoice) {
            $type = $invoice->invoice_type->valueName();
            $url = route('invoices.update', ['invoice_type' => $type, 'invoice' => $invoice]);
            $this->assertSame(url("/invoices/{$type}/{$invoice->id}"), $url);
            $this->get(route('invoices.edit', [$type, $invoice]))->assertOk()->assertSee('action="'.$url.'"', false);
            $payload = $this->moadianInvoiceUpdatePayload($invoice, $product, 1, 150);
            $payload['document_number'] = $invoice->number;
            $this->put($url, $payload)->assertSessionHas('success')->assertSessionHasNoErrors();
            $this->assertSame($payload['title'], $invoice->fresh()->title);
        }

        $this->user->revokePermissionTo('invoices.update');
        $url = route('invoices.update', ['invoice_type' => 'sell', 'invoice' => $sell]);
        $payload = $this->moadianInvoiceUpdatePayload($sell, $product, 1, 150);
        $payload['document_number'] = $sell->number;
        $payload['title'] = 'Patched sale';
        $this->patch($url, $payload)->assertForbidden();

        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $this->patch($url, $payload)->assertSessionHas('success')->assertSessionHasNoErrors();
        $this->assertSame('Patched sale', $sell->fresh()->title);
    }

    public function test_update_rejects_mismatched_unknown_and_legacy_urls(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)], false)['invoice'];
        $payload = $this->moadianInvoiceUpdatePayload($invoice, $product, 1, 150);
        $before = $invoice->getAttributes();

        foreach (['PUT', 'PATCH'] as $method) {
            $this->json($method, "/invoices/buy/{$invoice->id}", $payload)->assertNotFound();
            $this->json($method, "/invoices/unknown/{$invoice->id}", $payload)->assertNotFound();
            $this->json($method, "/invoices/{$invoice->id}", $payload)->assertNotFound();
        }

        $this->assertSame($before, $invoice->fresh()->getAttributes());
    }

    public function test_edit_routes_require_the_stored_invoice_type_and_edit_permission(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $openingItem = $this->productItem($product, 5, 100);
        $opening = InvoiceService::createInvoice($this->user, [
            'title' => 'Beginning inventory',
            'date' => now()->toDateString(),
            'invoice_type' => InvoiceType::BEGINNING_INVENTORY,
            'warehouse_id' => $openingItem['warehouse_id'],
            'number' => ++$this->nextInvoiceNumber,
        ], [$openingItem], false)['invoice'];
        $purchase = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $sale = $this->sell([$this->productItem($product, 5, 150)])['invoice'];
        $returnBuy = $this->returnBuy([$this->productItem($product, 2, 100)], $purchase->id)['invoice'];
        $returnSell = $this->returnSell([$this->productItem($product, 2, 150)], $sale->id)['invoice'];

        foreach (['buy' => $purchase, 'sell' => $sale, 'return_buy' => $returnBuy, 'return_sell' => $returnSell, 'beginning_inventory' => $opening] as $type => $invoice) {
            $url = "/invoices/{$type}/{$invoice->id}/edit";
            $this->assertSame(url($url), route('invoices.edit', [$type, $invoice]));
            $this->get($url)->assertOk()->assertViewIs('invoices.edit');
            foreach (array_diff(InvoiceType::valueNames(), [$type]) as $wrongType) {
                $this->get("/invoices/{$wrongType}/{$invoice->id}/edit")->assertNotFound();
            }
            $this->get("/invoices/invalid/{$invoice->id}/edit")->assertNotFound();
            $this->get("/invoices/{$invoice->id}/edit")->assertNotFound();
        }

        $this->user->revokePermissionTo('invoices.edit');
        $this->get("/invoices/sell/{$sale->id}/edit")->assertForbidden();
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $this->get("/invoices/sell/{$sale->id}/edit")->assertOk();
    }

    public function test_edit_is_blocked_for_invoices_sent_to_moadian(): void
    {
        $product = $this->createProduct(['quantity' => 10]);

        foreach (['SUCCESS', 'UNKNOWN'] as $status) {
            $invoice = $this->sell([$this->productItem($product, 1, 150)], false)['invoice'];
            MoadianHistory::create(['invoice_id' => $invoice->id, 'data' => ['status' => $status]]);
            $url = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);

            $this->from($url)->get(route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]))->assertRedirect($url)
                ->assertSessionHas('error', 'Editing is not allowed for invoices sent to Moadian.');
            $this->from($url)->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), [])->assertRedirect($url)
                ->assertSessionHas('error', 'Editing is not allowed for invoices sent to Moadian.');
        }
    }

    public function test_moadian_edit_permission_allows_successful_and_unknown_sales_without_invoice_edit_permissions(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $this->grantMoadianInvoiceEditPermission();
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.index'));
        $this->user->revokePermissionTo(['invoices.approve', 'invoices.change-status']);

        foreach (['SUCCESS', 'UNKNOWN'] as $status) {
            $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
            $invoice->moadianHistories()->create(['data' => ['status' => $status]]);

            $editUrl = route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]);
            $this->get($editUrl)->assertOk()
                ->assertSeeText('This invoice has already been sent to Moadian. Changes made here will be saved in FreeAmir only. The submitted version and Moadian history will not change.')
                ->assertSee('onsubmit="return confirm(this.dataset.moadianEditConfirmation)"', false)
                ->assertSee('Save these changes in FreeAmir only?', false);

            $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()->assertSee($editUrl, false);
            $this->get(route('invoices.index', ['invoice_type' => 'sell']))->assertOk()->assertSee($editUrl, false);
        }

        $invoice = Invoice::query()->where('invoice_type', InvoiceType::SELL)->latest('id')->firstOrFail();
        $this->post(route('invoices.change-status', [$invoice, 'unapproved']))->assertForbidden();
        $this->delete(route('invoices.destroy', [$invoice->invoice_type->valueName(), $invoice]))->assertForbidden();
    }

    public function test_moadian_edit_permission_rejects_failed_only_invoices_and_invoice_wildcards_but_allows_sent_void_invoices(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $invoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $showUrl = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);
        $editUrl = route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]);

        $this->user->revokePermissionTo(['invoices.edit', 'invoices.update', 'invoices.approve']);
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $this->from($showUrl)->get($editUrl)->assertRedirect($showUrl)
            ->assertSessionHas('error', 'Editing is not allowed for invoices sent to Moadian.');

        $this->user->revokePermissionTo('invoices.*');
        $this->user->givePermissionTo(Permission::findOrCreate('moadian.edit-sent-invoices'));
        $failedInvoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $failedInvoice->moadianHistories()->create(['data' => ['status' => 'FAILED']]);
        $this->get(route('invoices.edit', [$failedInvoice->invoice_type->valueName(), $failedInvoice]))->assertForbidden();

        $voided = (new InvoiceService)->voidInvoice(
            $this->sell([$this->productItem($product, 1, 150)])['invoice'],
            $this->user,
            now()->addDay()->toDateString(),
            ++$this->nextInvoiceNumber
        )['invoice'];
        $voided->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->get(route('invoices.edit', [$voided->invoice_type->valueName(), $voided]))->assertOk();
    }

    public function test_sent_invoice_edits_require_moadian_permission_and_failed_only_invoices_require_regular_permissions(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $invoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $showUrl = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);
        $editUrl = route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]);

        $this->user->revokePermissionTo(['invoices.edit', 'invoices.update', 'invoices.approve']);
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.*'));
        $this->from($showUrl)->get($editUrl)->assertRedirect($showUrl)
            ->assertSessionHas('error', 'Editing is not allowed for invoices sent to Moadian.');

        $this->user->revokePermissionTo('invoices.*');
        $this->user->givePermissionTo(Permission::findOrCreate('moadian.edit-sent-invoices'));
        $failedInvoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $failedInvoice->moadianHistories()->create(['data' => ['status' => 'FAILED']]);
        $this->get(route('invoices.edit', [$failedInvoice->invoice_type->valueName(), $failedInvoice]))->assertForbidden();

        $voided = (new InvoiceService)->voidInvoice(
            $this->sell([$this->productItem($product, 1, 150)])['invoice'],
            $this->user,
            now()->addDay()->toDateString(),
            ++$this->nextInvoiceNumber
        )['invoice'];
        $voided->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->get(route('invoices.edit', [$voided->invoice_type->valueName(), $voided]))->assertOk()->assertViewIs('invoices.edit-void');
    }

    public function test_moadian_edit_rebuilds_accounting_and_inventory_and_recalculates_payment_status_without_changing_history(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $invoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $invoice->moadianHistories()->create(['data' => ['status' => 'FAILED']]);

        $cashBook = Subject::withoutGlobalScopes()->findOrFail((int) config('amir.cash_book'));
        $cashSubject = Subject::factory()->withParent($cashBook)->create([
            'name' => 'صندوق',
            'fiscal_year_id' => $this->fiscalYearId,
        ]);
        $paymentDecision = app(PaymentService::class)->createPayment($this->user, $invoice, [
            'amount' => 150,
            'subject_id' => $cashSubject->id,
        ]);
        $this->assertFalse($paymentDecision->hasErrors(), $paymentDecision->toText());
        $payment = $invoice->payments()->sole();
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $payment)->hasErrors());
        $this->assertSame(InvoicePaymentStatus::PAID, app(PaymentService::class)->settlementStatus($invoice));

        $this->grantMoadianInvoiceEditPermission();
        $historyBefore = $invoice->moadianHistories()->orderBy('id')->get()->map(fn ($history) => [
            'id' => $history->id,
            'data' => $history->data,
        ])->all();
        $paymentBefore = $payment->fresh();
        $paymentDocumentId = $paymentBefore->document_id;
        $oldInvoiceDocumentId = $invoice->document_id;
        $disk = Storage::fake('public');
        $attachment = $invoice->document->documentFiles()->create([
            'user_id' => $this->user->id,
            'title' => 'Supporting evidence',
            'name' => 'receipt.txt',
            'path' => 'documents/'.$oldInvoiceDocumentId.'/receipt.txt',
        ]);
        $disk->put($attachment->path, 'Original accounting attachment');
        $originalTransactionIds = $invoice->document->transactions()->pluck('id');
        $payload = $this->moadianInvoiceUpdatePayload($invoice, $product, 2, 125);

        $otherCustomer = Customer::factory()->withGroup($this->customer->group)->withSubject()->create([
            'fiscal_year_id' => $this->fiscalYearId,
        ]);
        $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), array_replace($payload, ['customer_id' => $otherCustomer->id]))
            ->assertSessionHasErrors('customer_id');
        $this->assertSame($this->customer->id, $invoice->fresh()->customer_id);
        $this->assertSame($oldInvoiceDocumentId, $invoice->fresh()->document_id);
        $this->assertEqualsWithDelta(9, (float) $product->fresh()->quantity, 0.001);

        $excessStock = $this->moadianInvoiceUpdatePayload($invoice, $product, 11, 125);
        $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), $excessStock)
            ->assertSessionHasErrors('transactions.0.quantity');

        $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), $payload)->assertSessionHasNoErrors();

        $updated = $invoice->fresh(['document.transactions', 'items', 'payments', 'moadianHistories']);
        $paymentAfter = $updated->payments()->sole();
        $this->assertSame('Updated Moadian invoice', $updated->title);
        $this->assertSame(InvoiceStatus::APPROVED, $updated->status);
        $this->assertSame(InvoicePaymentStatus::PARTIALLY_PAID, app(PaymentService::class)->settlementStatus($updated));
        $this->assertEqualsWithDelta(250, (float) $updated->amount, 0.001);
        $this->assertEqualsWithDelta(8, (float) $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(8, (float) $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
        $this->assertSame($oldInvoiceDocumentId, $updated->document_id);
        $this->assertSame($attachment->id, $updated->document->documentFiles()->sole()->id);
        $this->assertSame('Original accounting attachment', $disk->get($attachment->path));
        $this->assertTrue($updated->document->transactions()->whereIn('id', $originalTransactionIds)->doesntExist());
        $this->assertEqualsWithDelta(0, (float) $updated->document->transactions()->sum('value'), 0.001);
        $this->assertSame($paymentBefore->id, $paymentAfter->id);
        $this->assertSame($paymentDocumentId, $paymentAfter->document_id);
        $this->assertEqualsWithDelta(150, app(PaymentService::class)->paidAmount($updated), 0.001);
        $this->assertSame($historyBefore, $updated->moadianHistories->sortBy('id')->values()->map(fn ($history) => [
            'id' => $history->id,
            'data' => $history->data,
        ])->all());
        $this->assertTrue($updated->isSentToMoadian());
    }

    public function test_moadian_edit_permission_can_update_a_sent_return_sell_invoice(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $original = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $return = $this->returnSell([$this->productItem($product, 1, 150)], $original->id)['invoice'];
        $return->moadianHistories()->create(['data' => ['status' => 'UNKNOWN']]);
        $this->grantMoadianInvoiceEditPermission();
        $payload = $this->moadianInvoiceUpdatePayload($return, $product, 1, 150);
        $payload['title'] = 'Updated return Moadian invoice';
        $payload['date'] = now()->addDay()->toDateString();

        $this->get(route('invoices.edit', [$return->invoice_type->valueName(), $return]))->assertOk();
        $this->put(route('invoices.update', ['invoice_type' => $return->invoice_type->valueName(), 'invoice' => $return]), $payload)->assertSessionHasNoErrors();

        $updated = $return->fresh(['document.transactions', 'moadianHistories']);
        $this->assertSame('Updated return Moadian invoice', $updated->title);
        $this->assertSame(InvoiceStatus::APPROVED, $updated->status);
        $this->assertEqualsWithDelta(9, (float) $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(0, (float) $updated->document->transactions()->sum('value'), 0.001);
        $this->assertCount(1, $updated->moadianHistories);
    }

    public function test_moadian_sale_edit_cannot_reduce_sale_below_total_posted_returns(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $sale = $this->sell([$this->productItem($product, 4, 150)])['invoice'];
        $firstReturn = $this->returnSell([$this->productItem($product, 2, 150)], $sale->id)['invoice'];
        $secondReturn = $this->returnSell([$this->productItem($product, 1, 150)], $sale->id)['invoice'];
        $sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->grantMoadianInvoiceEditPermission();
        $before = $this->accountingAndInventoryState();
        $updateUrl = route('invoices.update', ['invoice_type' => $sale->invoice_type->valueName(), 'invoice' => $sale]);

        $this->put($updateUrl, $this->moadianInvoiceUpdatePayload($sale, $product, 2, 150))
            ->assertSessionHasErrors('transactions');

        $this->assertSame($before, $this->accountingAndInventoryState());
        $this->assertEquals(4, $sale->items()->sole()->quantity);
        $this->assertSame(InvoiceStatus::APPROVED, $firstReturn->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $secondReturn->fresh()->status);

        $this->put($updateUrl, $this->moadianInvoiceUpdatePayload($sale, $product, 3, 150))
            ->assertSessionHas('success');
        $this->assertEquals(3, $sale->items()->sole()->quantity);
    }

    public function test_moadian_return_edit_applies_only_the_net_stock_change(): void
    {
        $product = $this->createProduct(['quantity' => 4, 'average_cost' => 80, 'oversell' => false]);
        $sale = $this->sell([$this->productItem($product, 4, 150)], date: now()->subDays(2)->toDateString())['invoice'];
        $return = $this->returnSell([$this->productItem($product, 2, 150)], $sale->id, date: now()->subDay()->toDateString())['invoice'];
        $this->sell([$this->productItem($product, 2, 150)]);
        $return->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->grantMoadianInvoiceEditPermission();
        $updateUrl = route('invoices.update', ['invoice_type' => $return->invoice_type->valueName(), 'invoice' => $return]);
        $quantityAt = $return->items()->sole()->quantity_at;
        $productCost = $product->fresh()->average_cost;
        $this->assertEquals(0, $product->fresh()->quantity);

        $this->put($updateUrl, $this->moadianInvoiceUpdatePayload($return, $product, 2, 150))
            ->assertSessionHas('success');
        $this->assertSame('Updated Moadian invoice', $return->fresh()->title);
        $this->assertEquals(0, $product->fresh()->quantity);
        $this->assertEquals(0, $product->warehouseStocks()->sole()->quantity);
        $this->assertSame($productCost, $product->fresh()->average_cost);
        $this->assertSame($quantityAt, $return->items()->sole()->quantity_at);

        $this->put($updateUrl, $this->moadianInvoiceUpdatePayload($return, $product, 3, 150))
            ->assertSessionHas('success');
        $this->assertEquals(1, $product->fresh()->quantity);
        $this->assertEquals(1, $product->warehouseStocks()->sole()->quantity);
        $this->assertEquals(0, $return->fresh()->document->transactions()->sum('value'));

        $this->put($updateUrl, $this->moadianInvoiceUpdatePayload($return, $product, 1, 150))
            ->assertSessionHasErrors('quantity');
        $this->assertEquals(3, $return->items()->sole()->quantity);
        $this->assertEquals(1, $product->fresh()->quantity);
        $this->assertEquals(1, $product->warehouseStocks()->sole()->quantity);
    }

    public function test_moadian_edit_only_user_returns_to_the_edit_page_after_saving(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $sale = $this->sell([$this->productItem($product, 3, 150)])['invoice'];
        $sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->user->syncPermissions([Permission::findOrCreate('moadian.edit-sent-invoices')]);

        $this->followingRedirects()
            ->put(route('invoices.update', ['invoice_type' => $sale->invoice_type->valueName(), 'invoice' => $sale]), $this->moadianInvoiceUpdatePayload($sale, $product, 2, 150))
            ->assertOk()
            ->assertSeeText('Invoice updated successfully.');

        $this->assertEquals(2, $sale->items()->sole()->quantity);
    }

    public function test_moadian_edit_permission_is_seeded_but_not_inherited_from_invoice_roles(): void
    {
        $permission = Permission::findByName('moadian.edit-sent-invoices', 'web');

        app(RolesAndPermissionsSeeder::class)->seedPermissionsAndRoles();

        $this->assertTrue(Role::findByName('Super-Admin', 'web')->hasPermissionTo($permission));

        foreach ([__('Admin'), __('Accountant'), __('Seller')] as $roleName) {
            $this->assertFalse(Role::findByName($roleName, 'web')->hasPermissionTo($permission));
        }
    }

    public function test_seller_role_can_manage_invoice_payments_without_listing_or_approving_them(): void
    {
        app(RolesAndPermissionsSeeder::class)->seedPermissionsAndRoles();
        $sellerRole = Role::findByName(__('Seller'), 'web');
        $this->user->assignRole($sellerRole);

        $seller = $this->user->fresh();
        foreach (['payments.store', 'payments.search-subjects', 'payments.store-cheque', 'payments.update', 'payments.destroy'] as $ability) {
            $this->assertTrue($seller->can($ability), $ability);
        }

        $this->assertFalse($seller->can('payments.index'));
        $this->assertFalse($seller->can('payments.change-status'));
    }

    public function test_change_status_is_blocked_for_invoices_sent_to_moadian(): void
    {
        $product = $this->createProduct(['quantity' => 10]);

        foreach (['SUCCESS', 'UNKNOWN'] as $status) {
            $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
            MoadianHistory::create(['invoice_id' => $invoice->id, 'data' => ['status' => $status]]);

            $this->post(route('invoices.change-status', [$invoice, 'unapproved']))->assertSessionHas('error');
            $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        }
    }

    public function test_edit_is_not_blocked_for_failed_moadian_history(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)], false)['invoice'];
        MoadianHistory::create(['invoice_id' => $invoice->id, 'data' => ['status' => 'FAILED']]);

        $this->get(route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]))->assertOk();
    }

    public function test_conflict_resolution_cannot_deactivate_a_sent_invoice_even_with_confirmation(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $invoice->moadianHistories()->create(['data' => ['status' => 'UNKNOWN']]);
        $this->user->givePermissionTo([Permission::findOrCreate('invoices.conflicts'), Permission::findOrCreate('invoices.group-action')]);
        $conflicts = route('invoices.conflicts', $invoice);
        $action = route('invoices.group-action', $invoice);

        $this->get($conflicts)->assertOk()->assertDontSee($action, false);
        $before = $this->accountingAndInventoryState();
        $this->post($action, ['confirm_moadian' => 1])->assertRedirect($conflicts)->assertSessionHas('error');
        $this->assertSame($before, $this->accountingAndInventoryState());
    }

    public function test_purchase_conflict_resolution_deactivates_a_dependent_sent_to_moadian(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];

        $this->assertCanResolveConflictsWithMoadianSubmission($invoice, $dependent, 'SUCCESS', [$invoice, $dependent]);
        $this->assertEqualsWithDelta(10, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_sale_conflict_resolution_deactivates_a_transitive_dependent_sent_to_moadian(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $laterPurchase = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];

        $this->assertCanResolveConflictsWithMoadianSubmission($invoice, $dependent, 'UNKNOWN', [$invoice, $laterPurchase, $dependent]);
        $this->assertEqualsWithDelta(10, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_conflict_resolution_reverses_a_linked_product_return_before_its_sent_sale(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $return = $this->returnSell([$this->productItem($product, 1, 150)], $dependent->id)['invoice'];

        $this->assertCanResolveConflictsWithMoadianSubmission($invoice, $dependent, 'SUCCESS', [$invoice, $dependent, $return]);
        $this->assertEqualsWithDelta(10, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_conflict_resolution_reverses_a_linked_void_before_its_sent_sale(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $void = (new InvoiceService)->voidInvoice(
            $dependent,
            $this->user,
            now()->addDay()->toDateString(),
            ++$this->nextInvoiceNumber
        )['invoice'];

        $this->assertCanResolveConflictsWithMoadianSubmission($invoice, $dependent, 'SUCCESS', [$invoice, $dependent, $void]);
        $this->assertEqualsWithDelta(10, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_conflict_resolution_leaves_a_linked_pending_return_untouched(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $return = $this->returnSell([$this->productItem($product, 1, 150)], $dependent->id, approved: false)['invoice'];

        $this->assertCanResolveConflictsWithMoadianSubmission($invoice, $dependent, 'SUCCESS', [$invoice, $dependent]);

        $return->refresh();
        $this->assertSame(InvoiceStatus::PENDING, $return->status);
        $this->assertSame($dependent->id, $return->returned_invoice_id);
        $this->assertNull($return->document_id);
        $this->assertEqualsWithDelta(10, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_sent_conflict_dependent_cannot_be_reversed_while_its_void_is_posted_outside_the_group(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $sale = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $service = new InvoiceService;
        $void = $service->voidInvoice($sale, $this->user, now()->addDay()->toDateString(), ++$this->nextInvoiceNumber)['invoice'];
        $sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $before = $this->accountingAndInventoryState();
        $message = __('invoices.status_change.blocked_by_return_invoice', ['invoice' => $void->fresh()->number]);

        $this->assertThrows(fn () => $service->unapproveConflictDependent($sale, []), ValidationException::class, $message);
        $this->assertSame($before, $this->accountingAndInventoryState());
    }

    public function test_conflict_resolution_leaves_a_linked_pending_void_untouched(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $void = $this->returnSell([$this->productItem($product, 2, 150)], $dependent->id, approved: false)['invoice'];
        $void->update(['invoice_type' => InvoiceType::VOID]);

        $this->assertCanResolveConflictsWithMoadianSubmission($invoice, $dependent, 'SUCCESS', [$invoice, $dependent]);

        $void->refresh();
        $this->assertSame(InvoiceStatus::PENDING, $void->status);
        $this->assertSame($dependent->id, $void->returned_invoice_id);
        $this->assertNull($void->document_id);
        $this->assertEqualsWithDelta(10, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_pending_return_cannot_be_approved_until_its_sent_sale_is_reactivated(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $return = $this->returnSell([$this->productItem($product, 1, 150)], $dependent->id, approved: false)['invoice'];
        $this->assertCanResolveConflictsWithMoadianSubmission($invoice, $dependent, 'SUCCESS', [$invoice, $dependent]);
        $before = $this->accountingAndInventoryState();
        $returnUrl = route('invoices.show', [$return->invoice_type->valueName(), $return]);
        $approveReturn = route('invoices.change-status', [$return, 'approved']);
        $message = 'The original sale invoice must be approved before approving its return.';

        $this->from($returnUrl)->post($approveReturn, ['confirm' => 1])
            ->assertRedirect($returnUrl)->assertSessionHas('error', $message);
        $this->assertThrows(fn () => (new InvoiceService)->changeInvoiceStatus($return, 'approved'), ValidationException::class, $message);
        $this->assertSame($before, $this->accountingAndInventoryState());

        $this->post(route('invoices.change-status', [$dependent, 'approved']), ['confirm' => 1])
            ->assertSessionHas('success', 'Invoice activated successfully.');
        $this->post($approveReturn, ['confirm' => 1])
            ->assertSessionHas('success', 'Invoice approved successfully.');
        $this->assertNotNull($dependent->fresh()->document_id);
        $this->assertSame(InvoiceStatus::APPROVED, $return->fresh()->status);
        $this->assertNotNull($return->fresh()->document_id);
        $this->assertEqualsWithDelta(9, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(9, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_approving_a_linked_return_locks_the_original_invoice_first(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $sale = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $return = $this->returnSell([$this->productItem($product, 1, 150)], $sale->id, approved: false)['invoice'];
        $invoiceLockOrder = [];
        $captureQueries = true;

        DB::listen(function (QueryExecuted $query) use (&$captureQueries, &$invoiceLockOrder): void {
            if (! $captureQueries || ! preg_match('/\bfrom\s+[`"]?invoices[`"]?/i', $query->sql)
                || ! preg_match('/\bwhere\s+(?:[`"]?invoices[`"]?\.)?[`"]?id[`"]?\s*=\s*\?/i', $query->sql)) {
                return;
            }

            $invoiceLockOrder[] = $query->bindings[0] ?? null;
        });

        (new InvoiceService)->changeInvoiceStatus($return, 'approved');
        $captureQueries = false;

        $this->assertSame([$sale->id, $return->id], array_slice($invoiceLockOrder, 0, 2));
        $this->assertSame(InvoiceStatus::APPROVED, $return->fresh()->status);
    }

    public function test_pending_void_approval_rechecks_the_sale_after_conflict_resolution(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($product, 10, 100)]);
        $purchase = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $sale = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $void = $this->returnSell([$this->productItem($product, 2, 150)], $sale->id, approved: false)['invoice'];
        $void->update(['invoice_type' => InvoiceType::VOID]);

        $groupAction = app(GroupActionService::class);
        $afterResolution = null;
        // Run conflict resolution after the controller's validation and before posting starts.
        $this->partialMock(InvoiceService::class)
            ->shouldReceive('changeInvoiceStatus')->once()
            ->withArgs(fn (Invoice $invoice, string $status) => $invoice->is($void) && $status === 'approved')
            ->andReturnUsing(function (Invoice $invoice, string $status) use ($groupAction, $purchase, &$afterResolution): void {
                $groupAction->inactivateDependentInvoices($purchase);
                $afterResolution = $this->accountingAndInventoryState();
                (new InvoiceService)->changeInvoiceStatus($invoice, $status);
            });

        $url = route('invoices.show', [$void->invoice_type->valueName(), $void]);
        $this->from($url)->post(route('invoices.change-status', [$void, 'approved']), ['confirm' => 1])
            ->assertRedirect($url)
            ->assertSessionHasErrors(['invoice' => 'Voided invoice is not approved']);

        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $sale->fresh()->status);
        $this->assertDatabaseMissing('documents', ['id' => $sale->document_id]);
        $this->assertSame(InvoiceStatus::PENDING, $void->fresh()->status);
        $this->assertNull($void->fresh()->document_id);
        $this->assertSame($afterResolution, $this->accountingAndInventoryState());
    }

    public function test_conflict_resolution_rolls_back_when_a_sent_dependent_has_a_linked_service_return(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $service = Service::factory()->withGroup()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $serviceItem = [
            'itemable_type' => 'service',
            'itemable_id' => $service->id,
            'quantity' => 1,
            'unit' => 150,
            'discount' => 0,
            'vat' => 0,
        ];
        $invoice = $this->buy([$this->productItem($product, 10, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150), $serviceItem])['invoice'];
        $return = $this->returnSell([$serviceItem], $dependent->id)['invoice'];
        // The group processes this sale before reaching the blocked dependent.
        $this->sell([$this->productItem($product, 1, 150)]);
        $history = $dependent->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $this->user->givePermissionTo([Permission::findOrCreate('invoices.conflicts'), Permission::findOrCreate('invoices.group-action')]);
        $conflicts = route('invoices.conflicts', $invoice);
        $message = __('invoices.status_change.blocked_by_return_invoice', ['invoice' => $return->number]);
        $before = $this->accountingAndInventoryState();

        $this->from($conflicts)->post(route('invoices.group-action', $invoice))
            ->assertRedirect($conflicts)
            ->assertSessionHasErrors(['invoice' => $message]);
        $this->get($conflicts)->assertOk()->assertSeeText($message);

        $this->assertSame($before, $this->accountingAndInventoryState());
        $this->assertSame($history->data, $dependent->moadianHistories()->sole()->data);
    }

    private function assertCanResolveConflictsWithMoadianSubmission(Invoice $invoice, Invoice $dependent, string $status, array $affected): void
    {
        $this->user->givePermissionTo([Permission::findOrCreate('invoices.conflicts'), Permission::findOrCreate('invoices.group-action')]);
        $dependent->update(['taxID' => 'sent-tax-id']);
        $history = $dependent->moadianHistories()->create(['data' => ['status' => $status, 'referenceNumber' => 'sent-reference']]);
        $conflicts = route('invoices.conflicts', $invoice);
        $action = route('invoices.group-action', $invoice);

        $this->get($conflicts)->assertOk()
            ->assertSee('action="'.$action.'"', false)
            ->assertSeeText('Dependent invoices sent to Moadian: '.$dependent->number)
            ->assertSeeText('Their submissions remain registered in Moadian after resolving conflicts in Amir.');

        $this->post($action)->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]));

        foreach ($affected as $affectedInvoice) {
            $this->assertNotNull($affectedInvoice->document_id);
            $this->assertDatabaseMissing('documents', ['id' => $affectedInvoice->document_id]);
            $this->assertDatabaseMissing('transactions', ['document_id' => $affectedInvoice->document_id]);
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $affectedInvoice->fresh()->status);
            $this->assertNull($affectedInvoice->fresh()->document_id);
        }
        $dependent->refresh();
        $this->assertSame('sent-tax-id', $dependent->taxID);
        $this->assertSame($history->data, $dependent->moadianHistories()->sole()->data);
    }

    public function test_resending_a_sent_invoice_to_moadian_is_rejected_with_a_message(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $invoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This invoice has already been sent to Moadian and cannot be sent again.');
        app(MoadianService::class)->sendInvoice($invoice->fresh());
    }

    public function test_pending_sent_invoices_can_be_approved_without_unlocking_other_workflow_actions(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $this->user->givePermissionTo([Permission::findOrCreate('invoices.destroy'), Permission::findOrCreate('invoices.index')]);

        foreach (['SUCCESS', 'UNKNOWN'] as $status) {
            $invoice = $this->sell([$this->productItem($product, 1, 150)], false)['invoice'];
            $invoice->update(['status' => InvoiceStatus::PRE_INVOICE, 'taxID' => 'tax-id']);
            $invoice->moadianHistories()->create(['data' => ['status' => $status, 'referenceNumber' => 'reference-'.$status]]);
            // A later status inquiry must not erase the earlier submission lock.
            $invoice->moadianHistories()->create(['data' => ['status' => 'FAILED']]);

            $approve = route('invoices.change-status', [$invoice, 'approved']);
            $edit = route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]);
            $issue = route('invoices.change-status', [$invoice, 'ready_to_approve']);
            $reject = route('invoices.change-status', [$invoice, 'rejected']);
            $delete = route('invoices.destroy', [$invoice->invoice_type->valueName(), $invoice]);
            $detail = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);
            $list = route('invoices.index', ['invoice_type' => 'sell']);

            foreach ([$detail, $list] as $page) {
                $response = $this->get($page)->assertOk()->assertSee($approve, false)
                    ->assertDontSee($edit, false)->assertDontSee($issue, false)->assertDontSee($reject, false);
                if ($page === $list) {
                    $response->assertDontSee('action="'.$delete.'"', false);
                }
            }

            $this->from($detail)->delete($delete)->assertSessionHas('error');
            $this->post($issue)->assertSessionHas('error');
            $this->post($reject)->assertSessionHas('error');
            $this->post($approve)->assertSessionHas('success');
            $invoice->refresh();
            $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
            $this->assertNotNull($invoice->document?->approved_at);
            $this->assertEquals(0, $invoice->document->transactions()->sum('value'));
            $this->assertSame('tax-id', $invoice->taxID);
            $this->assertSame('reference-'.$status, $invoice->moadianReferenceNumber());
            $this->assertCount(2, $invoice->moadianHistories);
        }

        $this->assertEquals(8, $product->fresh()->quantity);
    }

    public function test_conflict_resolution_needs_no_confirmation_without_moadian_history(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $this->user->givePermissionTo([Permission::findOrCreate('invoices.conflicts'), Permission::findOrCreate('invoices.group-action')]);

        $this->post(route('invoices.group-action', $invoice))->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]));
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
    }

    public function test_repeated_approval_does_not_create_a_second_invoice_document(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $documentId = $invoice->document_id;
        $quantityAfterFirstApproval = (float) $product->fresh()->quantity;
        (new InvoiceService)->changeInvoiceStatus($invoice->fresh(), 'approved');
        $invoice->refresh();

        $this->assertSame($documentId, $invoice->document_id);
        $this->assertSame($quantityAfterFirstApproval, (float) $product->fresh()->quantity);
        $this->assertSame(1, Document::where('documentable_type', Invoice::class)->where('documentable_id', $invoice->id)->count());
    }

    private function detailActionsRoundTripAccountingAndInventory(InvoiceType $type): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $purchase = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $invoice = match ($type) {
            InvoiceType::BUY => $purchase,
            InvoiceType::SELL => $this->sell([$this->productItem($product, 5, 150)])['invoice'],
            InvoiceType::RETURN_BUY => $this->returnBuy([$this->productItem($product, 5, 100)], $purchase->id)['invoice'],
            InvoiceType::RETURN_SELL => $this->returnSell([$this->productItem($product, 2, 150)], $this->sell([$this->productItem($product, 5, 150)])['invoice']->id)['invoice'],
        };
        $quantity = (float) $product->fresh()->quantity;
        $averageCost = (float) $product->fresh()->average_cost;
        $stock = $product->warehouseStocks()->firstOrFail();
        $cogAfter = (float) $invoice->items()->firstOrFail()->cog_after;
        $reversedQuantity = match ($type) {
            InvoiceType::BUY => 0,
            InvoiceType::SELL, InvoiceType::RETURN_BUY => 20,
            InvoiceType::RETURN_SELL => 15,
        };
        $oldDocumentId = $invoice->document_id;
        $url = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);
        $this->assertSame(url('/invoices/'.$type->valueName().'/'.$invoice->id), $url);
        $wrongType = $type === InvoiceType::SELL ? 'buy' : 'sell';
        $this->get('/invoices/'.$wrongType.'/'.$invoice->id)->assertNotFound();
        $this->get('/invoices/unknown/'.$invoice->id)->assertNotFound();
        $this->get('/invoices/'.$invoice->id)->assertNotFound();

        $deactivate = route('invoices.approve', $invoice);

        $unapprove = route('invoices.change-status', [$invoice, 'unapproved']);
        $this->get($url)->assertOk()
            ->assertSee($deactivate, false)->assertSeeText('Approve inactive')
            ->assertSee($unapprove, false)->assertSeeText('Unapprove');
        $this->from($url)->post($deactivate.'?confirm=1')->assertRedirect($url)->assertSessionHas('success', 'Invoice deactivated successfully.');
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->document_id);
        $this->assertDatabaseMissing('documents', ['id' => $oldDocumentId]);
        $this->assertDatabaseMissing('transactions', ['document_id' => $oldDocumentId]);
        $this->assertEqualsWithDelta($reversedQuantity, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta($reversedQuantity, $stock->fresh()->quantity, 0.001);

        $activate = route('invoices.change-status', [$invoice, 'approved']);
        $this->get($url)->assertOk()->assertSee($activate, false)->assertSeeText('Activate')->assertDontSee($deactivate, false)->assertDontSee($unapprove, false);
        $this->post($activate.'?confirm=1')->assertRedirect($url)->assertSessionHas('success', 'Invoice activated successfully.');
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertNotNull($invoice->document_id);
        $this->assertNotEquals($oldDocumentId, $invoice->document_id);
        $this->assertEqualsWithDelta(0, $invoice->document->transactions()->sum('value'), 0.01);
        $this->assertEqualsWithDelta($quantity, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta($averageCost, $product->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta($stock->quantity, $stock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta($cogAfter, $invoice->items()->firstOrFail()->cog_after, 0.001);
    }

    public function test_detail_reactivation_restores_settlement_status_without_payments(): void
    {
        $this->detailReactivationRestoresSettlementStatus(0, InvoicePaymentStatus::UNPAID);
    }

    public function test_detail_reactivation_restores_settlement_status_with_partial_payment(): void
    {
        $this->detailReactivationRestoresSettlementStatus(0.5, InvoicePaymentStatus::PARTIALLY_PAID);
    }

    public function test_detail_reactivation_restores_settlement_status_with_full_payment(): void
    {
        $this->detailReactivationRestoresSettlementStatus(1, InvoicePaymentStatus::PAID);
    }

    private function detailReactivationRestoresSettlementStatus(float $paidFraction, InvoicePaymentStatus $expectedStatus): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $payment = null;
        $oldPaymentDocumentId = null;

        if ($paidFraction > 0) {
            $cashBook = Subject::withoutGlobalScopes()->findOrFail((int) config('amir.cash_book'));
            $cashSubject = Subject::factory()->withParent($cashBook)->create([
                'name' => 'صندوق',
                'fiscal_year_id' => $this->fiscalYearId,
            ]);
            $decision = app(PaymentService::class)->createPayment($this->user, $invoice, [
                'amount' => (float) $invoice->amount * $paidFraction,
                'subject_id' => $cashSubject->id,
            ]);
            $this->assertFalse($decision->hasErrors(), $decision->toText());
            $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $invoice->payments()->latest('id')->firstOrFail())->hasErrors());
            $payment = $invoice->payments()->sole();
            $oldPaymentDocumentId = $payment->fresh()->document_id;
            $this->assertNotNull($oldPaymentDocumentId);
        }
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame($expectedStatus, app(PaymentService::class)->settlementStatus($invoice));
        $quantity = (float) $product->fresh()->quantity;

        // Retained payments also occur when dependency resolution deactivates an invoice.
        app(GroupActionService::class)->inactivateDependentInvoices($invoice->fresh('items'));
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->document_id);
        if ($payment) {
            $this->assertSame($oldPaymentDocumentId, $payment->fresh()->document_id);
            $this->assertDatabaseHas('documents', ['id' => $oldPaymentDocumentId]);
        }

        $url = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);
        $activate = route('invoices.change-status', [$invoice, 'approved']);
        $this->get($url)->assertOk()->assertSee($activate, false)->assertSeeText('Activate');
        $this->from($url)->post($activate.'?confirm=1')
            ->assertRedirect($url)->assertSessionHas('success', 'Invoice activated successfully.');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertSame($expectedStatus, app(PaymentService::class)->settlementStatus($invoice));
        $this->assertNotNull($invoice->document_id);
        $this->assertEqualsWithDelta(0, $invoice->document->transactions()->sum('value'), 0.01);
        $this->assertEqualsWithDelta($quantity, $product->fresh()->quantity, 0.001);
        $this->assertSame($payment ? 1 : 0, $invoice->payments()->count());
        if ($payment) {
            $payment->refresh();
            $this->assertSame($oldPaymentDocumentId, $payment->document_id);
            $this->assertEqualsWithDelta((float) $invoice->amount * $paidFraction, $payment->amount, 0.01);
            $this->assertEqualsWithDelta(0, $payment->document->transactions()->sum('value'), 0.01);
        }
    }

    public function test_unapprove_remains_available_alongside_deactivation(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $url = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);

        $this->from($url)->post(route('invoices.change-status', [$invoice, 'unapproved']))
            ->assertRedirect($url)->assertSessionHas('success', 'Invoice unapproved successfully.');

        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->get($url)->assertOk()
            ->assertSeeText('Approve')
            ->assertDontSeeText('Activate')
            ->assertDontSeeText('Deactivate')
            ->assertDontSee(route('invoices.change-status', [$invoice, 'approved_inactive']), false);
    }

    public function test_inactive_approval_uses_approval_permission_and_rejects_other_states(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $this->user->revokePermissionTo('invoices.change-status');
        $url = route('invoices.approve', $invoice);
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()->assertSee($url, false);
        $this->post($url)->assertSessionHas('success', 'Invoice deactivated successfully.');
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);

        $invoice->refresh();
        foreach (InvoiceStatus::cases() as $status) {
            if ($status->isApproved()) {
                continue;
            }
            $invoice->update(['status' => $status]);
            $documentId = $invoice->document_id;
            $this->post($url)->assertSessionHas('error', 'Invalid status action.');
            $this->assertSame($status, $invoice->fresh()->status);
            $this->assertSame($documentId, $invoice->fresh()->document_id);
        }
    }

    public function test_single_and_bulk_reactivation_restore_only_previously_approved_ancillary_costs(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $data = [
            'invoice_id' => $invoice->id, 'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId, 'date' => $invoice->date->toDateString(),
            'type' => 'Shipping', 'amount' => 200, 'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $product->id, 'amount' => 200]],
        ];
        $approved = AncillaryCostService::createAncillaryCost($this->user, $data, true)['ancillaryCost'];
        $draft = AncillaryCostService::createAncillaryCost($this->user, $data, false)['ancillaryCost'];
        $this->assertSame(InvoiceStatus::APPROVED, $approved->status);
        $averageCost = (float) $product->fresh()->average_cost;

        foreach ([false, true] as $bulk) {
            $this->post(route('invoices.approve', $invoice))->assertSessionHas('success');
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $approved->fresh()->status);
            $this->assertNull($approved->fresh()->document_id);
            $this->assertSame(InvoiceStatus::UNAPPROVED, $draft->fresh()->status);
            if ($bulk) {
                app(GroupActionService::class)->approveInactiveInvoices();
            } else {
                $this->post(route('invoices.change-status', [$invoice, 'approved']))->assertSessionHas('success');
            }
            $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
            $this->assertSame(InvoiceStatus::APPROVED, $approved->fresh()->status);
            $this->assertNotNull($approved->fresh()->document_id);
            $this->assertSame(InvoiceStatus::UNAPPROVED, $draft->fresh()->status);
            $this->assertEqualsWithDelta($averageCost, $product->fresh()->average_cost, 0.001);
        }
    }

    public function test_reactivation_restores_own_inactive_costs_individually(): void
    {
        $this->reactivationRestoresOwnInactiveCostsInDateOrder(false);
    }

    public function test_reactivation_restores_own_inactive_costs_in_bulk(): void
    {
        $this->reactivationRestoresOwnInactiveCostsInDateOrder(true);
    }

    private function reactivationRestoresOwnInactiveCostsInDateOrder(bool $bulk): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $createInactiveCost = function ($invoice, $product, string $date) {
            $cost = AncillaryCostService::createAncillaryCost($this->user, [
                'invoice_id' => $invoice->id,
                'customer_id' => $this->customer->id,
                'fiscal_year_id' => $this->fiscalYearId,
                'date' => $date,
                'type' => 'Shipping', 'amount' => 200, 'vatPrice' => 0,
                'ancillaryCosts' => [['product_id' => $product->id, 'amount' => 200]],
            ], false)['ancillaryCost'];
            $cost->update(['status' => InvoiceStatus::APPROVED_INACTIVE]);

            return $cost;
        };

        // Creation order deliberately differs from the required approval order.
        $lateCost = $createInactiveCost($invoice, $product, $invoice->date->copy()->addDay()->toDateString());
        $earlyCost = $createInactiveCost($invoice, $product, $invoice->date->toDateString());
        $otherProduct = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $otherInvoice = $this->buy([$this->productItem($otherProduct, 10, 100)])['invoice'];
        $otherCost = $createInactiveCost($otherInvoice, $otherProduct, $otherInvoice->date->toDateString());

        $this->post(route('invoices.approve', $invoice))->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
        if ($bulk) {
            app(GroupActionService::class)->approveInactiveInvoices();
        } else {
            $this->post(route('invoices.change-status', [$invoice, 'approved']))->assertSessionHas('success');
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $otherCost->fresh()->status);
            $this->assertNull($otherCost->fresh()->document_id);
        }

        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        foreach ([$earlyCost, $lateCost] as $cost) {
            $this->assertSame(InvoiceStatus::APPROVED, $cost->fresh()->status);
            $this->assertNotNull($cost->fresh()->document_id);
            $this->assertEqualsWithDelta(0, $cost->fresh()->document->transactions()->sum('value'), 0.01);
        }
        $this->assertLessThan($lateCost->fresh()->document_id, $earlyCost->fresh()->document_id);
        $this->assertEqualsWithDelta(120, $product->fresh()->average_cost, 0.001);
    }

    public function test_inactive_purchase_reverses_multiple_costs_and_restores_prior_inventory_value(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $prior = $this->buy([$this->productItem($product, 10, 100)])['invoice'];
        $createCost = function ($invoice, int $amount) use ($product) {
            return AncillaryCostService::createAncillaryCost($this->user, [
                'invoice_id' => $invoice->id, 'customer_id' => $this->customer->id,
                'fiscal_year_id' => $this->fiscalYearId, 'date' => $invoice->date->toDateString(),
                'type' => 'Shipping', 'amount' => $amount, 'vatPrice' => 0,
                'ancillaryCosts' => [['product_id' => $product->id, 'amount' => $amount]],
            ], true)['ancillaryCost'];
        };
        $priorCost = $createCost($prior, 100);
        $invoice = $this->buy([$this->productItem($product, 20, 200)])['invoice'];
        $costs = collect([$createCost($invoice, 200), $createCost($invoice, 100)]);
        $documents = $costs->pluck('document_id')->push($invoice->document_id);
        $stock = $product->warehouseStocks()->firstOrFail();
        $this->assertEqualsWithDelta(180, $product->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(180, $invoice->items()->firstOrFail()->cog_after, 0.001);

        $this->post(route('invoices.approve', $invoice))->assertSessionHas('success');

        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
        foreach ($costs as $cost) {
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $cost->fresh()->status);
            $this->assertNull($cost->fresh()->document_id);
        }
        foreach ($documents as $documentId) {
            $this->assertDatabaseMissing('documents', ['id' => $documentId]);
            $this->assertDatabaseMissing('transactions', ['document_id' => $documentId]);
        }
        $this->assertSame(InvoiceStatus::APPROVED, $priorCost->fresh()->status);
        $this->assertEqualsWithDelta(10, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $stock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(110, $product->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(110, $invoice->items()->firstOrFail()->cog_after, 0.001);
        $this->assertEqualsWithDelta(110, $prior->items()->firstOrFail()->cog_after, 0.001);

        $this->post(route('invoices.change-status', [$invoice, 'approved']))->assertSessionHas('success');
        $this->assertEqualsWithDelta(30, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(30, $stock->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(180, $product->fresh()->average_cost, 0.001);
        $this->assertEqualsWithDelta(180, $invoice->items()->firstOrFail()->cog_after, 0.001);
    }

    public function test_dependencies_and_posted_return_links_block_deactivation_without_side_effects(): void
    {
        $product = $this->createProduct();
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $quantity = (float) $product->fresh()->quantity;
        $documentId = $invoice->document_id;
        $url = route('invoices.approve', $invoice);
        $this->post($url.'?confirm=1')->assertSessionHas('error');
        $this->assertSame($quantity, (float) $product->fresh()->quantity);
        $this->unapproveInvoice($dependent);
        $this->returnBuy([$this->productItem($product, 1, 100)], $invoice->id, true);
        $quantityBeforeReturnCheck = (float) $product->fresh()->quantity;
        $this->post($url.'?confirm=1')->assertSessionHas('error');
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame($documentId, $invoice->fresh()->document_id);
        $this->assertEqualsWithDelta($quantityBeforeReturnCheck, $product->fresh()->quantity, 0.001);
    }

    public function test_approve_inactive_preserves_conflicts_without_changing_dependent_invoices(): void
    {
        $product = $this->createProduct(['quantity' => 10, 'average_cost' => 100]);
        $invoice = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        // A later sale does not depend on an earlier sale's cost; a later purchase does.
        $dependent = $this->buy([$this->productItem($product, 1, 150)])['invoice'];

        $documentId = $invoice->document_id;
        $this->post(route('invoices.approve', $invoice))->assertSessionHas('error');

        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $dependent->fresh()->status);
        $this->assertSame($documentId, $invoice->fresh()->document_id);
        $this->assertSame(9.0, (float) $product->fresh()->quantity);
    }

    public function test_resolve_conflicts_option_deactivates_selected_invoice_and_dependencies(): void
    {
        $this->user->givePermissionTo([
            Permission::findOrCreate('invoices.conflicts'),
            Permission::findOrCreate('invoices.group-action'),
        ]);
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $later = $this->sell([$this->productItem($product, 1, 150)])['invoice'];
        $documents = [$invoice->document_id, $dependent->document_id, $later->document_id];
        $detailsUrl = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);
        $conflictsUrl = route('invoices.conflicts', $invoice);
        $resolveUrl = route('invoices.group-action', $invoice);

        $this->get($detailsUrl)->assertOk()
            ->assertSee($conflictsUrl, false)
            ->assertSeeText('Resolve conflicts and deactivate invoice');
        $this->get($conflictsUrl)->assertOk()
            ->assertSee($resolveUrl, false)
            ->assertSeeText('Resolve conflicts and deactivate invoice');

        $this->post($resolveUrl)->assertRedirect($detailsUrl);

        foreach ([$invoice, $dependent, $later] as $affected) {
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $affected->fresh()->status);
            $this->assertNull($affected->fresh()->document_id);
        }
        foreach ($documents as $documentId) {
            $this->assertDatabaseMissing('documents', ['id' => $documentId]);
            $this->assertDatabaseMissing('transactions', ['document_id' => $documentId]);
        }
        $this->assertEqualsWithDelta(0, $product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(0, $product->warehouseStocks()->firstOrFail()->quantity, 0.001);
    }

    public function test_resolve_conflicts_option_requires_existing_permission_and_open_year(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.conflicts'));
        Permission::findOrCreate('invoices.group-action');
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $dependent = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $conflictsUrl = route('invoices.conflicts', $invoice);
        $resolveUrl = route('invoices.group-action', $invoice);

        $this->get($conflictsUrl)->assertOk()->assertSee($resolveUrl, false);
        $this->post($resolveUrl)->assertForbidden();

        $this->user->givePermissionTo('invoices.group-action');
        FiscalYear::findOrFail($this->fiscalYearId)->update(['closed_at' => now()]);
        $this->get($conflictsUrl)->assertOk()
            ->assertSeeText('Resolve conflicts and deactivate invoice')
            ->assertSee('disabled', false);
        $this->postJson($resolveUrl)->assertUnprocessable()->assertJsonValidationErrors('fiscal_year');
        foreach ([$invoice, $dependent] as $affected) {
            $this->assertSame(InvoiceStatus::APPROVED, $affected->fresh()->status);
            $this->assertNotNull($affected->fresh()->document_id);
        }
        $this->assertEqualsWithDelta(18, $product->fresh()->quantity, 0.001);
    }

    public function test_invalid_source_states_cannot_be_marked_approved_inactive(): void
    {
        $product = $this->createProduct();
        $invoice = $this->buy([$this->productItem($product, 20, 100)], false)['invoice'];
        foreach (InvoiceStatus::cases() as $status) {
            $invoice->update(['status' => $status]);
            $this->post(route('invoices.change-status', [$invoice, 'approved_inactive']).'?confirm=1')->assertSessionHas('error');
            $this->assertSame($status, $invoice->fresh()->status);
        }
    }

    public function test_permissions_closed_year_and_fiscal_scope_protect_both_actions(): void
    {
        $product = $this->createProduct();
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $deactivate = route('invoices.approve', $invoice);
        $activate = route('invoices.change-status', [$invoice, 'approved']);
        $this->user->revokePermissionTo('invoices.change-status');
        $this->user->revokePermissionTo('invoices.approve');
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertDontSee($deactivate, false);
        foreach ([$deactivate, $activate] as $url) {
            $this->post($url)->assertForbidden();
        }
        $this->user->givePermissionTo(['invoices.change-status', 'invoices.approve']);
        FiscalYear::findOrFail($this->fiscalYearId)->update(['closed_at' => now()]);
        foreach ([$deactivate, $activate] as $url) {
            $this->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('fiscal_year');
        }
        FiscalYear::findOrFail($this->fiscalYearId)->update(['closed_at' => null]);
        $otherYear = FiscalYear::factory()->create();
        $invoice->update(['fiscal_year_id' => $otherYear->id]);
        foreach ([$deactivate, $activate] as $url) {
            $this->post($url)->assertNotFound();
        }
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
    }

    public function test_successful_moadian_submission_blocks_deactivation(): void
    {
        $product = $this->createProduct(['quantity' => 10]);
        $invoice = $this->sell([$this->productItem($product, 2, 150)])['invoice'];
        $invoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
        $url = route('invoices.approve', $invoice);
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()->assertDontSee($url, false);
        $before = $this->accountingAndInventoryState();
        $this->post($url)->assertSessionHas('error');
        $this->assertSame($before, $this->accountingAndInventoryState());
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
    }

    private function accountingAndInventoryState(): array
    {
        $state = [];
        foreach (['invoices', 'invoice_items', 'documents', 'transactions', 'products', 'warehouse_product_stocks', 'payments', 'ancillary_costs', 'ancillary_cost_items'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $state;
    }

    public function test_closed_year_and_missing_permission_leave_all_relations_unchanged_when_deactivating(): void
    {
        $this->closedYearAndMissingPermissionLeaveAllRelationsUnchanged(false);
    }

    public function test_closed_year_and_missing_permission_leave_all_relations_unchanged_when_reactivating(): void
    {
        $this->closedYearAndMissingPermissionLeaveAllRelationsUnchanged(true);
    }

    private function closedYearAndMissingPermissionLeaveAllRelationsUnchanged(bool $reactivate): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $invoice->id, 'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId, 'date' => $invoice->date->toDateString(),
            'type' => 'Shipping', 'amount' => 200, 'vatPrice' => 0,
            'ancillaryCosts' => [['product_id' => $product->id, 'amount' => 200]],
        ], true);
        $cashBook = Subject::withoutGlobalScopes()->findOrFail((int) config('amir.cash_book'));
        $cashSubject = Subject::factory()->withParent($cashBook)->create([
            'name' => 'صندوق', 'fiscal_year_id' => $this->fiscalYearId,
        ]);
        $decision = app(PaymentService::class)->createPayment($this->user, $invoice->fresh(), [
            'amount' => 100, 'subject_id' => $cashSubject->id,
        ]);
        $this->assertFalse($decision->hasErrors(), $decision->toText());
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $invoice->payments()->latest('id')->firstOrFail())->hasErrors());
        // Settled invoices use the existing dependency flow to retain payments.
        app(GroupActionService::class)->inactivateDependentInvoices($invoice->fresh('items'));
        if (! $reactivate) {
            $this->post(route('invoices.change-status', [$invoice, 'approved']))->assertSessionHas('success');
        }
        $url = $reactivate
            ? route('invoices.change-status', [$invoice, 'approved'])
            : route('invoices.approve', $invoice);
        $permission = $reactivate ? 'invoices.change-status' : 'invoices.approve';
        $before = $this->accountingAndInventoryState();
        $this->user->revokePermissionTo($permission);
        $this->post($url.'?confirm=1')->assertForbidden();
        $this->assertSame($before, $this->accountingAndInventoryState());

        $this->user->givePermissionTo($permission);
        FiscalYear::findOrFail($this->fiscalYearId)->update(['closed_at' => now()]);
        $this->postJson($url.'?confirm=1')->assertUnprocessable()->assertJsonValidationErrors('fiscal_year');
        $this->assertSame($before, $this->accountingAndInventoryState());
    }

    public function test_dependency_conflict_blocks_reactivation_without_restoring_relations(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        $this->post(route('invoices.approve', $invoice))->assertSessionHas('success');
        $later = $this->buy([$this->productItem($product, 10, 200)])['invoice'];
        $before = $this->accountingAndInventoryState();

        $this->post(route('invoices.change-status', [$invoice, 'approved']).'?confirm=1')->assertSessionHas('error');

        $this->assertSame($before, $this->accountingAndInventoryState());
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $later->fresh()->status);
    }

    public function test_failed_reactivation_rolls_back_invoice_accounting_and_stock(): void
    {
        $product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $invoice = $this->buy([$this->productItem($product, 20, 100)])['invoice'];
        app(InvoiceService::class)->changeInvoiceStatus($invoice, 'approved_inactive');
        $documentCount = Document::count();
        $this->mock(AncillaryCostService::class)->shouldReceive('getChangeStatusValidation')
            ->andReturn(['allowed' => false, 'reason' => 'Cannot restore this cost']);
        $invoice->ancillaryCosts()->create([
            'fiscal_year_id' => $this->fiscalYearId, 'customer_id' => $this->customer->id,
            'number' => 1, 'date' => $invoice->date, 'type' => 1,
            'amount' => 200, 'vat' => 0, 'status' => InvoiceStatus::APPROVED_INACTIVE,
        ]);
        try {
            app(InvoiceService::class)->changeInvoiceStatus($invoice->fresh(), 'approved');
            $this->fail('Expected reactivation to fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ancillary_cost', $exception->errors());
        }
        $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->document_id);
        $this->assertSame($documentCount, Document::count());
        $this->assertEqualsWithDelta(0, $product->fresh()->quantity, 0.001);
    }

    private function grantMoadianInvoiceEditPermission(): void
    {
        $this->user->revokePermissionTo(['invoices.edit', 'invoices.update', 'invoices.approve']);
        $this->user->givePermissionTo(Permission::findOrCreate('moadian.edit-sent-invoices'));
    }

    private function moadianInvoiceUpdatePayload(Invoice $invoice, Product $product, int $quantity, float $unit): array
    {
        return [
            'title' => 'Updated Moadian invoice',
            'description' => $invoice->description,
            'date' => $invoice->date->toDateString(),
            'invoice_type' => $invoice->invoice_type->valueName(),
            'customer_id' => $invoice->customer_id,
            'invoice_id' => $invoice->id,
            'document_number' => $invoice->document?->number,
            'invoice_number' => $invoice->number,
            'returned_invoice_id' => $invoice->returned_invoice_id,
            'warehouse_id' => $invoice->warehouse_id,
            'subtraction' => 0,
            'transactions' => [[
                'item_id' => 'product-'.$product->id,
                'quantity' => $quantity,
                'unit' => $unit,
                'off' => 0,
                'vat' => 0,
                'total' => $quantity * $unit,
            ]],
        ];
    }
}
