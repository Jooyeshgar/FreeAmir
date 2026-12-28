<?php

namespace Tests\Feature;

use App\Enums\InvoicePrintFormat;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Helpers\NumberToWordHelper;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\MoadianHistory;
use App\Models\ProductGroup;
use App\Models\User;
use App\Notifications\ReportExportNotification;
use App\View\Components\InvoiceSteps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Mpdf\Mpdf;
use PHPUnit\Framework\Attributes\DataProvider;
use setasign\Fpdi\PdfParser\StreamReader;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class InvoicePrintFormatTest extends TestCase
{
    use InvoiceTestHelper, RefreshDatabase, SeederHelper;

    protected User $user;

    protected Customer $customer;

    protected int $fiscalYearId;

    protected int $nextInvoiceNumber = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->app->setLocale('en');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;
        config(['active-fiscal-year-id' => $this->fiscalYearId]);
        Cache::forever('active_fiscal_year_id', $this->fiscalYearId);
        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYearId]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->fiscalYearId);
        foreach (['invoices.show', 'invoices.print', 'invoices.approve', 'invoices.change-status', 'report'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->actingAs($this->user);
        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);
        ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $group = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->customer = Customer::factory()->withGroup($group)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    public function test_only_unapproved_invoices_offer_the_pre_invoice_and_simple_layouts(): void
    {
        $invoice = $this->preInvoice();
        $this->assertSame(InvoiceStatus::PRE_INVOICE, $invoice->status);
        $this->assertSame([InvoicePrintFormat::PRE_INVOICE, InvoicePrintFormat::SIMPLE], InvoicePrintFormat::availableFor($invoice));
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertSee('value="pre_invoice"', false)->assertSee('value="simple"', false)->assertDontSee('value="official"', false);

        $approved = $this->approvedInvoice();
        $this->assertSame([InvoicePrintFormat::OFFICIAL], InvoicePrintFormat::availableFor($approved));
        $this->get(route('invoices.show', [$approved->invoice_type->valueName(), $approved]))->assertOk()
            ->assertSee('value="official"', false)->assertDontSee('value="pre_invoice"', false)->assertDontSee('value="simple"', false);

        $opening = new Invoice(['invoice_type' => InvoiceType::BEGINNING_INVENTORY, 'status' => InvoiceStatus::PENDING]);
        $this->assertSame([InvoicePrintFormat::SIMPLE], InvoicePrintFormat::availableFor($opening));
    }

    public function test_requested_formats_never_escape_what_the_status_allows(): void
    {
        $approved = $this->approvedInvoice();
        $this->assertSame([InvoicePrintFormat::OFFICIAL], InvoicePrintFormat::resolve($approved, ['pre_invoice', 'simple']));
        $this->get(route('invoices.print', [$approved, 'formats' => ['simple']]))->assertOk()
            ->assertViewIs('invoices.print')->assertSee('صورتحساب فروش کالا و خدمات');

        $invoice = $this->preInvoice();
        foreach ([null, 'official', ['unknown'], [['simple']]] as $requested) {
            $this->assertSame([InvoicePrintFormat::PRE_INVOICE], InvoicePrintFormat::resolve($invoice, $requested));
        }
    }

    public function test_unapproved_invoice_is_printed_as_a_pre_invoice_a_simple_sheet_or_both(): void
    {
        $invoice = $this->preInvoice();

        $this->get(route('invoices.print', $invoice))->assertOk()->assertViewIs('invoices.print')
            ->assertSee('پیش فاکتور فروش کالا و خدمات')->assertDontSee('صورتحساب فروش');
        $this->get(route('invoices.print', [$invoice, 'formats' => ['simple']]))->assertOk()->assertViewIs('invoices.draft');

        $response = $this->get(route('invoices.print', [$invoice, 'formats' => ['pre_invoice', 'simple']]))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
        $this->assertSame(['L', 'P'], $this->pageOrientations($response->getContent()));
    }

    /** @param list<string> $formats */
    #[DataProvider('downloads')]
    public function test_pdf_download_contains_the_chosen_layouts(array $formats, string $filename, array $orientations): void
    {
        $invoice = $this->preInvoice();
        $response = $this->post(route('report'), [
            'export' => 'invoice_pdf', 'delivery' => 'download', 'filters' => ['invoice_id' => $invoice->id, 'formats' => $formats],
        ])->assertOk()->assertDownload($filename.(int) $invoice->number.'.pdf');

        $this->assertSame($orientations, $this->pageOrientations($response->streamedContent()));
    }

    public function test_split_invoice_numbers_can_be_downloaded(): void
    {
        $this->app->setLocale('fa');
        $invoice = $this->approvedInvoice();
        $invoice->update(['number' => 7010.5]);

        $this->post(route('report'), [
            'export' => 'invoice_pdf', 'delivery' => 'download', 'filters' => ['invoice_id' => $invoice->id],
        ])->assertOk()->assertDownload('invoice-7010-50.pdf');
    }

    public static function downloads(): array
    {
        return [
            'pre-invoice' => [['pre_invoice'], 'pre-invoice-', ['L']],
            'simple' => [['simple'], 'invoice-', ['P']],
            'both' => [['pre_invoice', 'simple'], 'pre-invoice-', ['L', 'P']],
        ];
    }

    public function test_both_layouts_are_emailed_as_one_attachment(): void
    {
        Notification::fake();
        $this->post(route('report'), [
            'export' => 'invoice_pdf', 'delivery' => 'email', 'email' => $this->user->email,
            'filters' => ['invoice_id' => $this->preInvoice()->id, 'formats' => ['pre_invoice', 'simple']],
        ])->assertSessionHas('success');

        Notification::assertSentTo($this->user, ReportExportNotification::class,
            fn (ReportExportNotification $notification): bool => $this->pageOrientations($notification->content) === ['L', 'P']);
    }

    public function test_printed_total_includes_tax_and_uses_the_invoice_date(): void
    {
        $invoice = $this->preInvoice();
        $invoice->update(['date' => '2026-07-04', 'created_at' => '2026-07-20']);
        $this->assertEquals(8690000, $invoice->amount);

        foreach (['invoices.draft', 'invoices.pdf-draft'] as $view) {
            $html = view($view, ['invoice' => $invoice->fresh()])->render();
            $this->assertMatchesRegularExpression('/<tr class="total-row">.*<td>8,690,000<\/td>/s', $html, $view);
            $this->assertStringContainsString('<td>790,000</td>', $html, $view);
            $this->assertStringContainsString(formatDate($invoice->fresh()->date), $html, $view);
            $this->assertStringNotContainsString(formatDate('2026-07-20'), $html, $view);
        }
    }

    public function test_simple_sheet_shows_the_full_split_invoice_number(): void
    {
        $this->app->setLocale('fa');
        $invoice = $this->preInvoice();
        $invoice->update(['number' => 7010.5]);

        $this->get(route('invoices.print', [$invoice, 'formats' => ['simple']]))->assertOk()->assertSee('۷۰۱۰/۵۰');
    }

    public function test_an_invoice_accepted_without_a_known_moadian_status_is_not_called_unsent(): void
    {
        $invoice = $this->approvedInvoice();
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()->assertSee('Not sent');

        MoadianHistory::create(['invoice_id' => $invoice->id, 'data' => ['uid' => 'sample', 'referenceNumber' => 'sample']]);
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()->assertDontSee('Not sent')->assertSee('UNKNOWN');
    }

    public function test_actions_follow_the_invoice_status(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.void'), Permission::findOrCreate('invoices.send-moadian'));

        $invoice = $this->preInvoice();
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertSee(route('invoices.change-status', [$invoice, 'ready_to_approve']))
            ->assertSee(route('invoices.change-status', [$invoice, 'rejected']))
            ->assertSee(route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]))
            ->assertSee('Only approved invoices can be returned.')
            ->assertSee('Approve the invoice first to send to moadian')
            ->assertSee('Invoice must be approved before voiding.')
            ->assertDontSee(route('invoices.send-moadian', $invoice))
            ->assertDontSee(route('invoices.void-form', $invoice));

        $approved = $this->approvedInvoice();
        $this->get(route('invoices.show', [$approved->invoice_type->valueName(), $approved]))->assertOk()
            ->assertSee(route('invoices.send-moadian', $approved))
            ->assertSee(route('invoices.void-form', $approved))
            ->assertSee(route('invoices.change-status', [$approved, 'unapproved']))
            ->assertSee('returned_invoice_id='.$approved->id, false)
            ->assertSee('Editing is not allowed for approved invoices.')
            ->assertDontSee(route('invoices.change-status', [$approved, 'ready_to_approve']))
            ->assertDontSee(route('invoices.edit', [$approved->invoice_type->valueName(), $approved]));
    }

    public function test_accounting_document_is_shown_only_to_users_who_may_open_documents(): void
    {
        $invoice = $this->approvedInvoice();
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()->assertDontSee('Accounting document:');

        $this->user->givePermissionTo(Permission::findOrCreate('documents.show'));
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertSee('Accounting document:')->assertSee(route('documents.show', $invoice->document));
    }

    public function test_official_form_keeps_decimal_quantities_and_the_company_currency(): void
    {
        config(['amir.currency' => 'Toman']);
        $invoice = $this->preInvoice();
        $invoice->items()->update(['quantity' => 1.5]);

        foreach (['invoices.print', 'invoices.pdf-print'] as $view) {
            $html = view($view, ['invoice' => $invoice->fresh()])->render();
            $this->assertStringContainsString('<td class="transactionsRow">1.5</td>', $html, $view);
            $this->assertStringContainsString('جمع کل ('.__('Toman', [], 'fa').')', $html, $view);
            $this->assertStringNotContainsString('(ریال)', $html, $view);
        }
    }

    #[DataProvider('steps')]
    public function test_invoice_steps_follow_the_status(InvoiceType $type, InvoiceStatus $status, float $remaining, array $states): void
    {
        $component = new InvoiceSteps(new Invoice(['invoice_type' => $type, 'status' => $status]), $remaining);

        $this->assertSame($states, array_column($component->steps, 'state', 'key'));
    }

    public static function steps(): array
    {
        $sell = fn (string ...$states) => array_combine(['pre_invoice', 'ready_to_approve', 'approved', 'settlement'], $states);
        $buy = fn (string ...$states) => array_combine(['pending', 'approved', 'settlement'], $states);

        return [
            'pre-invoice' => [InvoiceType::SELL, InvoiceStatus::PRE_INVOICE, 100, $sell('current', 'pending', 'pending', 'pending')],
            'rejected' => [InvoiceType::SELL, InvoiceStatus::REJECTED, 100, $sell('rejected', 'pending', 'pending', 'pending')],
            'ready' => [InvoiceType::SELL, InvoiceStatus::READY_TO_APPROVE, 100, $sell('completed', 'current', 'pending', 'pending')],
            'unapproved' => [InvoiceType::SELL, InvoiceStatus::UNAPPROVED, 100, $sell('completed', 'current', 'pending', 'pending')],
            'inactive' => [InvoiceType::SELL, InvoiceStatus::APPROVED_INACTIVE, 100, $sell('completed', 'completed', 'current', 'pending')],
            'approved' => [InvoiceType::SELL, InvoiceStatus::APPROVED, 100, $sell('completed', 'completed', 'completed', 'current')],
            'settled' => [InvoiceType::SELL, InvoiceStatus::APPROVED, 0, $sell('completed', 'completed', 'completed', 'completed')],
            'pending purchase' => [InvoiceType::BUY, InvoiceStatus::PENDING, 100, $buy('current', 'pending', 'pending')],
            'unapproved purchase' => [InvoiceType::BUY, InvoiceStatus::UNAPPROVED, 0, $buy('current', 'pending', 'pending')],
            'approved purchase' => [InvoiceType::BUY, InvoiceStatus::APPROVED, 100, $buy('completed', 'completed', 'current')],
        ];
    }

    #[DataProvider('amountsInWords')]
    public function test_amounts_are_written_in_correct_persian(int|float|string $amount, string $words): void
    {
        $this->app->setLocale('fa');

        $this->assertSame($words, NumberToWordHelper::convert($amount));
    }

    public static function amountsInWords(): array
    {
        return [
            [0, 'صفر'],
            [21, 'بیست و یک'],
            [100, 'صد'],
            [945, 'نهصد و چهل و پنج'],
            [7900000, 'هفت میلیون و نهصد هزار'],
            ['8690000.00', 'هشت میلیون و ششصد و نود هزار'],
            [-3, 'منفی سه'],
        ];
    }

    public function test_english_words_are_unchanged(): void
    {
        $this->assertSame('one thousand, two hundred and thirty-four', NumberToWordHelper::convert(1234));
    }

    private function preInvoice(): Invoice
    {
        return $this->sell([['vat' => 10] + $this->productItem($this->createProduct(), 1, 7900000)], false)['invoice']->fresh();
    }

    private function approvedInvoice(): Invoice
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 2, 100)]);

        return $this->sell([$this->productItem($product, 1, 200)])['invoice']->fresh();
    }

    public function test_official_form_prints_item_name_description_and_measurement_unit(): void
    {
        $invoice = $this->preInvoice();
        $item = $invoice->items()->first();
        $item->itemable->update(['name' => 'Sample Paper', 'measurement_unit' => 'Pack']);

        foreach (['invoices.print', 'invoices.pdf-print'] as $view) {
            foreach (['500 sheets' => 'Sample Paper - 500 sheets', '' => 'Sample Paper', 'Sample Paper' => 'Sample Paper'] as $description => $printed) {
                $item->update(['description' => $description]);
                $html = view($view, ['invoice' => $invoice->fresh()])->render();
                $this->assertMatchesRegularExpression('/<td class="transactionsRow">\s*'.$printed.'\s*<\/td>/', $html, $view);
                $this->assertStringContainsString('<td class="transactionsRow">Pack</td>', $html, $view);
            }
        }
    }

    public function test_tax_number_is_printed_alike_in_print_and_pdf_unless_the_submission_failed(): void
    {
        $invoice = $this->approvedInvoice();
        $invoice->update(['taxID' => 'SAMPLETAX']);

        foreach (['SUCCESS' => true, 'UNKNOWN' => true, 'FAILED' => false] as $status => $printed) {
            MoadianHistory::create(['invoice_id' => $invoice->id, 'data' => ['status' => $status]]);
            foreach (['invoices.print', 'invoices.pdf-print'] as $view) {
                $this->assertSame($printed, str_contains(view($view, ['invoice' => $invoice->fresh()])->render(), 'SAMPLETAX'), "$view $status");
            }
        }
    }

    public function test_purchase_show_back_link_uses_the_named_invoice_type(): void
    {
        $purchase = $this->buy([$this->productItem($this->createProduct(), 2, 100)])['invoice']->fresh();

        $this->get(route('invoices.show', [$purchase->invoice_type->valueName(), $purchase]))->assertOk()
            ->assertSee(route('invoices.index', ['invoice_type' => 'buy', 'service_buy' => false]));
    }

    public function test_settlement_is_the_primary_action_once_nothing_is_left_to_send(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('payments.store'));
        $primaryActions = function (Invoice $invoice): array {
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="utf-8">'.$this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()->getContent());
            $nodes = (new \DOMXPath($dom))->query('//*[@data-invoice-actions]//*[contains(@class, "btn-primary")][not(ancestor::dialog)]');

            return array_map(fn ($node): string => trim($node->textContent), iterator_to_array($nodes));
        };

        $purchase = $this->buy([$this->productItem($this->createProduct(), 2, 100)])['invoice']->fresh();
        $sale = $this->approvedInvoice();
        $this->assertSame(['Record Payment'], $primaryActions($purchase));
        $this->assertSame(['Record Payment'], $primaryActions($sale));

        $this->user->givePermissionTo(Permission::findOrCreate('invoices.send-moadian'));
        $this->assertSame(['Send Moadian'], $primaryActions($sale));
        $this->assertSame(['Record Payment'], $primaryActions($purchase));
    }

    /** @return list<string> */
    private function pageOrientations(string $pdf): array
    {
        $reader = new Mpdf(['tempDir' => config('pdf.temp_dir')]);
        $pages = $reader->setSourceFile(StreamReader::createByString($pdf));

        return array_map(fn (int $page): string => $reader->getTemplateSize($reader->importPage($page))['orientation'], range(1, $pages));
    }
}
