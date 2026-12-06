<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Extensions\Events\VoidInvoiceCreated;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GroupActionService;
use App\Services\InvoiceService;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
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
        $this->buy([$this->productItem($this->product, 10, 100)]);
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
        $this->assertEqualsWithDelta(28, $this->product->fresh()->quantity, 0.001);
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
            } catch (DeadlockException $exception) {
                // Laravel wraps lock timeouts from the nested status-change transaction.
                $lockError = $exception->getPrevious()->errorInfo[1] ?? null;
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
        $this->assertEqualsWithDelta(30, $this->product->fresh()->quantity, 0.001);

        $this->resolveConflicts();
        $this->assertReversed($this->purchase, $this->sale, $void);
        $this->assertInventoryAndMoadianHistoryAfterResolution();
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
        $this->assertEqualsWithDelta(10, $this->product->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta(10, $this->product->warehouseStocks()->sole()->quantity, 0.001);
        $this->assertSame(['status' => 'SUCCESS'], $this->sale->moadianHistories()->sole()->data);
    }
}
