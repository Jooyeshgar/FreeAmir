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
use Illuminate\Support\Facades\DB;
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

        Product::factory()->create();

        $this->get($inventoryUrl)->assertRedirect(route('home'));
        $this->get(route('onboarding.wizard'))->assertRedirect(route('home'));
        $this->get(route('onboarding.wizard', ['step' => 'done']))->assertRedirect(route('home'));
        $this->assertNull(app(OnboardingService::class)->forUser($this->user));

        $this->withSession(['onboarding_wizard_prompt' => true])
            ->get(route('home'))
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

    public function test_opening_document_rejects_unbalanced_entries_and_records_balanced_document(): void
    {
        $cookie = (string) $this->fiscalYear->id;
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);

        $cashSubject = Subject::query()->where('code', '011001')->firstOrFail();
        $capitalSubject = Subject::query()->where('code', '030001')->firstOrFail();

        // Unbalanced opening document must be rejected.
        $unbalancedResponse = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->from(route('onboarding.wizard', ['step' => 'opening']))
            ->post(route('onboarding.opening-document.store'), [
                'date' => '1405/01/01',
                'entries' => [
                    ['subject_id' => $cashSubject->id, 'side' => 'debit', 'amount' => '1000000'],
                    ['subject_id' => $capitalSubject->id, 'side' => 'credit', 'amount' => '800000'],
                ],
            ]);

        $unbalancedResponse->assertRedirect(route('onboarding.wizard', ['step' => 'opening']));
        $unbalancedResponse->assertSessionHasErrors('entries');
        $this->assertSame(0, Document::query()->count());

        // Balanced opening document succeeds and creates balanced transactions summing to zero.
        $this->user->syncPermissions(['home', 'documents.create', 'documents.approve', 'documents.show']);
        $balancedResponse = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->post(route('onboarding.opening-document.store'), [
                'date' => '1405/01/01',
                'approve' => '1',
                'entries' => [
                    ['subject_id' => $cashSubject->id, 'side' => 'debit', 'amount' => '1000000'],
                    ['subject_id' => $capitalSubject->id, 'side' => 'credit', 'amount' => '1000000'],
                ],
            ]);

        $balancedResponse->assertRedirect(route('onboarding.wizard', ['step' => 'done']));

        $document = Document::query()->with('transactions')->first();
        $this->assertNotNull($document);
        $this->assertNotNull($document->approved_at);
        $this->assertSame($this->user->id, $document->approver_id);
        $this->assertCount(2, $document->transactions);
        $this->assertSame(0.0, (float) $document->transactions->sum('value'));

        $this->get(route('onboarding.wizard', ['step' => 'done']))
            ->assertRedirect(route('home'))
            ->assertSessionHas('success', __('Opening document #:number created successfully.', ['number' => formatNumber($document->number)]));

        // Renaming the opening document must not allow creating a duplicate opening document.
        $document->update(['title' => 'Renamed Opening']);

        DB::enableQueryLog();
        $duplicateResponse = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->from(route('onboarding.wizard', ['step' => 'opening']))
            ->post(route('onboarding.opening-document.store'), [
                'date' => '1405/01/01',
                'entries' => [
                    ['subject_id' => $cashSubject->id, 'side' => 'debit', 'amount' => '500000'],
                    ['subject_id' => $capitalSubject->id, 'side' => 'credit', 'amount' => '500000'],
                ],
            ]);
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $lockIndex = $queries->search(fn (array $query): bool => str_contains($query['query'], '`fiscal_years`')
                && str_contains(strtolower($query['query']), 'for update')
                && $query['bindings'] === [$this->fiscalYear->id]);
            $lookupIndex = $queries->search(fn (array $query): bool => str_contains($query['query'], '`configs`')
                && in_array(OnboardingWizardService::OPENING_DOCUMENT_CONFIG_KEY, $query['bindings'], true));

            $this->assertIsInt($lockIndex);
            $this->assertIsInt($lookupIndex);
            $this->assertLessThan($lookupIndex, $lockIndex);
        }

        $duplicateResponse->assertRedirect(route('onboarding.wizard', ['step' => 'opening']));
        $duplicateResponse->assertSessionHasErrors('entries');
        $this->assertSame(1, Document::query()->count());
    }

    public function test_opening_document_rejects_non_leaf_or_temporary_subjects(): void
    {
        $cookie = (string) $this->fiscalYear->id;
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);

        $parentSubject = Subject::query()->where('code', '011')->whereNull('parent_id')->firstOrFail();
        $capitalSubject = Subject::query()->where('code', '030001')->firstOrFail();

        $response = $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', $cookie)
            ->from(route('onboarding.wizard', ['step' => 'opening']))
            ->post(route('onboarding.opening-document.store'), [
                'date' => '1405/01/01',
                'entries' => [
                    ['subject_id' => $parentSubject->id, 'side' => 'debit', 'amount' => '100000'],
                    ['subject_id' => $capitalSubject->id, 'side' => 'credit', 'amount' => '100000'],
                ],
            ]);

        $response->assertRedirect(route('onboarding.wizard', ['step' => 'opening']));
        $response->assertSessionHasErrors('entries');
        $this->assertSame(0, Document::query()->count());
    }

    public function test_opening_document_accepts_localized_amounts_and_opposite_sides_as_a_draft(): void
    {
        $this->actingAs($this->user)->withCookie('active-fiscal-year-id', (string) $this->fiscalYear->id);
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        $openingUrl = route('onboarding.wizard', ['step' => 'opening']);
        $otherAccount = Subject::query()->where('code', '014001')->firstOrFail();
        $cashAccount = Subject::query()->where('code', '011001')->firstOrFail();
        [$start, $end] = $this->fiscalYear->range();

        $this->get($openingUrl)
            ->assertOk()
            ->assertSee(formatDate($start))
            ->assertSee($otherAccount->name)
            ->assertDontSee('name="approve" value="1" class="checkbox checkbox-sm checkbox-primary" checked', false);

        $entries = [
            ['subject_id' => $otherAccount->id, 'side' => 'debit', 'amount' => '۵٬۰۰۰٫۵۰'],
            ['subject_id' => $cashAccount->id, 'side' => 'credit', 'amount' => '٥٠٠٠٫٥٠'],
        ];
        foreach ([$start->copy()->subDay(), $end->copy()->addDay()] as $outsideDate) {
            $this->from($openingUrl)->post(route('onboarding.opening-document.store'), [
                'date' => formatDate($outsideDate),
                'entries' => $entries,
            ])->assertRedirect($openingUrl)->assertSessionHasErrors('date');
        }

        $invalidEntries = $entries;
        $invalidEntries[0]['amount'] = '1.2.3';
        $this->from($openingUrl)->post(route('onboarding.opening-document.store'), [
            'date' => formatDate($start),
            'entries' => $invalidEntries,
        ])->assertRedirect($openingUrl)->assertSessionHasErrors([
            'entries' => __('Enter a valid opening balance amount.'),
        ]);
        $this->assertSame(0, Document::query()->count());

        $this->post(route('onboarding.opening-document.store'), [
            'date' => formatDate($start),
            'entries' => $entries,
        ])->assertRedirect(route('onboarding.wizard', ['step' => 'done']));

        $document = Document::query()->firstOrFail();
        $this->assertNull($document->approved_at);
        $this->assertDatabaseHas('transactions', ['document_id' => $document->id, 'subject_id' => $otherAccount->id, 'value' => -5000.50]);
        $this->assertDatabaseHas('transactions', ['document_id' => $document->id, 'subject_id' => $cashAccount->id, 'value' => 5000.50]);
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

    public function test_home_renders_wizard_prompt_banner_when_flashed(): void
    {
        $this->actingAs($this->user)
            ->withCookie('active-fiscal-year-id', (string) $this->fiscalYear->id)
            ->withSession(['onboarding_wizard_prompt' => true])
            ->get(route('home'))
            ->assertOk()
            ->assertSee('data-onboarding-checklist', false)
            ->assertDontSee('data-company-onboarding-prompt', false);
    }
}
