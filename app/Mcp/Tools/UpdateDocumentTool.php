<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ResolvesDocumentRows;
use App\Models\CommercialLedgerExport;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Services\DocumentService;
use App\Services\FiscalYearMutationGuard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class UpdateDocumentTool extends AccountingTool
{
    use ResolvesDocumentRows;

    // At 2^46, adjacent floating-point values are more than one cent apart.
    private const FLOAT_NUMBER_LIMIT = 70_368_744_177_664;

    protected string $name = 'update_document';

    protected string $description = 'Edit an UNAPPROVED accounting document (سند حسابداری) of the selected authorized open fiscal year, found by document_id or exact number. Send any of title, date, rows to change; fields you omit stay as they are. A rows list REPLACES all existing rows and follows the create_document rules: at least two rows, each with a subject (subject_id or subject_code), a description and exactly one of debit or credit, total debit equal to total credit, subjects from the selected fiscal year. The date must be inside the fiscal year. The document number never changes and the document is never approved or unapproved by this tool. Rejected: approved documents (unapprove in the app first), documents linked to an invoice, cheque or other record, the fiscal year closing document, and closed fiscal years. Not idempotent for rows: check the document with get_document before retrying after an uncertain error. Amounts use the selected fiscal year company currency. Monetary fields are numbers; corresponding *_exact fields are decimal strings that preserve cents.';

    protected array $permissionGroups = [['documents.update', 'documents.edit']];

    protected bool $readOnlyHint = false;

    protected bool $destructiveHint = true;

    public function schema(JsonSchema $schema): array
    {
        $row = $schema->object([
            'subject_id' => $schema->integer()->min(1)->description('Subject ID in the selected fiscal year. Provide either subject_id or subject_code.'),
            'subject_code' => $schema->string()->max(30)->description('Full subject code (digits, with or without / separators). Provide either subject_id or subject_code.'),
            'description' => $schema->string()->min(1)->max(500)->required(),
            'debit' => $schema->number()->min(0)->max(self::MAX_ROW_AMOUNT)->description('Debit amount in the company currency. Provide exactly one of debit or credit, greater than zero.'),
            'credit' => $schema->number()->min(0)->max(self::MAX_ROW_AMOUNT)->description('Credit amount in the company currency. Provide exactly one of debit or credit, greater than zero.'),
        ])->withoutAdditionalProperties();

        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'document_id' => $schema->integer()->min(1)->description('Document ID. Provide document_id or number.'),
            'number' => $schema->union(['string', 'number'])->description('Exact document number with up to 14 digits before the decimal point and two after it. Use a decimal string to preserve precision for large numbers. If precision or duplicate numbers prevent an exact match, use document_id.'),
            'date' => $schema->string()->description('New Gregorian document date in YYYY-MM-DD format, within the selected fiscal year.'),
            'title' => $schema->string()->min(3)->max(255)->description('New document title.'),
            'ledger_confirmation' => $schema->boolean()->description('Set true to confirm the edit if the current or new document date is covered by an exported commercial ledger.'),
            'rows' => $schema->array()->min(2)->max(200)->items($row)->description('Complete new list of rows; replaces all existing rows. Omit to keep the current rows.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'document_id' => ['required_without:arguments.number', 'prohibits:arguments.number', 'integer', 'min:1'],
            'number' => ['required_without:arguments.document_id', 'numeric'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'title' => ['sometimes', 'string', 'min:3', 'max:255'],
            'ledger_confirmation' => ['sometimes', 'boolean'],
            'rows' => ['sometimes', 'array', 'min:2', 'max:200'],
            'rows.*' => ['required', 'array:subject_id,subject_code,description,debit,credit'],
            'rows.*.subject_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'rows.*.subject_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'rows.*.description' => ['required', 'string', 'min:1', 'max:500'],
            'rows.*.debit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:'.self::MAX_ROW_AMOUNT],
            'rows.*.credit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:'.self::MAX_ROW_AMOUNT],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        if (! isset($arguments['date']) && ! isset($arguments['title']) && ! isset($arguments['rows'])) {
            throw ValidationException::withMessages(['arguments' => __('Provide at least one of title, date or rows to change.')]);
        }

        return DB::transaction(fn () => $this->update($arguments, $fiscalYear));
    }

    private function update(array $arguments, FiscalYear $fiscalYear): Response
    {
        // Take the same first lock as the closing service and recheck the selected year.
        $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);
        app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);

        $query = Document::query()->where('fiscal_year_id', $fiscalYear->id);
        isset($arguments['document_id'])
            ? $query->where('id', (int) $arguments['document_id'])
            : $query->whereRaw('number = CAST(? AS DECIMAL(16, 2))', [$this->exactDocumentNumber($arguments['number'])]);
        $matches = $query->lockForUpdate()->limit(2)->get();
        if ($matches->count() > 1) {
            return $this->error(__('Multiple documents have this number in the selected fiscal year. Provide document_id to select one.'));
        }

        $document = $matches->first();
        if (! $document) {
            return $this->error(__('Document not found in the selected fiscal year.'));
        }

        if ($document->approved_at !== null) {
            return $this->error(__('This document is approved and cannot be edited. Unapprove it in the application first.'));
        }
        if ($fiscalYear->closing_document_id !== null && (int) $fiscalYear->closing_document_id === (int) $document->id) {
            return $this->error(__('The fiscal year closing document cannot be edited.'));
        }
        if ($document->documentable_type !== null || $document->invoice()->exists()) {
            $type = $document->documentable_type !== null ? class_basename($document->documentable_type) : 'Invoice';

            return $this->error(__('Cannot edit this document because it is linked to').' '.__($type).'.');
        }

        $date = $arguments['date'] ?? null;
        if ($date !== null) {
            [$start, $end] = $fiscalYear->range();
            if ($date < $start->toDateString() || $date > $end->toDateString()) {
                throw ValidationException::withMessages(['date' => __('Provide a document date within the selected fiscal year.')]);
            }
        }

        if (! ($arguments['ledger_confirmation'] ?? false)) {
            $affectedDates = array_unique(array_filter([$document->date?->toDateString(), $date]));
            foreach ($affectedDates as $affectedDate) {
                if (CommercialLedgerExport::query()->where('from_date', '<=', $affectedDate)->where('to_date', '>=', $affectedDate)->exists()) {
                    throw ValidationException::withMessages(['date' => __('A commercial ledger already exists for this date. Set ledger_confirmation to true to continue.')]);
                }
            }
        }

        $data = array_intersect_key($arguments, ['title' => true, 'date' => true]);
        $transactions = null;
        if (isset($arguments['rows'])) {
            $resolved = $this->resolveRows($arguments['rows']);

            $transactions = array_map(function (array $row) {
                $credit = $row['credit_minor_units'];
                $debit = $row['debit_minor_units'];

                return [
                    'subject_id' => $row['subject']->id,
                    'value' => $this->minorUnitsToDecimal($credit - $debit),
                    'desc' => $row['desc'],
                ];
            }, $resolved['rows']);
        }

        DocumentService::updateDocument($document, $data);
        if ($transactions !== null) {
            DocumentService::updateDocumentTransactions($document->id, $transactions);
        }

        $document->load([
            'transactions' => fn ($q) => $q->orderBy('id'),
            'transactions.subject:id,code,name',
        ]);

        $totalDebit = 0;
        $totalCredit = 0;
        $rows = [];
        foreach ($document->transactions as $transaction) {
            $value = $this->decimalToMinorUnits((string) $transaction->value);

            $debit = max(-$value, 0);
            $credit = max($value, 0);
            $totalDebit += $debit;
            $totalCredit += $credit;

            $rows[] = [
                'subject_id' => (int) $transaction->subject_id,
                'subject_code' => (string) $transaction->subject?->code,
                'subject_name' => (string) $transaction->subject?->name,
                'description' => $transaction->desc,
                'debit' => $debit / 100,
                'credit' => $credit / 100,
                'debit_exact' => $this->minorUnitsToDecimal($debit),
                'credit_exact' => $this->minorUnitsToDecimal($credit),
            ];
        }

        return $this->success([
            'id' => $document->id,
            'number' => $document->number,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'date' => $document->date?->toDateString(),
            'title' => $document->title,
            'approved' => false,
            'currency' => (string) ($fiscalYear->company?->currency ?: 'Rial'),
            'total_debit' => $totalDebit / 100,
            'total_credit' => $totalCredit / 100,
            'total_debit_exact' => $this->minorUnitsToDecimal($totalDebit),
            'total_credit_exact' => $this->minorUnitsToDecimal($totalCredit),
            'rows' => $rows,
            'message' => __('Document updated successfully. It remains an unapproved draft.'),
        ]);
    }

    private function decimalToMinorUnits(string $value): int
    {
        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw ValidationException::withMessages(['value' => __('Invalid monetary value: :value', ['value' => $value])]);
        }

        $whole = (int) $matches[2];

        if ($whole > intdiv(PHP_INT_MAX - 99, 100)) {
            throw ValidationException::withMessages(['value' => __('Monetary value exceeds integer capacity.')]);
        }

        $fraction = (int) str_pad($matches[3] ?? '', 2, '0');

        $amount = ($whole * 100) + $fraction;

        return ($matches[1] ?? '') === '-' ? -$amount : $amount;
    }

    private function exactDocumentNumber(string|int|float $value): string
    {
        if (is_float($value) && abs($value) >= self::FLOAT_NUMBER_LIMIT) {
            throw ValidationException::withMessages(['number' => __('Provide this document number as a decimal string or use document_id.')]);
        }

        $number = is_float($value) ? sprintf('%.2F', $value) : (string) $value;
        if (! preg_match('/\A[+-]?[0-9]{1,14}(?:\.[0-9]{1,2})?\z/', $number) || (is_float($value) && (float) $number !== $value)) {
            throw ValidationException::withMessages(['number' => __('Provide a document number with at most 14 digits before the decimal point and two decimal places.')]);
        }

        // SQLite can store different decimal numbers as the same floating-point value.
        if (DB::connection()->getDriverName() === 'sqlite' && abs((float) $number) >= self::FLOAT_NUMBER_LIMIT) {
            throw ValidationException::withMessages(['number' => __('This document number cannot be matched precisely. Use document_id.')]);
        }

        return $number;
    }

    protected function unexpectedErrorMessage(): string
    {
        return __('Failed to update record. Please try again or contact support.');
    }
}
