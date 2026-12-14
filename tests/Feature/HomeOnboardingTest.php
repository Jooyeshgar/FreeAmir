<?php

namespace Tests\Feature;

use App\Enums\BankAccountType;
use App\Enums\CustomerType;
use App\Enums\InvoiceType;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\Subject;
use App\Models\User;
use App\Services\OnboardingService;
use Database\Seeders\ConfigSeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HomeOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $fiscalYear;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $company = Company::factory()->create(['name' => 'Onboarding Test Co']);
        $this->fiscalYear = FiscalYear::query()->create([
            'company_id' => $company->id,
            'year' => 1405,
        ]);

        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->fiscalYear->id);

        foreach ([
            'home',
            'documents.index',
            'documents.show',
            'documents.create',
            'customers.index',
            'customers.create',
            'products.index',
            'products.create',
            'services.index',
            'services.create',
            'invoices.index',
            'invoices.create',
            'subjects.index',
            'subjects.create',
            'bank-accounts.index',
            'bank-accounts.create',
        ] as $permissionName) {
            Permission::findOrCreate($permissionName, 'web');
            $this->user->givePermissionTo($permissionName);
        }
    }

    public function test_fresh_company_shows_onboarding_checklist_with_action_buttons(): void
    {
        $response = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', (string) $this->fiscalYear->id)
            ->get(route('home'));

        $response->assertOk();
        $response->assertSee('data-onboarding-checklist', false);
        $response->assertSee('data-onboarding-hide-now', false);
        $response->assertSee('data-onboarding-dismiss', false);
        $response->assertSee('data-onboarding-step="banks"', false);
        $response->assertSee('data-onboarding-step="customers"', false);
        $response->assertSee('data-onboarding-step="partners"', false);
        $response->assertSee('data-onboarding-step="inventory"', false);
        $response->assertSee('data-onboarding-step="opening"', false);
        $response->assertSee('data-onboarding-wizard-link', false);
        $response->assertSee(route('onboarding.wizard'), false);
    }

    public function test_steps_complete_automatically_and_hide_when_all_done(): void
    {
        $this->actingAs($this->user);
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        app(SubjectSeeder::class)->run($this->fiscalYear->id);
        app(ConfigSeeder::class)->run($this->fiscalYear->id);

        $service = app(OnboardingService::class);
        $initial = $service->forUser($this->user);

        $this->assertNotNull($initial);
        $this->assertSame(0, $initial['completedCount']);
        $this->assertSame(5, $initial['totalCount']);
        $this->assertTrue($initial['steps'][0]['current']); // banks is first incomplete

        $bank = Bank::query()->create([
            'name' => 'Melli',
            'fiscal_year_id' => $this->fiscalYear->id,
        ]);
        BankAccount::query()->create([
            'name' => 'Main account',
            'number' => '1234567890',
            'type' => BankAccountType::cases()[0],
            'bank_id' => $bank->id,
        ]);

        $customerGroup = CustomerGroup::factory()->create(['fiscal_year_id' => $this->fiscalYear->id]);
        Customer::factory()->create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'group_id' => $customerGroup->id,
        ]);

        $partnersRoot = Subject::query()->where('code', '068')->whereNull('parent_id')->firstOrFail();
        Subject::query()->create([
            'name' => 'Partner One',
            'code' => '068002',
            'parent_id' => $partnersRoot->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'type' => $partnersRoot->type,
            'is_permanent' => true,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'number' => 1,
            'date' => now()->toDateString(),
            'invoice_type' => InvoiceType::BEGINNING_INVENTORY,
            'amount' => 100000,
            'vat' => 0,
            'subtraction' => 0,
            'creator_id' => $this->user->id,
            'fiscal_year_id' => $this->fiscalYear->id,
        ]);

        $mid = $service->forUser($this->user);
        $this->assertNotNull($mid);
        $this->assertSame(4, $mid['completedCount']);
        $this->assertTrue($mid['steps'][4]['current']); // opening is now current

        Document::withoutGlobalScopes()->create([
            'number' => 1,
            'title' => __('Opening Document'),
            'date' => now()->toDateString(),
            'creator_id' => $this->user->id,
            'fiscal_year_id' => $this->fiscalYear->id,
        ]);

        // All 5 steps completed -> checklist disappears automatically without mutating user state.
        $this->assertNull($service->forUser($this->user));
        $this->assertNull($this->user->fresh()->onboarding_dismissed_at);

        $response = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', (string) $this->fiscalYear->id)
            ->get(route('home'));

        $response->assertOk();
        $response->assertDontSee('data-onboarding-checklist', false);

        // Switching to a fresh second company must still show onboarding for that company.
        $secondCompany = Company::factory()->create(['name' => 'Second Co']);
        $secondFiscalYear = FiscalYear::query()->create([
            'company_id' => $secondCompany->id,
            'year' => 1405,
        ]);
        $this->user->fiscalYears()->attach($secondFiscalYear->id);

        config(['active-fiscal-year-id' => $secondFiscalYear->id]);
        $secondState = $service->forUser($this->user);
        $this->assertNotNull($secondState);
        $this->assertSame(0, $secondState['completedCount']);
    }

    public function test_user_can_permanently_dismiss_onboarding_checklist(): void
    {
        $dismissResponse = $this->actingAs($this->user)
            ->postJson(route('home.onboarding.dismiss'));

        $dismissResponse->assertOk()->assertJson(['dismissed' => true]);

        $this->user->refresh();
        $this->assertNotNull($this->user->onboarding_dismissed_at);

        $homeResponse = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', (string) $this->fiscalYear->id)
            ->get(route('home'));

        $homeResponse->assertOk();
        $homeResponse->assertDontSee('data-onboarding-checklist', false);
        $homeResponse->assertSee('data-header-onboarding-wizard-link', false);
    }

    public function test_onboarding_respects_user_permissions(): void
    {
        $limitedUser = User::factory()->create();
        $limitedUser->fiscalYears()->attach($this->fiscalYear->id);
        $limitedUser->givePermissionTo(['home', 'customers.index', 'customers.create']);

        $this->actingAs($limitedUser);
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);

        $state = app(OnboardingService::class)->forUser($limitedUser);

        $this->assertNotNull($state);
        $this->assertSame(['customers'], array_column($state['steps'], 'key'));
    }

    public function test_core_index_pages_show_onboarding_empty_states_and_switch_to_filtered_state(): void
    {
        $cookie = (string) $this->fiscalYear->id;

        foreach ([
            route('customers.index') => route('customers.create'),
            route('products.index') => route('products.create'),
            route('services.index') => route('services.create'),
            route('documents.index') => route('documents.create'),
            route('bank-accounts.index') => route('bank-accounts.create'),
            route('invoices.index', ['invoice_type' => 'sell']) => route('invoices.create', ['invoice_type' => 'sell']),
        ] as $indexUrl => $createUrl) {
            $response = $this->actingAs($this->user)
                ->withCookie('active-fiscal-year-id', $cookie)
                ->get($indexUrl);

            $response->assertOk();
            $response->assertSee('data-empty-state="onboarding"', false);
            $response->assertSee($createUrl, false);
        }

        // When a search filter is active on an empty list, show the filtered empty state instead.
        $filteredResponse = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->get(route('customers.index', ['name' => 'NonExistent']));

        $filteredResponse->assertOk();
        $filteredResponse->assertSee('data-empty-state="filtered"', false);
        $filteredResponse->assertDontSee('data-empty-state="onboarding"', false);
    }

    public function test_invoice_empty_state_shows_live_prerequisites_with_safe_return_to_links(): void
    {
        $cookie = (string) $this->fiscalYear->id;
        $sellUrl = route('invoices.index', ['invoice_type' => 'sell']);

        $response = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->get($sellUrl);

        $response->assertOk();
        $response->assertSee('data-empty-state-prerequisites', false);
        $response->assertSee('data-prerequisite-item="customer" data-prerequisite-done="0"', false);
        $response->assertSee('data-prerequisite-item="catalog" data-prerequisite-done="0"', false);
        $response->assertSee('return_to=%2Finvoices%3Finvoice_type%3Dsell', false);

        // Only missing prerequisites are shown after a customer is created.
        $customerGroup = CustomerGroup::factory()->create(['fiscal_year_id' => $this->fiscalYear->id]);
        Customer::factory()->create([
            'fiscal_year_id' => $this->fiscalYear->id,
            'group_id' => $customerGroup->id,
        ]);

        $afterCustomer = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->get($sellUrl);

        $afterCustomer->assertOk();
        $afterCustomer->assertDontSee('data-prerequisite-item="customer"', false);
        $afterCustomer->assertSee('data-prerequisite-item="catalog" data-prerequisite-done="0"', false);

        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        Product::factory()->create();

        $this->withCookie('active-fiscal-year-id', $cookie)
            ->get($sellUrl)
            ->assertOk()
            ->assertDontSee('data-empty-state-prerequisites', false)
            ->assertSee(route('invoices.create', ['invoice_type' => 'sell']), false);

        // Verify safeReturnUrl rejects external, protocol-relative, and control-character bypass URLs.
        $this->assertSame('/invoices?invoice_type=sell', OnboardingService::safeReturnUrl('/invoices?invoice_type=sell'));
        $this->assertNull(OnboardingService::safeReturnUrl('https://evil.example/phish'));
        $this->assertNull(OnboardingService::safeReturnUrl('//evil.example/phish'));
        $this->assertNull(OnboardingService::safeReturnUrl('/\\evil.example'));
        $this->assertNull(OnboardingService::safeReturnUrl("/\t/evil.example"));
        $this->assertNull(OnboardingService::safeReturnUrl("/\n/evil.example"));
        $this->assertNull(OnboardingService::safeReturnUrl("/\r/evil.example"));
        $this->assertNull(OnboardingService::safeReturnUrl('/ /evil.example'));
    }

    public function test_store_actions_honor_safe_return_to_and_reject_external_redirects(): void
    {
        foreach (['customers.store', 'products.store', 'services.store'] as $perm) {
            Permission::findOrCreate($perm, 'web');
            $this->user->givePermissionTo($perm);
        }

        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        app(SubjectSeeder::class)->run($this->fiscalYear->id);
        app(ConfigSeeder::class)->run($this->fiscalYear->id);

        $cookie = (string) $this->fiscalYear->id;
        $customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYear->id]);
        $productGroup = ProductGroup::factory()->create(['fiscal_year_id' => $this->fiscalYear->id]);
        $serviceGroup = ServiceGroup::factory()->create(['fiscal_year_id' => $this->fiscalYear->id]);

        // Valid internal return_to on customer, product, and service store endpoints.
        $customerType = CustomerType::valueNames()[0];

        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('customers.store'), [
                'name' => 'Return Customer',
                'group_id' => $customerGroup->id,
                'type' => $customerType,
                'return_to' => '/invoices?invoice_type=sell',
            ])
            ->assertRedirect('/invoices?invoice_type=sell');

        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('products.store'), [
                'code' => '1001',
                'name' => 'Return Product',
                'group' => $productGroup->id,
                'return_to' => '/invoices?invoice_type=sell',
            ])
            ->assertRedirect('/invoices?invoice_type=sell');

        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('services.store'), [
                'code' => '2001',
                'name' => 'Return Service',
                'group' => $serviceGroup->id,
                'return_to' => '/',
            ])
            ->assertRedirect('/');

        // External / protocol-relative return_to must be ignored and fall back to index.
        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('customers.store'), [
                'name' => 'Unsafe Customer',
                'group_id' => $customerGroup->id,
                'type' => $customerType,
                'return_to' => 'https://evil.example/phish',
            ])
            ->assertRedirect(route('customers.index'));

        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('products.store'), [
                'code' => '1002',
                'name' => 'Unsafe Product',
                'group' => $productGroup->id,
                'return_to' => '//evil.example/phish',
            ])
            ->assertRedirect(route('products.index'));

        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('services.store'), [
                'code' => '2002',
                'name' => 'Unsafe Service',
                'group' => $serviceGroup->id,
                'return_to' => 'https://evil.example/phish',
            ])
            ->assertRedirect(route('services.index'));
    }
}
