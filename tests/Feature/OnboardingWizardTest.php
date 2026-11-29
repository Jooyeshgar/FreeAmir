<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Models\User;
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
        $this->assertCount(2, $document->transactions);
        $this->assertSame(0.0, (float) $document->transactions->sum('value'));
    }
}
