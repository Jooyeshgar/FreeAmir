<?php

namespace App\Mcp\Tools;

use App\Http\Requests\StoreTransactionRequest;
use App\Mcp\Tools\Concerns\ResolvesDocumentRows;
use App\Models\CommercialLedgerExport;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Services\DocumentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class UpdateDocumentTool extends AccountingTool
{
    use ResolvesDocumentRows;

    protected string $name = 'update_document';

    protected string $description = 'Edit an UNAPPROVED accounting document (سند حسابداری) of the selected authorized open fiscal year, found by document_id or exact number. Send any of title, date, rows to change; fields you omit stay as they are. A rows list REPLACES all existing rows and follows the create_document rules: at least two rows, each with a subject (subject_id or subject_code), a description and exactly one of debit or credit, total debit equal to total credit, subjects from the selected fiscal year. The date must be inside the fiscal year. The document number never changes and the document is never approved or unapproved by this tool. Rejected: approved documents (unapprove in the app first), documents linked to an invoice, cheque or other record, the fiscal year closing document, and closed fiscal years. Not idempotent for rows: check the document with get_document before retrying after an uncertain error. Amounts use the selected fiscal year company currency.';

    protected array $permissionGroups = [['documents.update', 'documents.edit']];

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
            'document_id' => $schema->integer()->min(1)->description('Document ID. Provide document_id or number.'),
            'number' => $schema->number()->description('Exact document number. Provide document_id or number.'),
            'date' => $schema->string()->description('New Gregorian document date in YYYY-MM-DD format, within the selected fiscal year.'),
            'title' => $schema->string()->min(3)->max(255)->description('New document title.'),
            'ledger_confirmation' => $schema->boolean()->description('Set true to confirm editing a document on a date already covered by an exported commercial ledger (the app asks for the same confirmation).'),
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
            'rows.*.debit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'rows.*.credit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $hasDate = isset($arguments['date']);
        $hasTitle = isset($arguments['title']);
        $hasRows = isset($arguments['rows']);
        if (! $hasDate && ! $hasTitle && ! $hasRows) {
            throw ValidationException::withMessages(['arguments' => __('Provide at least one of title, date or rows to change.')]);
        }

        $query = Document::query()->where('fiscal_year_id', $fiscalYear->id);
        isset($arguments['document_id'])
            ? $query->where('id', (int) $arguments['document_id'])
            : $query->where('number', (float) $arguments['number']);
        $document = $query->first();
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

        $date = $arguments['date'] ?? $document->date?->toDateString();
        if ($hasDate) {
            [$start, $end] = $fiscalYear->range();
            if ($date < $start->toDateString() || $date > $end->toDateString()) {
                throw ValidationException::withMessages(['date' => __('Provide a document date within the selected fiscal year.')]);
            }
        }

        $resolved = $hasRows ? $this->resolveRows($arguments['rows']) : null;

        if ($date !== null && ! ($arguments['ledger_confirmation'] ?? false)
            && CommercialLedgerExport::query()->where('from_date', '<=', $date)->where('to_date', '>=', $date)->exists()) {
            throw ValidationException::withMessages(['date' => __('A commercial ledger already exists for this date. Set ledger_confirmation to true to continue.')]);
        }

        $data = [];
        $transactions = null;
        if ($hasRows) {
            // Same normalization and checks as the web form; the stored date and title are reused when not sent.
            $request = $this->validateFormRequest(StoreTransactionRequest::class, [
                'title' => $arguments['title'] ?? $document->title,
                'number' => null,
                'date' => convertToJalali($date, true),
                'transactions' => array_map(fn (array $row) => [
                    'subject_id' => $row['subject']->id,
                    'debit' => $row['debit'],
                    'credit' => $row['credit'],
                    'desc' => $row['desc'],
                    'transaction_id' => 0,
                ], $resolved['rows']),
            ]);
            $data = ['title' => $request->validated('title'), 'date' => $request->validated('date')];
            // A null transaction_id makes the service create every row new and delete the old ones (full replacement).
            $transactions = collect($request->validated('transactions'))->map(fn (array $row) => [
                'transaction_id' => null,
                'subject_id' => $row['subject_id'],
                'value' => $row['credit'] - $row['debit'],
                'desc' => $row['desc'],
            ])->all();
        } else {
            if ($hasTitle) {
                $data['title'] = $arguments['title'];
            }
            if ($hasDate) {
                $data['date'] = $date;
            }
        }

        // Never touches approved_at/approver_id or the number.
        DB::transaction(function () use ($document, $data, $transactions) {
            DocumentService::updateDocument($document, $data);
            if ($transactions !== null) {
                DocumentService::updateDocumentTransactions($document->id, $transactions);
            }
        });

        $document = $document->fresh(['transactions' => fn ($q) => $q->orderBy('id'), 'transactions.subject:id,code,name']);
        $rows = $document->transactions->map(function ($transaction): array {
            $value = (float) $transaction->value;

            return [
                'subject_id' => (int) $transaction->subject_id,
                'subject_code' => (string) $transaction->subject?->code,
                'subject_name' => (string) $transaction->subject?->name,
                'description' => $transaction->desc,
                'debit' => $value < 0 ? round(-$value, 2) : 0.0,
                'credit' => $value > 0 ? round($value, 2) : 0.0,
            ];
        })->values()->all();

        return $this->success([
            'id' => $document->id,
            'number' => $document->number,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'date' => $document->date?->toDateString(),
            'title' => $document->title,
            'approved' => false,
            'currency' => (string) ($fiscalYear->company?->currency ?: 'Rial'),
            'total_debit' => round(array_sum(array_column($rows, 'debit')), 2),
            'total_credit' => round(array_sum(array_column($rows, 'credit')), 2),
            'rows' => $rows,
            'message' => __('Document updated successfully. It remains an unapproved draft.'),
        ]);
    }

    protected function unexpectedErrorMessage(): string
    {
        return __('Failed to update record. Please try again or contact support.');
    }
}
