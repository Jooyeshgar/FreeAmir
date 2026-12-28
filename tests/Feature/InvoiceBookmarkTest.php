<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InvoiceBookmarkTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $fiscalYear;

    private User $user;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->fiscalYear = FiscalYear::factory()->create(['year' => 1405]);
        $this->user = $this->viewer('invoices.index', 'invoices.show', 'invoices.export', 'invoices.bookmark');
        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYear->id]);
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        $this->app->setLocale('en');
        $this->customer = Customer::create(['name' => 'Bookmark customer', 'fiscal_year_id' => $this->fiscalYear->id]);
    }

    public function test_typed_invoice_lists_share_the_index_permission(): void
    {
        $wildcardViewer = $this->viewer('invoices.*');
        $nonViewer = $this->viewer('invoices.show');

        foreach (['sell', 'buy', 'return_sell', 'return_buy', 'void', 'beginning_inventory'] as $type) {
            $url = '/invoices/'.$type;
            $this->assertSame(url($url), route('invoices.index', ['invoice_type' => $type]));
            $this->actingAs($this->user)->get($url)->assertOk();
            $this->actingAs($wildcardViewer)->get($url)->assertOk();
            $this->actingAs($nonViewer)->get($url)->assertForbidden();
        }
    }

    public function test_invoice_type_is_selected_only_from_the_path(): void
    {
        $sell = $this->invoice(InvoiceType::SELL);
        $this->invoice(InvoiceType::BUY);

        $this->actingAs($this->user)->get('/invoices')->assertOk()
            ->assertSee(__('Please select invoice type to show invoices'));
        $this->get('/invoices?invoice_type=sell')->assertOk()
            ->assertSee(__('Please select invoice type to show invoices'));
        $this->get('/invoices/sell?invoice_type=buy&status=unapproved')->assertOk()
            ->assertViewHas('invoices', fn ($invoices) => $invoices->pluck('id')->all() === [$sell->id])
            ->assertSee('action="'.url('/invoices/sell').'"', false)
            ->assertSee('name="filters[invoice_type]" value="sell"', false)
            ->assertDontSee('name="invoice_type"', false);
        $this->get('/invoices/sell/'.$sell->id)->assertOk()->assertViewHas('invoice');
        $this->get('/invoices/'.$sell->id)->assertNotFound();

        $this->actingAs($this->viewer('invoices.all'))->get('/invoices/all')->assertOk()
            ->assertViewHas('invoices', fn ($invoices) => $invoices->total() === 2);
    }

    public function test_service_purchase_lists_select_services_from_the_path(): void
    {
        $wildcardViewer = $this->viewer('invoices.*');
        $nonViewer = $this->viewer('invoices.show');

        foreach ([InvoiceType::BUY, InvoiceType::RETURN_BUY] as $type) {
            $productInvoice = $this->invoice($type);
            $serviceInvoice = $this->invoice($type, true);
            $baseUrl = '/invoices/'.$type->valueName();
            $serviceUrl = $baseUrl.'/service_buy';

            $this->assertSame(url($serviceUrl), route('invoices.index', [
                'invoice_type' => $type->valueName(), 'service_buy' => 'service_buy',
            ]));
            $this->actingAs($this->user)->get($serviceUrl.'?status=unapproved&service_buy=0')->assertOk()
                ->assertViewHas('invoices', fn ($invoices) => $invoices->pluck('id')->all() === [$serviceInvoice->id])
                ->assertSee('action="'.url($serviceUrl).'"', false)
                ->assertSee('name="filters[service_buy]" value="1"', false)
                ->assertSee($serviceUrl.'?status=approved', false)
                ->assertDontSee('name="service_buy"', false);
            $this->get($baseUrl.'?service_buy=1')->assertOk()
                ->assertViewHas('invoices', fn ($invoices) => $invoices->pluck('id')->all() === [$productInvoice->id]);
            $this->actingAs($wildcardViewer)->get($serviceUrl)->assertOk();
            $this->actingAs($nonViewer)->get($serviceUrl)->assertForbidden();
        }

        $this->actingAs($this->user)->get('/invoices/sell/service_buy')->assertNotFound();
    }

    public function test_invoice_show_does_not_subtract_invoice_deductions_from_the_stored_total_again(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['amount' => -3, 'subtraction' => 103]);

        $response = $this->actingAs($this->user)->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $grandTotal = $xpath->query('//*[@data-invoice-paper]//dt[normalize-space(.)="Payable amount"]/following-sibling::dd[1]')->item(0);

        $this->assertNotNull($grandTotal);
        $this->assertSame(formatNumber(-3), trim($grandTotal->textContent));
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_buy(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::BUY, false);
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_sell(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::SELL, false);
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_return_buy(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::RETURN_BUY, false);
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_return_sell(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::RETURN_SELL, false);
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_void(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::VOID, false);
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_beginning_inventory(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::BEGINNING_INVENTORY, false);
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_service_buy(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::BUY, true);
    }

    public function test_viewers_share_bookmarks_from_index_and_detail_for_every_invoice_type_return_service_buy(): void
    {
        $this->viewersShareBookmarksFromIndexAndDetail(InvoiceType::RETURN_BUY, true);
    }

    private function viewersShareBookmarksFromIndexAndDetail(InvoiceType $type, bool $serviceBuy): void
    {
        $invoice = $this->invoice($type, $serviceBuy);
        $original = $invoice->getAttributes();
        $documents = Document::count();
        $transactions = Transaction::count();
        $indexUrl = route('invoices.index', ['invoice_type' => $type->valueName(), 'service_buy' => $serviceBuy ? 'service_buy' : null]);
        $detailUrl = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);

        $this->actingAs($this->user)->get($indexUrl)->assertOk()
            ->assertSee(route('invoices.bookmark', $invoice), false)
            ->assertSee('aria-pressed="false"', false)
            ->assertSee('name="bookmarked"', false);

        $this->from($indexUrl)->patch(route('invoices.bookmark', $invoice), ['is_bookmarked' => 1])
            ->assertRedirect($indexUrl);
        $this->assertTrue($invoice->fresh()->is_bookmarked);

        $otherViewer = $this->viewer('invoices.show', 'invoices.bookmark');
        $this->actingAs($otherViewer)->get($detailUrl)->assertOk()
            ->assertSee(route('invoices.bookmark', $invoice), false)
            ->assertSee('aria-pressed="true"', false);
        $this->from($detailUrl)->patch(route('invoices.bookmark', $invoice), ['is_bookmarked' => 0])
            ->assertRedirect($detailUrl);

        $this->actingAs($this->user)->get($indexUrl)->assertOk()
            ->assertSee('aria-pressed="false"', false);
        $this->assertFalse($invoice->fresh()->is_bookmarked);
        $this->assertSame(Arr::except($original, ['is_bookmarked', 'updated_at']),
            Arr::except($invoice->fresh()->getAttributes(), ['is_bookmarked', 'updated_at']));
        $this->assertSame($documents, Document::count());
        $this->assertSame($transactions, Transaction::count());
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_buy(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::BUY, false);
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_sell(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::SELL, false);
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_return_buy(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::RETURN_BUY, false);
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_return_sell(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::RETURN_SELL, false);
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_void(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::VOID, false);
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_beginning_inventory(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::BEGINNING_INVENTORY, false);
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_service_buy(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::BUY, true);
    }

    public function test_filter_returns_only_bookmarked_invoices_and_filters_totals_return_service_buy(): void
    {
        $this->filterReturnsOnlyBookmarkedInvoices(InvoiceType::RETURN_BUY, true);
    }

    private function filterReturnsOnlyBookmarkedInvoices(InvoiceType $type, bool $serviceBuy): void
    {
        $included = $this->invoice($type, $serviceBuy);
        $included->is_bookmarked = true;
        $included->save();
        $this->invoice($type, $serviceBuy);

        $response = $this->actingAs($this->user)->get(route('invoices.index', [
            'invoice_type' => $type->valueName(), 'bookmarked' => 1, 'service_buy' => $serviceBuy ? 'service_buy' : null,
        ]));

        $response->assertOk()->assertViewHas('invoices', fn ($invoices) => $invoices->pluck('id')->all() === [$included->id]
            && (float) $invoices->totalAmount === 100.0);
        $response->assertViewHas('statusCounts', fn ($counts) => $counts->sum() === 1);
    }

    public function test_index_only_viewer_can_set_a_bookmark_idempotently(): void
    {
        $invoice = $this->invoice();
        $viewer = $this->viewer('invoices.index', 'invoices.bookmark');

        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($viewer)->patch(route('invoices.bookmark', $invoice), ['is_bookmarked' => 1])->assertRedirect();
        }

        $this->assertTrue($invoice->fresh()->is_bookmarked);
    }

    public function test_disabling_the_filter_shows_both_states_and_status_navigation_preserves_it(): void
    {
        $bookmarked = $this->invoice();
        $bookmarked->is_bookmarked = true;
        $bookmarked->save();
        $this->invoice();

        $this->actingAs($this->user)->get(route('invoices.index', ['invoice_type' => 'sell', 'bookmarked' => 0]))
            ->assertOk()->assertViewHas('invoices', fn ($invoices) => $invoices->total() === 2);

        $this->get(route('invoices.index', ['invoice_type' => 'sell', 'bookmarked' => 1, 'status' => 'unapproved']))
            ->assertOk()->assertSee(route('invoices.index', ['invoice_type' => 'sell', 'bookmarked' => 1]))
            ->assertViewHas('invoices', fn ($invoices) => $invoices->pluck('id')->all() === [$bookmarked->id]);
    }

    public function test_guest_and_user_without_viewing_access_cannot_bookmark(): void
    {
        $invoice = $this->invoice();
        $this->patch(route('invoices.bookmark', $invoice), ['is_bookmarked' => 1])->assertRedirect(route('login'));
        $nonViewer = $this->viewer('invoices.edit');
        $this->actingAs($nonViewer)->patch(route('invoices.bookmark', $invoice), ['is_bookmarked' => 1])->assertForbidden();
        $this->assertFalse($invoice->fresh()->is_bookmarked);
    }

    public function test_bookmark_requires_a_valid_explicit_state(): void
    {
        $invoice = $this->invoice();
        foreach ([[], ['is_bookmarked' => 'invalid']] as $data) {
            $this->actingAs($this->user)->patch(route('invoices.bookmark', $invoice), $data)
                ->assertSessionHasErrors('is_bookmarked');
        }
        $this->assertFalse($invoice->fresh()->is_bookmarked);
    }

    public function test_invoice_in_another_fiscal_year_cannot_be_bookmarked_or_listed(): void
    {
        $otherYear = FiscalYear::factory()->create(['company_id' => $this->fiscalYear->company_id, 'year' => 1404]);
        config(['active-fiscal-year-id' => $otherYear->id]);
        $otherInvoice = $this->invoice();
        $otherInvoice->is_bookmarked = true;
        $otherInvoice->save();
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);

        $this->actingAs($this->user)->patch(route('invoices.bookmark', $otherInvoice), ['is_bookmarked' => 0])->assertNotFound();
        $this->get(route('invoices.index', ['invoice_type' => 'sell', 'bookmarked' => 1]))
            ->assertOk()->assertViewHas('invoices', fn ($invoices) => $invoices->isEmpty());
        $this->assertTrue($otherInvoice->fresh()->is_bookmarked);
    }

    public function test_user_outside_the_fiscal_year_cannot_bookmark(): void
    {
        $invoice = $this->invoice();
        $outsider = $this->viewer('invoices.show', 'invoices.bookmark');
        $outsider->fiscalYears()->detach();

        $this->actingAs($outsider)->patch(route('invoices.bookmark', $invoice), ['is_bookmarked' => 1])->assertForbidden();
        $this->assertFalse($invoice->fresh()->is_bookmarked);
    }

    public function test_bookmark_filter_is_preserved_in_pagination_and_export(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $invoice = $this->invoice();
            $invoice->is_bookmarked = true;
            $invoice->save();
        }
        $unbookmarked = $this->invoice();
        $this->actingAs($this->user)->get(route('invoices.index', ['invoice_type' => 'sell', 'bookmarked' => 1]))
            ->assertOk()->assertSee('/invoices/sell?bookmarked=1&amp;page=2', false)
            ->assertViewHas('invoices', fn ($invoices) => $invoices->total() === 26);

        $response = $this->get(route('invoices.export', ['invoice_type' => 'sell', 'bookmarked' => 1]));
        $response->assertOk();
        $lines = preg_split('/\r\n|\n|\r/', trim($response->streamedContent()));
        $this->assertCount(27, $lines);
        $numbers = array_map(fn ($line) => str_getcsv($line)[0], array_slice($lines, 1));
        $this->assertNotContains((string) $unbookmarked->number, $numbers);
    }

    public function test_closed_fiscal_year_keeps_its_mutation_protection(): void
    {
        $invoice = $this->invoice();
        $this->fiscalYear->update(['closed_at' => now()]);
        $this->actingAs($this->user)->patch(route('invoices.bookmark', $invoice), ['is_bookmarked' => 1])
            ->assertSessionHasErrors('fiscal_year');
        $this->assertFalse($invoice->fresh()->is_bookmarked);
    }

    private function viewer(string ...$permissions): User
    {
        $user = User::factory()->create();
        $this->fiscalYear->users()->attach($user);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        return $user;
    }

    private function invoice(InvoiceType $type = InvoiceType::SELL, bool $serviceBuy = false): Invoice
    {
        $invoice = Invoice::create([
            'number' => Invoice::withoutGlobalScopes()->count() + 1000,
            'date' => '2026-10-21',
            'invoice_type' => $type,
            'status' => InvoiceStatus::UNAPPROVED,
            'customer_id' => $type->isBeginningInventory() ? null : $this->customer->id,
            'creator_id' => $this->user->id,
            'subtraction' => 0,
            'vat' => 0,
            'amount' => 100,
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => $serviceBuy ? Service::class : Product::class,
            'quantity' => 1,
            'unit_price' => 100,
            'discount' => 0,
            'vat' => 0,
            'amount' => 100,
        ]);

        return $invoice->refresh();
    }
}
