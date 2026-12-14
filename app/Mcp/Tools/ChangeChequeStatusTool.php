<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\ContextResolver;
use App\Models\BankAccount;
use App\Models\Cheque;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\ChequeService;
use App\Services\FiscalYearMutationGuard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent(false)]
class ChangeChequeStatusTool extends AccountingTool
{
    private const ACTIONS = ['deposit', 'clear', 'endorse', 'bounce', 'return', 'cancel', 'execute', 'fee'];

    protected string $name = 'change_cheque_status';

    protected string $description = 'Transition the lifecycle status of an existing cheque or record a bank service fee in the selected authorized open fiscal year. Valid actions: deposit (requires bank_account_id), clear (uses cheque bank_account_id or fallback bank_account_id), endorse (requires either subject_id or customer_id), bounce, return, cancel, execute (converts guarantee cheque to settlement), and fee (requires bank_service_fee > 0). Any linked accounting document is created as an unapproved draft (document_approved = false) and never auto-approved. Monetary values use the selected fiscal year company currency. Not idempotent: if a call fails with an uncertain error, check list_cheques or get_cheque before retrying.';

    protected array $permissionGroups = [['cheques.transition']];

    protected bool $readOnlyHint = false;

    protected function unexpectedErrorMessage(): string
    {
        return __('Failed to update cheque status. Please try again or contact support.');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized open fiscal year ID.')->required(),
            'cheque_id' => $schema->integer()->min(1)->description('Cheque ID in the selected fiscal year (from list_cheques).')->required(),
            'action' => $schema->string()->enum(self::ACTIONS)->description('Lifecycle action to perform: deposit, clear, endorse, bounce, return, cancel, execute, or fee.')->required(),
            'date' => $schema->string()->description('Optional Gregorian transition date in YYYY-MM-DD format (defaults to today).'),
            'bank_account_id' => $schema->integer()->min(1)->description('Bank account ID in the selected fiscal year (required for deposit; optional fallback for clear when the cheque has no bank account).'),
            'subject_id' => $schema->integer()->min(1)->description('Destination accounting subject ID in the selected fiscal year (for endorse; provide either subject_id or customer_id).'),
            'customer_id' => $schema->integer()->min(1)->description('Destination customer ID in the selected fiscal year (for endorse; provide either subject_id or customer_id).'),
            'bank_service_fee' => $schema->number()->min(0)->description('Optional bank service fee in the selected fiscal year company currency (required > 0 for fee, default: 0).'),
            'description' => $schema->string()->max(1000)->description('Optional description or memo.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'cheque_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'string', 'in:'.implode(',', self::ACTIONS)],
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'subject_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'bank_service_fee' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2', 'lt:1000000000000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        return DB::transaction(function () use ($arguments, $fiscalYear): Response {
            $lockedYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($lockedYear);

            return $this->transitionCheque($arguments, $lockedYear);
        });
    }

    private function transitionCheque(array $arguments, FiscalYear $fiscalYear): Response
    {
        $description = isset($arguments['description']) ? trim((string) $arguments['description']) : null;
        $description = $description === '' ? null : $description;

        $cheque = Cheque::query()
            ->where('fiscal_year_id', $fiscalYear->id)
            ->find((int) $arguments['cheque_id']);

        if (! $cheque) {
            return $this->error(__('Cheque not found in the selected fiscal year.'));
        }

        if (filled($arguments['bank_account_id'] ?? null)
            && ! BankAccount::query()->where('fiscal_year_id', $fiscalYear->id)->whereKey((int) $arguments['bank_account_id'])->exists()) {
            throw ValidationException::withMessages([
                'bank_account_id' => __('validation.exists', ['attribute' => __('Bank account')]),
            ]);
        }

        if (filled($arguments['customer_id'] ?? null)
            && ! Customer::query()->where('fiscal_year_id', $fiscalYear->id)->whereKey((int) $arguments['customer_id'])->exists()) {
            throw ValidationException::withMessages([
                'customer_id' => __('The selected customer is invalid.'),
            ]);
        }

        if (filled($arguments['subject_id'] ?? null)
            && ! Subject::query()->where('fiscal_year_id', $fiscalYear->id)->whereKey((int) $arguments['subject_id'])->exists()) {
            throw ValidationException::withMessages([
                'subject_id' => __('The selected Subject does not exist.'),
            ]);
        }

        if ($arguments['action'] === 'endorse'
            && filled($arguments['subject_id'] ?? null)
            && filled($arguments['customer_id'] ?? null)) {
            throw ValidationException::withMessages([
                'subject_id' => __('Provide either subject_id or customer_id, not both.'),
            ]);
        }

        $data = [
            'date' => filled($arguments['date'] ?? null) ? $arguments['date'] : null,
            'bank_account_id' => filled($arguments['bank_account_id'] ?? null) ? (int) $arguments['bank_account_id'] : null,
            'subject_id' => filled($arguments['subject_id'] ?? null) ? (int) $arguments['subject_id'] : null,
            'customer_id' => filled($arguments['customer_id'] ?? null) ? (int) $arguments['customer_id'] : null,
            'bank_service_fee' => isset($arguments['bank_service_fee']) ? round((float) $arguments['bank_service_fee'], 2) : 0,
            'description' => $description,
        ];

        $updated = app(ChequeService::class)->transition(
            $cheque,
            ContextResolver::authContext()->user,
            $arguments['action'],
            $data,
            approveDocuments: false,
        );

        $updated->load(['customer:id,name', 'endorsedTo:id,name', 'bankAccount.bank']);
        $history = $updated->histories()->with('document')->latest('id')->first();
        $document = $history?->document;

        return $this->success([
            'cheque_id' => (int) $updated->id,
            'action' => $arguments['action'],
            'from_status' => $history?->from_status?->valueName(),
            'to_status' => $history?->to_status?->valueName(),
            'status' => $updated->status?->valueName(),
            'fiscal_year_id' => (int) $updated->fiscal_year_id,
            'currency' => (string) ($fiscalYear->company?->currency ?: 'Rial'),
            'document_id' => $document ? (int) $document->id : null,
            'document_number' => $document ? (string) $document->number : null,
            'document_approved' => $document ? $document->approved_at !== null : null,
            'payment_id' => $history?->payment_id !== null ? (int) $history->payment_id : null,
            'bank_service_fee' => round((float) ($history?->bank_service_fee ?? 0), 2),
            'cheque' => ListChequesTool::summary($updated),
            'message' => __('Cheque status updated successfully.'),
        ]);
    }
}
