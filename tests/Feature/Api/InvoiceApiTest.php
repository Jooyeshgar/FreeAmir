<?php

namespace Tests\Feature\Api;

use App\Enums\InvoiceStatus;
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
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class InvoiceApiTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private FiscalYear $fiscalYear;

    private User $user;

    private Customer $customer;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fiscalYear = FiscalYear::factory()->create(['year' => 1404]);
        $this->user = User::factory()->create();
        $this->fiscalYear->users()->attach($this->user);
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);

        $this->importSubjects($this->fiscalYear->id);
        $this->importConfigs($this->fiscalYear->id);

        $productGroup = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYear->id]);
        $customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYear->id]);

        $this->customer = Customer::factory()
            ->withGroup($customerGroup)
            ->withSubject()
            ->create();

        $this->warehouse = Warehouse::create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'name' => 'انبار اصلی',
            'code' => 'MAIN',
        ]);

        $this->product = Product::factory()
            ->withGroup($productGroup)
            ->withSubjects()
            ->create([
                'quantity' => 0,
                'average_cost' => 100,
            ]);

        WarehouseProductStock::firstOrCreate(
            ['warehouse_id' => $this->warehouse->id, 'product_id' => $this->product->id],
            ['quantity' => 0, 'average_cost' => 100]
        );
    }

    private function grant(User $user, array $permissions): void
    {
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission]));
        }
    }

    /**
     * Build the Authorization header for a Sanctum token that carries the given abilities.
     */
    private function apiHeaders(User $user, array $abilities): array
    {
        return [
            'Authorization' => 'Bearer '.$user->createToken('test', $abilities)->plainTextToken,
        ];
    }

    private function apiUrl(string $path): string
    {
        return '/api/companies/'.$this->fiscalYear->id.$path;
    }

    private function invoicePayload(array $overrides = []): array
    {
        return array_merge([
            'invoice_type' => 'buy',
            'date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice_number' => 1001,
            'document_number' => 1001,
            'title' => 'API buy invoice',
            'items' => [
                [
                    'item_type' => 'product',
                    'item_id' => $this->product->id,
                    'quantity' => 2,
                    'unit_price' => 500,
                    'unit_discount' => 0,
                    'vat' => 0,
                ],
            ],
        ], $overrides);
    }

    private function createInvoice(User $user, array $abilities = ['api.access', 'invoices.store']): int
    {
        return $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload(),
            $this->apiHeaders($user, $abilities)
        )->assertCreated()->json('data.id');
    }

    public function test_store_invoice_requires_invoices_store_permission(): void
    {
        $limitedUser = User::factory()->create();
        $this->fiscalYear->users()->attach($limitedUser);
        $this->grant($limitedUser, ['api.access', 'invoices.index']);

        $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload(),
            $this->apiHeaders($limitedUser, ['api.access', 'invoices.index'])
        )->assertForbidden();

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_store_invoice_creates_a_buy_invoice_with_permission(): void
    {
        $this->grant($this->user, ['api.access', 'invoices.store']);

        $response = $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload(),
            $this->apiHeaders($this->user, ['api.access', 'invoices.store'])
        );

        $response->assertCreated()
            ->assertJsonPath('data.invoice_type', 'buy')
            ->assertJsonPath('data.customer_id', $this->customer->id)
            ->assertJsonPath('data.warehouse_id', $this->warehouse->id)
            ->assertJsonPath('data.items_count', 1);

        $this->assertDatabaseHas('invoices', [
            'id' => $response->json('data.id'),
            'fiscal_year_id' => $this->fiscalYear->id,
            'customer_id' => $this->customer->id,
        ]);
    }

    public function test_show_invoice_returns_404_for_non_numeric_id(): void
    {
        $this->grant($this->user, ['api.access', 'invoices.show']);

        $this->getJson(
            $this->apiUrl('/invoices/abc'),
            $this->apiHeaders($this->user, ['api.access', 'invoices.show'])
        )->assertNotFound();
    }

    public function test_show_invoice_returns_item_discount(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.show'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);

        $payload = $this->invoicePayload([
            'invoice_number' => 1002,
            'document_number' => 1002,
            'items' => [
                [
                    'item_type' => 'product',
                    'item_id' => $this->product->id,
                    'quantity' => 2,
                    'unit_price' => 500,
                    'unit_discount' => 75,
                    'vat' => 0,
                ],
            ],
        ]);

        $invoiceId = $this->postJson($this->apiUrl('/invoices'), $payload, $headers)
            ->assertCreated()
            ->json('data.id');

        // Decimal columns come back as strings on MySQL and as numbers on SQLite, so compare loosely.
        $response = $this->getJson($this->apiUrl("/invoices/{$invoiceId}"), $headers)
            ->assertOk();

        $this->assertEquals(75, $response->json('data.items.0.discount'));
    }

    public function test_invoices_from_other_fiscal_years_are_not_accessible(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.show', 'invoices.index'];
        $this->grant($this->user, $permissions);
        $invoiceId = $this->createInvoice($this->user, $permissions);

        $otherYear = FiscalYear::create(['company_id' => $this->fiscalYear->company_id, 'year' => 1405]);
        $this->user->fiscalYears()->syncWithoutDetaching([$otherYear->id]);

        DB::table('invoices')->where('id', $invoiceId)->update([
            'fiscal_year_id' => $otherYear->id,
        ]);

        $this->getJson(
            $this->apiUrl("/invoices/{$invoiceId}"),
            $this->apiHeaders($this->user, $permissions)
        )->assertNotFound();

        $this->getJson(
            $this->apiUrl('/invoices'),
            $this->apiHeaders($this->user, $permissions)
        )->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');
    }

    public function test_index_rejects_invalid_type_status_and_date_filters(): void
    {
        $permissions = ['api.access', 'invoices.index'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);

        $this->getJson($this->apiUrl('/invoices').'?invoice_type=not_a_type', $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['invoice_type']);

        $this->getJson($this->apiUrl('/invoices').'?status=not_a_status', $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->getJson($this->apiUrl('/invoices').'?start_date=garbage', $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);

        $this->getJson($this->apiUrl('/invoices').'?end_date=1405/13/40', $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['end_date']);
    }

    public function test_store_invoice_accepts_external_reference_id_and_blocks_duplicates(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.show', 'invoices.index'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);

        $payload = $this->invoicePayload(['external_reference_id' => 'shop:ORDER-1', 'invoice_number' => 2001, 'document_number' => 2001]);

        $response = $this->postJson($this->apiUrl('/invoices'), $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.external_reference_id', 'shop:ORDER-1');

        $invoiceId = $response->json('data.id');

        $this->getJson($this->apiUrl("/invoices/{$invoiceId}"), $headers)
            ->assertOk()
            ->assertJsonPath('data.external_reference_id', 'shop:ORDER-1');

        $this->getJson($this->apiUrl('/invoices'), $headers)
            ->assertOk()
            ->assertJsonPath('data.0.external_reference_id', 'shop:ORDER-1');

        $this->postJson($this->apiUrl('/invoices'), array_merge($payload, ['invoice_number' => 2002, 'document_number' => 2002]), $headers)
            ->assertStatus(422);

        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_store_invoice_with_approve_requires_token_ability(): void
    {
        // The user holds the permission, but the token was not granted the ability.
        $this->grant($this->user, ['api.access', 'invoices.store', 'invoices.approve']);
        $tokenAbilities = ['api.access', 'invoices.store'];

        $response = $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload(['approve' => true]),
            $this->apiHeaders($this->user, $tokenAbilities)
        )->assertForbidden();

        $this->assertSame(__('You do not have permission to approve invoices.'), $response->json('message'));
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_store_invoice_approves_when_permission_and_token_ability_granted(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);

        $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload(['approve' => true, 'invoice_number' => 3001, 'document_number' => 3001]),
            $this->apiHeaders($this->user, $permissions)
        )->assertCreated()
            ->assertJsonPath('meta.approved', true);

        $this->assertDatabaseHas('invoices', [
            'status' => InvoiceStatus::APPROVED->value,
        ]);
        $this->assertDatabaseHas('documents', [
            'approver_id' => $this->user->id,
        ]);
    }

    public function test_approve_requires_approve_permission(): void
    {
        $this->grant($this->user, ['api.access', 'invoices.store']);
        $invoiceId = $this->createInvoice($this->user);

        $this->postJson(
            $this->apiUrl("/invoices/{$invoiceId}/approve"),
            [],
            $this->apiHeaders($this->user, ['api.access', 'invoices.store'])
        )->assertForbidden();

        $this->assertDatabaseHas('invoices', [
            'id' => $invoiceId,
            'status' => InvoiceStatus::PENDING->value,
        ]);
    }

    public function test_approve_requires_token_ability(): void
    {
        $this->grant($this->user, ['api.access', 'invoices.store', 'invoices.approve']);
        $invoiceId = $this->createInvoice($this->user);

        $this->postJson(
            $this->apiUrl("/invoices/{$invoiceId}/approve"),
            [],
            $this->apiHeaders($this->user, ['api.access', 'invoices.store'])
        )->assertForbidden();

        $this->assertDatabaseHas('invoices', [
            'id' => $invoiceId,
            'status' => InvoiceStatus::PENDING->value,
        ]);
    }

    public function test_approve_approves_invoice_and_records_approver(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $invoiceId = $this->createInvoice($this->user, $permissions);

        $this->postJson(
            $this->apiUrl("/invoices/{$invoiceId}/approve"),
            [],
            $this->apiHeaders($this->user, $permissions)
        )->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approver_id', $this->user->id);

        $invoice = DB::table('invoices')->find($invoiceId);

        $this->assertSame(InvoiceStatus::APPROVED->value, (int) $invoice->status);
        $this->assertSame($this->user->id, (int) $invoice->approver_id);
        $this->assertNotNull($invoice->document_id);
    }

    public function test_invoice_endpoints_target_the_requested_invoice_id_not_the_fiscal_year_id(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.show', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);

        $firstId = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload(), $headers)
            ->assertCreated()
            ->json('data.id');

        $secondId = $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload(['invoice_number' => 1002, 'document_number' => 1002]),
            $headers
        )->assertCreated()->json('data.id');

        $this->assertNotSame($this->fiscalYear->id, $secondId);

        $secondShow = $this->getJson($this->apiUrl("/invoices/{$secondId}"), $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $secondId);

        // Decimal columns come back as strings on MySQL and as numbers on SQLite, so compare loosely.
        $this->assertEquals(1002, $secondShow->json('data.number'));

        $this->postJson($this->apiUrl("/invoices/{$secondId}/approve"), ['confirm' => true], $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $secondId);

        $this->assertSame(
            InvoiceStatus::APPROVED->value,
            (int) DB::table('invoices')->find($secondId)->status
        );
        $this->assertSame(
            InvoiceStatus::PENDING->value,
            (int) DB::table('invoices')->find($firstId)->status
        );
    }

    public function test_approve_needs_confirmation_for_oversell_and_proceeds_after_confirm(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);

        $this->product->update(['oversell' => true]);

        $sellInvoiceId = $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload([
                'invoice_type' => 'sell',
                'invoice_number' => 4001,
                'document_number' => 4001,
            ]),
            $headers
        )->assertCreated()->json('data.id');

        $this->assertDatabaseCount('documents', 0);

        $this->postJson($this->apiUrl("/invoices/{$sellInvoiceId}/approve"), [], $headers)
            ->assertStatus(409)
            ->assertJsonPath('needs_confirmation', true)
            ->assertJsonPath('conflicts.0.type', 'product')
            ->assertJsonPath('conflicts.0.id', $this->product->id);

        $this->assertDatabaseCount('documents', 0);

        $this->postJson(
            $this->apiUrl("/invoices/{$sellInvoiceId}/approve"),
            ['confirm' => true],
            $headers
        )->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('documents', [
            'id' => DB::table('invoices')->find($sellInvoiceId)->document_id,
        ]);
    }

    public function test_store_invoice_rejects_an_item_without_quantity(): void
    {
        $permissions = ['api.access', 'invoices.store'];
        $this->grant($this->user, $permissions);

        $payload = $this->invoicePayload([
            'items' => [
                [
                    'item_type' => 'product',
                    'item_id' => $this->product->id,
                    'unit_price' => 500,
                    'vat' => 0,
                ],
            ],
        ]);

        $this->postJson(
            $this->apiUrl('/invoices'),
            $payload,
            $this->apiHeaders($this->user, $permissions)
        )->assertStatus(422)
            ->assertJsonValidationErrors('items.0.quantity');

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_unapprove_reverts_invoice_and_clears_approver(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $invoiceId = $this->createInvoice($this->user, $permissions);

        $this->postJson(
            $this->apiUrl("/invoices/{$invoiceId}/approve"),
            [],
            $this->apiHeaders($this->user, $permissions)
        )->assertOk();

        $this->postJson(
            $this->apiUrl("/invoices/{$invoiceId}/unapprove"),
            [],
            $this->apiHeaders($this->user, $permissions)
        )->assertOk()
            ->assertJsonPath('data.status', 'unapproved')
            ->assertJsonPath('data.approver_id', null);

        $invoice = DB::table('invoices')->find($invoiceId);

        $this->assertSame(InvoiceStatus::UNAPPROVED->value, (int) $invoice->status);
        $this->assertNull($invoice->approver_id);
    }

    public function test_unapprove_preserves_approved_payment_and_accounting_document(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);
        $invoiceId = $this->createInvoice($this->user, $permissions);

        $this->postJson($this->apiUrl("/invoices/{$invoiceId}/approve"), [], $headers)->assertOk();

        $invoice = Invoice::query()->findOrFail($invoiceId);
        $cashSubject = Subject::factory()->withParent(Subject::findOrFail((int) config('amir.cash_book')))->create([
            'fiscal_year_id' => $this->fiscalYear->id,
        ]);
        $paymentService = app(PaymentService::class);
        $this->assertFalse($paymentService->createPayment($this->user, $invoice, [
            'amount' => 100,
            'subject_id' => $cashSubject->id,
        ])->hasErrors());

        $payment = $invoice->payments()->latest('id')->firstOrFail();
        $this->assertFalse($paymentService->approvePayment($this->user, $payment)->hasErrors());
        $payment = $payment->fresh();
        $documentId = $payment->document_id;

        $this->postJson($this->apiUrl("/invoices/{$invoiceId}/unapprove"), [], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'unapproved');

        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->assertSame(PaymentStatus::APPROVED, $payment->fresh()->status);
        $this->assertSame($documentId, $payment->fresh()->document_id);
        $this->assertDatabaseHas('documents', ['id' => $documentId]);
    }

    public function test_repeated_approval_after_later_movement_keeps_the_original_approver_and_document(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $firstHeaders = $this->apiHeaders($this->user, $permissions);

        $secondUser = User::factory()->create();
        $this->fiscalYear->users()->attach($secondUser);
        $this->grant($secondUser, $permissions);
        $secondHeaders = $this->apiHeaders($secondUser, $permissions);

        $invoiceId = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload(), $firstHeaders)
            ->assertCreated()
            ->json('data.id');

        $documentId = $this->postJson($this->apiUrl("/invoices/{$invoiceId}/approve"), [], $firstHeaders)
            ->assertOk()
            ->assertJsonPath('data.approver_id', $this->user->id)
            ->json('data.document_id');

        $laterId = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload([
            'invoice_number' => 1002,
            'document_number' => 1002,
        ]), $firstHeaders)->assertCreated()->json('data.id');
        $laterDocumentId = $this->postJson($this->apiUrl("/invoices/{$laterId}/approve"), [], $firstHeaders)
            ->assertOk()->json('data.document_id');

        $this->postJson($this->apiUrl("/invoices/{$invoiceId}/approve"), [], $secondHeaders)
            ->assertOk()
            ->assertJsonPath('data.approver_id', $this->user->id)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.document_id', $documentId);

        $this->assertSame($this->user->id, (int) DB::table('invoices')->find($invoiceId)->approver_id);
        $this->assertEquals($laterDocumentId, Invoice::findOrFail($laterId)->document_id);
        $this->assertDatabaseCount('documents', 2);
        $this->assertEqualsWithDelta(4, $this->product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(4, $this->product->warehouseStocks()->sole()->quantity, 0.001);
    }

    public function test_store_with_approve_requires_confirmation_for_prior_unapproved_buy(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);

        $firstId = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload(), $headers)
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseCount('documents', 0);

        $conflict = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload([
            'invoice_number' => 1002,
            'document_number' => 1002,
            'approve' => true,
        ]), $headers)
            ->assertStatus(409)
            ->assertJsonPath('needs_confirmation', true)
            ->assertJsonPath('conflicts.0.type', 'invoice')
            ->assertJsonPath('conflicts.0.id', $firstId);

        $conflictedId = $conflict->json('invoice_id');
        $this->assertNotNull($conflictedId);
        $this->assertSame(1002, (int) DB::table('invoices')->find($conflictedId)->number);

        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('invoices', 2);

        // The client re-approves the saved invoice through /approve instead of
        // re-sending the whole store payload.
        $this->postJson($this->apiUrl("/invoices/{$conflictedId}/approve"), ['confirm' => true], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.document_id', DB::table('invoices')->find($conflictedId)->document_id);

        $this->assertDatabaseCount('documents', 1);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertSame(InvoiceStatus::APPROVED->value, (int) DB::table('invoices')->find($conflictedId)->status);
    }

    public function test_store_with_approve_uses_the_requested_document_number(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);

        $invoiceId = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload([
            'document_number' => 3001,
            'approve' => true,
        ]), $this->apiHeaders($this->user, $permissions))
            ->assertCreated()
            ->assertJsonPath('meta.approved', true)
            ->json('data.id');

        $documentId = DB::table('invoices')->find($invoiceId)->document_id;
        $this->assertNotNull($documentId);

        $document = DB::table('documents')->find($documentId);

        $this->assertNotNull($document);
        $this->assertSame(3001.0, (float) $document->number);
    }

    public function test_store_with_approve_reports_approval_errors_in_the_response(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        $this->grant($this->user, $permissions);
        $headers = $this->apiHeaders($this->user, $permissions);

        $sellId = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload([
            'invoice_type' => 'sell',
            'invoice_number' => 1001,
            'document_number' => 1001,
        ]), $headers)
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseCount('documents', 0);

        $return = $this->postJson($this->apiUrl('/invoices'), $this->invoicePayload([
            'invoice_type' => 'return_sell',
            'date' => now()->addDay()->toDateString(),
            'invoice_number' => 1002,
            'document_number' => 1002,
            'returned_invoice_id' => $sellId,
            'items' => [
                [
                    'item_type' => 'product',
                    'item_id' => $this->product->id,
                    'quantity' => 1,
                    'unit_price' => 500,
                    'unit_discount' => 0,
                    'vat' => 0,
                ],
            ],
            'approve' => true,
        ]), $headers)
            ->assertCreated()
            ->assertJsonPath('meta.approved', false);

        $approvalErrors = $return->json('meta.approval_errors');

        $this->assertIsArray($approvalErrors);
        $this->assertNotEmpty($approvalErrors);

        $returnId = $return->json('data.id');
        $this->assertSame(
            InvoiceStatus::PENDING->value,
            (int) DB::table('invoices')->find($returnId)->status
        );
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_store_accepts_a_jalali_date_in_english_locale(): void
    {
        $this->app->setLocale('en');

        $permissions = ['api.access', 'invoices.store'];
        $this->grant($this->user, $permissions);

        $invoiceId = $this->postJson(
            $this->apiUrl('/invoices'),
            $this->invoicePayload(['date' => '1404/08/10']),
            $this->apiHeaders($this->user, $permissions)
        )->assertCreated()
            ->json('data.id');

        $this->assertSame(
            '2025-11-01',
            substr((string) DB::table('invoices')->find($invoiceId)->date, 0, 10)
        );
    }

    public function test_store_rejects_an_invalid_jalali_date_regardless_of_locale(): void
    {
        $permissions = ['api.access', 'invoices.store'];
        $this->grant($this->user, $permissions);

        foreach (['fa', 'en'] as $locale) {
            $this->app->setLocale($locale);

            $this->postJson(
                $this->apiUrl('/invoices'),
                $this->invoicePayload(['date' => '1404/08/32']),
                $this->apiHeaders($this->user, $permissions)
            )->assertStatus(422)
                ->assertJsonValidationErrors(['date']);
        }

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_store_rejects_a_non_array_invoice_item(): void
    {
        $permissions = ['api.access', 'invoices.store'];
        $this->grant($this->user, $permissions);

        $payload = $this->invoicePayload([
            'items' => ['product-1'],
        ]);

        $this->postJson(
            $this->apiUrl('/invoices'),
            $payload,
            $this->apiHeaders($this->user, $permissions)
        )->assertStatus(422)
            ->assertJsonValidationErrors(['items.0']);

        $this->assertDatabaseCount('invoices', 0);
    }
}
