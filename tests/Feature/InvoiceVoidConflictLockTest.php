<?php

namespace Tests\Feature;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\SubjectType;
use App\Extensions\Events\VoidInvoiceCreated;
use App\Models\Config;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\FiscalYearOperationLockService;
use App\Services\FiscalYearService;
use App\Services\GroupActionService;
use App\Services\InventoryAdjustmentService;
use App\Services\InvoiceService;
use App\Services\WarehouseService;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class InvoiceVoidConflictLockTest extends TestCase
{
    use DatabaseMigrations, InvoiceTestHelper, SeederHelper;

    private User $user;

    private Customer $customer;

    private int $fiscalYearId;

    private int $nextInvoiceNumber = 9000;

    private Product $product;

    private Invoice $purchase;

    private Invoice $sale;

    public function runDatabaseMigrations(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Requires MySQL or MariaDB row locks on two connections.');
        }

        $this->refreshTestDatabase();
        RefreshDatabaseState::$migrated = false;

        // Both sessions need committed fixtures, and migration rollback fails on MySQL.
        $this->beforeApplicationDestroyed(fn () => $this->artisan('db:wipe')->assertSuccessful());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('en');
        config([
            'database.connections.conflicts' => config('database.connections.'.DB::getDefaultConnection()),
            'permission.cache.store' => 'array',
        ]);
        app(PermissionRegistrar::class)->initializeCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;
        config(['active-fiscal-year-id' => $this->fiscalYearId]);
        $this->withCookie('active-fiscal-year-id', (string) $this->fiscalYearId);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->fiscalYearId);
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.group-action'));
        $this->actingAs($this->user);
        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);
        ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $group = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->customer = Customer::factory()->withGroup($group)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);

        $this->product = $this->createProduct(['quantity' => 0, 'average_cost' => 0]);
        $this->buy([$this->productItem($this->product, 50, 100)]);
        $this->purchase = $this->buy([$this->productItem($this->product, 20, 100)])['invoice'];
        $this->sale = $this->sell([$this->productItem($this->product, 2, 150)])['invoice'];
        $this->sale->moadianHistories()->create(['data' => ['status' => 'SUCCESS']]);
    }

    public function test_conflict_resolution_after_initial_void_validation_rejects_the_stale_void(): void
    {
        $service = app(InvoiceService::class);
        $date = $this->sale->date->addDay()->toDateString();
        $this->assertFalse($service->validateVoidingInvoice($this->sale, $date)->hasErrors());

        $this->resolveConflicts();
        $this->assertReversed($this->purchase, $this->sale);
        $before = [Invoice::count(), Document::count(), Transaction::count()];

        $this->assertThrows(
            fn () => $service->voidInvoice($this->sale, $this->user, $date, ++$this->nextInvoiceNumber),
            ValidationException::class,
            'Invoice must be approved before voiding.',
        );

        $this->assertSame($before, [Invoice::count(), Document::count(), Transaction::count()]);
        $this->assertFalse($this->sale->voidInvoice()->exists());
        $this->assertInventoryAndMoadianHistoryAfterResolution();
    }

    public function test_void_posting_requires_the_approved_sale_to_have_a_document(): void
    {
        $this->sale->update(['document_id' => null]);
        $before = [Invoice::count(), Document::count(), Transaction::count()];

        $this->assertThrows(
            fn () => app(InvoiceService::class)->voidInvoice(
                $this->sale,
                $this->user,
                $this->sale->date->addDay()->toDateString(),
                ++$this->nextInvoiceNumber,
            ),
            ValidationException::class,
            'Invoice must be approved before voiding.',
        );

        $this->assertSame($before, [Invoice::count(), Document::count(), Transaction::count()]);
        $this->assertEqualsWithDelta(68, $this->product->fresh()->quantity, 0.001);
    }

    public function test_void_posting_holds_the_sale_lock_until_conflict_resolution_can_see_the_void(): void
    {
        DB::connection('conflicts')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $lockError = null;
        Event::listen(VoidInvoiceCreated::class, function () use (&$lockError): void {
            try {
                DB::usingConnection('conflicts', function (): void {
                    $purchase = Invoice::findOrFail($this->purchase->id);
                    app(GroupActionService::class)->inactivateDependentInvoices($purchase);
                });
            } catch (QueryException $exception) {
                $lockError = $exception->errorInfo[1] ?? null;
            }
        });

        $void = app(InvoiceService::class)->voidInvoice(
            $this->sale,
            $this->user,
            $this->sale->date->addDay()->toDateString(),
            ++$this->nextInvoiceNumber,
        )['invoice'];

        $this->assertSame(1205, $lockError);
        $this->assertSame(InvoiceStatus::APPROVED, $this->sale->fresh()->status);
        $this->assertSame(InvoiceStatus::APPROVED, $void->status);
        $this->assertNotNull($void->document_id);
        $this->assertEqualsWithDelta(70, $this->product->fresh()->quantity, 0.001);

        $this->resolveConflicts();
        $this->assertReversed($this->purchase, $this->sale, $void);
        $this->assertInventoryAndMoadianHistoryAfterResolution();
    }

    public function test_overlapping_conflict_resolutions_reverse_inventory_only_once(): void
    {
        $firstConnection = DB::connection();
        $secondConnection = DB::connection('conflicts');
        $this->assertNotSame($firstConnection->getPdo(), $secondConnection->getPdo());
        $firstResolutionFinished = false;
        $secondConnection->beforeStartingTransaction(function () use ($firstConnection, &$firstResolutionFinished): void {
            if ($firstResolutionFinished) {
                return;
            }

            // The second request has collected the conflicts. Let the first commit before it can process them.
            DB::usingConnection($firstConnection->getName(), function (): void {
                app(GroupActionService::class)->inactivateDependentInvoices($this->purchase->fresh());
                $this->assertReversed($this->purchase, $this->sale);
                $this->assertInventoryAndMoadianHistoryAfterResolution();
            });
            $firstResolutionFinished = true;
        });

        $this->resolveConflicts();

        $this->assertTrue($firstResolutionFinished);
        $this->assertReversed($this->purchase, $this->sale);
        $this->assertInventoryAndMoadianHistoryAfterResolution();
    }

    public function test_second_approval_rechecks_the_invoice_after_the_first_transaction_commits(): void
    {
        $invoice = $this->buy([$this->productItem($this->product, 5, 200)], false)['invoice'];
        $first = DB::connection();
        $second = DB::connection('conflicts');
        $postedDocumentId = null;
        $second->beforeStartingTransaction(function () use ($first, $invoice, &$postedDocumentId): void {
            if ($postedDocumentId !== null) {
                return;
            }

            DB::usingConnection($first->getName(), function () use ($invoice, &$postedDocumentId): void {
                app(InvoiceService::class)->changeInvoiceStatus($invoice->fresh(), 'approved');
                $postedDocumentId = $invoice->fresh()->document_id;
            });
        });

        DB::usingConnection('conflicts', fn () => app(InvoiceService::class)->changeInvoiceStatus($invoice, 'approved'));

        $this->assertNotNull($postedDocumentId);
        $this->assertSame($postedDocumentId, $invoice->fresh()->document_id);
        $this->assertEqualsWithDelta(73, $this->product->fresh()->quantity, 0.001);
    }

    #[TestWith(['ready_to_approve'])]
    #[TestWith(['rejected'])]
    public function test_stale_sales_status_request_cannot_overwrite_a_concurrent_approval(string $status): void
    {
        $invoice = $this->sell([$this->productItem($this->product, 5, 150)], false)['invoice'];
        $this->assertSame(InvoiceStatus::PRE_INVOICE, $invoice->status);
        $service = app(InvoiceService::class);
        $first = DB::connection();
        $documentCount = Document::count();
        $postedDocumentId = null;

        DB::connection('conflicts')->beforeStartingTransaction(function () use ($first, $service, $invoice, &$postedDocumentId): void {
            if ($postedDocumentId !== null) {
                return;
            }

            DB::usingConnection($first->getName(), function () use ($service, $invoice, &$postedDocumentId): void {
                $service->changeInvoiceStatus($invoice->fresh(), 'approved');
                $postedDocumentId = $invoice->fresh()->document_id;
            });
        });

        $this->assertThrows(
            fn () => DB::usingConnection('conflicts', fn () => $service->changeInvoiceStatus($invoice, $status)),
            ValidationException::class,
            'Invalid status action.',
        );

        $this->assertNotNull($postedDocumentId);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame($postedDocumentId, $invoice->fresh()->document_id);
        $service->changeInvoiceStatus($invoice->fresh(), 'approved');
        $this->assertSame($postedDocumentId, $invoice->fresh()->document_id);
        $this->assertSame($documentCount + 1, Document::count());
        $this->assertEqualsWithDelta(63, $this->product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(63, $this->product->warehouseStocks()->sole()->quantity, 0.001);
        $this->assertEqualsWithDelta(100, $this->product->fresh()->average_cost, 0.001);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function test_public_approval_observes_concurrent_approval_and_a_later_movement(bool $rest, bool $adjustment): void
    {
        if ($adjustment) {
            $this->user->givePermissionTo(Permission::findOrCreate('inventory_adjustment.*'));
            $expense = Subject::factory()->create(['type' => SubjectType::DEBTOR, 'is_permanent' => false]);
            Config::updateOrCreate(['fiscal_year_id' => $this->fiscalYearId, 'key' => 'inventory_adjustment'],
                ['value' => $expense->id, 'type' => 3, 'category' => 1, 'desc' => 'ضایعات کالا']);
            [$draft] = app(InventoryAdjustmentService::class)->saveDraft(null, $this->user, [
                'date' => $this->sale->date->toDateString(),
                'warehouse_id' => $this->purchase->warehouse_id,
                'reason' => InventoryAdjustmentReason::DEFECTIVE,
                'transactions' => [['product_id' => $this->product->id, 'quantity' => 5]],
            ]);
            $invoice = $draft->invoice;
        } else {
            $invoice = $this->sell([$this->productItem($this->product, 5, 150)], false)['invoice'];
        }
        $later = $this->sell([$this->productItem($this->product, 3, 150)], false)['invoice'];
        $permissions = ['api.access', 'invoices.change-status', 'invoices.approve'];
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $token = $this->user->createToken('Approver', $permissions)->plainTextToken;
        if ($rest) {
            config(['sanctum.guard' => []]);
        }

        $first = DB::connection();
        $documentCount = Document::count();
        $postedDocumentId = null;
        DB::listen(function (QueryExecuted $query) use ($first, $invoice, $later, &$postedDocumentId): void {
            if ($postedDocumentId !== null || $query->connectionName !== 'conflicts'
                || ! preg_match('/\bfrom\s+`?invoices`?/i', $query->sql)
                || ! in_array($invoice->id, $query->bindings)) {
                return;
            }

            // The request has read the draft row; commit both movements before
            // it can make its approval decision.
            DB::usingConnection($first->getName(), function () use ($invoice, $later, &$postedDocumentId): void {
                $service = app(InvoiceService::class);
                $service->changeInvoiceStatus($invoice->fresh(), 'approved', $this->user);
                $postedDocumentId = $invoice->fresh()->document_id;
                $service->changeInvoiceStatus($later->fresh(), 'approved');
            });
        });

        $response = DB::usingConnection('conflicts', fn () => $rest
            ? $this->withToken($token)->postJson(route('api.invoices.approve', [$this->fiscalYearId, $invoice->id]))
            : $this->post(route('invoices.change-status', [$invoice, 'approved'])));

        $this->assertNotNull($postedDocumentId, $response->getContent());
        if ($rest) {
            $response->assertOk()->assertJsonPath('data.document_id', $postedDocumentId);
        } else {
            $response->assertSessionHas('success', 'Invoice approved successfully.');
        }
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame($postedDocumentId, $invoice->fresh()->document_id);
        $this->assertSame(InvoiceStatus::APPROVED, $later->fresh()->status);
        $this->assertSame($documentCount + 2, Document::count());
        $this->assertEqualsWithDelta(60, $this->product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(60, $this->product->warehouseStocks()->sole()->quantity, 0.001);
    }

    public function test_rest_create_reports_concurrent_approval_after_the_draft_commits(): void
    {
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $token = $this->user->createToken('Approver', $permissions)->plainTextToken;
        config(['sanctum.guard' => []]);
        $number = ++$this->nextInvoiceNumber;
        $first = DB::connection()->getName();
        $documentCount = Document::count();
        $posted = null;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($first, $number, &$posted): void {
            if ($posted || $event->connectionName !== 'conflicts' || $event->connection->transactionLevel() !== 0) {
                return;
            }

            DB::usingConnection($first, function () use ($number, &$posted): void {
                $posted = Invoice::where('number', $number)->where('invoice_type', $this->purchase->invoice_type)->first();
                if ($posted) {
                    app(InvoiceService::class)->changeInvoiceStatus($posted, 'approved', $this->user);
                    $this->buy([$this->productItem($this->product, 5, 200)]);
                }
            });
        });

        $response = DB::usingConnection('conflicts', fn () => $this->withToken($token)->postJson(route('api.invoices.store', $this->fiscalYearId), [
            'invoice_type' => 'buy',
            'invoice_number' => $number,
            'document_number' => $number,
            'title' => 'Concurrent REST purchase',
            'date' => $this->sale->date->toDateString(),
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->purchase->warehouse_id,
            'approve' => true,
            'items' => [['item_type' => 'product', 'item_id' => $this->product->id, 'quantity' => 7, 'unit_price' => 300, 'unit_discount' => 0, 'vat' => 0]],
        ]));

        $this->assertNotNull($posted?->document_id, $response->getContent());
        $response->assertCreated()
            ->assertJsonPath('data.id', $posted->id)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.document_id', $posted->document_id)
            ->assertJsonPath('meta.approved', true)
            ->assertJsonPath('meta.document_id', $posted->document_id)
            ->assertJsonPath('meta.approval_errors', []);
        $this->assertSame($posted->document_id, $posted->fresh()->document_id);
        $this->assertSame($documentCount + 2, Document::count());
        $this->assertEqualsWithDelta(80, $this->product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(80, $this->product->warehouseStocks()->sole()->quantity, 0.001);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_mcp_approval_observes_an_overlapping_web_posting(bool $sameInvoice): void
    {
        $firstInvoice = $this->buy([$this->productItem($this->product, 5, 200)], false)['invoice'];
        $secondInvoice = $sameInvoice ? $firstInvoice : $this->buy([$this->productItem($this->product, 7, 300)], false)['invoice'];
        $this->user->givePermissionTo(Permission::findOrCreate('api.access'), Permission::findOrCreate('invoices.approve'));
        $token = $this->user->createToken('Approver', ['invoices.approve'])->plainTextToken;
        $first = DB::connection();
        $second = DB::connection('conflicts');
        $first->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $second->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $documentCount = Document::count();
        $postedDocumentId = null;

        // The web posting commits just as MCP attempts to acquire its first scope lock.
        // If MCP has already locked the invoice or opened a read snapshot, this exposes the inversion or stale read.
        $second->beforeExecuting(function (string $query, array $bindings, Connection $connection) use ($first, $firstInvoice, &$postedDocumentId): void {
            if ($postedDocumentId !== null || ! in_array('operation_lock_external_reference', $bindings, true)) {
                return;
            }
            DB::usingConnection($first->getName(), function () use ($firstInvoice, &$postedDocumentId): void {
                app(InvoiceService::class)->changeInvoiceStatus($firstInvoice->fresh(), 'approved', $this->user);
                $postedDocumentId = $firstInvoice->fresh()->document_id;
            });
        });

        $response = DB::usingConnection('conflicts', fn () => $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'approve_invoice', 'arguments' => [
                'fiscal_year_id' => $this->fiscalYearId,
                'invoice_id' => $secondInvoice->id,
                'confirm' => true,
            ]],
        ])->assertOk());

        $this->assertNotNull($postedDocumentId);
        $this->assertSame($postedDocumentId, $firstInvoice->fresh()->document_id);
        $this->assertSame(InvoiceStatus::APPROVED, $secondInvoice->fresh()->status);
        if ($sameInvoice) {
            $response->assertJsonPath('result.isError', true);
            $this->assertSame($documentCount + 1, Document::count());
            $this->assertEqualsWithDelta(73, $this->product->fresh()->quantity, 0.001);
            $this->assertEqualsWithDelta((68 * 100 + 5 * 200) / 73, $this->product->fresh()->average_cost, 0.01);
        } else {
            $this->assertNotSame(true, $response->json('result.isError'));
            $this->assertSame($documentCount + 2, Document::count());
            $this->assertEqualsWithDelta(80, $this->product->fresh()->quantity, 0.001);
            $this->assertEqualsWithDelta((68 * 100 + 5 * 200 + 7 * 300) / 80, $this->product->fresh()->average_cost, 0.01);
        }
        $this->assertEqualsWithDelta($this->product->fresh()->quantity, $this->product->warehouseStocks()->sole()->quantity, 0.001);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function test_rest_approval_observes_an_overlapping_posting(bool $approveAtCreation, bool $laterMovement): void
    {
        $date = $this->sale->date;
        $firstInvoice = $this->buy(
            [$this->productItem($this->product, 5, 200)],
            false,
            number: $laterMovement ? $this->nextInvoiceNumber + 100 : null,
            date: ($laterMovement ? $date->copy()->addDay() : $date)->toDateString(),
        )['invoice'];
        $secondInvoice = $approveAtCreation ? null : $this->buy([$this->productItem($this->product, 7, 300)], false, date: $date->toDateString())['invoice'];
        $permissions = ['api.access', 'invoices.store', 'invoices.approve'];
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $token = $this->user->createToken('Approver', $permissions)->plainTextToken;
        // Fixtures use a web session; REST requests must authenticate the bearer token.
        config(['sanctum.guard' => []]);
        $first = DB::connection();
        $second = DB::connection('conflicts');
        $second->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $documentCount = Document::count();
        $postedDocumentId = null;

        $second->beforeExecuting(function (string $query, array $bindings) use ($first, $firstInvoice, &$postedDocumentId): void {
            if ($postedDocumentId !== null || ! in_array('operation_lock_external_reference', $bindings, true)) {
                return;
            }
            DB::usingConnection($first->getName(), function () use ($firstInvoice, &$postedDocumentId): void {
                app(InvoiceService::class)->changeInvoiceStatus($firstInvoice->fresh(), 'approved', $this->user);
                $postedDocumentId = $firstInvoice->fresh()->document_id;
            });
        });

        $response = DB::usingConnection('conflicts', fn () => $approveAtCreation
            ? $this->withToken($token)->postJson(route('api.invoices.store', $this->fiscalYearId), [
                'invoice_type' => 'buy',
                'invoice_number' => ++$this->nextInvoiceNumber,
                'document_number' => $this->nextInvoiceNumber,
                'title' => 'Concurrent REST purchase',
                'date' => $date->toDateString(),
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->purchase->warehouse_id,
                'approve' => true,
                'confirm' => true,
                'items' => [['item_type' => 'product', 'item_id' => $this->product->id, 'quantity' => 7, 'unit_price' => 300, 'unit_discount' => 0, 'vat' => 0]],
            ])
            : $this->withToken($token)->postJson(route('api.invoices.approve', [$this->fiscalYearId, $secondInvoice->id]), ['confirm' => true]));

        $this->assertNotNull($postedDocumentId, $response->getContent());
        $this->assertSame($postedDocumentId, $firstInvoice->fresh()->document_id);
        if ($laterMovement) {
            $response->assertUnprocessable()->assertJsonValidationErrors('invoice');
            if (! $approveAtCreation) {
                $response->assertJsonValidationErrors('status');
            }
            $secondInvoice ??= Invoice::where('number', $this->nextInvoiceNumber)->where('invoice_type', $firstInvoice->invoice_type)->sole();
            $this->assertFalse($secondInvoice->fresh()->status->isApproved());
            $this->assertNull($secondInvoice->fresh()->document_id);
            $this->assertSame($documentCount + 1, Document::count());
            $this->assertEqualsWithDelta(73, $this->product->fresh()->quantity, 0.001);
            $this->assertEqualsWithDelta((68 * 100 + 5 * 200) / 73, $this->product->fresh()->average_cost, 0.01);
        } else {
            $response->assertStatus($approveAtCreation ? 201 : 200);
            $secondInvoice ??= Invoice::findOrFail($response->json('data.id'));
            $this->assertSame(InvoiceStatus::APPROVED, $secondInvoice->fresh()->status);
            $this->assertSame($documentCount + 2, Document::count());
            $this->assertEqualsWithDelta(80, $this->product->fresh()->quantity, 0.001);
            $this->assertEqualsWithDelta((68 * 100 + 5 * 200 + 7 * 300) / 80, $this->product->fresh()->average_cost, 0.01);
        }
        $this->assertEqualsWithDelta($this->product->fresh()->quantity, $this->product->warehouseStocks()->sole()->quantity, 0.001);
    }

    public function test_draft_creation_rechecks_a_reference_claimed_by_another_connection(): void
    {
        $first = DB::connection();
        $create = fn (int $number) => InvoiceService::createInvoice($this->user, [
            'title' => 'Purchase',
            'date' => $this->purchase->date->toDateString(),
            'invoice_type' => $this->purchase->invoice_type,
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->purchase->warehouse_id,
            'number' => $number,
            'external_reference_id' => 'order:123',
        ], [$this->productItem($this->product, 1, 120)]);

        DB::connection('conflicts')->beforeExecuting(function (string $query, array $bindings) use ($first, $create): void {
            if (in_array('operation_lock_external_reference', $bindings, true)) {
                DB::usingConnection($first->getName(), fn () => $create(9101));
            }
        });

        $this->assertThrows(
            fn () => DB::usingConnection('conflicts', fn () => $create(9102)),
            fn (ValidationException $exception) => isset($exception->errors()['external_reference_id']),
        );
        $this->assertEquals(9101, Invoice::where('external_reference_id', 'order:123')->sole()->number);
    }

    public function test_posting_lock_blocks_same_year_but_allows_another_fiscal_year(): void
    {
        $otherYear = FiscalYear::factory()->create(['year' => 1404]);
        $second = DB::connection('conflicts');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');

        DB::transaction(function () use ($otherYear, $second): void {
            FiscalYearOperationLockService::lockInventoryPostingScope($this->fiscalYearId);

            DB::usingConnection('conflicts', function () use ($otherYear, $second): void {
                $second->transaction(function () use ($otherYear): void {
                    FiscalYearOperationLockService::lockInventoryPostingScope($otherYear->id);
                });

                try {
                    $second->transaction(function (): void {
                        FiscalYearOperationLockService::lockInventoryPostingScope($this->fiscalYearId);
                    });
                    $this->fail('A posting in the same fiscal year must wait.');
                } catch (QueryException $exception) {
                    $this->assertSame(1205, $exception->errorInfo[1]);
                }
            });
        });

        DB::usingConnection('conflicts', fn () => $second->transaction(fn () => FiscalYearOperationLockService::lockInventoryPostingScope($this->fiscalYearId)));
    }

    public function test_lock_records_are_excluded_from_fiscal_year_configuration(): void
    {
        DB::transaction(function (): void {
            FiscalYearOperationLockService::lockExternalReferenceScope($this->fiscalYearId);
            FiscalYearOperationLockService::lockInventoryPostingScope($this->fiscalYearId);
        });

        $this->assertSame(2, DB::table('configs')->where('fiscal_year_id', $this->fiscalYearId)
            ->where('category', Config::OPERATION_LOCK_CATEGORY)->count());
        $this->assertFalse(Config::where('category', Config::OPERATION_LOCK_CATEGORY)->exists());
        $export = FiscalYearService::exportData($this->fiscalYearId, ['configs']);
        $this->assertNotContains(Config::OPERATION_LOCK_CATEGORY, array_column($export['configs'], 'category'));
    }

    public function test_draft_creation_and_edit_do_not_wait_for_posting_lock(): void
    {
        DB::connection('conflicts')->statement('SET SESSION innodb_lock_wait_timeout = 1');

        DB::transaction(function (): void {
            FiscalYearOperationLockService::lockInventoryPostingScope($this->fiscalYearId);

            DB::usingConnection('conflicts', function (): void {
                $invoice = $this->buy([$this->productItem($this->product, 5, 120)], false)['invoice'];
                InvoiceService::updateInvoice($invoice->id, [
                    'title' => 'Draft edit',
                    'date' => $invoice->date->toDateString(),
                    'invoice_type' => $invoice->invoice_type,
                    'customer_id' => $invoice->customer_id,
                    'warehouse_id' => $invoice->warehouse_id,
                    'number' => $invoice->number,
                ], [$this->productItem($this->product, 7, 120)]);

                $this->assertEquals(7, $invoice->items()->sole()->quantity);
                $this->assertNull($invoice->fresh()->document_id);
            });
        });

        $this->assertEqualsWithDelta(68, $this->product->fresh()->quantity, 0.001);
    }

    public function test_adjustment_drafts_and_warehouse_transfers_share_the_posting_protocol(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('inventory_adjustment.*'));
        $source = Warehouse::findOrFail($this->purchase->warehouse_id);
        $destination = Warehouse::create(['name' => 'Destination', 'code' => 'DEST']);
        $service = app(InventoryAdjustmentService::class);
        $data = [
            'date' => $this->sale->date->toDateString(),
            'warehouse_id' => $source->id,
            'reason' => InventoryAdjustmentReason::DEFECTIVE,
            'transactions' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ];
        DB::connection('conflicts')->statement('SET SESSION innodb_lock_wait_timeout = 1');

        DB::transaction(function () use ($service, $data, $source, $destination): void {
            FiscalYearOperationLockService::lockInventoryPostingScope($this->fiscalYearId);

            DB::usingConnection('conflicts', function () use ($service, $data, $source, $destination): void {
                [$draft] = $service->saveDraft(null, $this->user, $data);
                $version = InventoryAdjustmentService::editVersion($draft->invoice()->firstOrFail());
                [$draft] = $service->saveDraft($draft, $this->user, $data + ['edit_version' => $version]);
                $this->assertNull($draft->invoice->document_id);

                foreach ([
                    fn () => $service->changeStatus($draft->invoice, InvoiceStatus::APPROVED, $this->user),
                    fn () => app(WarehouseService::class)->transfer($this->product, $source, $destination, 1),
                ] as $post) {
                    try {
                        $post();
                        $this->fail('Inventory posting must wait for the fiscal-year lock.');
                    } catch (QueryException $exception) {
                        $this->assertSame(1205, $exception->errorInfo[1]);
                    }
                }

                $service->deleteDraft($draft);
            });
        });

        $this->assertEqualsWithDelta(68, $this->product->fresh()->quantity, 0.001);
    }

    public function test_unapproved_void_edit_does_not_wait_for_posting_lock(): void
    {
        $service = app(InvoiceService::class);
        $void = $service->voidInvoice($this->sale, $this->user, $this->sale->date->addDay()->toDateString(), ++$this->nextInvoiceNumber)['invoice'];
        $service->changeInvoiceStatus($void, 'unapproved', $this->user);
        $void->refresh();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $void->status);
        $this->assertNotNull($this->sale->fresh()->warehouse_id);
        $documentCount = Document::count();
        $stock = $this->product->fresh()->warehouseStocks()->sole();
        DB::connection('conflicts')->statement('SET SESSION innodb_lock_wait_timeout = 1');

        DB::transaction(function () use ($void, $service): void {
            FiscalYearOperationLockService::lockInventoryPostingScope($this->fiscalYearId);

            DB::usingConnection('conflicts', function () use ($void, $service): void {
                $draft = Invoice::findOrFail($void->id);
                $this->assertNull($service->updateVoidMetadata(
                    $draft,
                    $draft->date->toDateString(),
                    (string) $draft->number,
                    'Draft void edit',
                    true,
                    editVersion: InvoiceService::editVersion($draft),
                ));
                $this->assertSame('Draft void edit', $draft->fresh()->title);
            });
        });

        $this->assertSame(InvoiceStatus::UNAPPROVED, $void->fresh()->status);
        $this->assertNull($void->fresh()->document_id);
        $this->assertSame($documentCount, Document::count());
        $this->assertEqualsWithDelta(68, $this->product->fresh()->quantity, 0.001);
        $this->assertEquals($stock->quantity, $stock->fresh()->quantity);
        $this->assertEquals($stock->average_cost, $stock->fresh()->average_cost);
    }

    public function test_void_edit_rechecks_approval_before_writing_without_posting_lock(): void
    {
        $service = app(InvoiceService::class);
        $void = $service->voidInvoice($this->sale, $this->user, $this->sale->date->addDay()->toDateString(), ++$this->nextInvoiceNumber)['invoice'];
        $service->changeInvoiceStatus($void, 'unapproved', $this->user);
        $void->refresh();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $void->status);
        $first = DB::connection();
        $postedDocumentId = null;
        DB::connection('conflicts')->beforeStartingTransaction(function () use ($first, $service, $void, &$postedDocumentId): void {
            if ($postedDocumentId !== null) {
                return;
            }

            DB::usingConnection($first->getName(), function () use ($service, $void, &$postedDocumentId): void {
                $service->changeInvoiceStatus($void->fresh(), 'approved', $this->user);
                $postedDocumentId = $void->fresh()->document_id;
            });
        });

        $this->assertThrows(
            fn () => DB::usingConnection('conflicts', fn () => $service->updateVoidMetadata(
                $void,
                $void->date->toDateString(),
                (string) $void->number,
                'Stale draft edit',
                true,
            )),
            ValidationException::class,
            'The invoice has changed. Reload it before editing.',
        );

        $this->assertNotNull($postedDocumentId);
        $this->assertSame(InvoiceStatus::APPROVED, $void->fresh()->status);
        $this->assertSame($postedDocumentId, $void->fresh()->document_id);
        $this->assertSame($void->title, $void->fresh()->title);
        $this->assertEqualsWithDelta(70, $this->product->fresh()->quantity, 0.001);
    }

    private function resolveConflicts(): void
    {
        DB::usingConnection('conflicts', fn () => $this->post(route('invoices.group-action', $this->purchase))
            ->assertRedirect(route('invoices.show', $this->purchase)));
    }

    private function assertReversed(Invoice ...$invoices): void
    {
        foreach ($invoices as $invoice) {
            $this->assertSame(InvoiceStatus::APPROVED_INACTIVE, $invoice->fresh()->status);
            $this->assertNull($invoice->fresh()->document_id);
            $this->assertDatabaseMissing('documents', ['id' => $invoice->document_id]);
            $this->assertDatabaseMissing('transactions', ['document_id' => $invoice->document_id]);
        }
    }

    private function assertInventoryAndMoadianHistoryAfterResolution(): void
    {
        $this->assertEqualsWithDelta(50, $this->product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(50, $this->product->warehouseStocks()->sole()->quantity, 0.001);
        $this->assertSame(['status' => 'SUCCESS'], $this->sale->moadianHistories()->sole()->data);
    }
}
