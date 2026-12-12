<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_payment_grants_and_token_abilities_move_to_payments_permissions_without_changing_the_payments_table(): void
    {
        $paymentColumns = Schema::getColumnListing('payments');

        $legacyPaymentWildcard = Permission::findOrCreate('invoices.payments.*', 'web');
        $legacyInvoiceWildcard = Permission::findOrCreate('invoices.*', 'web');
        $legacyPaymentStore = Permission::findOrCreate('invoices.payments.store', 'web');

        $legacyPaymentRole = Role::create(['name' => 'Legacy payment role', 'guard_name' => 'web']);
        $legacyPaymentRole->givePermissionTo($legacyPaymentWildcard);
        $legacySellerRole = Role::create(['name' => 'Legacy seller role', 'guard_name' => 'web']);
        $legacySellerRole->givePermissionTo($legacyInvoiceWildcard);

        $user = User::factory()->create();
        $user->givePermissionTo($legacyPaymentStore);
        $token = $user->createToken('Legacy payment token', ['invoices.payments.store']);

        $migration = require database_path('migrations/2026_12_12_000001_unify_payment_permissions.php');
        $migration->up();

        $paymentsWildcard = Permission::findByName('payments.*', 'web');
        $this->assertTrue($legacyPaymentRole->fresh()->hasPermissionTo($paymentsWildcard));
        $this->assertTrue($legacySellerRole->fresh()->hasPermissionTo($paymentsWildcard));
        $this->assertTrue($user->fresh()->can('payments.store'));
        $this->assertDatabaseMissing('permissions', ['name' => 'invoices.payments.*', 'guard_name' => 'web']);
        $this->assertDatabaseMissing('permissions', ['name' => 'invoices.payments.store', 'guard_name' => 'web']);
        $this->assertSame(
            ['payments.store'],
            json_decode(DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->value('abilities'), true)
        );
        $this->assertSame($paymentColumns, Schema::getColumnListing('payments'));
        $this->assertContains('status', $paymentColumns);
        $this->assertContains('invoice_unapproved_at', $paymentColumns);
    }
}
