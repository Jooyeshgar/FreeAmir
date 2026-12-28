<?php

namespace Tests\Feature;

use App\Enums\ChequeType;
use App\Enums\FiscalYearSection;
use App\Enums\InvoicePaymentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Http\Middleware\CheckPermission;
use App\Models\AncillaryCost;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Cheque;
use App\Models\Config;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ProductGroup;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\AncillaryCostService;
use App\Services\FiscalYearService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ProductService;
use Cookie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\InvoiceTestHelper;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class InvoicePaymentTest extends TestCase
{
    use InvoiceTestHelper, RefreshDatabase, SeederHelper;

    protected User $user;

    protected Customer $customer;

    protected int $fiscalYearId;

    protected int $nextInvoiceNumber = 8000;

    protected PaymentService $paymentService;

    protected ?int $cashBoxSubjectId = null;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->paymentService = app(PaymentService::class);

        $this->fiscalYearId = FiscalYear::factory()->create(['year' => 1405])->id;

        Cache::forever('active_fiscal_year_id', $this->fiscalYearId);
        Cookie::queue('active-fiscal-year-id', (string) $this->fiscalYearId);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->fiscalYearId;

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->importSubjects($this->fiscalYearId);
        $this->importConfigs($this->fiscalYearId);

        ProductGroup::factory()->withSubjects()->create(['name' => 'عمومی', 'vat' => 10, 'fiscal_year_id' => $this->fiscalYearId]);
        $customerGroup = CustomerGroup::factory()->withSubject()->create(['name' => 'عمومی', 'description' => 'گروه مشتریان عمومی', 'fiscal_year_id' => $this->fiscalYearId]);

        $this->customer = Customer::factory()->withGroup($customerGroup)->withSubject()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    private function cashSubjectId(): int
    {
        if ($this->cashBoxSubjectId !== null) {
            return $this->cashBoxSubjectId;
        }

        $cashBook = Subject::withoutGlobalScopes()->find((int) config('amir.cash_book'));
        $box = Subject::factory()->withParent($cashBook)->create([
            'name' => 'صندوق',
            'fiscal_year_id' => $this->fiscalYearId,
        ]);

        return $this->cashBoxSubjectId = (int) $box->id;
    }

    private function bankAccountSubjectId(): int
    {
        $bank = new Bank(['name' => 'بانک نمونه']);
        $bank->fiscal_year_id = $this->fiscalYearId;
        $bank->save();

        $account = BankAccount::factory()->withSubject()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'bank_id' => $bank->id,
        ]);

        return (int) $account->subject_id;
    }

    private function feeSubjectId(): int
    {
        $subject = Subject::factory()->withParent(Subject::findOrFail((int) config('amir.cost')))->create([
            'name' => 'کارمزد بانک',
            'fiscal_year_id' => $this->fiscalYearId,
        ]);
        Config::create([
            'key' => 'bank_service_fee', 'value' => (string) $subject->id,
            'desc' => 'کارمزد بانک', 'type' => 3, 'category' => 1, 'fiscal_year_id' => $this->fiscalYearId,
        ]);

        return (int) $subject->id;
    }

    private function approvedSell(float $unit, int $qty): Invoice
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, $qty, $unit * 0.5)], true, ++$this->nextInvoiceNumber);
        $sell = $this->sell([$this->productItem($product, $qty, $unit)], true, ++$this->nextInvoiceNumber)['invoice'];

        return $this->findInvoice($sell->id);
    }

    private function recordPayment(Invoice $invoice, array $data): Payment
    {
        $decision = $this->paymentService->createPayment($this->user, $invoice, $data);
        $this->assertFalse($decision->hasErrors(), $decision->messages->pluck('text')->implode(' '));

        $payment = $invoice->payments()->latest('id')->firstOrFail();
        $this->assertFalse($this->paymentService->approvePayment($this->user, $payment)->hasErrors());

        return $payment->fresh();
    }

    public function test_unpaid_when_no_payments(): void
    {
        $sell = $this->approvedSell(1000, 2);

        $this->assertSettlementStatus($sell, InvoicePaymentStatus::UNPAID);
        $this->assertEqualsWithDelta(0, $this->paymentService->paidAmount($sell), 0.01);
        $this->assertEqualsWithDelta(2000, $this->paymentService->remainingAmount($sell), 0.01);
    }

    public function test_payment_review_requires_its_own_permission_and_preserves_records(): void
    {
        $this->withoutVite();
        $invoice = $this->approvedSell(1000, 2);
        foreach (['invoices.approve', 'payments.store', 'payments.index'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }

        $this->post(route('payments.store', $invoice), [
            'amount' => 500, 'subject_id' => $this->cashSubjectId(),
        ])->assertSessionHasNoErrors();
        $payment = $invoice->payments()->sole();
        $this->assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertNull($payment->document_id);
        $this->assertSame(0.0, $this->paymentService->paidAmount($invoice));
        $this->get(route('payments.index'))->assertOk()
            ->assertSee('badge-warning">'.e(PaymentStatus::PENDING->label()), false)
            ->assertSee('badge-ghost whitespace-nowrap">'.e(__('No accounting document')), false);

        $approve = route('payments.change-status', [$payment, 'approve']);
        $this->post($approve)->assertForbidden();
        $this->user->givePermissionTo(Permission::findOrCreate('payments.change-status'));
        $this->get(route('payments.index'))->assertOk()
            ->assertSee('action="'.$approve.'"', false)
            ->assertSee('action="'.route('payments.change-status', [$payment, 'reject']).'"', false);
        $this->post($approve, ['return_to' => 'payments'])
            ->assertRedirect(route('payments.index'))
            ->assertSessionHas('success');
        $payment->refresh();
        $this->assertSame(PaymentStatus::APPROVED, $payment->status);
        $this->assertNotNull($payment->document->approved_at);
        $this->assertEqualsWithDelta(0, $payment->document->transactions()->sum('value'), 0.001);
        $this->assertSame(500.0, $this->paymentService->paidAmount($invoice));
        $this->get(route('payments.index'))->assertOk()
            ->assertSee('badge-success">'.e(PaymentStatus::APPROVED->label()), false)
            ->assertSeeText(__('Payment approved successfully.'));

        $documentId = $payment->document_id;
        foreach (['documents.destroy', 'documents.change-status'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->delete(route('documents.destroy', $documentId))->assertForbidden();
        $this->post(route('documents.change-status', $documentId))->assertForbidden();
        $this->post(route('payments.change-status', [$payment, 'unapprove']))->assertSessionHas('success');
        $this->assertDatabaseMissing('documents', ['id' => $documentId]);
        $this->assertSame(PaymentStatus::UNAPPROVED, $payment->fresh()->status);
        $this->assertSame(0.0, $this->paymentService->paidAmount($invoice));
        $this->get(route('payments.index'))->assertOk()
            ->assertSee('badge-error">'.e(PaymentStatus::UNAPPROVED->label()), false);
    }

    public function test_payments_wildcard_authorizes_invoice_payment_list_and_status_routes(): void
    {
        $this->withoutVite();
        $invoice = $this->approvedSell(1000, 2);
        $this->user->givePermissionTo(Permission::findOrCreate('payments.*', 'web'));

        $this->post(route('payments.store', $invoice), [
            'amount' => 500, 'subject_id' => $this->cashSubjectId(),
        ])->assertSessionHasNoErrors();

        $payment = $invoice->payments()->sole();
        $this->get(route('payments.index'))->assertOk();
        $this->post(route('payments.change-status', [$payment, 'reject']))
            ->assertSessionHas('success');

        $this->assertSame(PaymentStatus::UNAPPROVED, $payment->fresh()->status);
    }

    public function test_invoice_unapproval_and_reapproval_preserve_payment_records_and_documents(): void
    {
        $invoice = $this->approvedSell(1000, 2);
        foreach (['invoices.change-status', 'payments.change-status'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $data = ['amount' => 400, 'subject_id' => $this->cashSubjectId()];
        $approved = $this->recordPayment($invoice, $data);
        $this->paymentService->createPayment($this->user, $invoice, $data);
        $pending = $invoice->payments()->latest('id')->firstOrFail();
        $this->paymentService->createPayment($this->user, $invoice, $data);
        $rejected = $invoice->payments()->latest('id')->firstOrFail();
        $this->post(route('payments.change-status', [$rejected, 'reject']))->assertSessionHas('success');

        $unapprove = route('invoices.change-status', [$invoice, 'unapproved']);
        $documentId = $approved->document_id;
        $paymentRows = $approved->document->transactions()->orderBy('id')->get()->toArray();
        $this->post($unapprove)->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->document_id);
        $this->assertSame(PaymentStatus::APPROVED, $approved->fresh()->status);
        $this->assertSame($documentId, $approved->fresh()->document_id);
        $this->post(route('invoices.change-status', [$invoice, 'approved']), ['confirm' => true])->assertSessionHas('success');
        $this->assertSame(PaymentStatus::APPROVED, $approved->fresh()->status);
        $this->assertSame($documentId, $approved->fresh()->document_id);
        $this->assertSame($paymentRows, $approved->fresh()->document->transactions()->orderBy('id')->get()->toArray());
        $this->assertSame(PaymentStatus::PENDING, $pending->fresh()->status);
        $this->assertSame(PaymentStatus::UNAPPROVED, $rejected->fresh()->status);
        $this->assertSame(400.0, $this->paymentService->paidAmount($invoice));
    }

    public function test_paid_invoice_can_be_edited_and_its_payments_managed_after_unapproval(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.approve'));
        $invoice = $this->approvedSell(100, 1);
        $subject = $this->cashSubjectId();
        $payment = $this->recordPayment($invoice, ['amount' => 80, 'subject_id' => $subject]);
        $secondPayment = $this->recordPayment($invoice, ['amount' => 20, 'subject_id' => $subject]);
        $documentId = $payment->document_id;
        $original = $payment->getRawOriginal();
        $show = route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);

        $this->post(route('invoices.change-status', [$invoice, 'unapproved']))->assertSessionHas('success');
        $this->get(route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]))->assertOk();

        $payload = [
            'title' => 'Edited sale',
            'date' => toEnglish(formatDate($invoice->date)),
            'invoice_type' => 'sell',
            'customer_id' => $invoice->customer_id,
            'invoice_id' => $invoice->id,
            'document_number' => 99999,
            'invoice_number' => $invoice->number,
            'warehouse_id' => $invoice->warehouse_id,
            'transactions' => [[
                'item_id' => 'product-'.$invoice->items()->sole()->itemable_id,
                'quantity' => 1,
                'unit' => 15,
                'off' => 0,
                'vat' => 0,
                'total' => 15,
            ]],
        ];

        $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), $payload)->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(15, $invoice->fresh()->amount, 0.001);
        $this->assertSame($original, $payment->fresh()->getRawOriginal());
        $this->get($show)->assertOk()->assertSee('data-payment-status="'.InvoicePaymentStatus::OVERPAID->value.'"', false);

        $this->get(route('invoices.index', ['invoice_type' => 'sell']))
            ->assertOk()
            ->assertSee('action="'.route('invoices.destroy', [$invoice->invoice_type->valueName(), $invoice]).'"', false)
            ->assertDontSee('action="'.route('invoices.destroy', [$invoice->invoice_type->valueName(), $invoice]).'?confirm=1"', false);
        $this->delete(route('invoices.destroy', [$invoice->invoice_type->valueName(), $invoice]))->assertSessionHas('warning');
        $this->assertModelExists($invoice);
        $this->assertModelExists($payment);
        $this->assertDatabaseHas('documents', ['id' => $documentId]);

        $this->put(route('payments.update', [$invoice, $payment]), ['amount' => 10, 'subject_id' => $subject])
            ->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect($show);
        $this->assertSame($documentId, $payment->fresh()->document_id);
        $this->assertEqualsWithDelta(0, $payment->fresh()->document->transactions()->sum('value'), 0.001);

        $this->delete(route('payments.destroy', [$invoice, $secondPayment]))->assertRedirect($show);
        $this->assertModelMissing($secondPayment);
        $this->assertDatabaseMissing('documents', ['id' => $secondPayment->document_id]);
        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->get($show)->assertOk()->assertSee('data-payment-status="'.InvoicePaymentStatus::PARTIALLY_PAID->value.'"', false);

        $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), [...$payload, 'approve' => 1])->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::READY_TO_APPROVE, $invoice->fresh()->status);
        $this->post(route('invoices.change-status', [$invoice, 'approved']))->assertSessionHas('success');
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::PARTIALLY_PAID);
        $this->assertSame($documentId, $payment->fresh()->document_id);
    }

    #[DataProvider('otherPayableInvoiceTypes')]
    public function test_unapproval_preserves_posted_payments_on_other_invoice_types(InvoiceType $type): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $product = $this->createProduct();
        $purchase = $this->buy([$this->productItem($product, 2, 100)])['invoice'];
        $invoice = match ($type) {
            InvoiceType::BUY => $purchase,
            InvoiceType::RETURN_BUY => $this->returnBuy([$this->productItem($product, 1, 100)], $purchase->id)['invoice'],
            InvoiceType::VOID => app(InvoiceService::class)->voidInvoice(
                $this->sell([$this->productItem($product, 1, 100)])['invoice'],
                $this->user,
                now()->addDay()->toDateString(),
                ++$this->nextInvoiceNumber,
            )['invoice'],
            InvoiceType::RETURN_SELL => $this->returnSell(
                [$this->productItem($product, 1, 100)],
                $this->sell([$this->productItem($product, 1, 100)])['invoice']->id,
            )['invoice'],
        };
        $subject = $this->cashSubjectId();
        $payment = $this->recordPayment($invoice, ['amount' => 80, 'subject_id' => $subject]);

        $this->post(route('invoices.change-status', [$invoice, 'unapproved']), ['confirm' => true])->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->assertSame(PaymentStatus::APPROVED, $payment->fresh()->status);
        $this->assertSame($payment->document_id, $payment->fresh()->document_id);

        if ($type === InvoiceType::VOID) {
            $this->user->givePermissionTo(Permission::findOrCreate('invoices.approve'));
        }

        $editResponse = $this->get(route('invoices.edit', [$invoice->invoice_type->valueName(), $invoice]))->assertOk();
        if ($type === InvoiceType::VOID) {
            $editResponse->assertSee('name="approve"', false);

            $voidAmount = (float) $invoice->amount;
            $paymentDocumentId = $payment->document_id;
            $voidEdit = [
                'date' => convertToJalali($invoice->date, true),
                'invoice_number' => (string) $invoice->number,
                'title' => 'Edited void invoice',
            ];

            $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), $voidEdit)
                ->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))
                ->assertSessionHasNoErrors();
            $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
            $this->assertEqualsWithDelta($voidAmount, (float) $invoice->fresh()->amount, 0.001);
            $this->assertSame(PaymentStatus::APPROVED, $payment->fresh()->status);
            $this->assertSame($paymentDocumentId, $payment->fresh()->document_id);

            $approvalResponse = $this->put(route('invoices.update', ['invoice_type' => $invoice->invoice_type->valueName(), 'invoice' => $invoice]), [...$voidEdit, 'title' => 'Approved void invoice', 'approve' => '1'])
                ->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]));
            if (! $invoice->fresh()->status->isApproved()) {
                $approvalResponse->assertSessionHas('confirm_invoice_status_change', true);
                $this->post(route('invoices.change-status', [$invoice, 'approved']), ['confirm' => true])
                    ->assertSessionHas('success');
            }
            $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
            $this->assertEqualsWithDelta($voidAmount, (float) $invoice->fresh()->amount, 0.001);
            $this->assertNotNull($invoice->fresh()->document_id);
            $this->assertSame(__('For Void').' Approved void invoice', $invoice->fresh()->document->title);
            $this->assertSame(PaymentStatus::APPROVED, $payment->fresh()->status);
            $this->assertSame($paymentDocumentId, $payment->fresh()->document_id);
        }
    }

    public static function otherPayableInvoiceTypes(): array
    {
        return [
            'purchase' => [InvoiceType::BUY],
            'purchase return' => [InvoiceType::RETURN_BUY],
            'sales return' => [InvoiceType::RETURN_SELL],
            'void invoice' => [InvoiceType::VOID],
        ];
    }

    #[DataProvider('paymentLocales')]
    public function test_invoice_detail_and_lists_show_each_payment_status_beside_approval(string $locale, array $labels): void
    {
        $this->withoutMiddleware(CheckPermission::class)->withSession(['locale' => $locale]);
        foreach (['Unpaid', 'Partially paid', 'Paid', 'Overpaid', 'Deleting this invoice also deletes its payments and accounting documents. Confirm to proceed.'] as $label) {
            $this->assertTrue(Lang::hasForLocale($label, $locale), $label);
        }

        foreach ([
            InvoicePaymentStatus::UNPAID->value => 0,
            InvoicePaymentStatus::PARTIALLY_PAID->value => 40,
            InvoicePaymentStatus::PAID->value => 100,
            InvoicePaymentStatus::OVERPAID->value => 120,
        ] as $status => $amount) {
            $invoice = $this->approvedSell(100, 1);
            if ($amount > 0) {
                $this->recordPayment($invoice, ['amount' => $amount, 'subject_id' => $this->cashSubjectId()]);
            }

            $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
            $icon = 'data-payment-status="'.$status.'"';
            $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
                ->assertSee($icon, false)
                ->assertSee('aria-label="'.e($labels[$status]).'"', false);

            $orders = $this->get(route('customers.show', $this->customer))->assertOk();
            $invoiceLink = preg_quote('href="'.route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]).'"', '~');
            $this->assertMatchesRegularExpression(
                '~'.$invoiceLink.'(?:(?!</tr>).)*badge-success(?:(?!</tr>).)*'
                    .preg_quote('aria-label="'.e($labels[$status]).'" '.$icon, '~').'~s',
                $orders->getContent()
            );
        }

        foreach (['invoices.index', 'invoices.all'] as $route) {
            $response = $this->get(route($route, ['invoice_type' => 'sell', 'status' => 'approved']))->assertOk();
            foreach (InvoicePaymentStatus::cases() as $status) {
                $response->assertSee('data-payment-status="'.$status->value.'"', false)
                    ->assertSee('aria-label="'.e($labels[$status->value]).'"', false);
            }
        }

        // The payment icon lives in its own column, never inside the lifecycle status cell.
        $html = $this->get(route('invoices.index', ['invoice_type' => 'sell', 'status' => 'approved']))->assertOk()->getContent();
        $this->assertStringContainsString(e(__('Payment')).'</th>', $html);
        $this->assertDoesNotMatchRegularExpression(
            '~<td[^>]*>\s*'.preg_quote(e(InvoiceStatus::APPROVED->label()), '~').'\s*<svg~',
            $html
        );
    }

    public static function paymentLocales(): array
    {
        return [
            'English' => ['en', [
                InvoicePaymentStatus::UNPAID->value => 'Unpaid',
                InvoicePaymentStatus::PARTIALLY_PAID->value => 'Partially paid',
                InvoicePaymentStatus::PAID->value => 'Paid',
                InvoicePaymentStatus::OVERPAID->value => 'Overpaid',
            ]],
            'Persian' => ['fa', [
                InvoicePaymentStatus::UNPAID->value => 'پرداخت نشده',
                InvoicePaymentStatus::PARTIALLY_PAID->value => 'پرداخت ناقص',
                InvoicePaymentStatus::PAID->value => 'پرداخت شده است',
                InvoicePaymentStatus::OVERPAID->value => 'بیش‌پرداخت‌شده',
            ]],
        ];
    }

    public function test_migration_preserves_approval_and_ledger_documents_for_legacy_settled_invoices(): void
    {
        $partial = $this->approvedSell(100, 1);
        $paid = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($paid, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);
        DB::table('invoices')->where('id', $partial->id)->update(['status' => 8]);
        DB::table('invoices')->where('id', $paid->id)->update(['status' => 9]);

        $migration = require database_path('migrations/2026_12_12_000001_normalize_settled_invoice_statuses.php');
        $migration->up();

        $this->assertSame(InvoiceStatus::APPROVED, $partial->fresh()->status);
        $this->assertSettlementStatus($paid->fresh(), InvoicePaymentStatus::PAID);
        $this->assertSame($paid->document_id, $paid->fresh()->document_id);
        $this->assertSame($payment->document_id, $payment->fresh()->document_id);
    }

    public function test_payment_list_shows_invoice_cheques_once_and_excludes_other_fiscal_years(): void
    {
        $this->withoutVite();
        $this->user->givePermissionTo([Permission::findOrCreate('payments.index'), Permission::findOrCreate('cheques.show')]);
        $invoice = $this->approvedSell(1000, 2);
        $otherYear = FiscalYear::factory()->create();

        $cheques = collect([$this->fiscalYearId, $this->fiscalYearId, $otherYear->id])->map(fn ($year) => Cheque::create([
            'fiscal_year_id' => $year,
            'amount' => 100,
            'write_date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'direction' => ChequeType::RECEIVABLE,
            'purpose' => ChequeType::SETTLEMENT,
            'status' => ChequeType::REGISTERED,
            'customer_id' => $this->customer->id,
        ]));
        $invoice->payments()->create([
            'cheque_id' => $cheques[0]->id, 'amount' => 100, 'date' => now()->toDateString(),
        ]);
        $this->paymentService->createPayment($this->user, $invoice, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);

        $customerHref = 'href="'.route('customers.show', $this->customer).'"';
        $this->get(route('payments.index'))->assertOk()
            ->assertViewHas('entries', fn ($entries) => $entries->total() === 3)
            ->assertSee(route('cheques.show', $cheques[0]), false)
            ->assertSee(route('cheques.show', $cheques[1]), false)
            ->assertDontSee(route('cheques.show', $cheques[2]), false)
            ->assertSeeText($this->customer->name)
            ->assertDontSee($customerHref, false)
            ->assertSee('badge-primary">'.e(ChequeType::REGISTERED->label()), false);

        $this->user->givePermissionTo(Permission::findOrCreate('customers.show'));
        $response = $this->get(route('payments.index'))->assertOk();
        $this->assertSame(3, substr_count($response->getContent(), $customerHref));
    }

    public function test_partial_payment_posts_balanced_document_and_updates_status(): void
    {
        $sell = $this->approvedSell(1000, 2);

        $payment = $this->recordPayment($sell, [
            'amount' => 800,
            'subject_id' => $this->cashSubjectId(),
        ]);

        $this->assertNotNull($payment->document_id);

        $values = $payment->document->transactions->pluck('value');
        $this->assertEqualsWithDelta(0, $values->sum(), 0.01);

        $customerSubjectId = $sell->customer->subject->id;
        $customerTx = $payment->document->transactions->firstWhere('subject_id', $customerSubjectId);
        $this->assertGreaterThan(0, $customerTx->value);
        $this->assertEqualsWithDelta(800, $customerTx->value, 0.01);

        $sell = $this->findInvoice($sell->id);
        $this->assertSettlementStatus($sell, InvoicePaymentStatus::PARTIALLY_PAID);
        $this->assertEqualsWithDelta(800, $this->paymentService->paidAmount($sell), 0.01);
        $this->assertEqualsWithDelta(1200, $this->paymentService->remainingAmount($sell), 0.01);
    }

    public function test_payment_date_can_be_earlier_than_invoice_date(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $paymentDate = $sell->date->copy()->subDay()->toDateString();

        $payment = $this->recordPayment($sell, [
            'amount' => 800,
            'subject_id' => $this->cashSubjectId(),
            'date' => $paymentDate,
        ]);

        $this->assertSame($paymentDate, $payment->date->toDateString());
        $this->assertSame($paymentDate, $payment->document->date->toDateString());
    }

    public function test_full_payment_marks_invoice_paid(): void
    {
        $sell = $this->approvedSell(1000, 2);

        $this->recordPayment($sell, ['amount' => 1200, 'subject_id' => $this->cashSubjectId()]);
        $this->recordPayment($sell, ['amount' => 800, 'subject_id' => $this->cashSubjectId()]);

        $sell = $this->findInvoice($sell->id);
        $this->assertSettlementStatus($sell, InvoicePaymentStatus::PAID);
        $this->assertEqualsWithDelta(0, $this->paymentService->remainingAmount($sell), 0.01);
    }

    public function test_buy_invoice_payable_amount_includes_approved_ancillary_costs(): void
    {
        $product = $this->createProduct();
        $buy = $this->findInvoice($this->buy([$this->productItem($product, 2, 1000)], true, ++$this->nextInvoiceNumber)['invoice']->id);

        AncillaryCost::create([
            'number' => 1,
            'invoice_id' => $buy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => $buy->date,
            'type' => 1,
            'amount' => 300,
            'vat' => 0,
            'status' => InvoiceStatus::APPROVED,
        ]);

        AncillaryCost::create([
            'number' => 2,
            'invoice_id' => $buy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => $buy->date,
            'type' => 2,
            'amount' => 500,
            'vat' => 0,
            'status' => InvoiceStatus::UNAPPROVED,
        ]);

        $this->assertEqualsWithDelta(2300, $this->paymentService->payableAmount($buy), 0.01);
        $this->assertEqualsWithDelta(2300, $this->paymentService->remainingAmount($buy), 0.01);

        $this->recordPayment($buy, ['amount' => 2000, 'subject_id' => $this->cashSubjectId()]);
        $this->assertSettlementStatus($this->findInvoice($buy->id), InvoicePaymentStatus::PARTIALLY_PAID);
        $this->assertEqualsWithDelta(300, $this->paymentService->remainingAmount($buy), 0.01);

        $this->recordPayment($this->findInvoice($buy->id), ['amount' => 300, 'subject_id' => $this->cashSubjectId()]);
        $this->assertSettlementStatus($this->findInvoice($buy->id), InvoicePaymentStatus::PAID);
        $this->withoutMiddleware(CheckPermission::class)
            ->get(route('customers.show', $this->customer))->assertOk()
            ->assertSee('data-payment-status="'.InvoicePaymentStatus::PAID->value.'"', false);
    }

    public function test_approving_new_ancillary_cost_resyncs_paid_buy_invoice_status(): void
    {
        $product = $this->createProduct();
        $buy = $this->findInvoice($this->buy([$this->productItem($product, 2, 1000)], true, ++$this->nextInvoiceNumber)['invoice']->id);

        $this->recordPayment($buy, ['amount' => 2000, 'subject_id' => $this->cashSubjectId()]);
        $this->assertSettlementStatus($this->findInvoice($buy->id), InvoicePaymentStatus::PAID);

        AncillaryCostService::createAncillaryCost($this->user, [
            'invoice_id' => $buy->id,
            'customer_id' => $this->customer->id,
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => $buy->date->toDateString(),
            'type' => 'Shipping',
            'amount' => 300,
            'vatPrice' => 0,
            'ancillaryCosts' => [
                ['product_id' => $product->id, 'amount' => 300],
            ],
        ], true);

        $buy = $this->findInvoice($buy->id);
        $this->assertSettlementStatus($buy, InvoicePaymentStatus::PARTIALLY_PAID);
        $this->assertEqualsWithDelta(300, $this->paymentService->remainingAmount($buy), 0.01);
    }

    public function test_payment_can_exceed_invoice_total(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $sell = $this->approvedSell(1000, 2);
        $cashSubjectId = $this->cashSubjectId();

        $this->post(route('payments.store', $sell), [
            'amount' => '۲,۵۰۰', 'subject_id' => $cashSubjectId,
        ])->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect(route('invoices.show', [$sell->invoice_type->valueName(), $sell]));

        $payment = $sell->payments()->sole();
        $this->assertFalse($this->paymentService->approvePayment($this->user, $payment)->hasErrors());
        $payment->refresh();
        $transactions = $payment->document->transactions;
        $this->assertSame('2500.00', $payment->amount);
        $this->assertEquals(2500, $transactions->where('subject_id', $sell->customer->subject_id)->sum('value'));
        $this->assertEquals(-2500, $transactions->where('subject_id', $cashSubjectId)->sum('value'));
        $this->assertEquals(0, $transactions->sum('value'));
        $this->assertEquals(2500, $this->paymentService->paidAmount($sell));
        $this->assertEquals(0, $this->paymentService->remainingAmount($sell));
        $this->assertSettlementStatus($sell->fresh(), InvoicePaymentStatus::OVERPAID);
    }

    public function test_payment_rejected_for_invalid_settlement_subject(): void
    {
        $sell = $this->approvedSell(1000, 2);

        $decision = $this->paymentService->createPayment($this->user, $sell, [
            'amount' => 1000,
            'subject_id' => 99999999,
        ]);

        $this->assertTrue($decision->hasErrors());
        $this->assertCount(0, $sell->payments()->get());
    }

    public function test_payment_can_settle_against_a_non_bank_or_cash_subject(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $subject = Subject::factory()->withParent($sell->customer->subject->parent)->create(['name' => 'حساب تسویه عمومی']);
        $payment = $this->recordPayment($sell, ['amount' => 1000, 'subject_id' => $subject->id]);

        $this->assertSame($subject->id, $payment->settlement_subject_id);
        $this->assertEqualsWithDelta(-1000, $payment->document->transactions->firstWhere('subject_id', $subject->id)->value, 0.01);
        $this->assertEqualsWithDelta(0, $payment->document->transactions->sum('value'), 0.01);
        $this->assertSettlementStatus($sell->fresh(), InvoicePaymentStatus::PARTIALLY_PAID);
    }

    public function test_payment_rejects_another_fiscal_year_subject(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $fiscalYear = FiscalYear::factory()->create();
        $subject = Subject::factory()->create(['fiscal_year_id' => $fiscalYear->id]);
        $decision = $this->paymentService->createPayment($this->user, $sell, ['amount' => 1000, 'subject_id' => $subject->id]);

        $this->assertTrue($decision->hasErrors());
        $this->assertCount(0, $sell->payments()->get());
    }

    public function test_payment_rejects_a_root_subject(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $subject = Subject::whereNull('parent_id')->firstOrFail();
        $decision = $this->paymentService->createPayment($this->user, $sell, ['amount' => 1000, 'subject_id' => $subject->id]);

        $this->assertTrue($decision->hasErrors());
        $this->assertCount(0, $sell->payments()->get());
    }

    public function test_settlement_subjects_are_limited_and_search_all_company_subjects(): void
    {
        $parent = Subject::whereNull('parent_id')->firstOrFail();
        for ($i = 0; $i < 30; $i++) {
            Subject::factory()->withParent($parent)->create();
        }
        $subject = Subject::factory()->withParent($parent)->create(['name' => 'Unique settlement subject']);
        $fiscalYear = FiscalYear::factory()->create();
        $otherParent = Subject::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'is_permanent' => true]);
        Subject::factory()->withParent($otherParent)->create(['name' => $subject->name, 'fiscal_year_id' => $fiscalYear->id]);

        $initial = $this->paymentService->settlementSubjects();
        $this->assertCount(25, $initial);
        $this->assertFalse($initial->contains('id', $parent->id));
        $this->assertFalse($initial->contains('id', $subject->id));
        $this->assertSame([$subject->id], $this->paymentService->settlementSubjects('Unique settlement')->modelKeys());
        $this->assertSame([$subject->id], $this->paymentService->settlementSubjects($subject->formattedCode())->modelKeys());
    }

    public function test_settlement_search_uses_its_own_permission_and_returns_remote_results(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $subject = Subject::factory()->withParent(Subject::whereNull('parent_id')->firstOrFail())->create(['name' => 'Remote settlement subject']);
        $this->user->givePermissionTo(Permission::findOrCreate('payments.search-subjects'));

        $this->getJson(route('payments.search-subjects', [$sell, 'q' => 'Remote settlement']))
            ->assertOk()->assertJsonPath('0.options.0.id', $subject->id);

        $this->user->revokePermissionTo('payments.search-subjects');
        $this->getJson(route('payments.search-subjects', [$sell, 'q' => 'Remote settlement']))->assertForbidden();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_deleting_payment_reverses_document_and_restores_status(): void
    {
        $this->feeSubjectId();
        $sell = $this->approvedSell(1000, 2);

        $payment = $this->recordPayment($sell, ['amount' => 2000, 'bank_service_fee' => 2, 'subject_id' => $this->cashSubjectId()]);
        $documentId = $payment->document_id;
        $transactionIds = $payment->document->transactions->pluck('id');

        $this->assertSettlementStatus($this->findInvoice($sell->id), InvoicePaymentStatus::PAID);

        $this->paymentService->deletePayment($payment);

        $this->assertNull(Payment::withoutGlobalScopes()->find($payment->id));
        $this->assertNull(Document::withoutGlobalScopes()->find($documentId));
        $this->assertSame(0, Transaction::whereIn('id', $transactionIds)->count());
        $this->assertTrue($this->findInvoice($sell->id)->status->isApproved());
    }

    public function test_typed_delete_requires_confirmation_for_payments_and_documents(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $invoice = $this->approvedSell(1000, 2);
        $payment = $this->recordPayment($invoice, ['amount' => 500, 'subject_id' => $this->cashSubjectId()]);
        $invoiceDocumentId = $invoice->document_id;
        $paymentDocumentId = $payment->document_id;
        $url = route('invoices.destroy', ['sell', $invoice]);

        $this->delete($url)->assertSessionHas('warning');
        $this->assertModelExists($invoice);
        $this->assertModelExists($payment);
        $this->assertDatabaseHas('documents', ['id' => $invoiceDocumentId]);
        $this->assertDatabaseHas('documents', ['id' => $paymentDocumentId]);

        $this->delete($url, ['confirm' => true])
            ->assertRedirect(route('invoices.index', ['invoice_type' => 'sell']));
        $this->assertModelMissing($invoice);
        $this->assertModelMissing($payment);
        $this->assertDatabaseMissing('documents', ['id' => $invoiceDocumentId]);
        $this->assertDatabaseMissing('documents', ['id' => $paymentDocumentId]);
    }

    public function test_payments_are_deleted_when_their_invoice_is_deleted(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $payment = $this->recordPayment($sell, ['amount' => 500, 'subject_id' => $this->cashSubjectId()]);
        $this->assertNotNull(Payment::find($payment->id));

        Invoice::withoutGlobalScopes()->findOrFail($sell->id)->delete();

        $this->assertNull(Payment::find($payment->id));
    }

    public function test_payment_rejected_for_unapproved_invoice(): void
    {
        $product = $this->createProduct();
        $sell = $this->sell([$this->productItem($product, 1, 1000)], false, ++$this->nextInvoiceNumber)['invoice'];
        $invoice = $this->findInvoice($sell->id);

        $decision = $this->paymentService->createPayment($this->user, $invoice, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);

        $this->assertTrue($decision->hasErrors());
        $this->assertCount(0, $invoice->payments()->get());
    }

    public function test_record_payment_decision_reports_reasons(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $this->assertFalse($this->paymentService->validateInvoicePayment($sell)->hasErrors());

        $product = $this->createProduct();
        $draft = $this->findInvoice($this->sell([$this->productItem($product, 1, 1000)], false, ++$this->nextInvoiceNumber)['invoice']->id);
        $this->assertTrue($this->paymentService->validateInvoicePayment($draft)->hasErrors());

        $this->recordPayment($sell, ['amount' => 2000, 'subject_id' => $this->cashSubjectId()]);
        $this->assertTrue($this->paymentService->validateInvoicePayment($this->findInvoice($sell->id))->hasErrors());
    }

    public function test_bank_account_settlement_posts_to_its_subject_and_counts_as_paid(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $bankSubjectId = $this->bankAccountSubjectId();

        $payment = $this->recordPayment($sell, [
            'amount' => 2000,
            'subject_id' => $bankSubjectId,
        ]);

        $this->assertNotNull($payment->document_id);
        $bankTx = $payment->document->transactions->firstWhere('subject_id', $bankSubjectId);
        $this->assertNotNull($bankTx);
        $this->assertLessThan(0, $bankTx->value);

        $this->assertSettlementStatus($this->findInvoice($sell->id), InvoicePaymentStatus::PAID);
    }

    public function test_payments_are_exported_and_imported_with_the_fiscal_year(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $this->feeSubjectId();
        $this->recordPayment($sell, ['amount' => 800, 'bank_service_fee' => 2, 'subject_id' => $this->cashSubjectId()]);

        $sections = [
            FiscalYearSection::SUBJECTS->value,
            FiscalYearSection::CUSTOMERS->value,
            FiscalYearSection::PRODUCTS->value,
            FiscalYearSection::DOCUMENTS->value,
            FiscalYearSection::INVOICES->value,
        ];

        $exportData = FiscalYearService::exportData($this->fiscalYearId, $sections);
        $this->assertArrayHasKey('payments', $exportData);
        $this->assertCount(1, $exportData['payments']);
        foreach ($exportData['invoices'] as $index => $exportedInvoice) {
            if ($exportedInvoice['id'] === $sell->id) {
                $exportData['invoices'][$index]['status'] = 'partially_paid';
            }
        }

        $newFiscalYear = FiscalYearService::importData($exportData, [
            'company_id' => FiscalYear::findOrFail($this->fiscalYearId)->company_id,
            'year' => 1406,
        ]);

        $importedSell = Invoice::withoutGlobalScopes()->where('fiscal_year_id', $newFiscalYear->id)->where('invoice_type', InvoiceType::SELL)->first();
        $this->assertSame(InvoiceStatus::APPROVED, $importedSell->status);
        $importedPayments = Payment::where('invoice_id', $importedSell->id)->get();
        $this->assertCount(1, $importedPayments);

        $importedPayment = $importedPayments->first();
        $this->assertEqualsWithDelta(800, (float) $importedPayment->amount, 0.01);
        $this->assertNotNull($importedPayment->document_id);
        $this->assertSame('2.00', $importedPayment->bank_service_fee);
    }

    public function test_return_sell_payment_refunds_customer_with_reversed_signs(): void
    {
        $product = $this->createProduct();
        $this->buy([$this->productItem($product, 10, 500)], true, ++$this->nextInvoiceNumber);
        $sell = $this->sell([$this->productItem($product, 4, 1000)], true, ++$this->nextInvoiceNumber)['invoice'];
        $returnSell = $this->returnSell([$this->productItem($product, 2, 1000)], $sell->id, true, ++$this->nextInvoiceNumber)['invoice'];
        $returnSell = $this->findInvoice($returnSell->id);

        $payment = $this->recordPayment($returnSell, [
            'amount' => 2000,
            'subject_id' => $this->cashSubjectId(),
        ]);

        $values = $payment->document->transactions->pluck('value');
        $this->assertEqualsWithDelta(0, $values->sum(), 0.01);

        $customerSubjectId = $returnSell->customer->subject->id;
        $customerTx = $payment->document->transactions->firstWhere('subject_id', $customerSubjectId);
        $this->assertLessThan(0, $customerTx->value);

        $this->assertSettlementStatus($this->findInvoice($returnSell->id), InvoicePaymentStatus::PAID);
    }

    public function test_paid_buy_invoice_still_counts_for_cost_of_goods(): void
    {
        $product = $this->createProduct();
        $buy = $this->buy([$this->productItem($product, 10, 500)], true, ++$this->nextInvoiceNumber)['invoice'];

        $productService = app(ProductService::class);
        $this->assertEqualsWithDelta(500, $productService->lastApprovedBuyInvoiceItemCOG($this->findProduct($product->id)), 0.01);

        $this->recordPayment($this->findInvoice($buy->id), [
            'amount' => (float) $this->findInvoice($buy->id)->amount,
            'subject_id' => $this->cashSubjectId(),
        ]);
        $this->assertSettlementStatus($this->findInvoice($buy->id), InvoicePaymentStatus::PAID);

        $this->assertEqualsWithDelta(500, $productService->lastApprovedBuyInvoiceItemCOG($this->findProduct($product->id)), 0.01);
    }

    public function test_partial_then_remaining_payment_walks_to_paid_and_back(): void
    {
        $sell = $this->approvedSell(1000, 2);

        $first = $this->recordPayment($sell, ['amount' => 800, 'subject_id' => $this->cashSubjectId()]);
        $this->assertSettlementStatus($this->findInvoice($sell->id), InvoicePaymentStatus::PARTIALLY_PAID);

        $this->recordPayment($this->findInvoice($sell->id), ['amount' => 1200, 'subject_id' => $this->cashSubjectId()]);
        $this->assertSettlementStatus($this->findInvoice($sell->id), InvoicePaymentStatus::PAID);

        $this->paymentService->deletePayment($first);
        $this->assertSettlementStatus($this->findInvoice($sell->id), InvoicePaymentStatus::PARTIALLY_PAID);
    }

    public function test_removing_payment_document_keeps_payment_and_reverts_status(): void
    {
        $sell = $this->approvedSell(1000, 2);
        $payment = $this->recordPayment($sell, ['amount' => 2000, 'subject_id' => $this->cashSubjectId()]);
        $documentId = $payment->document_id;
        $this->assertSettlementStatus($this->findInvoice($sell->id), InvoicePaymentStatus::PAID);

        $this->paymentService->removePaymentDocument($payment);

        $this->assertNull(Document::withoutGlobalScopes()->find($documentId));
        $kept = Payment::find($payment->id);
        $this->assertNotNull($kept);
        $this->assertNull($kept->document_id);
        $this->assertNotNull($kept->settlement_subject_id);
        $this->assertTrue($this->findInvoice($sell->id)->status->isApproved());
    }

    public function test_recreating_payment_document_restores_paid_status(): void
    {
        $expenseSubjectId = $this->feeSubjectId();
        $sell = $this->approvedSell(1000, 2);
        $payment = $this->recordPayment($sell, ['amount' => 2000, 'bank_service_fee' => 2, 'subject_id' => $this->cashSubjectId()]);
        $this->paymentService->removePaymentDocument($payment);
        $this->assertTrue($this->findInvoice($sell->id)->status->isApproved());

        $this->paymentService->createPaymentDocument($this->user, $payment->fresh());

        $payment->refresh();
        $this->assertNotNull($payment->document_id);
        $this->assertNotNull($payment->document);
        $this->assertSame('2.00', $payment->bank_service_fee);
        $this->assertEquals(-2, $payment->document->transactions->where('subject_id', $expenseSubjectId)->sum('value'));
        $this->assertEqualsWithDelta(0, $payment->document->transactions->sum('value'), 0.01);
        $this->assertSettlementStatus($this->findInvoice($sell->id), InvoicePaymentStatus::PAID);
    }

    public function test_fee_is_separate_from_settlement_for_sell_invoice_with_cash(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::SELL, 'cash');
    }

    public function test_fee_is_separate_from_settlement_for_sell_invoice_with_bank(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::SELL, 'bank');
    }

    public function test_fee_is_separate_from_settlement_for_buy_invoice_with_cash(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::BUY, 'cash');
    }

    public function test_fee_is_separate_from_settlement_for_buy_invoice_with_bank(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::BUY, 'bank');
    }

    public function test_fee_is_separate_from_settlement_for_return_sell_invoice_with_cash(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::RETURN_SELL, 'cash');
    }

    public function test_fee_is_separate_from_settlement_for_return_sell_invoice_with_bank(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::RETURN_SELL, 'bank');
    }

    public function test_fee_is_separate_from_settlement_for_return_buy_invoice_with_cash(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::RETURN_BUY, 'cash');
    }

    public function test_fee_is_separate_from_settlement_for_return_buy_invoice_with_bank(): void
    {
        $this->assertFeeIsSeparateFromSettlement(InvoiceType::RETURN_BUY, 'bank');
    }

    private function assertFeeIsSeparateFromSettlement(InvoiceType $type, string $method): void
    {
        $expenseSubjectId = $this->feeSubjectId();
        $settlementSubjectId = $method === 'cash' ? $this->cashSubjectId() : $this->bankAccountSubjectId();
        $invoice = Invoice::create([
            'number' => ++$this->nextInvoiceNumber, 'date' => now()->toDateString(),
            'creator_id' => $this->user->id, 'customer_id' => $this->customer->id,
            'amount' => 100, 'subtraction' => 0, 'vat' => 0,
            'invoice_type' => $type, 'status' => InvoiceStatus::APPROVED,
        ]);
        $payment = $this->recordPayment($invoice, [
            'amount' => 100, 'bank_service_fee' => 2, 'subject_id' => $settlementSubjectId,
        ]);

        $this->assertSame('2.00', $payment->bank_service_fee);
        $this->assertSame('100.00', $payment->amount);
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::PAID);
        $this->assertEquals(100, $this->paymentService->paidAmount($invoice));
        $transactions = $payment->document->transactions;
        $this->assertEqualsWithDelta(0, $transactions->sum('value'), 0.001);
        $this->assertEquals(-2, $transactions->where('subject_id', $expenseSubjectId)->sum('value'));
        $customerCredit = in_array($type, [InvoiceType::SELL, InvoiceType::RETURN_BUY]) ? 100 : -100;
        $this->assertEquals($customerCredit, $transactions->where('subject_id', $invoice->customer->subject_id)->sum('value'));
        $this->assertEquals(-$customerCredit + 2, $transactions->where('subject_id', $settlementSubjectId)->sum('value'));
    }

    public function test_fee_is_separate_from_invoice_payments_including_overpayment(): void
    {
        $expenseSubjectId = $this->feeSubjectId();
        $invoice = $this->approvedSell(100, 1);
        $data = ['subject_id' => $this->cashSubjectId(), 'amount' => 40, 'bank_service_fee' => 2];
        $this->recordPayment($invoice, $data);
        $this->assertEquals(60, $this->paymentService->remainingAmount($invoice));
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::PARTIALLY_PAID);

        $payment = $this->recordPayment($invoice->fresh(), [...$data, 'amount' => 61]);
        $transactions = $payment->document->transactions;
        $this->assertEquals(-2, $transactions->where('subject_id', $expenseSubjectId)->sum('value'));
        $this->assertEquals(0, $transactions->sum('value'));
        $this->assertEquals(101, $this->paymentService->paidAmount($invoice));
        $this->assertEquals(0, $this->paymentService->remainingAmount($invoice));
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::OVERPAID);
    }

    public function test_negative_fee_is_rejected_by_the_service_without_posting(): void
    {
        $invoice = $this->approvedSell(100, 1);
        $before = Document::count();
        $decision = $this->paymentService->createPayment($this->user, $invoice, [
            'subject_id' => $this->cashSubjectId(), 'amount' => 100, 'bank_service_fee' => -2,
        ]);
        $this->assertTrue($decision->hasErrors());
        $this->assertSame($before, Document::count());
        $this->assertSame(0, $invoice->payments()->count());
    }

    public function test_http_normalizes_blank_fee(): void
    {
        $this->assertHttpNormalizesFee('', '0.00');
    }

    public function test_http_normalizes_zero_fee(): void
    {
        $this->assertHttpNormalizesFee('0', '0.00');
    }

    public function test_http_normalizes_persian_fee(): void
    {
        $this->assertHttpNormalizesFee('۲', '2.00');
    }

    public function test_http_normalizes_persian_decimal_fee(): void
    {
        $this->assertHttpNormalizesFee('۲٫۵۰', '2.50');
    }

    private function assertHttpNormalizesFee(string $fee, string $expected): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $this->feeSubjectId();
        $invoice = $this->approvedSell(100, 1);
        $this->post(route('payments.store', $invoice), [
            'subject_id' => $this->cashSubjectId(), 'amount' => '۱۰۰', 'bank_service_fee' => $fee,
        ])->assertSessionHasNoErrors()->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]));
        $payment = $invoice->payments()->firstOrFail();
        $this->assertFalse($this->paymentService->approvePayment($this->user, $payment)->hasErrors());
        $payment->refresh();
        $this->assertSame($expected, $payment->bank_service_fee);
        $this->assertCount($expected === '0.00' ? 2 : 4, $payment->document->transactions);
    }

    public function test_http_rejects_negative_fee(): void
    {
        $this->assertHttpRejectsInvalidFee('-۲');
    }

    public function test_http_rejects_text_fee(): void
    {
        $this->assertHttpRejectsInvalidFee('invalid');
    }

    public function test_http_rejects_array_fee(): void
    {
        $this->assertHttpRejectsInvalidFee(['2']);
    }

    private function assertHttpRejectsInvalidFee(mixed $fee): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $invoice = $this->approvedSell(100, 1);
        $this->post(route('payments.store', $invoice), [
            'subject_id' => $this->cashSubjectId(), 'amount' => 100, 'bank_service_fee' => $fee,
        ])->assertSessionHasErrors('bank_service_fee');
        $this->assertSame(0, $invoice->payments()->count());
    }

    public function test_positive_fee_requires_an_expense_subject_in_the_active_fiscal_year(): void
    {
        $invoice = $this->approvedSell(100, 1);
        $expenseSubjectId = $this->feeSubjectId();
        $otherYear = FiscalYear::factory()->create([
            'company_id' => FiscalYear::findOrFail($this->fiscalYearId)->company_id,
            'year' => 1406,
        ]);
        Subject::withoutGlobalScopes()->whereKey($expenseSubjectId)->update(['fiscal_year_id' => $otherYear->id]);
        // A cached setting from another year must never bypass fiscal-year scoping.
        config(['amir.bank_service_fee' => $expenseSubjectId]);
        $decision = $this->paymentService->createPayment($this->user, $invoice, [
            'subject_id' => $this->cashSubjectId(), 'amount' => 100, 'bank_service_fee' => 2,
        ]);
        $this->assertTrue($decision->hasErrors());
        $this->assertSame(0, $invoice->payments()->count());

        Config::where('key', 'bank_service_fee')->delete();
        $decision = $this->paymentService->createPayment($this->user, $invoice, [
            'subject_id' => $this->cashSubjectId(), 'amount' => 100, 'bank_service_fee' => 2,
        ]);
        $this->assertTrue($decision->hasErrors());
    }

    public function test_fee_uses_the_current_year_setting_even_when_cached_setting_is_from_another_year(): void
    {
        $expenseSubjectId = $this->feeSubjectId();
        $otherYear = FiscalYear::factory()->create([
            'company_id' => FiscalYear::findOrFail($this->fiscalYearId)->company_id,
            'year' => 1406,
        ]);
        $otherSubject = Subject::factory()->create(['fiscal_year_id' => $otherYear->id, 'parent_id' => null]);
        Config::create([
            'fiscal_year_id' => $otherYear->id, 'key' => 'bank_service_fee', 'value' => (string) $otherSubject->id,
            'desc' => 'Other year fee', 'type' => 3, 'category' => 1,
        ]);
        config(['amir.bank_service_fee' => $otherSubject->id]);
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, [
            'amount' => 100, 'bank_service_fee' => 2, 'subject_id' => $this->cashSubjectId(),
        ]);
        $this->assertEquals(-2, $payment->document->transactions->where('subject_id', $expenseSubjectId)->sum('value'));
        $this->assertCount(0, $payment->document->transactions->where('subject_id', $otherSubject->id));
    }

    public function test_invoice_page_renders_fee_input_and_recorded_fee(): void
    {
        $this->user->givePermissionTo([
            Permission::findOrCreate('invoices.show'), Permission::findOrCreate('payments.store'), Permission::findOrCreate('customers.show'),
        ]);
        $this->feeSubjectId();
        $invoice = $this->approvedSell(100, 1);
        $this->recordPayment($invoice, [
            'amount' => 40, 'bank_service_fee' => 2, 'subject_id' => $this->cashSubjectId(),
        ]);
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertSee(__('Bank service fee'))
            ->assertSee('name="bank_service_fee"', false)
            ->assertSee('id="invoice_payment_fee"', false)
            ->assertSee('dark:text-white', false)
            ->assertSee('dark:text-slate-200', false)
            ->assertSee('dark:text-slate-100', false)
            ->assertSee('href="'.route('customers.show', $invoice->customer).'"', false);
    }

    public function test_recreating_fee_payment_document_rejects_overpayment_after_a_new_payment(): void
    {
        $this->feeSubjectId();
        $invoice = $this->approvedSell(100, 1);
        $data = ['amount' => 100, 'bank_service_fee' => 2, 'subject_id' => $this->cashSubjectId()];
        $original = $this->recordPayment($invoice, $data);
        $this->paymentService->removePaymentDocument($original);
        $this->recordPayment($invoice->fresh(), $data);

        $decision = $this->paymentService->createPaymentDocument($this->user, $original->fresh());
        $this->assertTrue($decision->hasErrors());
        $this->assertNull($original->fresh()->document_id);
        $this->assertEquals(100, $this->paymentService->paidAmount($invoice));
    }

    public function test_edit_payment_syncs_existing_document_and_invoice_status(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $expense = $this->feeSubjectId();
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, [
            'amount' => 100, 'bank_service_fee' => 2, 'subject_id' => $this->cashSubjectId(),
        ]);
        $document = $payment->document;
        $bank = $this->bankAccountSubjectId();
        $before = Document::count();
        $this->user->givePermissionTo(Permission::findOrCreate('payments.update'));

        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertSee('<button type="button" x-data="{}" class="btn btn-xs btn-outline" data-payment-id="'.$payment->id.'"', false)
            ->assertSee('data-payment-id="'.$payment->id.'"', false)
            ->assertSee('id="payment_modal"', false)
            ->assertSee('name="bank_service_fee"', false)
            ->assertSee('name="subject_id"', false);
        $this->put(route('payments.update', [$invoice, $payment]), [
            'amount' => '۶۰', 'bank_service_fee' => '۳٫۵۰', 'subject_id' => $bank,
            'date' => '1405/07/01', 'description' => 'اصلاح پرداخت', 'reference_number' => 'new-ref',
        ])->assertSessionHasNoErrors()->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]));

        $payment->refresh();
        $this->assertSame($document->id, $payment->document_id);
        $this->assertSame($before, Document::count());
        $this->assertSame('60.00', $payment->amount);
        $this->assertSame('3.50', $payment->bank_service_fee);
        $this->assertSame($bank, $payment->settlement_subject_id);
        $this->assertSame('اصلاح پرداخت', $payment->description);
        $this->assertSame('new-ref', $payment->reference_number);
        $document->refresh();
        $this->assertSame($payment->date->toDateString(), $document->date->toDateString());
        $this->assertSame($payment->id, $document->documentable_id);
        $this->assertSame($payment->getMorphClass(), $document->documentable_type);
        $this->assertNotNull($document->approved_at);
        $transactions = $document->transactions;
        $this->assertCount(4, $transactions);
        $this->assertEquals(0, $transactions->sum('value'));
        $this->assertEquals(-3.5, $transactions->where('subject_id', $expense)->sum('value'));
        $this->assertEquals(-56.5, $transactions->where('subject_id', $bank)->sum('value'));
        $this->assertCount(0, $transactions->where('subject_id', $this->cashSubjectId()));
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::PARTIALLY_PAID);

        $this->paymentService->updatePayment($this->user, $payment, [
            'amount' => 100, 'bank_service_fee' => 0, 'subject_id' => $bank,
        ]);
        $this->assertCount(2, $document->fresh()->transactions);
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::PAID);
    }

    public function test_edit_adds_fee_rows_and_preserves_document_number(): void
    {
        $expense = $this->feeSubjectId();
        foreach ([InvoiceType::BUY, InvoiceType::SELL, InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL] as $type) {
            $invoice = Invoice::create([
                'number' => ++$this->nextInvoiceNumber, 'date' => now()->toDateString(),
                'creator_id' => $this->user->id, 'customer_id' => $this->customer->id,
                'amount' => 100, 'subtraction' => 0, 'vat' => 0,
                'invoice_type' => $type, 'status' => InvoiceStatus::APPROVED,
            ]);
            $payment = $this->recordPayment($invoice, ['amount' => 50, 'subject_id' => $this->cashSubjectId()]);
            $number = $payment->document->number;
            $this->assertFalse($this->paymentService->updatePayment($this->user, $payment, [
                'amount' => 75, 'bank_service_fee' => 5, 'subject_id' => $this->cashSubjectId(),
            ])->hasErrors());
            $transactions = $payment->fresh()->document->transactions;
            $sign = in_array($type, [InvoiceType::SELL, InvoiceType::RETURN_BUY]) ? 1 : -1;
            $this->assertEquals($sign * 75, $transactions->where('subject_id', $invoice->customer->subject_id)->sum('value'));
            $this->assertEquals(-5, $transactions->where('subject_id', $expense)->sum('value'));
            $this->assertEquals(0, $transactions->sum('value'));
            $this->assertEquals($number, $payment->fresh()->document->number);
        }
    }

    public function test_edit_payment_can_exceed_remaining_balance(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $invoice = $this->approvedSell(100, 1);
        $subjectId = $this->cashSubjectId();
        $payment = $this->recordPayment($invoice, ['amount' => 40, 'subject_id' => $subjectId]);
        $documentId = $payment->document_id;
        $this->recordPayment($invoice->fresh(), ['amount' => 60, 'subject_id' => $subjectId]);

        $this->put(route('payments.update', [$invoice, $payment]), [
            'amount' => 41, 'subject_id' => $subjectId,
        ])->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]));

        $payment->refresh();
        $this->assertSame('41.00', $payment->amount);
        $this->assertSame($documentId, $payment->document_id);
        $this->assertEquals(-41, $payment->document->transactions->where('subject_id', $subjectId)->sum('value'));
        $this->assertEquals(0, $payment->document->transactions->sum('value'));
        $this->assertEquals(101, $this->paymentService->paidAmount($invoice));
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::OVERPAID);
    }

    public function test_edit_rejects_invalid_subject_or_fee_without_changing_records(): void
    {
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, ['amount' => 40, 'subject_id' => $this->cashSubjectId()]);
        $this->recordPayment($invoice->fresh(), ['amount' => 60, 'subject_id' => $this->cashSubjectId()]);
        $before = $payment->document->transactions->toArray();
        $otherYear = FiscalYear::factory()->create(['year' => 1406]);
        $otherSubject = Subject::factory()->create(['fiscal_year_id' => $otherYear->id]);
        foreach ([
            ['subject_id' => $otherSubject->id],
            ['bank_service_fee' => -1],
            ['bank_service_fee' => 2], // No expense account configured.
        ] as $invalid) {
            $decision = $this->paymentService->updatePayment($this->user, $payment, array_replace([
                'amount' => 40, 'subject_id' => $this->cashSubjectId(), 'bank_service_fee' => 0,
            ], $invalid));
            $this->assertTrue($decision->hasErrors());
            $this->assertSame('40.00', $payment->fresh()->amount);
            $this->assertSame($before, $payment->fresh()->document->transactions->toArray());
        }
    }

    public function test_edit_without_document_keeps_payment_unposted(): void
    {
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);
        $this->paymentService->removePaymentDocument($payment);
        $this->assertFalse($this->paymentService->updatePayment($this->user, $payment, [
            'amount' => 60, 'subject_id' => $this->cashSubjectId(),
        ])->hasErrors());
        $this->assertNull($payment->fresh()->document_id);
        $this->assertEquals(0, $this->paymentService->paidAmount($invoice));
        $this->assertTrue($invoice->fresh()->status->isApproved());
    }

    public function test_edit_routes_reject_payment_from_another_invoice(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $invoice = $this->approvedSell(100, 1);
        $other = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($other, ['amount' => 40, 'subject_id' => $this->cashSubjectId()]);
        $this->user->givePermissionTo(Permission::findOrCreate('payments.update'));
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertDontSee('data-payment-id="'.$payment->id.'"', false);
        $this->put(route('payments.update', [$invoice, $payment]), [
            'amount' => 10, 'subject_id' => $this->cashSubjectId(),
        ])->assertNotFound();
        $this->assertSame('40.00', $payment->fresh()->amount);
    }

    public function test_payment_edit_requires_its_own_permissions(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('invoices.show'));
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertDontSee('data-payment-id="'.$payment->id.'"', false);
        $data = ['amount' => 60, 'subject_id' => $this->cashSubjectId()];
        $this->put(route('payments.update', [$invoice, $payment]), $data)->assertForbidden();
        $this->user->givePermissionTo(Permission::findOrCreate('payments.update'));
        $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk()
            ->assertSee('data-payment-id="'.$payment->id.'"', false);
        $this->put(route('payments.update', [$invoice, $payment]), $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]));
        $this->assertSame('60.00', $payment->fresh()->amount);
    }

    public function test_payment_edit_is_rejected_for_a_closed_fiscal_year(): void
    {
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);
        FiscalYear::findOrFail($this->fiscalYearId)->update(['closed_at' => now()]);
        try {
            $this->paymentService->updatePayment($this->user, $payment, ['amount' => 60, 'subject_id' => $this->cashSubjectId()]);
            $this->fail('Expected closed fiscal year rejection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('fiscal_year', $exception->errors());
        }
        $this->assertSame('100.00', $payment->fresh()->amount);
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::PAID);
    }

    public function test_closed_invoice_disables_payment_editing_and_displays_one_closure_banner(): void
    {
        $this->withoutMiddleware(CheckPermission::class);
        $this->user->givePermissionTo(Permission::findOrCreate('payments.update'));
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);
        FiscalYear::findOrFail($this->fiscalYearId)->update(['closed_at' => now()]);

        $response = $this->get(route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $edit = $xpath->query('//button[@data-payment-id="'.$payment->id.'"]')->item(0);
        $this->assertNotNull($edit);
        $this->assertTrue($edit->hasAttribute('disabled'));
        $this->assertSame(__('This fiscal year is already closed.'), $edit->getAttribute('title'));
        $submit = $xpath->query('//dialog[@id="payment_modal"]//button[@type="submit"]')->item(0);
        $this->assertTrue($submit->hasAttribute('disabled'));
        $this->assertSame(1, substr_count($response->getContent(), __('Invoice and settlement operations are read-only.')));
        $response->assertSee('if (initial.closed || !initial.restore) return;', false)
            ->assertSee('if (initial.closed) return;', false);
    }

    public function test_edit_payment_rolls_back_when_document_update_fails(): void
    {
        $invoice = $this->approvedSell(100, 1);
        $payment = $this->recordPayment($invoice, ['amount' => 100, 'subject_id' => $this->cashSubjectId()]);
        $transactions = $payment->document->transactions->toArray();
        $activityLog = $this->mock(ActivityLogService::class);
        $activityLog->shouldReceive('recordModelEvent')->andReturnNull();
        $activityLog->shouldReceive('deleteModels')->once()->andThrow(new \RuntimeException('Posting failed'));
        try {
            $this->paymentService->updatePayment($this->user, $payment, ['amount' => 60, 'subject_id' => $this->cashSubjectId()]);
            $this->fail('Expected posting failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Posting failed', $exception->getMessage());
        }
        $this->assertSame('100.00', $payment->fresh()->amount);
        $this->assertSame($transactions, $payment->fresh()->document->transactions->toArray());
        $this->assertSettlementStatus($invoice->fresh(), InvoicePaymentStatus::PAID);
    }

    public function test_payment_wildcard_grants_editing_through_a_role_or_direct_assignment(): void
    {
        Permission::query()->where('name', 'payments.update')->where('guard_name', 'web')->first()?->delete();
        $wildcard = Permission::findOrCreate('payments.*', 'web');
        $role = Role::create(['name' => 'Payment recorder', 'guard_name' => 'web']);
        $role->givePermissionTo($wildcard);
        $this->user->assignRole($role);

        $this->assertDatabaseMissing('permissions', ['name' => 'payments.update']);
        $this->assertTrue($this->user->fresh()->can('payments.update'));
        $this->assertFalse($this->user->fresh()->can('roles.update'));

        $unprivileged = User::factory()->create();
        $this->assertFalse($unprivileged->can('payments.update'));

        $directUser = User::factory()->create();
        $directUser->givePermissionTo($wildcard);
        $this->assertTrue($directUser->can('payments.update'));
    }

    private function assertSettlementStatus(Invoice $invoice, InvoicePaymentStatus $status): void
    {
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->status);
        $this->assertSame($status, $this->paymentService->settlementStatus($invoice));
    }
}
