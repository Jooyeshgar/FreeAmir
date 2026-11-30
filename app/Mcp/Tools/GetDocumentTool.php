<?php

namespace App\Mcp\Tools;

use App\Models\Document;
use App\Models\FiscalYear;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

class GetDocumentTool extends AccountingTool
{
    protected string $name = 'get_document';

    protected string $description = 'Retrieve one complete accounting document (سند حسابداری) of the selected authorized fiscal year by document ID or exact document number: number, date, title, approval status, creator, the linked record (type and ID, such as an invoice) if any, every row with its subject (id, code, name), description, debit and credit, and total debit and credit. document_id and document_number match the values returned by get_subject_ledger and create_document. Requires documents view access. Read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['documents.show']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID the document is read from.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'document_id' => $schema->integer()->min(1)->description('Document ID. Provide document_id or number.'),
            'number' => $schema->number()->description('Exact document number. Provide document_id or number.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'document_id' => ['required_without:arguments.number', 'prohibits:arguments.number', 'integer', 'min:1'],
            'number' => ['required_without:arguments.document_id', 'numeric'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $currency = (string) ($fiscalYear->company?->currency ?: 'Rial');

        $query = Document::query()
            ->with(['creator:id,name', 'transactions' => fn ($q) => $q->orderBy('id'), 'transactions.subject:id,code,name'])
            ->where('fiscal_year_id', $fiscalYear->id);

        if (isset($arguments['document_id'])) {
            $query->where('id', (int) $arguments['document_id']);
        } else {
            $query->where('number', (float) $arguments['number']);
        }

        $document = $query->first();
        if (! $document) {
            return $this->error(__('Document not found in the selected fiscal year.'));
        }

        $rows = $document->transactions->map(function ($transaction): array {
            $value = (float) $transaction->value;

            return [
                'transaction_id' => (int) $transaction->id,
                'subject_id' => (int) $transaction->subject_id,
                'subject_code' => (string) $transaction->subject?->code,
                'subject_name' => (string) $transaction->subject?->name,
                'description' => $transaction->desc,
                'debit' => $value < 0 ? round(-$value, 2) : 0.0,
                'credit' => $value > 0 ? round($value, 2) : 0.0,
            ];
        })->values()->all();

        $document->total_debit = array_sum(array_column($rows, 'debit'));
        $document->total_credit = array_sum(array_column($rows, 'credit'));

        $linked = $document->documentable_type !== null
            ? ['type' => class_basename($document->documentable_type), 'id' => (int) $document->documentable_id]
            : null;
        $invoice = $document->invoice()->first(['id', 'number']);
        if ($linked === null && $invoice) {
            $linked = ['type' => 'Invoice', 'id' => (int) $invoice->id];
        }

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => $currency,
            'document' => ListDocumentsTool::summary($document, $fiscalYear) + [
                'creator' => $document->creator?->name,
                'linked_record' => $linked,
                'rows' => $rows,
            ],
            'human_summary' => __('Document :number (ID :id): :count rows, total debit :debit, total credit :credit.', [
                'number' => $document->number, 'id' => $document->id, 'count' => count($rows),
                'debit' => round((float) $document->total_debit, 2), 'credit' => round((float) $document->total_credit, 2),
            ]),
        ]);
    }
}
