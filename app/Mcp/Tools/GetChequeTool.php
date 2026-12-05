<?php

namespace App\Mcp\Tools;

use App\Models\Cheque;
use App\Models\ChequeHistory;
use App\Models\Document;
use App\Models\FiscalYear;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

class GetChequeTool extends AccountingTool
{
    protected string $name = 'get_cheque';

    protected string $description = 'Retrieve one cheque (چک) of the selected authorized fiscal year by cheque ID: all list_cheques fields plus description, the chequebook (serial prefix and leaf range) when it was issued from one, the accounting documents linked to the cheque, and its status history (each transition with from/to status, date, user, bank service fee, and the document_id and document_number it posted). Linked documents are those posted by the status history, by the cheque payments, or attached to the cheque as the linked record; each linked_documents entry has id and number (the same document ID and document number used by get_document, get_subject_ledger and list_documents), plus totals and linked_via (the reasons it is linked). Requires cheque view access. Read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['cheques.show']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID the cheque is read from.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'cheque_id' => $schema->integer()->min(1)->description('Cheque ID (from list_cheques or the linked_record of get_document).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'cheque_id' => ['required', 'integer', 'min:1'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $currency = (string) ($fiscalYear->company?->currency ?: 'Rial');

        $cheque = Cheque::query()
            ->with(['customer:id,name', 'endorsedTo:id,name', 'bankAccount.bank', 'chequebook.bankAccount.bank', 'histories' => fn ($q) => $q->orderBy('id'), 'histories.user:id,name', 'payments:id,cheque_id,document_id'])
            ->where('cheques.fiscal_year_id', $fiscalYear->id)
            ->find((int) $arguments['cheque_id']);
        if (! $cheque) {
            return $this->error(__('Cheque not found in the selected fiscal year.'));
        }

        $documents = $this->linkedDocuments($cheque, $fiscalYear);
        $documentNumbers = $documents->pluck('number', 'id');

        $chequebook = $cheque->chequebook;

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => $currency,
            'cheque' => ListChequesTool::summary($cheque) + [
                'description' => $cheque->desc,
                'chequebook' => $chequebook ? [
                    'id' => (int) $chequebook->id,
                    'serial_prefix' => $chequebook->serial_prefix,
                    'first_leaf' => $chequebook->first_leaf,
                    'last_leaf' => $chequebook->last_leaf,
                    'next_leaf' => $chequebook->next_leaf,
                    'description' => $chequebook->desc,
                    'bank_account' => $chequebook->bankAccount ? [
                        'id' => (int) $chequebook->bankAccount->id,
                        'name' => $chequebook->bankAccount->name,
                        'account_number' => $chequebook->bankAccount->number !== null ? (string) $chequebook->bankAccount->number : null,
                        'bank_name' => $chequebook->bankAccount->bank?->name,
                    ] : null,
                ] : null,
                'linked_documents' => $documents->map(fn (Document $document): array => ListDocumentsTool::summary($document, $fiscalYear) + ['linked_via' => $document->getAttribute('linked_via')])->values()->all(),
                'history' => $cheque->histories->map(fn (ChequeHistory $history): array => [
                    'id' => (int) $history->id,
                    'from_status' => $history->from_status?->valueName(),
                    'from_status_label' => $history->from_status?->label(),
                    'to_status' => $history->to_status?->valueName(),
                    'to_status_label' => $history->to_status?->label(),
                    'changed_at' => $history->created_at?->toAtomString(),
                    'user' => $history->user ? ['id' => (int) $history->user->id, 'name' => $history->user->name] : null,
                    'document_id' => $history->document_id !== null ? (int) $history->document_id : null,
                    'document_number' => $history->document_id !== null ? $documentNumbers->get($history->document_id) : null,
                    'payment_id' => $history->payment_id !== null ? (int) $history->payment_id : null,
                    'bank_service_fee' => round((float) $history->bank_service_fee, 2),
                    'description' => $history->desc,
                ])->values()->all(),
            ],
            'human_summary' => __('Cheque :number (ID :id): status :status, amount :amount, :documents linked documents, :history status changes.', [
                'number' => $cheque->cheque_number ?: $cheque->serial ?: '-', 'id' => $cheque->id, 'status' => $cheque->status?->valueName(),
                'amount' => round((float) $cheque->amount, 2), 'documents' => $documents->count(), 'history' => $cheque->histories->count(),
            ]),
        ]);
    }

    /** Documents of the cheque's fiscal year that the status history, payments or the linked record point at. */
    private function linkedDocuments(Cheque $cheque, FiscalYear $fiscalYear)
    {
        $reasons = [];
        foreach ($cheque->histories as $history) {
            if ($history->document_id !== null) {
                $reasons[(int) $history->document_id][] = 'history';
            }
        }
        foreach ($cheque->payments as $payment) {
            if ($payment->document_id !== null) {
                $reasons[(int) $payment->document_id][] = 'payment';
            }
        }
        foreach (Document::query()->where('documentable_type', $cheque->getMorphClass())->where('documentable_id', $cheque->id)->pluck('id') as $id) {
            $reasons[(int) $id][] = 'linked_record';
        }

        if ($reasons === []) {
            return collect();
        }

        return Document::query()
            ->where('documents.fiscal_year_id', $fiscalYear->id)
            ->whereIn('documents.id', array_keys($reasons))
            ->select('documents.*')
            ->selectSub(ListDocumentsTool::sumSubquery('<'), 'total_debit')
            ->selectSub(ListDocumentsTool::sumSubquery('>'), 'total_credit')
            ->orderBy('documents.date')->orderBy('documents.number')->orderBy('documents.id')
            ->get()
            ->each(fn (Document $document) => $document->setAttribute('linked_via', array_values(array_unique($reasons[(int) $document->id]))));
    }
}
