<?php

namespace App\Mcp\Tools;

use App\Http\Requests\StoreTransactionRequest;
use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\Concerns\ResolvesDocumentRows;
use App\Models\CommercialLedgerExport;
use App\Models\FiscalYear;
use App\Services\DocumentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class CreateDocumentTool extends AccountingTool
{
    use ResolvesDocumentRows;

    protected string $name = 'create_document';

    protected string $description = 'Create a manual accounting document (سند حسابداری) as an UNAPPROVED draft in the selected authorized open fiscal year. Provide at least two rows; each row has a subject (subject_id or subject_code, see list_subjects), a description, and either a debit or a credit amount. Total debit must equal total credit or the document is rejected. The document number is assigned automatically within the fiscal year unless an explicit number is given. The opening document of the fiscal year (سند افتتاحیه) is document number 1 dated on the first day of the fiscal year; a number already used in the fiscal year is rejected. The document is never approved by this tool. Not idempotent: if a call fails with an uncertain error, check the ledger before retrying. Amounts use the selected fiscal year company currency. Monetary fields are numbers; corresponding *_exact fields are decimal strings that preserve cents.';

    protected array $permissionGroups = [['documents.store', 'documents.create']];

    protected bool $readOnlyHint = false;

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
            'date' => $schema->string()->description('Gregorian document date in YYYY-MM-DD format, within the selected fiscal year.')->required(),
            'title' => $schema->string()->min(3)->max(255)->description('Document title or description.'),
            'number' => $schema->integer()->min(1)->description('Optional document number. Defaults to the next number in the fiscal year. Use 1 for the opening document.'),
            'ledger_confirmation' => $schema->boolean()->description('Set true to confirm creating a document on a date already covered by an exported commercial ledger (the app asks for the same confirmation).'),
            'rows' => $schema->array()->min(2)->max(200)->items($row)->required(),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'title' => ['sometimes', 'nullable', 'string', 'min:3', 'max:255'],
            'number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'ledger_confirmation' => ['sometimes', 'boolean'],
            'rows' => ['required', 'array', 'min:2', 'max:200'],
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
        $yearId = (int) $fiscalYear->id;
        $date = $arguments['date'];
        [$start, $end] = $fiscalYear->range();
        if ($date < $start->toDateString() || $date > $end->toDateString()) {
            throw ValidationException::withMessages(['date' => __('Provide a document date within the selected fiscal year.')]);
        }

        ['rows' => $rows, 'total_debit' => $totalDebit, 'total_credit' => $totalCredit] = $this->resolveRows($arguments['rows']);

        if (! ($arguments['ledger_confirmation'] ?? false)
            && CommercialLedgerExport::query()->where('from_date', '<=', $date)->where('to_date', '>=', $date)->exists()) {
            throw ValidationException::withMessages(['date' => __('A commercial ledger already exists for this date. Set ledger_confirmation to true to continue.')]);
        }

        $request = $this->validateFormRequest(StoreTransactionRequest::class, [
            'title' => $arguments['title'] ?? null,
            'number' => $arguments['number'] ?? null,
            'date' => convertToJalali($date, true),
            'transactions' => array_map(fn (array $row) => [
                'subject_id' => $row['subject']->id,
                'debit' => $row['debit'],
                'credit' => $row['credit'],
                'desc' => $row['desc'],
                'transaction_id' => 0,
            ], $rows),
        ]);

        $transactions = collect($request->validated('transactions'))->map(fn (array $row) => [
            'subject_id' => $row['subject_id'],
            'value' => $row['credit'] - $row['debit'],
            'desc' => $row['desc'],
        ])->all();

        // Never approved here: no approved_at/approver_id. The fiscal year is passed explicitly so the
        // closed-year guard and the Document::max('number') numbering both use the selected year.
        $document = DocumentService::createDocument(
            ContextResolver::authContext()->user,
            [
                'title' => $request->validated('title'),
                'number' => $request->validated('number'),
                'date' => $request->validated('date'),
                'fiscal_year_id' => $yearId,
            ],
            $transactions,
        );

        return $this->success([
            'id' => $document->id,
            'number' => $document->number,
            'fiscal_year_id' => $yearId,
            'date' => $date,
            'title' => $document->title,
            'approved' => false,
            'currency' => (string) ($fiscalYear->company?->currency ?: 'Rial'),
            'total_debit' => $totalDebit / 100,
            'total_credit' => $totalCredit / 100,
            'total_debit_exact' => $this->minorUnitsToDecimal($totalDebit),
            'total_credit_exact' => $this->minorUnitsToDecimal($totalCredit),
            'rows' => collect($rows)->map(fn (array $row) => [
                'subject_id' => (int) $row['subject']->id,
                'subject_code' => (string) $row['subject']->code,
                'subject_name' => (string) $row['subject']->name,
                'description' => $row['desc'],
                'debit' => $row['debit'],
                'credit' => $row['credit'],
                'debit_exact' => $this->minorUnitsToDecimal($row['debit_minor_units']),
                'credit_exact' => $this->minorUnitsToDecimal($row['credit_minor_units']),
            ])->all(),
            'message' => __('Document created successfully as an unapproved draft.'),
        ]);
    }
}
