<?php

namespace Tests\Feature;

use App\Enums\InvoicePaymentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Config;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subject;
use App\Models\User;
use App\Services\ApiTokenAbilityService;
use App\Services\PaymentService;
use App\Services\SubjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class McpInvoicePaymentTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year;

    private User $user;

    private Customer $customer;

    private Subject $settlement;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->year = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $this->year->id]);

        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->year);
        foreach (['api.access', 'invoices.show', 'payments.store'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->token = $this->user->createToken('Payments', ['invoices.show', 'payments.store'])->plainTextToken;

        $parent = Subject::factory()->create(['is_permanent' => true]);
        $this->settlement = Subject::factory()->withParent($parent)->create();
        $bank = Bank::create(['name' => 'بانک نمونه', 'fiscal_year_id' => $this->year->id]);
        BankAccount::factory()->withBank($bank)->create(['subject_id' => $this->settlement->id]);
        $customerSubject = Subject::factory()->withParent($parent)->create();
        $this->customer = Customer::factory()->create(['subject_id' => $customerSubject->id]);
    }

    public function test_mcp_posts_partial_and_full_payments_and_get_invoice_shows_their_documents(): void
    {
        $invoice = $this->invoice();
        $feeSubject = Subject::factory()->withParent($this->settlement->parent)->create();
        Config::create([
            'key' => 'bank_service_fee', 'value' => (string) $feeSubject->id,
            'desc' => 'کارمزد بانک', 'type' => 3, 'category' => 1, 'fiscal_year_id' => $this->year->id,
        ]);

        $partial = $this->payload($this->callTool('create_invoice_payment', [
            ...$this->paymentArguments($invoice),
            'amount' => 40.25,
            'bank_service_fee' => 2.50,
            'description' => 'دریافت از مشتری',
            'reference_number' => 'bank-42',
        ]));
        $this->assertSame('approved', $partial['status']);
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);

        $payment = $invoice->payments()->sole();
        $this->assertNull($payment->document_id);
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $payment)->hasErrors());
        $payment->refresh();
        $this->assertNotNull($payment->document->approved_at);
        $this->assertSame($this->user->id, $payment->creator_id);
        $this->assertTrue($payment->document->documentable->is($payment));
        $this->assertStringContainsString(localizeNumber($invoice->number), $payment->document->title);
        $this->assertCount(4, $payment->document->transactions);
        $this->assertEqualsWithDelta(0, $payment->document->transactions->sum('value'), 0.001);
        $this->assertEqualsWithDelta(-2.50, $payment->document->transactions->firstWhere('subject_id', $feeSubject->id)->value, 0.001);
        $this->assertEqualsWithDelta(-37.75, SubjectService::sumSubject($this->settlement->id, approvedOnly: true), 0.001);

        $invoiceLookup = ['fiscal_year_id' => $this->year->id, 'invoice_id' => $invoice->id];
        $detail = $this->payload($this->callTool('get_invoice', $invoiceLookup));
        $this->assertCount(1, $detail['invoice']['payments']);
        $this->assertSame($payment->document_id, $detail['invoice']['payments'][0]['document_id']);

        $full = $this->payload($this->callTool('create_invoice_payment', [
            ...$this->paymentArguments($invoice),
            'amount' => 59.75,
        ]));
        $this->assertSame('approved', $full['status']);
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $invoice->payments()->latest('id')->firstOrFail())->hasErrors());
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame(InvoicePaymentStatus::PAID, app(PaymentService::class)->settlementStatus($invoice));
        $this->callTool('create_invoice_payment', $this->paymentArguments($invoice))->assertOk()
            ->assertJsonPath('result.isError', true);

        $detail = $this->payload($this->callTool('get_invoice', $invoiceLookup));
        $payments = $detail['invoice']['payments'];
        $this->assertCount(2, $payments);
        $this->assertSame([
            'id' => $payment->id,
            'amount' => '40.25',
            'bank_service_fee' => '2.50',
            'subject_id' => $this->settlement->id,
            'subject_name' => $this->settlement->name,
            'date' => '2026-05-01',
            'description' => 'دریافت از مشتری',
            'reference_number' => 'bank-42',
            'document_id' => $payment->document_id,
            'document_number' => $payment->document->number,
        ], $payments[0]);
        $this->assertSame('0.00', $payments[1]['bank_service_fee']);

        $payment->update(['settlement_subject_id' => null]);
        $legacy = $this->payload($this->callTool('get_invoice', $invoiceLookup));
        $this->assertSame($this->settlement->id, $legacy['invoice']['payments'][0]['subject_id']);
    }

    public function test_mcp_reuses_payment_errors_and_rejects_out_of_scope_records(): void
    {
        $draft = $this->invoice(InvoiceStatus::PRE_INVOICE);
        $this->callTool('create_invoice_payment', $this->paymentArguments($draft))->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', __('The invoice must be approved before recording a payment.'));

        $otherYear = FiscalYear::factory()->create(['year' => 1404]);
        $this->user->fiscalYears()->attach($otherYear);
        config(['active-fiscal-year-id' => $otherYear->id]);
        $otherInvoice = $this->invoice();
        $foreignParent = Subject::factory()->create(['is_permanent' => true]);
        $foreignAccount = Subject::factory()->withParent($foreignParent)->create();
        config(['active-fiscal-year-id' => $this->year->id]);

        $this->callTool('create_invoice_payment', $this->paymentArguments($otherInvoice))->assertOk()
            ->assertJsonPath('result.content.0.text', __('Invoice not found in the selected fiscal year.'));

        $approved = $this->invoice();
        $this->callTool('create_invoice_payment', [
            ...$this->paymentArguments($approved), 'subject_id' => $foreignAccount->id,
        ])->assertOk()->assertJsonPath('result.content.0.text', __('The selected settlement account is invalid.'));

        $this->callTool('create_invoice_payment', [
            ...$this->paymentArguments($approved), 'bank_service_fee' => 2,
        ])->assertOk()->assertJsonPath('result.content.0.text', __('Configure a bank service fee expense account for the active fiscal year.'));

        $this->year->update(['closed_at' => now()]);
        $this->callTool('create_invoice_payment', $this->paymentArguments($approved))->assertOk()
            ->assertJsonPath('result.isError', true);

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_mcp_rejects_a_customer_receivables_account_without_posting_a_payment(): void
    {
        $invoice = $this->invoice();

        $this->callTool('create_invoice_payment', [
            ...$this->paymentArguments($invoice), 'subject_id' => $this->customer->subject_id,
        ])->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', __('The selected settlement account is invalid.'));

        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_mcp_accepts_configured_cash_and_bank_subjects_without_bank_account_records(): void
    {
        foreach (['cash_book' => 'صندوق', 'bank' => 'بانک'] as $key => $name) {
            $parent = Subject::factory()->create(['is_permanent' => true, 'name' => $name]);
            Config::create([
                'key' => $key, 'value' => (string) $parent->id,
                'desc' => $name, 'type' => 3, 'category' => 1, 'fiscal_year_id' => $this->year->id,
            ]);
            $settlement = Subject::factory()->withParent($parent)->create();
            $invoice = $this->invoice();

            $payment = $this->payload($this->callTool('create_invoice_payment', [
                ...$this->paymentArguments($invoice), 'subject_id' => $settlement->id,
            ]));

            $this->assertSame('approved', $payment['status']);
            $this->assertSame($settlement->id, $invoice->payments()->sole()->settlement_subject_id);
        }
    }

    public function test_mcp_payment_requires_the_web_permission_and_token_ability(): void
    {
        $invoice = $this->invoice();
        $readToken = $this->user->createToken('Read only', ['invoices.show'])->plainTextToken;
        $this->callTool('create_invoice_payment', $this->paymentArguments($invoice), $readToken)->assertBadRequest();

        $this->user->revokePermissionTo('payments.store');
        $this->callTool('create_invoice_payment', $this->paymentArguments($invoice))->assertBadRequest();

        $this->user->givePermissionTo(Permission::findOrCreate('payments.*', 'web'));
        $this->assertContains('payments.store', app(ApiTokenAbilityService::class)->grantableAbilities($this->user));
        $tools = $this->withToken($this->token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ])->assertOk()->json('result.tools');
        $tool = collect($tools)->firstWhere('name', 'create_invoice_payment');
        $this->assertFalse($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['idempotentHint']);
        $this->assertStringContainsString('invoices.show', $tool['description']);

        $this->payload($this->callTool('create_invoice_payment', $this->paymentArguments($invoice)));
        $this->assertSame(1, Payment::count());
    }

    private function invoice(InvoiceStatus $status = InvoiceStatus::APPROVED): Invoice
    {
        return Invoice::create([
            'customer_id' => $this->customer->id,
            'creator_id' => $this->user->id,
            'invoice_type' => InvoiceType::SELL,
            'status' => $status,
            'number' => 314 + Invoice::withoutGlobalScopes()->count(),
            'date' => '2026-05-01',
            'amount' => 100,
            'vat' => 0,
            'subtraction' => 0,
        ]);
    }

    private function paymentArguments(Invoice $invoice): array
    {
        return [
            'fiscal_year_id' => $this->year->id,
            'invoice_id' => $invoice->id,
            'subject_id' => $this->settlement->id,
            'amount' => 100,
            'date' => '2026-05-01',
        ];
    }

    private function callTool(string $tool, array $arguments, ?string $token = null): TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withToken($token ?? $this->token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);
    }

    private function payload(TestResponse $response): array
    {
        return json_decode($response->assertOk()->assertJsonPath('result.isError', false)
            ->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }
}
