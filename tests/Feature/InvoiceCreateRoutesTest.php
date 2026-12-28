<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InvoiceCreateRoutesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $year = FiscalYear::factory()->create();
        $this->user = User::factory()->create();
        $year->users()->attach($this->user);
        config(['active-fiscal-year-id' => $year->id]);
        $this->withCookies(['active-fiscal-year-id' => $year->id]);
        $subject = Subject::factory()->create(['fiscal_year_id' => $year->id]);
        config(['amir.inventory' => $subject->id, 'amir.cust_subject' => $subject->id]);
        $this->actingAs($this->user);
    }

    public function test_create_routes_use_the_path_type_and_the_existing_permission(): void
    {
        $this->get('/invoices/sell/create')->assertForbidden();
        $this->get('/invoices/create')->assertForbidden();

        foreach (['invoices.create', 'invoices.*'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));

            foreach (['sell', 'buy', 'return_sell', 'return_buy', 'beginning_inventory'] as $type) {
                $url = '/invoices/'.$type.'/create';
                $this->assertSame(url($url), route('invoices.create', ['invoice_type' => $type]));
                $this->get($url.'?invoice_type=void')
                    ->assertOk()->assertViewIs('invoices.create')->assertViewHas('invoice_type', $type)
                    ->assertSee('action="'.route('invoices.store', ['invoice_type' => $type]).'"', false);
            }

            foreach (['/invoices/create', '/invoices/create?invoice_type=sell'] as $url) {
                $this->get($url)->assertOk()->assertViewIs('invoices.select-type')
                    ->assertSee(__('Please select invoice type to create an invoice'));
            }

            $this->user->revokePermissionTo($permission);
        }

        $this->get('/invoices/unknown/create')->assertNotFound();
        $this->get('/invoices/void/create')->assertNotFound();
    }

    public function test_create_type_selection_uses_its_own_permission(): void
    {
        foreach (['invoices.create.select', 'invoices.create.*'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));

            foreach (['/invoices/create', '/invoices/create?invoice_type=sell'] as $url) {
                $this->get($url)->assertOk()->assertViewIs('invoices.select-type')
                    ->assertSee(__('Please select invoice type to create an invoice'));
            }

            $this->user->revokePermissionTo($permission);
        }
    }

    public function test_create_routes_preserve_query_parameters(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.create'));
        $customer = Customer::factory()->create();
        $purchase = Invoice::create([
            'invoice_type' => InvoiceType::BUY,
            'number' => 1,
            'date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'creator_id' => $this->user->id,
            'status' => InvoiceStatus::APPROVED,
            'subtraction' => 0,
            'vat' => 0,
        ]);

        $this->get('/invoices/buy/create?service_buy=1')->assertOk()->assertViewHas('isServiceBuy', true);
        $this->get('/invoices/return_buy/create?service_buy=1&returned_invoice_id='.$purchase->id)
            ->assertOk()->assertViewHas('isReturnServiceBuy', true)
            ->assertViewHas('prefilledReturnedInvoiceId', $purchase->id)
            ->assertViewHas('lockReturnedInvoiceSelection', true);
        $this->get('/invoices/beginning_inventory/create?return_to=%2Fonboarding%2Fwizard')
            ->assertOk()->assertSee('name="return_to" value="/onboarding/wizard"', false);
    }
}
