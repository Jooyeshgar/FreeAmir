<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;
use App\Services\OnboardingService;
use App\Services\OnboardingWizardService;
use Database\Seeders\ConfigSeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OnboardingWizardTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $fiscalYear;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $company = Company::factory()->create(['name' => 'Wizard Test Co']);
        $this->fiscalYear = FiscalYear::query()->create([
            'company_id' => $company->id,
            'year' => 1405,
        ]);

        app(SubjectSeeder::class)->run($this->fiscalYear->id);
        app(ConfigSeeder::class)->run($this->fiscalYear->id);

        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->fiscalYear->id);

        foreach ([
            'home',
            'bank-accounts.create',
            'customers.create',
            'subjects.create',
            'subjects.destroy',
            'products.create',
            'invoices.create',
            'documents.create',
            'documents.approve',
            'documents.show',
        ] as $permissionName) {
            Permission::findOrCreate($permissionName, 'web');
            $this->user->givePermissionTo($permissionName);
        }
    }

    public function test_wizard_renders_all_five_steps_and_allows_skipping(): void
    {
        $cookie = (string) $this->fiscalYear->id;

        foreach (['banks', 'customers', 'partners', 'inventory', 'opening', 'done'] as $step) {
            $response = $this->actingAs($this->user)
                ->withCookie('active-fiscal-year-id', $cookie)
                ->get(route('onboarding.wizard', ['step' => $step]));

            $response->assertOk();
            $response->assertSee('data-onboarding-wizard', false);
        }
    }

    public function test_wizard_shows_only_permitted_steps_and_counts_progress_for_them(): void
    {
        Permission::findOrCreate('products.index', 'web');
        $this->user->syncPermissions(['home', 'subjects.create', 'products.create', 'products.index']);
        $this->actingAs($this->user)->withCookie('active-fiscal-year-id', (string) $this->fiscalYear->id);

        $this->get(route('onboarding.wizard', ['step' => 'opening']))
            ->assertOk()
            ->assertViewHas('activeStep', 'partners')
            ->assertViewHas('totalCount', 2)
            ->assertSee('data-wizard-nav-step="partners"', false)
            ->assertSee('data-wizard-nav-step="inventory"', false)
            ->assertDontSee('data-wizard-nav-step="banks"', false)
            ->assertDontSee('data-wizard-nav-step="customers"', false)
            ->assertDontSee('data-wizard-nav-step="opening"', false)
            ->assertSee('href="'.route('onboarding.wizard', ['step' => 'inventory']).'" class="btn btn-info btn-sm" data-wizard-next', false);

        $this->post(route('onboarding.partners.store'), ['name' => 'علی رضایی'])
            ->assertRedirect(route('onboarding.wizard', ['step' => 'partners']));

        $inventoryUrl = route('onboarding.wizard', ['step' => 'inventory']);
        $this->get($inventoryUrl)
            ->assertOk()
            ->assertViewHas('percentage', 50)
            ->assertDontSee(__('Beginning inventory invoices'))
            ->assertSee('href="'.route('onboarding.wizard', ['step' => 'done']).'" class="btn btn-info btn-sm" data-wizard-next', false);

        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        $this->assertSame(50, app(OnboardingService::class)->forUser($this->user)['percentage']);
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-onboarding-wizard-link', false);

        $this->postJson(route('home.onboarding.dismiss'))->assertOk();
        $this->get($inventoryUrl)->assertOk();
        $this->get(route('onboarding.wizard'))->assertOk()->assertViewHas('activeStep', 'inventory');
        $this->get(route('onboarding.wizard', ['step' => 'partners']))
            ->assertOk()
            ->assertViewHas('activeStep', 'partners');

        Product::factory()->create();

        $this->get($inventoryUrl)->assertOk()->assertViewHas('activeStep', 'inventory');
        $this->get(route('onboarding.wizard'))->assertOk()->assertViewHas('activeStep', 'done');
        $this->get(route('onboarding.wizard', ['step' => 'done']))->assertOk();
        $this->assertNull(app(OnboardingService::class)->forUser($this->user));

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-onboarding-checklist', false)
            ->assertDontSee('data-header-onboarding-wizard-link', false)
            ->assertDontSee('data-company-onboarding-prompt', false);
    }

    public function test_user_can_add_and_delete_partner_accounts_under_current_partners_subject(): void
    {
        $cookie = (string) $this->fiscalYear->id;

        $storeResponse = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('onboarding.partners.store'), [
                'name' => 'علی رضایی',
            ]);

        $storeResponse->assertRedirect(route('onboarding.wizard', ['step' => 'partners']));

        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        $partnersRoot = Subject::query()->where('code', '068')->whereNull('parent_id')->firstOrFail();
        $partner = Subject::query()->where('parent_id', $partnersRoot->id)->where('name', 'علی رضایی')->first();

        $this->assertNotNull($partner);

        // Partner step should now show as completed in the wizard.
        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->get(route('onboarding.wizard', ['step' => 'partners']))
            ->assertOk()
            ->assertSee('علی رضایی')
            ->assertSee('data-wizard-nav-step="partners" data-wizard-step-done="1"', false);

        // Unused partner can be deleted cleanly.
        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->delete(route('onboarding.partners.destroy', $partner))
            ->assertRedirect(route('onboarding.wizard', ['step' => 'partners']));

        $this->assertDatabaseMissing('subjects', ['id' => $partner->id]);
    }

    public function test_setup_wizard_stays_in_accounting_menu_and_is_dimmed_once_complete(): void
    {
        $cookie = (string) $this->fiscalYear->id;
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        Permission::findOrCreate('documents.index', 'web');
        $this->user->syncPermissions(['home', 'documents.index', 'products.create']);
        $wizardUrl = route('onboarding.wizard');
        $link = 'href="'.$wizardUrl.'"';

        $this->actingAs($this->user)->withCookie('active-fiscal-year-id', $cookie);
        $this->postJson(route('home.onboarding.dismiss'))->assertOk();

        $pending = $this->get(route('documents.index'))->assertOk()->assertSee($link, false);
        $this->assertDoesNotMatchRegularExpression('/<a '.preg_quote($link, '/').'[^>]*opacity-60/', $pending->getContent());

        Product::factory()->create();

        $done = $this->get(route('documents.index'))->assertOk()->assertSee($link, false);
        $this->assertMatchesRegularExpression('/<a '.preg_quote($link, '/').'[^>]*opacity-60/', $done->getContent());
        $this->get($wizardUrl)->assertOk();

        $limitedUser = User::factory()->create();
        $limitedUser->givePermissionTo(['home', 'documents.index']);
        $this->assertFalse(app(OnboardingWizardService::class)->canAccessWizard($limitedUser));
    }

    public function test_opening_step_links_to_regular_document_form_until_document_number_one_exists(): void
    {
        $cookie = (string) $this->fiscalYear->id;
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        $this->user->syncPermissions(['home', 'bank-accounts.create', 'documents.create', 'documents.show']);

        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->get(route('onboarding.wizard', ['step' => 'opening']))
            ->assertOk()
            ->assertViewHas('openingDocument', null)
            ->assertSee('href="'.route('documents.create', ['opening' => 1]).'"', false);

        // A document that is not number 1 does not count as the opening document.
        Document::withoutGlobalScopes()->create([
            'number' => 2,
            'title' => 'Regular',
            'date' => now(),
            'fiscal_year_id' => $this->fiscalYear->id,
        ]);
        $this->get(route('onboarding.wizard', ['step' => 'opening']))
            ->assertViewHas('openingDocument', null);

        $document = Document::withoutGlobalScopes()->create([
            'number' => 1,
            'title' => 'Mistaken first document',
            'date' => now(),
            'fiscal_year_id' => $this->fiscalYear->id,
        ]);

        $this->get(route('onboarding.wizard', ['step' => 'opening']))
            ->assertOk()
            ->assertViewHas('openingDocument', fn (Document $found) => $found->is($document))
            ->assertSee('Mistaken first document')
            ->assertSee(route('documents.show', $document), false)
            ->assertDontSee('data-create-opening-document', false)
            ->assertViewHas('openingDocumentDifference', 0.0)
            ->assertSee('data-opening-check="recorded" data-state="done"', false)
            ->assertSee('data-opening-check="balanced" data-state="done"', false)
            ->assertSee('data-opening-check="inventory" data-state="pending"', false);

        $cash = Subject::query()->where('code', '011001')->firstOrFail();
        $document->transactions()->create([
            'subject_id' => $cash->id,
            'value' => -1500,
            'desc' => 'x',
        ]);

        $this->get(route('onboarding.wizard', ['step' => 'opening']))
            ->assertOk()
            ->assertViewHas('openingDocumentDifference', -1500.0)
            ->assertSee('data-opening-check="balanced" data-state="warning"', false)
            ->assertSee(__('Opening document is not balanced'));
    }

    public function test_document_create_form_prefills_opening_document_values_only_when_requested(): void
    {
        $cookie = (string) $this->fiscalYear->id;
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        $this->user->syncPermissions(['home', 'documents.create']);
        [$start] = $this->fiscalYear->range();

        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->get(route('documents.create', ['opening' => 1]))
            ->assertOk()
            ->assertSee(__('Opening Document'))
            ->assertSee(convertToJalali($start, true))
            ->assertSee("number: '".formatDocumentNumber(1)."'", false);

        $this->get(route('documents.create'))
            ->assertOk()
            ->assertDontSee(__('Opening Document'));

        Document::withoutGlobalScopes()->create([
            'number' => 1,
            'title' => 'Existing',
            'date' => now(),
            'fiscal_year_id' => $this->fiscalYear->id,
        ]);

        $this->get(route('documents.create', ['opening' => 1]))
            ->assertOk()
            ->assertDontSee(__('Opening Document'));
    }

    public function test_wizard_enforces_permissions_for_show_and_partner_deletion(): void
    {
        $cookie = (string) $this->fiscalYear->id;

        // User with only 'home' permission cannot open the wizard.
        $homeOnlyUser = User::factory()->create();
        $homeOnlyUser->fiscalYears()->attach($this->fiscalYear->id);
        $homeOnlyUser->givePermissionTo('home');

        $this->actingAs($homeOnlyUser)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->get(route('onboarding.wizard'))
            ->assertForbidden();

        // User with only 'subjects.create' (without 'subjects.destroy') cannot delete a partner.
        $createOnlyUser = User::factory()->create();
        $createOnlyUser->fiscalYears()->attach($this->fiscalYear->id);
        $createOnlyUser->givePermissionTo('subjects.create');

        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        $partnersRoot = Subject::query()->where('code', '068')->whereNull('parent_id')->firstOrFail();
        $partner = Subject::query()->create([
            'name' => 'شریک تست',
            'code' => '068002',
            'parent_id' => $partnersRoot->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'type' => $partnersRoot->type,
            'is_permanent' => true,
        ]);

        $this->actingAs($createOnlyUser)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->delete(route('onboarding.partners.destroy', $partner))
            ->assertForbidden();

        $this->assertDatabaseHas('subjects', ['id' => $partner->id]);
    }

    public function test_closed_fiscal_year_blocks_wizard_mutations(): void
    {
        $this->fiscalYear->forceFill(['closed_at' => now()])->save();

        $response = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', (string) $this->fiscalYear->id)
            ->post(route('onboarding.partners.store'), [
                'name' => 'شریک سال بسته',
            ]);

        $response->assertRedirect();
        $this->assertDatabaseMissing('subjects', ['name' => 'شریک سال بسته']);
    }
}
