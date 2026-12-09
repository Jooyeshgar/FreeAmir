<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\ContextResolver;
use App\Models\BankAccount;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Subject;
use App\Services\FiscalYearMutationGuard;
use App\Services\PaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent(false)]
class CreateInvoicePaymentTool extends AccountingTool
{
    protected string $name = 'create_invoice_payment';

    protected string $description = 'Record a cash or bank payment for an eligible invoice in the selected authorized open fiscal year. The payment awaits approval before it posts an accounting document or contributes to the paid amount. Only call when the user explicitly asks to record a payment. Retrying can record a duplicate payment. Before retrying, verify the invoice payments with get_invoice, which requires invoices.show. Grant both invoices.payments.store and invoices.show when creating a restricted payment token.';

    protected bool $readOnlyHint = false;

    public function shouldRegister(): bool
    {
        $context = ContextResolver::authContext();
        $permission = 'invoices.payments.store';

        return $context?->userCan('api.access')
            && ($context->userCan($permission) || $context->userCan('invoices.payments.*'))
            && collect($context->abilities)->contains(fn (string $ability) => Str::is($ability, $permission));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized open fiscal year ID.')->required(),
            'invoice_id' => $schema->integer()->min(1)->required(),
            'amount' => $schema->number()->min(0.01)->description('Amount in the company currency, with up to two decimal places.')->required(),
            'bank_service_fee' => $schema->number()->min(0)->max(99999999.99)->description('Bank service fee in the company currency. Defaults to zero.'),
            'subject_id' => $schema->integer()->min(1)->description('Bank account or cash box subject ID in the selected fiscal year.')->required(),
            'date' => $schema->string()->description('Gregorian payment date in YYYY-MM-DD format. Defaults to today.'),
            'description' => $schema->string()->max(1000),
            'reference_number' => $schema->string()->max(20),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'invoice_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'lt:10000000000000000'],
            'bank_service_fee' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'subject_id' => ['required', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference_number' => ['nullable', 'string', 'max:20'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        return DB::transaction(function () use ($arguments, $fiscalYear): Response {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);

            $invoice = Invoice::query()->where('fiscal_year_id', $fiscalYear->id)->lockForUpdate()->find($arguments['invoice_id']);

            if (! $invoice) {
                return $this->error(__('Invoice not found in the selected fiscal year.'));
            }

            $eligibleSettlement = Subject::query()
                ->whereKey($arguments['subject_id'])
                ->whereNotNull('parent_id')
                ->where(fn ($query) => $query
                    ->whereIn('parent_id', [config('amir.bank'), config('amir.cash_book')])
                    ->orWhereIn('id', BankAccount::query()->select('subject_id')))
                ->exists();

            if (! $eligibleSettlement) {
                return $this->error(__('The selected settlement account is invalid.'));
            }

            $decision = app(PaymentService::class)->createPayment(ContextResolver::authContext()->user, $invoice, $arguments);
            if ($decision->hasErrors()) {
                return $this->error($decision->messages->pluck('text')->implode("\n"));
            }

            return $this->success([
                'invoice_id' => $invoice->id,
                'fiscal_year_id' => $fiscalYear->id,
                'status' => $invoice->status->valueName(),
                'message' => __('Payment recorded successfully; it is awaiting approval.'),
            ]);
        });
    }
}
