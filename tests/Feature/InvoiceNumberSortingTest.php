<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Requests\StoreInvoiceRequest;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\MoadianHistory;
use App\Models\Product;
use App\Models\Service;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InvoiceNumberSortingTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year;

    private User $user;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->year = FiscalYear::factory()->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->year->users()->attach($this->user);
        config(['active-fiscal-year-id' => $this->year->id]);
        $this->withCookies(['active-fiscal-year-id' => $this->year->id]);
        $this->customer = Customer::create(['name' => 'Customer', 'fiscal_year_id' => $this->year->id]);
    }

    public function test_explicit_sort_reorders_a_gapless_sequence_and_is_idempotent(): void
    {
        $late = $this->invoice(InvoiceType::SELL, 1, '2026-06-20');
        $early = $this->invoice(InvoiceType::SELL, 2, '2026-06-01');
        $middle = $this->invoice(InvoiceType::SELL, 3, '2026-06-10');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));

        $tokens = $this->previewTokens();
        $this->actingAs($this->user)->from('/invoices/sell')
            ->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $tokens])->assertRedirect('/invoices/sell');

        $this->assertNumbers([$early, $middle, $late], [2, 3, 4]);
        $this->sortAll();
        $this->assertNumbers([$early, $middle, $late], [2, 3, 4]);
    }

    public function test_changing_first_invoice_number_to_one_starts_sorting_from_one(): void
    {
        $early = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $middle = $this->invoice(InvoiceType::SELL, 280, '2026-06-10');
        $late = $this->invoice(InvoiceType::SELL, 310, '2026-06-20');

        $this->sortAll();
        $this->assertNumbers([$early, $middle, $late], [250, 251, 252]);

        $early->update(['number' => 1]);
        $this->sortAll();
        $this->assertNumbers([$early, $middle, $late], [1, 2, 3]);
    }

    public function test_returns_and_voids_follow_their_reference_in_separate_sequences(): void
    {
        $sale = $this->invoice(InvoiceType::SELL, 70, '2026-06-01');
        $otherSale = $this->invoice(InvoiceType::SELL, 80, '2026-06-03');
        $lateReturn = $this->invoice(InvoiceType::RETURN_SELL, 70, '2026-06-20', $sale);
        $earlyReturn = $this->invoice(InvoiceType::RETURN_SELL, 80, '2026-06-10', $sale);
        $void = $this->invoice(InvoiceType::VOID, 70, '2026-06-30', $otherSale);
        $purchase = $this->invoice(InvoiceType::BUY, 70, '2026-06-01');
        $otherPurchase = $this->invoice(InvoiceType::BUY, 80, '2026-06-02');
        $purchaseReturn = $this->invoice(InvoiceType::RETURN_BUY, 70, '2026-06-20', $purchase);
        $inventory = $this->invoice(InvoiceType::BEGINNING_INVENTORY, 70, '2026-05-01');
        $unlinked = $this->invoice(InvoiceType::RETURN_BUY, 80, '2026-06-25');

        $this->sortAll();

        $this->assertNumbers([$sale, $earlyReturn, $lateReturn, $otherSale, $void], [70, 71, 72, 73, 74]);
        $this->assertNumbers([$purchase, $purchaseReturn, $otherPurchase, $unlinked], [70, 71, 72, 73]);
        $this->assertNumbers([$inventory], [70]);
        $this->assertSame($sale->id, $earlyReturn->refresh()->returned_invoice_id);
        $this->assertSame('2026-06-10', $earlyReturn->date->toDateString());
        $this->assertSame(InvoiceStatus::PENDING, $earlyReturn->status);
    }

    public function test_sort_does_not_change_another_year_or_company(): void
    {
        $activeYear = $this->year->id;
        $otherYear = FiscalYear::factory()->create(['year' => 1404, 'company_id' => $this->year->company_id]);
        config(['active-fiscal-year-id' => $otherYear->id]);
        $previous = $this->invoice(InvoiceType::SELL, 10, '2025-06-01');
        $otherCompany = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $otherCompany->id]);
        $foreign = $this->invoice(InvoiceType::SELL, 20, '2026-06-01');
        config(['active-fiscal-year-id' => $activeYear]);
        $active = $this->invoice(InvoiceType::SELL, 30, '2026-06-01');
        $activeLater = $this->invoice(InvoiceType::SELL, 50, '2026-06-02');

        $this->sortAll();

        $this->assertNumbers([$active, $activeLater, $previous, $foreign], [30, 31, 10, 20]);
    }

    public function test_date_edits_and_earlier_creation_preserve_existing_numbers(): void
    {
        $original = $this->invoice(InvoiceType::SELL, 25, '2026-06-20');
        $earlier = $this->invoice(InvoiceType::SELL, 40, '2026-06-01');
        $original->update(['date' => '2026-05-01']);
        $this->assertNumbers([$original, $earlier], [25, 40]);
    }

    public function test_sort_requires_permission(): void
    {
        Permission::findOrCreate('invoices.sort-numbers');
        Permission::findOrCreate('invoices.*');
        $invoice = $this->invoice(InvoiceType::SELL, 25, '2026-06-01');
        $this->actingAs($this->user)->post(route('invoices.sort-numbers'))->assertForbidden();
        $this->assertNumbers([$invoice], [25]);
    }

    public function test_invoice_list_displays_the_sort_action_for_authorized_users(): void
    {
        $this->user->givePermissionTo([
            Permission::findOrCreate('invoices.index'),
            Permission::findOrCreate('invoices.sort-numbers'),
        ]);

        foreach (['sell', 'buy', 'return_sell', 'return_buy', 'beginning_inventory', 'void'] as $type) {
            $this->actingAs($this->user)->get(route('invoices.index', ['invoice_type' => $type]))
                ->assertOk()
                ->assertSee($this->previewUrl(), false)
                ->assertSeeText($this->year->company->name)
                ->assertSeeText(__('Fiscal Year').' '.localizeNumber($this->year->year))
                ->assertSee(route('invoices.sort-numbers'), false)
                ->assertSee('name="groups[]"', false)
                ->assertSeeText(__('Sort invoice numbers'))
                ->assertSeeText(__('Invoices sent to Moadian will keep their existing numbers.'))
                ->assertSeeText(__('From number'))
                ->assertSeeText(__('To number'))
                ->assertSeeText(__('cancel'))
                ->assertSeeText(__('Confirm'));
        }

        $this->year->update(['closed_at' => now()]);
        $this->actingAs($this->user)->get(route('invoices.index', ['invoice_type' => 'sell']))
            ->assertOk()
            ->assertSeeText(__('Sort invoice numbers'))
            ->assertDontSee(route('invoices.sort-numbers.preview'), false)
            ->assertDontSee(route('invoices.sort-numbers'), false);
    }

    public function test_preview_returns_all_group_ranges_without_modifying_numbers_and_matches_sort(): void
    {
        app()->setLocale('fa');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale1 = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $sale2 = $this->invoice(InvoiceType::SELL, 300, '2026-06-05');
        $buy1 = $this->invoice(InvoiceType::BUY, 80, '2026-06-02');
        $buy2 = $this->invoice(InvoiceType::BUY, 95, '2026-06-06');
        $adjustment = $this->invoice(InvoiceType::INVENTORY_ADJUSTMENT, 20, '2026-06-03');

        $response = $this->actingAs($this->user)->getJson($this->previewUrl())->assertOk();
        $tokens = array_column($response->json('groups'), 'token', 'key');
        foreach (InvoiceNumberService::GROUPS as $group) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $tokens[$group]);
        }
        $response
            ->assertExactJson([
                'groups' => [
                    [
                        'key' => 'sales',
                        'token' => $tokens['sales'],
                        'label' => __('Sell, Return sell and void'),
                        'count' => 2,
                        'from' => 250,
                        'to' => 251,
                        'from_formatted' => formatDocumentNumber(250),
                        'to_formatted' => formatDocumentNumber(251),
                    ],
                    [
                        'key' => 'purchases',
                        'token' => $tokens['purchases'],
                        'label' => __('Buy, Service buy, Return buy and Return service buy'),
                        'count' => 2,
                        'from' => 80,
                        'to' => 81,
                        'from_formatted' => formatDocumentNumber(80),
                        'to_formatted' => formatDocumentNumber(81),
                    ],
                    [
                        'key' => 'beginning_inventory',
                        'token' => $tokens['beginning_inventory'],
                        'label' => __('Beginning Inventory'),
                        'count' => 0,
                        'from' => null,
                        'to' => null,
                        'from_formatted' => '-',
                        'to_formatted' => '-',
                    ],
                    [
                        'key' => 'inventory_adjustments',
                        'token' => $tokens['inventory_adjustments'],
                        'label' => __('Inventory Adjustment'),
                        'count' => 1,
                        'from' => 20,
                        'to' => 20,
                        'from_formatted' => formatDocumentNumber(20),
                        'to_formatted' => formatDocumentNumber(20),
                    ],
                ],
            ]);

        // Preview must not alter any invoice numbers (e.g. if the user cancels).
        $this->assertNumbers([$sale1, $sale2, $buy1, $buy2, $adjustment], [250, 300, 80, 95, 20]);

        $this->actingAs($this->user)->from('/invoices/sell')
            ->post(route('invoices.sort-numbers'), ['groups' => InvoiceNumberService::GROUPS, 'preview_tokens' => $tokens])
            ->assertRedirect('/invoices/sell');

        $this->assertNumbers([$sale1, $sale2, $buy1, $buy2, $adjustment], [250, 251, 80, 81, 20]);
    }

    public function test_sorting_only_selected_groups_preserves_all_other_invoice_numbers(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $saleReturn = $this->invoice(InvoiceType::RETURN_SELL, 300, '2026-06-03', $sale);
        $saleVoid = $this->invoice(InvoiceType::VOID, 310, '2026-06-04', $sale);
        $purchase = $this->invoice(InvoiceType::BUY, 80, '2026-06-01');
        $purchaseReturn = $this->invoice(InvoiceType::RETURN_BUY, 95, '2026-06-03', $purchase);
        $inventory = $this->invoice(InvoiceType::BEGINNING_INVENTORY, 5, '2026-06-01');
        $laterInventory = $this->invoice(InvoiceType::BEGINNING_INVENTORY, 12, '2026-06-02');
        $adjustment = $this->invoice(InvoiceType::INVENTORY_ADJUSTMENT, 20, '2026-06-01');
        $laterAdjustment = $this->invoice(InvoiceType::INVENTORY_ADJUSTMENT, 35, '2026-06-02');

        $tokens = $this->previewTokens();
        $this->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => ['sales' => $tokens['sales']]])->assertRedirect();
        $this->assertNumbers([$sale, $saleVoid, $saleReturn], [250, 251, 252]);
        $this->assertNumbers([$purchase, $purchaseReturn, $inventory, $laterInventory, $adjustment, $laterAdjustment], [80, 95, 5, 12, 20, 35]);

        $this->post(route('invoices.sort-numbers'), ['groups' => ['purchases', 'inventory_adjustments'], 'preview_tokens' => $tokens])->assertRedirect();
        $this->assertNumbers([$purchase, $purchaseReturn, $adjustment, $laterAdjustment], [80, 81, 20, 21]);
        $this->assertNumbers([$sale, $saleVoid, $saleReturn, $inventory, $laterInventory], [250, 251, 252, 5, 12]);

        $this->post(route('invoices.sort-numbers'), ['groups' => ['beginning_inventory'], 'preview_tokens' => $tokens])->assertRedirect();
        $this->assertNumbers([$inventory, $laterInventory], [5, 6]);
    }

    public function test_confirmation_rejects_a_changed_range_until_the_user_previews_again(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $first = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $last = $this->invoice(InvoiceType::SELL, 300, '2026-06-05');
        $tokens = $this->previewTokens();
        $earlier = $this->invoice(InvoiceType::SELL, 240, '2026-05-30');

        $this->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $tokens])
            ->assertSessionHasErrors('preview_tokens');
        $this->assertNumbers([$earlier, $first, $last], [240, 250, 300]);

        $this->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $this->previewTokens()])
            ->assertSessionHas('success');
        $this->assertNumbers([$earlier, $first, $last], [240, 241, 242]);
    }

    public function test_preview_rejects_a_missing_year_or_a_switch_since_the_list_was_rendered(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.index'), Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $later = $this->invoice(InvoiceType::SELL, 300, '2026-06-05');
        $url = $this->previewUrl();
        $this->actingAs($this->user)->get(route('invoices.index', ['invoice_type' => 'sell']))
            ->assertOk()->assertSee($url, false);
        $this->getJson(route('invoices.sort-numbers.preview'))->assertUnprocessable()->assertJsonValidationErrors('fiscal_year');

        $other = FiscalYear::factory()->create(['year' => 1404, 'company_id' => $this->year->company_id]);
        $other->users()->attach($this->user);
        config(['active-fiscal-year-id' => $other->id]);
        $this->customer = Customer::create(['name' => 'Other customer', 'fiscal_year_id' => $other->id]);
        $otherSale = $this->invoice(InvoiceType::SELL, 250, '2025-06-01');
        $otherLater = $this->invoice(InvoiceType::SELL, 300, '2025-06-05');
        config(['active-fiscal-year-id' => $this->year->id]);

        $this->withCookies(['active-fiscal-year-id' => $other->id])->withCredentials()->getJson($url)
            ->assertUnprocessable()
            ->assertJsonPath('errors.fiscal_year.0', __('The active fiscal year has changed. Reload the page before sorting invoice numbers.'))
            ->assertJsonMissingPath('groups');
        $this->assertSame($other->id, getActiveFiscalYear());
        $this->assertNumbers([$sale, $later, $otherSale, $otherLater], [250, 300, 250, 300]);
        $this->getJson(route('invoices.sort-numbers.preview', ['fiscal_year_id' => $other->id]))->assertOk();
    }

    public function test_confirmation_cannot_follow_a_fiscal_year_switch_even_with_the_same_range(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $later = $this->invoice(InvoiceType::SELL, 300, '2026-06-05');
        $tokens = $this->previewTokens();

        $other = FiscalYear::factory()->create(['year' => 1404, 'company_id' => $this->year->company_id]);
        $other->users()->attach($this->user);
        config(['active-fiscal-year-id' => $other->id]);
        $this->customer = Customer::create(['name' => 'Other customer', 'fiscal_year_id' => $other->id]);
        $otherSale = $this->invoice(InvoiceType::SELL, 250, '2025-06-01');
        $otherLater = $this->invoice(InvoiceType::SELL, 300, '2025-06-05');
        config(['active-fiscal-year-id' => $this->year->id]);

        $this->withCookies(['active-fiscal-year-id' => $other->id])
            ->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $tokens])
            ->assertSessionHasErrors('preview_tokens');
        $this->assertSame($other->id, getActiveFiscalYear());
        $this->assertNumbers([$sale, $later, $otherSale, $otherLater], [250, 300, 250, 300]);
    }

    public function test_confirmation_checks_each_selected_group_even_when_the_range_is_unchanged(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $later = $this->invoice(InvoiceType::SELL, 300, '2026-06-05');
        $purchase = $this->invoice(InvoiceType::BUY, 80, '2026-06-01');
        $laterPurchase = $this->invoice(InvoiceType::BUY, 95, '2026-06-05');
        $tokens = $this->previewTokens();
        $groups = ['sales', 'purchases'];

        $this->postJson(route('invoices.sort-numbers'), ['groups' => $groups])
            ->assertUnprocessable()->assertJsonValidationErrors('preview_tokens');
        $this->postJson(route('invoices.sort-numbers'), ['groups' => $groups, 'preview_tokens' => ['sales' => $tokens['sales']]])
            ->assertUnprocessable()->assertJsonValidationErrors('preview_tokens');

        $laterPurchase->update(['number' => 100]);
        $this->postJson(route('invoices.sort-numbers'), ['groups' => $groups, 'preview_tokens' => $tokens])
            ->assertUnprocessable()->assertJsonValidationErrors('preview_tokens');
        $this->assertNumbers([$sale, $later, $purchase, $laterPurchase], [250, 300, 80, 100]);

        $this->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $tokens])
            ->assertSessionHas('success');
        $this->assertNumbers([$sale, $later, $purchase, $laterPurchase], [250, 251, 80, 100]);
    }

    public function test_an_invoice_sent_to_moadian_after_preview_requires_a_fresh_confirmation(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $first = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $sent = $this->invoice(InvoiceType::SELL, 255, '2026-06-10');
        $later = $this->invoice(InvoiceType::SELL, 300, '2026-06-20');
        $tokens = $this->previewTokens();
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'SUCCESS']]);

        $this->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $tokens])
            ->assertSessionHasErrors(['preview_tokens' => __('The invoice numbering preview is out of date. Preview the numbers again before confirming.')]);
        $this->assertNumbers([$first, $sent, $later], [250, 255, 300]);

        $this->post(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $this->previewTokens()])
            ->assertSessionHas('success');
        $this->assertNumbers([$first, $sent, $later], [250, 255, 256]);
    }

    public function test_sort_rejects_missing_empty_or_invalid_group_selection(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $later = $this->invoice(InvoiceType::SELL, 300, '2026-06-02');

        $this->actingAs($this->user)->postJson(route('invoices.sort-numbers'))->assertUnprocessable()->assertJsonValidationErrors('groups');
        $this->postJson(route('invoices.sort-numbers'), ['groups' => []])->assertUnprocessable()->assertJsonValidationErrors('groups');
        $this->postJson(route('invoices.sort-numbers'), ['groups' => ['sales', 'unknown']])->assertUnprocessable()->assertJsonValidationErrors('groups.1');
        $this->assertNumbers([$sale, $later], [250, 300]);
    }

    public function test_preview_requires_permission_allows_wildcard_and_rejects_closed_year(): void
    {
        Permission::findOrCreate('invoices.sort-numbers');
        $wildcard = Permission::findOrCreate('invoices.*');
        $previewPermission = Permission::findOrCreate('invoices.sort-numbers.preview');

        $this->actingAs($this->user)->getJson($this->previewUrl())->assertForbidden();

        $this->user->givePermissionTo($previewPermission);
        $this->actingAs($this->user)->getJson($this->previewUrl())->assertOk();
        $this->actingAs($this->user)->post(route('invoices.sort-numbers'))->assertForbidden();
        $this->user->revokePermissionTo($previewPermission);

        $this->user->givePermissionTo($wildcard);
        $this->actingAs($this->user)->getJson($this->previewUrl())->assertOk();

        $this->year->update(['closed_at' => now()]);
        $this->actingAs($this->user)->getJson($this->previewUrl())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fiscal_year');
    }

    public function test_closed_year_cannot_be_sorted(): void
    {
        $invoice = $this->invoice(InvoiceType::SELL, 25, '2026-06-01');
        $this->year->update(['closed_at' => now()]);
        try {
            $this->sortAll();
            $this->fail('A closed fiscal year must reject renumbering.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('fiscal_year', $exception->errors());
        }
        $this->assertNumbers([$invoice], [25]);
    }

    public function test_sorting_closes_gaps_in_adjustment_numbers_by_date_independently_of_purchases(): void
    {
        $later = $this->invoice(InvoiceType::INVENTORY_ADJUSTMENT, 10, '2026-06-03');
        $earlier = $this->invoice(InvoiceType::INVENTORY_ADJUSTMENT, 1, '2026-06-01');
        $purchase = $this->invoice(InvoiceType::BUY, 7, '2026-06-02');

        $this->sortAll();

        $this->assertNumbers([$earlier, $later, $purchase], [1, 2, 7]);
    }

    public function test_sorting_an_empty_year_is_allowed(): void
    {
        $this->assertSame(['sales' => 0, 'purchases' => 0, 'beginning_inventory' => 0, 'inventory_adjustments' => 0], $this->sortAll());
    }

    public function test_manual_numbers_keep_existing_type_specific_validation_after_sorting(): void
    {
        $this->invoice(InvoiceType::SELL, 25, '2026-06-01');
        $this->sortAll();

        $request = StoreInvoiceRequest::create('/invoices', 'POST', ['invoice_type' => 'sell']);
        $rules = ['invoice_number' => $request->rules()['invoice_number']];
        $this->assertTrue(Validator::make(['invoice_number' => 77], $rules)->passes());
        $this->assertTrue(Validator::make(['invoice_number' => 1], $rules)->passes());
        $this->assertFalse(Validator::make(['invoice_number' => 25], $rules)->passes());
        $this->assertFalse(Validator::make(['invoice_number' => 1.5], $rules)->passes());
        $this->assertFalse(Validator::make([], $rules)->passes());

        $purchaseRequest = StoreInvoiceRequest::create('/invoices', 'POST', ['invoice_type' => 'buy']);
        $this->assertTrue(Validator::make(['invoice_number' => 1], [
            'invoice_number' => $purchaseRequest->rules()['invoice_number'],
        ])->passes());
    }

    public function test_a_higher_number_cannot_carry_an_earlier_date(): void
    {
        $this->invoice(InvoiceType::SELL, 9, '2026-06-10');
        $service = app(InvoiceNumberService::class);

        $this->assertNotNull($service->orderViolation(InvoiceType::SELL, 10, '2026-06-05'));
        $this->assertNull($service->orderViolation(InvoiceType::SELL, 10, '2026-06-10'));
        $this->assertNull($service->orderViolation(InvoiceType::SELL, 10, '2026-06-20'));
        // A lower number may not be dated after a higher-numbered invoice either.
        $this->assertNotNull($service->orderViolation(InvoiceType::SELL, 8, '2026-06-11'));
        $this->assertNull($service->orderViolation(InvoiceType::SELL, 8, '2026-06-10'));
    }

    public function test_editing_a_date_is_checked_against_the_rest_of_the_sequence_but_not_itself(): void
    {
        $first = $this->invoice(InvoiceType::SELL, 1, '2026-06-01');
        $second = $this->invoice(InvoiceType::SELL, 2, '2026-06-10');
        $service = app(InvoiceNumberService::class);

        $this->assertNotNull($service->orderViolation(InvoiceType::SELL, 2, '2026-05-20', null, $second->id));
        $this->assertNull($service->orderViolation(InvoiceType::SELL, 2, '2026-06-12', null, $second->id));
        $this->assertNull($service->orderViolation(InvoiceType::SELL, 1, '2026-06-02', null, $first->id));
    }

    public function test_sequences_are_separate_and_returns_and_voids_use_their_reference_sequence(): void
    {
        $sale = $this->invoice(InvoiceType::SELL, 5, '2026-06-10');
        $this->invoice(InvoiceType::BUY, 5, '2026-06-10');
        $service = app(InvoiceNumberService::class);

        $this->assertNull($service->orderViolation(InvoiceType::BUY, 6, '2026-06-10'));
        $this->assertNotNull($service->orderViolation(InvoiceType::BUY, 1, '2026-06-20'));
        $this->assertNotNull($service->orderViolation(InvoiceType::RETURN_SELL, 6, '2026-06-01'));
        $this->assertNull($service->orderViolation(InvoiceType::RETURN_BUY, 3, '2026-06-10'));
        $this->assertNotNull($service->orderViolation(InvoiceType::VOID, 6, '2026-06-01', null, null, $sale->id));
        $this->assertNull($service->orderViolation(InvoiceType::VOID, 6, '2026-06-11', null, null, $sale->id));

        // Existing voids count in the sales sequence, not the purchases one.
        $this->invoice(InvoiceType::VOID, 7, '2026-06-30', $sale);
        $this->assertNotNull($service->orderViolation(InvoiceType::SELL, 8, '2026-06-20'));
        $this->assertNull($service->orderViolation(InvoiceType::BUY, 8, '2026-06-20'));
    }

    public function test_beginning_inventory_is_not_checked(): void
    {
        $this->invoice(InvoiceType::BEGINNING_INVENTORY, 1, '2026-06-10');
        $this->assertNull(app(InvoiceNumberService::class)->orderViolation(InvoiceType::BEGINNING_INVENTORY, 2, '2026-01-01'));
    }

    public function test_conflict_with_a_moadian_sent_invoice_has_a_dedicated_message(): void
    {
        app()->setLocale('en');
        $sent = $this->invoice(InvoiceType::SELL, 5, '2026-06-10');
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'SUCCESS']]);
        $plain = $this->invoice(InvoiceType::SELL, 6, '2026-06-10');

        $service = app(InvoiceNumberService::class);
        $this->assertStringContainsString('Moadian', $service->orderViolation(InvoiceType::SELL, 4, '2026-06-20'));
        $this->assertStringNotContainsString('Moadian', $service->orderViolation(InvoiceType::SELL, 7, '2026-06-01', null, $sent->id));
        $this->assertNull($service->orderViolation(InvoiceType::SELL, 7, '2026-06-10', null, $plain->id));
    }

    public function test_sort_leaves_moadian_sent_invoices_unchanged(): void
    {
        $late = $this->invoice(InvoiceType::SELL, 1, '2026-06-20');
        $early = $this->invoice(InvoiceType::SELL, 2, '2026-06-01');
        $sent = $this->invoice(InvoiceType::SELL, 3, '2026-06-10');
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'UNKNOWN']]);

        $preview = $this->previewRanges();
        $this->assertSame(['count' => 3, 'from' => 2, 'to' => 4], $preview['sales']);

        $this->sortAll();

        $this->assertNumbers([$sent], [3]);
        $this->assertNumbers([$early, $late], [2, 4]);
    }

    public function test_a_sent_return_does_not_push_an_intervening_sale_past_its_fixed_number(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $middle = $this->invoice(InvoiceType::SELL, 255, '2026-06-03');
        $return = $this->invoice(InvoiceType::RETURN_SELL, 300, '2026-06-20', $sale);
        foreach ([$sale, $return] as $sent) {
            MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'SUCCESS']]);
        }

        $response = $this->actingAs($this->user)->getJson($this->previewUrl())->assertOk()
            ->assertJsonPath('groups.0.from', 250)->assertJsonPath('groups.0.to', 300);
        $this->post(route('invoices.sort-numbers'), [
            'groups' => ['sales'], 'preview_tokens' => ['sales' => $response->json('groups.0.token')],
        ])->assertSessionHas('success');

        $this->assertNumbers([$sale, $middle, $return], [250, 251, 300]);
        $this->assertNull(app(InvoiceNumberService::class)->orderConflict(
            InvoiceType::SELL, $middle->number, '2026-06-03', exceptInvoiceId: $middle->id,
        ));
    }

    public function test_unsent_children_stay_in_reference_order_within_their_fixed_date_interval(): void
    {
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $sent = $this->invoice(InvoiceType::SELL, 260, '2026-06-05');
        $later = $this->invoice(InvoiceType::SELL, 287, '2026-06-06');
        $return = $this->invoice(InvoiceType::RETURN_SELL, 290, '2026-06-10', $sale);
        $void = $this->invoice(InvoiceType::VOID, 295, '2026-06-11', $return);
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'UNKNOWN']]);

        $this->sortAll();
        $this->assertNumbers([$sale, $sent, $return, $void, $later], [250, 260, 261, 262, 263]);
    }

    public function test_a_group_without_space_before_a_fixed_invoice_cannot_be_confirmed(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $return = $this->invoice(InvoiceType::RETURN_SELL, 250, '2026-06-03', $sale);
        $sent = $this->invoice(InvoiceType::SELL, 251, '2026-06-20');
        $buy = $this->invoice(InvoiceType::BUY, 80, '2026-06-01');
        $laterBuy = $this->invoice(InvoiceType::BUY, 95, '2026-06-02');
        $tokens = $this->previewTokens();
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'SUCCESS']]);

        $message = __('This group cannot be sorted while preserving the date order, return order, and fixed numbers of invoices sent to Moadian.');
        $this->getJson($this->previewUrl())->assertOk()
            ->assertJsonPath('groups.0.error', $message)
            ->assertJsonPath('groups.0.token', null)
            ->assertJsonPath('groups.0.from', null)
            ->assertJsonPath('groups.0.to', null)
            ->assertJsonPath('groups.1.to', 81);

        $this->postJson(route('invoices.sort-numbers'), ['groups' => ['sales', 'purchases'], 'preview_tokens' => $tokens])
            ->assertUnprocessable()->assertJsonPath('errors.groups.0', $message);
        $this->assertNumbers([$sale, $return, $sent, $buy, $laterBuy], [250, 250, 251, 80, 95]);

        $this->post(route('invoices.sort-numbers'), ['groups' => ['purchases'], 'preview_tokens' => ['purchases' => $tokens['purchases']]])
            ->assertSessionHas('success');
        $this->assertNumbers([$sale, $return, $sent, $buy, $laterBuy], [250, 250, 251, 80, 81]);
    }

    public function test_a_same_day_invoice_can_fill_a_gap_before_the_next_fixed_date(): void
    {
        $first = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $sent = $this->invoice(InvoiceType::SELL, 260, '2026-06-03');
        $sameDay = $this->invoice(InvoiceType::SELL, 255, '2026-06-03');
        $nextDay = $this->invoice(InvoiceType::SELL, 261, '2026-06-04');
        foreach ([$sent, $nextDay] as $fixed) {
            MoadianHistory::create(['invoice_id' => $fixed->id, 'data' => ['status' => 'SUCCESS']]);
        }

        $this->sortAll();
        $this->assertNumbers([$first, $sameDay, $sent, $nextDay], [250, 251, 260, 261]);
    }

    public function test_a_same_day_void_follows_its_fixed_sale_even_when_lower_numbers_are_available(): void
    {
        $first = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $sent = $this->invoice(InvoiceType::SELL, 260, '2026-06-03');
        $void = $this->invoice(InvoiceType::VOID, 280, '2026-06-03', $sent);
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'SUCCESS']]);

        $this->sortAll();
        $this->assertNumbers([$first, $sent, $void], [250, 260, 261]);
    }

    public function test_a_same_day_return_follows_its_fixed_earlier_sibling(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $firstReturn = $this->invoice(InvoiceType::RETURN_SELL, 260, '2026-06-03', $sale);
        $secondReturn = $this->invoice(InvoiceType::RETURN_SELL, 270, '2026-06-03', $sale);
        foreach ([$sale, $firstReturn] as $fixed) {
            MoadianHistory::create(['invoice_id' => $fixed->id, 'data' => ['status' => 'SUCCESS']]);
        }

        $response = $this->actingAs($this->user)->getJson($this->previewUrl())->assertOk()
            ->assertJsonPath('groups.0.from', 250)->assertJsonPath('groups.0.to', 261);
        $this->post(route('invoices.sort-numbers'), [
            'groups' => ['sales'], 'preview_tokens' => ['sales' => $response->json('groups.0.token')],
        ])->assertSessionHas('success');

        $this->assertNumbers([$sale, $firstReturn, $secondReturn], [250, 260, 261]);
    }

    public function test_an_unrelated_same_day_sale_can_fill_a_gap_below_ordered_returns(): void
    {
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $firstReturn = $this->invoice(InvoiceType::RETURN_SELL, 260, '2026-06-03', $sale);
        $secondReturn = $this->invoice(InvoiceType::RETURN_SELL, 270, '2026-06-03', $sale);
        $sameDay = $this->invoice(InvoiceType::SELL, 255, '2026-06-03');
        $nextDay = $this->invoice(InvoiceType::SELL, 262, '2026-06-04');
        foreach ([$sale, $firstReturn, $nextDay] as $fixed) {
            MoadianHistory::create(['invoice_id' => $fixed->id, 'data' => ['status' => 'SUCCESS']]);
        }

        $this->assertSame(['count' => 5, 'from' => 250, 'to' => 262], $this->previewRanges()['sales']);
        $this->sortAll();
        $this->assertNumbers([$sale, $firstReturn, $secondReturn, $sameDay, $nextDay], [250, 260, 261, 251, 262]);
    }

    public function test_a_group_without_space_before_a_fixed_sibling_return_cannot_be_confirmed(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.sort-numbers'));
        $sale = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $firstReturn = $this->invoice(InvoiceType::RETURN_SELL, 270, '2026-06-03', $sale);
        $secondReturn = $this->invoice(InvoiceType::RETURN_SELL, 251, '2026-06-03', $sale);
        $tokens = $this->previewTokens();
        foreach ([$sale, $secondReturn] as $fixed) {
            MoadianHistory::create(['invoice_id' => $fixed->id, 'data' => ['status' => 'SUCCESS']]);
        }

        $this->getJson($this->previewUrl())->assertOk()
            ->assertJsonPath('groups.0.token', null)
            ->assertJsonPath('groups.0.error', __('This group cannot be sorted while preserving the date order, return order, and fixed numbers of invoices sent to Moadian.'));
        $this->postJson(route('invoices.sort-numbers'), ['groups' => ['sales'], 'preview_tokens' => $tokens])
            ->assertUnprocessable()->assertJsonValidationErrors('groups');
        $this->assertNumbers([$sale, $firstReturn, $secondReturn], [250, 270, 251]);
    }

    public function test_sort_and_preview_preserve_moadian_number_when_it_exceeds_the_start(): void
    {
        $early = $this->invoice(InvoiceType::SELL, 250, '2026-06-01');
        $sent = $this->invoice(InvoiceType::SELL, 255, '2026-06-10');
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'SUCCESS']]);
        $late = $this->invoice(InvoiceType::SELL, 300, '2026-06-20');

        $preview = $this->previewRanges();
        $this->assertSame(['count' => 3, 'from' => 250, 'to' => 256], $preview['sales']);

        $this->sortAll();

        $this->assertNumbers([$early, $sent, $late], [250, 255, 256]);
        $this->assertNull(app(InvoiceNumberService::class)->orderConflict(
            InvoiceType::SELL, $late->number, $late->date->toDateString(), exceptInvoiceId: $late->id,
        ));
    }

    public function test_a_collision_with_a_fixed_start_can_only_be_skipped_on_the_same_date(): void
    {
        $buy = $this->invoice(InvoiceType::BUY, 50, '2026-06-01');
        $sentReturn = $this->invoice(InvoiceType::RETURN_BUY, 50, '2026-06-05', $buy);
        MoadianHistory::create(['invoice_id' => $sentReturn->id, 'data' => ['status' => 'SUCCESS']]);

        $this->assertArrayHasKey('error', $this->previewRanges()['purchases']);
        $this->assertNumbers([$sentReturn, $buy], [50, 50]);

        $buy->update(['date' => '2026-06-05']);
        $this->assertSame(['count' => 2, 'from' => 50, 'to' => 51], $this->previewRanges()['purchases']);
        $this->sortAll();
        $this->assertNumbers([$sentReturn, $buy], [50, 51]);
    }

    public function test_sort_and_preview_preserve_decimal_first_number_and_floor_non_positive_to_one(): void
    {
        $firstSale = $this->invoice(InvoiceType::SELL, '250.50', '2026-06-01');
        $secondSale = $this->invoice(InvoiceType::SELL, 300, '2026-06-05');
        $firstBuy = $this->invoice(InvoiceType::BUY, 0, '2026-06-01');
        $secondBuy = $this->invoice(InvoiceType::BUY, 10, '2026-06-05');

        $preview = $this->previewRanges();
        $this->assertSame(['count' => 2, 'from' => '250.50', 'to' => 251], $preview['sales']);
        $this->assertSame(['count' => 2, 'from' => 1, 'to' => 2], $preview['purchases']);

        $this->sortAll();

        $this->assertNumbers([$firstSale, $secondSale], [250.50, 251]);
        $this->assertNumbers([$firstBuy, $secondBuy], [1, 2]);
    }

    public function test_positive_first_number_below_one_is_kept_and_the_next_number_is_one(): void
    {
        $first = $this->invoice(InvoiceType::SELL, '0.50', '2026-06-01');
        $later = $this->invoice(InvoiceType::SELL, 100, '2026-06-05');

        $this->assertSame(['count' => 2, 'from' => '0.50', 'to' => 1], $this->previewRanges()['sales']);
        $this->sortAll();
        $this->assertNumbers([$first, $later], [0.50, 1]);
    }

    public function test_void_form_rejects_a_number_that_breaks_the_date_order(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.void'));
        $sale = $this->invoice(InvoiceType::SELL, 1, '2026-06-01');
        $this->invoice(InvoiceType::SELL, 9, '2026-06-20');

        $warehouse = Warehouse::create(['name' => 'Warehouse', 'code' => 'MAIN']);
        $response = $this->actingAs($this->user)->from('/back')
            ->post(route('invoices.void', $sale), ['date' => convertToJalali('2026-06-05', true), 'invoice_number' => 3, 'warehouse_id' => $warehouse->id]);

        $response->assertRedirect('/back')->assertSessionHas('error');
        $this->assertSame(0, Invoice::where('invoice_type', InvoiceType::VOID)->count());
    }

    public function test_next_number_follows_the_whole_sequence_and_the_referenced_sequence_for_voids(): void
    {
        $service = app(InvoiceNumberService::class);
        $sale = $this->invoice(InvoiceType::SELL, 5, '2026-06-01');
        $this->invoice(InvoiceType::RETURN_SELL, 12, '2026-06-05', $sale);
        $this->invoice(InvoiceType::BUY, 3, '2026-06-01');

        $this->assertSame(13, $service->nextNumber(InvoiceType::SELL));
        $this->assertSame(13, $service->nextNumber('return_sell'));
        $this->assertSame(4, $service->nextNumber(InvoiceType::BUY));
        // A void with no reference falls back to its own per-type numbering; with one it joins the referenced sequence.
        $this->assertSame(1, $service->nextNumber(InvoiceType::VOID));
        $this->assertSame(13, $service->nextNumber(InvoiceType::VOID, null, null, $sale->id));
        // With a date, the number follows the last invoice dated on or before it unless that number is taken.
        $this->assertSame(6, $service->nextNumber(InvoiceType::SELL, null, '2026-06-02'));
        $this->assertSame(13, $service->nextNumber(InvoiceType::SELL, null, '2026-06-05'));
        $this->assertNull($service->orderViolation(InvoiceType::SELL, $service->nextNumber(InvoiceType::SELL, null, '2026-06-02'), '2026-06-02'));
    }

    public function test_void_form_prefills_a_number_in_the_referenced_sequence(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.void-form'));
        $this->invoice(InvoiceType::SELL, 49, '2026-06-01');
        $sale = $this->invoice(InvoiceType::SELL, 50, '2026-06-01');
        $sale->update(['status' => InvoiceStatus::APPROVED]);

        $this->actingAs($this->user)->get(route('invoices.void-form', $sale))
            ->assertOk()->assertSee("invoice_number: '".formatDocumentNumber(51)."'", false);
    }

    public function test_the_order_message_names_the_conflicting_invoice(): void
    {
        app()->setLocale('en');
        $this->invoice(InvoiceType::SELL, 9, '2026-06-10');

        $this->assertStringContainsString('conflicts in order with invoice', app(InvoiceNumberService::class)->orderViolation(InvoiceType::SELL, 10, '2026-06-05'));
    }

    public function test_create_shows_a_persian_warning_and_saves_the_entered_number_only_after_confirmation(): void
    {
        $this->withoutVite();
        app()->setLocale('fa');
        foreach (['invoices.create', 'invoices.store'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->invoice(InvoiceType::BUY, 8, '2026-06-10');
        $payload = $this->servicePurchasePayload();
        config(['amir.inventory' => $this->customer->subject_id, 'amir.cust_subject' => $this->customer->subject_id]);
        $createUrl = route('invoices.create', ['invoice_type' => 'buy', 'service_buy' => '1']);

        $this->actingAs($this->user)->from($createUrl)->post(route('invoices.store', ['invoice_type' => $payload['invoice_type']]), $payload)
            ->assertRedirect($createUrl)
            ->assertSessionHas('number_order_warning')
            ->assertSessionHasNoErrors()
            ->assertSessionHasInput('transactions.0.quantity', 3.0)
            ->assertSessionHasInput('date', $payload['date']);
        $this->assertStringContainsString('تداخل دارد', session('number_order_warning'));
        $this->assertDatabaseMissing('invoices', ['number' => 10]);

        $this->post(route('invoices.store', ['invoice_type' => $payload['invoice_type']]), $payload + ['confirm_number_order' => 'stale'])
            ->assertSessionHas('number_order_warning');
        $this->assertDatabaseMissing('invoices', ['number' => 10]);

        $token = session('number_order_token');
        $this->get($createUrl)->assertOk()
            ->assertSee('value="'.$token.'"', false)
            ->assertSee("invoice_number: '".formatDocumentNumber(10)."'", false);

        $this->post(route('invoices.store', ['invoice_type' => $payload['invoice_type']]), $payload + ['confirm_number_order' => $token])
            ->assertRedirect(route('invoices.index', ['invoice_type' => 'buy', 'service_buy' => 'service_buy']))
            ->assertSessionHasNoErrors();

        $invoice = Invoice::where('number', 10)->firstOrFail();
        $this->assertSame('2026-06-05', $invoice->date->toDateString());
        $this->assertEquals(3, $invoice->items()->sole()->quantity);
    }

    public function test_the_warning_keeps_the_save_and_approve_intent_for_the_confirmation(): void
    {
        app()->setLocale('fa');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.store'));
        $this->invoice(InvoiceType::BUY, 9, '2026-06-10');
        $payload = $this->servicePurchasePayload();

        $this->actingAs($this->user)->from('/back')->post(route('invoices.store', ['invoice_type' => $payload['invoice_type']]), $payload + ['approve' => '1'])
            ->assertSessionHas('number_order_approve', true);

        $this->post(route('invoices.store', ['invoice_type' => $payload['invoice_type']]), $payload)
            ->assertSessionHas('number_order_approve', false);
    }

    public function test_invoice_validation_messages_have_persian_translations(): void
    {
        $fa = json_decode(file_get_contents(lang_path('fa.json')), true);
        $missing = [];

        foreach (['Http/Requests/StoreInvoiceRequest.php', 'Services/InvoiceNumberService.php', 'Services/InvoiceService.php', 'Http/Controllers/InvoiceController.php'] as $file) {
            preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'/", file_get_contents(app_path($file)), $matches);
            foreach (array_unique($matches[1]) as $key) {
                $key = str_replace("\\'", "'", $key);
                if (($fa[$key] ?? $key) === $key) {
                    $missing[] = $key;
                }
            }
        }

        $this->assertSame([], $missing, 'Untranslated invoice messages in lang/fa.json');
    }

    public function test_edit_keeps_the_existing_invoice_until_the_new_number_is_confirmed(): void
    {
        $this->withoutVite();
        app()->setLocale('fa');
        foreach (['invoices.edit', 'invoices.update'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $invoice = $this->invoice(InvoiceType::BUY, 8, '2026-06-05');
        $this->invoice(InvoiceType::BUY, 9, '2026-06-10');
        $payload = $this->servicePurchasePayload() + ['invoice_id' => $invoice->id];
        $editUrl = route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]);

        $this->actingAs($this->user)->from($editUrl)->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), $payload)
            ->assertRedirect($editUrl)
            ->assertSessionHas('number_order_warning')
            ->assertSessionHasInput('date', $payload['date']);
        $this->assertEquals(8, $invoice->refresh()->number);

        $token = session('number_order_token');
        $this->get($editUrl)->assertOk()
            ->assertSee('value="'.$token.'"', false)
            ->assertSee("invoice_number: '".formatDocumentNumber(10)."'", false);

        $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), $payload + ['confirm_number_order' => $token])
            ->assertRedirect(route('invoices.index', ['invoice_type' => 'buy', 'service_buy' => 'service_buy']))
            ->assertSessionHasNoErrors();
        $this->assertEquals(10, $invoice->refresh()->number);
        $this->assertEquals(3, $invoice->items()->sole()->quantity);
    }

    public function test_moadian_conflict_is_a_persian_validation_error_even_when_confirmed(): void
    {
        app()->setLocale('fa');
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.store'));
        $this->invoice(InvoiceType::SELL, 8, '2026-06-11');
        $sent = $this->invoice(InvoiceType::SELL, 9, '2026-06-10');
        MoadianHistory::create(['invoice_id' => $sent->id, 'data' => ['status' => 'SUCCESS']]);
        $warehouse = Warehouse::create(['name' => 'Warehouse', 'code' => 'MAIN']);
        $payload = array_replace($this->servicePurchasePayload(), [
            'invoice_type' => 'sell',
            'warehouse_id' => $warehouse->id,
            'confirm_number_order' => '1',
        ]);

        $this->actingAs($this->user)->from('/back')->post(route('invoices.store', ['invoice_type' => $payload['invoice_type']]), $payload)
            ->assertRedirect('/back')
            ->assertSessionHasErrors('invoice_number');

        $this->assertStringContainsString('به سامانه مودیان ارسال شده', session('errors')->first('invoice_number'));
        $this->assertDatabaseMissing('invoices', ['number' => 10]);
    }

    public function test_edit_restores_the_submitted_product_and_quantity_after_validation_fails(): void
    {
        $this->withoutVite();
        app()->setLocale('fa');
        foreach (['invoices.edit', 'invoices.update'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $invoice = $this->invoice(InvoiceType::SELL, 8, '2026-06-05');
        $product = Product::factory()->create();
        $warehouse = Warehouse::create(['name' => 'Warehouse', 'code' => 'MAIN']);
        $editUrl = route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]);

        $this->actingAs($this->user)->from($editUrl)->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), [
            'invoice_id' => $invoice->id,
            'invoice_type' => 'sell',
            'invoice_number' => 8,
            'document_number' => 100,
            'date' => convertToJalali('2026-06-05', true),
            'customer_id' => $this->customer->id,
            'warehouse_id' => $warehouse->id,
            'title' => 'x',
            'transactions' => [[
                'item_id' => 'product-'.$product->id,
                'quantity' => '۷',
                'unit' => 100,
                'off' => 5,
                'vat' => 0,
                'total' => 695,
            ]],
        ])->assertRedirect($editUrl)->assertSessionHasErrors('title');

        $this->get($editUrl)->assertOk()->assertViewHas('transactions', function ($rows) use ($product) {
            $row = $rows->sole();

            return convertToInt($row['quantity']) === 7
                && $row['product_id'] === $product->id
                && $row['off'] == 5;
        });
    }

    private function servicePurchasePayload(): array
    {
        $subject = Subject::factory()->create(['fiscal_year_id' => $this->year->id]);
        $this->customer->update(['subject_id' => $subject->id]);
        $service = Service::factory()->create();

        return [
            'title' => 'خرید خدمت',
            'invoice_type' => 'buy',
            'invoice_number' => 10,
            'document_number' => 100,
            'date' => convertToJalali('2026-06-05', true),
            'customer_id' => $this->customer->id,
            'transactions' => [[
                'item_id' => 'service-'.$service->id,
                'quantity' => 3,
                'unit' => 100,
                'vat' => 0,
                'total' => 300,
            ]],
        ];
    }

    public function test_failed_sort_rolls_back_all_numbers(): void
    {
        $first = $this->invoice(InvoiceType::SELL, 20, '2026-06-01');
        $second = $this->invoice(InvoiceType::SELL, 30, '2026-06-02');
        Invoice::updating(function (Invoice $invoice) use ($second): void {
            if ($invoice->id === $second->id && (int) $invoice->number === 21) {
                throw new \RuntimeException('Simulated write failure');
            }
        });

        try {
            $this->sortAll();
            $this->fail('The simulated write failure should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated write failure', $exception->getMessage());
        }

        $this->assertNumbers([$first, $second], [20, 30]);
    }

    private function previewUrl(): string
    {
        return route('invoices.sort-numbers.preview', ['fiscal_year_id' => $this->year->id]);
    }

    private function previewTokens(): array
    {
        $response = $this->actingAs($this->user)->getJson($this->previewUrl())->assertOk();

        return array_column($response->json('groups'), 'token', 'key');
    }

    private function previewRanges(): array
    {
        return array_map(fn (array $range) => array_diff_key($range, ['token' => true]), app(InvoiceNumberService::class)->preview());
    }

    private function sortAll(): array
    {
        $service = app(InvoiceNumberService::class);
        $tokens = array_map(fn (array $range) => $range['token'], $service->preview());

        return $service->sort(InvoiceNumberService::GROUPS, $tokens);
    }

    private function invoice(InvoiceType $type, int|float|string $number, string $date, ?Invoice $reference = null): Invoice
    {
        return Invoice::create([
            'invoice_type' => $type,
            'number' => $number,
            'date' => $date,
            'customer_id' => $this->customer->id,
            'creator_id' => $this->user->id,
            'status' => InvoiceStatus::PENDING,
            'subtraction' => 0,
            'vat' => 0,
            'returned_invoice_id' => $reference?->id,
        ]);
    }

    private function assertNumbers(array $invoices, array $numbers): void
    {
        foreach ($invoices as $index => $invoice) {
            $this->assertEquals($numbers[$index], $invoice->refresh()->number);
        }
    }
}
