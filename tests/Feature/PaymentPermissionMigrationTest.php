<?php

namespace Tests\Feature;

use App\Mcp\Auth\AuthContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICE_PAYMENT_ACTIONS = [
        'payments.store',
        'payments.search-subjects',
        'payments.store-cheque',
        'payments.update',
        'payments.destroy',
    ];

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
        $user->givePermissionTo(Permission::findOrCreate('invoices.payments.change-status'));
        $token = $user->createToken('Legacy payment token', ['invoices.payments.store']);
        $patternToken = $user->createToken('Legacy payment pattern', ['invoices.payments.st*']);

        $paymentUser = User::factory()->create()->assignRole($legacyPaymentRole);
        $seller = User::factory()->create()->assignRole($legacySellerRole);
        $approver = User::factory()->create()->assignRole($legacyPaymentRole);
        $approver->givePermissionTo(['payments.index', 'payments.change-status']);
        $paymentToken = $paymentUser->createToken('Legacy invoice payments', ['invoices.payments.*']);
        $sellerToken = $seller->createToken('Legacy invoices', ['invoices.*']);
        $approverToken = $approver->createToken('Legacy approver', ['invoices.payments.*', 'payments.change-status']);

        $migration = require database_path('migrations/2026_12_12_000001_unify_payment_permissions.php');
        $migration->up();

        foreach ([$paymentUser->fresh(), $seller->fresh()] as $invoiceUser) {
            foreach (self::INVOICE_PAYMENT_ACTIONS as $ability) {
                $this->assertTrue($invoiceUser->can($ability), $ability);
            }

            $this->assertFalse($invoiceUser->can('payments.index'));
            $this->assertFalse($invoiceUser->can('payments.change-status'));
            $this->assertFalse($invoiceUser->can('payments.*'));
        }

        $this->assertTrue($seller->fresh()->can('invoices.show'));
        $this->assertTrue($approver->fresh()->can('payments.index'));
        $this->assertTrue($approver->fresh()->can('payments.change-status'));
        $user = $user->fresh();
        $this->assertTrue($user->can('payments.store'));
        $this->assertFalse($user->can('payments.update'));
        $this->assertFalse($user->can('payments.change-status'));
        $this->assertSame(['invoices.payments.*', ...self::INVOICE_PAYMENT_ACTIONS], $paymentToken->accessToken->fresh()->abilities);
        $this->assertSame(['invoices.payments.st*', 'payments.store', 'payments.store-cheque'], $patternToken->accessToken->fresh()->abilities);
        $this->assertSame(['invoices.*', ...self::INVOICE_PAYMENT_ACTIONS], $sellerToken->accessToken->fresh()->abilities);
        $this->assertSame(['invoices.payments.*', 'payments.change-status', ...self::INVOICE_PAYMENT_ACTIONS], $approverToken->accessToken->fresh()->abilities);
        $this->assertSame(['invoices.payments.store', 'payments.store'], $token->accessToken->fresh()->abilities);
        $this->assertSame($paymentColumns, Schema::getColumnListing('payments'));
        $this->assertContains('status', $paymentColumns);
        $this->assertContains('invoice_unapproved_at', $paymentColumns);
    }

    public function test_existing_role_and_restricted_token_work_in_both_releases_against_the_upgraded_database(): void
    {
        $role = Role::create(['name' => 'Invoice payment recorder', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::findOrCreate('invoices.payments.store', 'web'));
        $user = User::factory()->create()->assignRole($role);
        $token = $user->createToken('Restricted payment token', ['invoices.payments.store'])->accessToken;

        $migration = require database_path('migrations/2026_12_12_000001_unify_payment_permissions.php');
        $migration->up();

        // A release rollback serves the old code against the upgraded database without running down().
        $context = new AuthContext($user->fresh(), $token->fresh()->abilities);
        $this->assertTrue($context->can('invoices.payments.store'));
        $this->assertTrue($context->can('payments.store'));
        $this->assertFalse($context->can('payments.change-status'));
        $this->assertFalse($context->can('payments.update'));

        $migration->down();
        $migration->up();

        $this->assertSame(['invoices.payments.store', 'payments.store'], $token->fresh()->abilities);
        $this->assertTrue($user->fresh()->can('invoices.payments.store'));
        $this->assertTrue($user->fresh()->can('payments.store'));
    }

    public function test_bare_parent_and_combined_legacy_grants_preserve_their_original_scope(): void
    {
        $parent = User::factory()->create()->givePermissionTo(Permission::findOrCreate('invoices.payments'));
        $combined = User::factory()->create()->givePermissionTo(Permission::findOrCreate('invoices.payments,ancillary-costs.store'));
        $this->assertTrue($parent->can('invoices.payments.destroy'));
        $this->assertTrue($combined->can('invoices.payments.store'));
        $this->assertTrue($combined->can('invoices.ancillary-costs.store'));
        $this->assertFalse($combined->can('invoices.payments.update'));

        $migration = require database_path('migrations/2026_12_12_000001_unify_payment_permissions.php');
        $migration->up();

        $parent = $parent->fresh();
        foreach (self::INVOICE_PAYMENT_ACTIONS as $ability) {
            $this->assertTrue($parent->can($ability), $ability);
        }

        $combined = $combined->fresh();
        $this->assertTrue($combined->can('payments.store'));
        $this->assertTrue($combined->can('invoices.ancillary-costs.store'));
        $this->assertFalse($combined->can('payments.update'));
        foreach ([$parent, $combined] as $user) {
            $this->assertTrue($user->can('invoices.payments.store'));
            $this->assertFalse($user->can('payments.index'));
            $this->assertFalse($user->can('payments.change-status'));
        }
    }
}
