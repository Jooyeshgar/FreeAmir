<?php

namespace App\Mcp\Tools;

use App\Http\Requests\StoreTransactionRequest;
use App\Mcp\Support\ContextResolver;
use App\Models\CommercialLedgerExport;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\DocumentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class CreateDocumentTool extends AccountingTool
{
    protected string $name = 'create_document';

    protected string $description = 'Create a manual accounting document (سند حسابداری) as an UNAPPROVED draft in the selected authorized open fiscal year. Provide at least two rows; each row has a subject (subject_id or subject_code, see list_subjects), a description, and either a debit or a credit amount. Total debit must equal total credit or the document is rejected. The document number is assigned automatically within the fiscal year. The document is never approved by this tool. Not idempotent: if a call fails with an uncertain error, check the ledger before retrying. Amounts use the selected fiscal year company currency.';

    protected array $permissionGroups = [['documents.store', 'documents.create']];

    protected bool $readOnlyHint = false;

    public function schema(JsonSchema $schema): array
    {
        $row = $schema->object([
            'subject_id' => $schema->integer()->min(1)->description('Subject ID in the selected fiscal year. Provide either subject_id or subject_code.'),
            'subject_code' => $schema->string()->max(30)->description('Full subject code (digits, with or without / separators). Provide either subject_id or subject_code.'),
            'description' => $schema->string()->min(1)->max(500)->required(),
            'debit' => $schema->number()->min(0)->description('Debit amount in the company currency. Provide exactly one of debit or credit, greater than zero.'),
            'credit' => $schema->number()->min(0)->description('Credit amount in the company currency. Provide exactly one of debit or credit, greater than zero.'),
        ])->withoutAdditionalProperties();

        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'date' => $schema->string()->description('Gregorian document date in YYYY-MM-DD format, within the selected fiscal year.')->required(),
            'title' => $schema->string()->min(3)->max(255)->description('Document title or description.'),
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
            'ledger_confirmation' => ['sometimes', 'boolean'],
            'rows' => ['required', 'array', 'min:2', 'max:200'],
            'rows.*' => ['required', 'array:subject_id,subject_code,description,debit,credit'],
            'rows.*.subject_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'rows.*.subject_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'rows.*.description' => ['required', 'string', 'min:1', 'max:500'],
            'rows.*.debit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'rows.*.credit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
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

        $rows = [];
        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($arguments['rows'] as $index => $row) {
            $subject = $this->resolveSubject($row, $index);
            // Compare in hundredths so float noise never decides balance.
            $debit = (int) round(((float) ($row['debit'] ?? 0)) * 100);
            $credit = (int) round(((float) ($row['credit'] ?? 0)) * 100);
            if (($debit > 0) === ($credit > 0)) {
                throw ValidationException::withMessages(["rows.$index" => __('Each row needs exactly one of debit or credit, greater than zero.')]);
            }
            $totalDebit += $debit;
            $totalCredit += $credit;
            $rows[] = ['subject' => $subject, 'desc' => (string) $row['description'], 'debit' => $debit / 100, 'credit' => $credit / 100];
        }

        if ($totalDebit !== $totalCredit) {
            throw ValidationException::withMessages(['rows' => __('The document is not balanced: total debit :debit differs from total credit :credit.', [
                'debit' => $totalDebit / 100,
                'credit' => $totalCredit / 100,
            ])]);
        }

        if (! ($arguments['ledger_confirmation'] ?? false)
            && CommercialLedgerExport::query()->where('from_date', '<=', $date)->where('to_date', '>=', $date)->exists()) {
            throw ValidationException::withMessages(['date' => __('A commercial ledger already exists for this date. Set ledger_confirmation to true to continue.')]);
        }

        $request = $this->validateFormRequest(StoreTransactionRequest::class, [
            'title' => $arguments['title'] ?? null,
            'number' => null,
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
            'rows' => collect($rows)->map(fn (array $row) => [
                'subject_id' => (int) $row['subject']->id,
                'subject_code' => (string) $row['subject']->code,
                'subject_name' => (string) $row['subject']->name,
                'description' => $row['desc'],
                'debit' => $row['debit'],
                'credit' => $row['credit'],
            ])->all(),
            'message' => __('Document created successfully as an unapproved draft.'),
        ]);
    }

    private function resolveSubject(array $row, int $index): Subject
    {
        $hasId = isset($row['subject_id']);
        $code = isset($row['subject_code']) ? preg_replace('/[^0-9]/', '', (string) $row['subject_code']) : '';
        if ($hasId === ($code !== '')) {
            throw ValidationException::withMessages(["rows.$index.subject_id" => __('Provide exactly one of subject_id or subject_code for each row.')]);
        }

        // Subject is scoped to the selected fiscal year, so another company's subjects never resolve.
        $subject = $hasId ? Subject::query()->find((int) $row['subject_id']) : Subject::query()->where('code', $code)->first();
        if (! $subject) {
            throw ValidationException::withMessages(["rows.$index.subject_id" => __('The selected subject is invalid.')]);
        }

        return $subject;
    }
}
