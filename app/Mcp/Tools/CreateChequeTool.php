<?php

namespace App\Mcp\Tools;

use App\Enums\ChequeType;
use App\Mcp\Support\ContextResolver;
use App\Models\FiscalYear;
use App\Services\ChequeService;
use App\Services\FiscalYearMutationGuard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent(false)]
class CreateChequeTool extends AccountingTool
{
    protected string $name = 'create_cheque';

    protected string $description = 'Register a received (received / دریافتی) or issued (issued / پرداختی) cheque in the selected authorized open fiscal year, with purpose settlement (default) or guarantee. The linked accounting document is created as an unapproved draft (approved = false) and never auto-approved. For issued cheques, chequebook_id is optional, must belong to bank_account_id, and automatically allocates next_leaf as cheque_number. Monetary values use the selected fiscal year company currency. Not idempotent: if a call fails with an uncertain error, check list_cheques before retrying.';

    protected array $permissionGroups = [['cheques.store']];

    protected bool $readOnlyHint = false;

    protected function unexpectedErrorMessage(): string
    {
        return __('Failed to create cheque. Please try again or contact support.');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized open fiscal year ID.')->required(),
            'direction' => $schema->string()->enum(['received', 'issued'])->description('Cheque direction: received (دریافتی) or issued (پرداختی).')->required(),
            'purpose' => $schema->string()->enum(['settlement', 'guarantee'])->description('Cheque purpose: settlement (default) or guarantee (ضمانتی).'),
            'customer_id' => $schema->integer()->min(1)->description('Counterparty customer ID in the selected fiscal year (from list_customers).')->required(),
            'amount' => $schema->number()->min(0.01)->description('Cheque amount in the selected fiscal year company currency (greater than zero, up to 2 decimal places).')->required(),
            'write_date' => $schema->string()->description('Gregorian write/issue date in YYYY-MM-DD format.')->required(),
            'due_date' => $schema->string()->description('Gregorian due date in YYYY-MM-DD format, on or after write_date.')->required(),
            'sayad_number' => $schema->string()->max(50)->description('Optional 16-digit Sayad identifier, unique within the selected fiscal year.'),
            'cheque_number' => $schema->string()->max(50)->description('Cheque number. Required unless a chequebook supplies the next leaf.'),
            'serial' => $schema->string()->max(50)->description('Optional cheque serial.'),
            'title' => $schema->string()->max(255)->description('Optional cheque title (at least 2 characters when provided; defaults to Cheque #<cheque_number>).'),
            'bank_account_id' => $schema->integer()->min(1)->description('Bank account ID in the selected fiscal year (from list_bank_accounts). Required for issued cheques; optional for received cheques.'),
            'chequebook_id' => $schema->integer()->min(1)->description('Optional chequebook ID (from list_chequebooks), only for issued cheques. Must belong to bank_account_id and have unused leaves.'),
            'bank_service_fee' => $schema->number()->min(0)->description('Optional bank service fee in the selected fiscal year company currency (default: 0).'),
            'description' => $schema->string()->max(1000)->description('Optional description or memo.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'direction' => ['required', 'string', 'in:received,issued'],
            'purpose' => ['sometimes', 'nullable', 'string', 'in:settlement,guarantee'],
            'customer_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'lt:1000000000000'],
            'write_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:arguments.write_date'],
            'sayad_number' => ['nullable', 'string', 'max:50'],
            'cheque_number' => ['required_without:arguments.chequebook_id', 'nullable', 'string', 'max:50'],
            'serial' => ['sometimes', 'nullable', 'string', 'max:50'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'chequebook_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'bank_service_fee' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2', 'lt:1000000000000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        return DB::transaction(function () use ($arguments, $fiscalYear): Response {
            $lockedYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($lockedYear);

            return $this->registerCheque($arguments, $lockedYear);
        });
    }

    private function registerCheque(array $arguments, FiscalYear $fiscalYear): Response
    {
        $sayadNumber = $this->normalizeOptionalString($arguments['sayad_number'] ?? null, true);
        $chequeNumber = $this->normalizeOptionalString($arguments['cheque_number'] ?? null, true);
        $serial = $this->normalizeOptionalString($arguments['serial'] ?? null, true);
        $title = $this->normalizeOptionalString($arguments['title'] ?? null);
        $description = $this->normalizeOptionalString($arguments['description'] ?? null);

        if ($title !== null && mb_strlen($title) < 2) {
            throw ValidationException::withMessages([
                'title' => __('validation.min.string', ['attribute' => __('Cheque Title'), 'min' => 2]),
            ]);
        }

        $direction = $arguments['direction'] === 'issued' ? ChequeType::PAYABLE : ChequeType::RECEIVABLE;
        $purpose = ($arguments['purpose'] ?? 'settlement') === 'guarantee' ? ChequeType::GUARANTEE : ChequeType::SETTLEMENT;

        $cheque = app(ChequeService::class)->register(
            ContextResolver::authContext()->user,
            [
                'fiscal_year_id' => (int) $fiscalYear->id,
                'direction' => $direction->value,
                'purpose' => $purpose->value,
                'customer_id' => (int) $arguments['customer_id'],
                'amount' => number_format((float) $arguments['amount'], 2, '.', ''),
                'issue_date' => $arguments['write_date'],
                'due_date' => $arguments['due_date'],
                'sayad_number' => $sayadNumber === null ? null : preg_replace('/\D/', '', $sayadNumber),
                'cheque_number' => $chequeNumber,
                'serial' => $serial,
                'title' => $title,
                'bank_account_id' => isset($arguments['bank_account_id']) ? (int) $arguments['bank_account_id'] : null,
                'chequebook_id' => isset($arguments['chequebook_id']) ? (int) $arguments['chequebook_id'] : null,
                'bank_service_fee' => isset($arguments['bank_service_fee']) ? round((float) $arguments['bank_service_fee'], 2) : 0,
                'description' => $description,
            ],
            approveDocuments: false,
        );

        $cheque->load(['customer:id,name', 'endorsedTo:id,name', 'bankAccount.bank']);
        $history = $cheque->histories()->with('document')->latest('id')->first();
        $document = $history?->document;

        return $this->success([
            'id' => (int) $cheque->id,
            'cheque_id' => (int) $cheque->id,
            'fiscal_year_id' => (int) $cheque->fiscal_year_id,
            'currency' => (string) ($fiscalYear->company?->currency ?: 'Rial'),
            'document_id' => $document ? (int) $document->id : null,
            'document_number' => $document ? (string) $document->number : null,
            'document_approved' => $document ? $document->approved_at !== null : null,
            'cheque' => ListChequesTool::summary($cheque) + [
                'description' => $cheque->desc,
                'bank_service_fee' => round((float) ($history?->bank_service_fee ?? 0), 2),
            ],
            'message' => __('Cheque registered successfully.'),
        ]);
    }

    private function normalizeOptionalString(?string $value, bool $convertDigits = false): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($convertDigits ? toEnglish($value) : $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
