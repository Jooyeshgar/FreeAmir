<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BalanceFormatter;
use App\Models\BankAccount;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Mcp\Response;

class GetSubjectLedgerTool extends AccountingTool
{
    protected string $name = 'get_subject_ledger';

    protected string $description = 'Get the ledger / turnover (گردش) of one account for a date range: per entry the document number and date, document title, entry description, debit, credit and running balance, plus opening balance, period totals and closing balance. The account is a subject_id (any chart-of-accounts subject, including bank and cash box subjects) or a bank_account_id; entries of all its descendant subjects are included. Dates are Gregorian YYYY-MM-DD, must lie inside the fiscal year, and default to the whole fiscal year. Entries are ordered by document date, document number and entry id. Balances are positive amounts with a debtor/creditor/settled status code. The fiscal year closing document is excluded from the opening balance, the entries and the totals. Requires transactions access or ledger and result report access. Read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['transactions.index'], ['reports.ledger', 'reports.result']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID the ledger is read from.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'subject_id' => $schema->integer()->min(1)->description('Subject ID (from list_subjects or list_bank_accounts). Provide subject_id or bank_account_id.'),
            'bank_account_id' => $schema->integer()->min(1)->description('Bank account ID (from list_bank_accounts). Provide subject_id or bank_account_id.'),
            'start_date' => $schema->string()->description('Optional inclusive start date, Gregorian YYYY-MM-DD (default: fiscal year start).'),
            'end_date' => $schema->string()->description('Optional inclusive end date, Gregorian YYYY-MM-DD (default: fiscal year end).'),
            'page' => $schema->integer()->min(1)->description('Page number (default: 1).'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number of entries per page (default: 50, max: 100).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'subject_id' => ['required_without:arguments.bank_account_id', 'prohibits:arguments.bank_account_id', 'integer', 'min:1'],
            'bank_account_id' => ['required_without:arguments.subject_id', 'integer', 'min:1'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $currency = (string) ($fiscalYear->company?->currency ?: 'Rial');
        $limit = isset($arguments['limit']) ? max(1, min(100, (int) $arguments['limit'])) : 50;
        $page = isset($arguments['page']) ? max(1, (int) $arguments['page']) : 1;

        $subject = $this->resolveSubject($arguments);

        [$fiscalStart, $fiscalEnd] = $fiscalYear->range();
        $start = ! empty($arguments['start_date']) ? $arguments['start_date'] : $fiscalStart->toDateString();
        $end = ! empty($arguments['end_date']) ? $arguments['end_date'] : $fiscalEnd->toDateString();
        foreach (['start_date' => $start, 'end_date' => $end] as $key => $date) {
            if ($date < $fiscalStart->toDateString() || $date > $fiscalEnd->toDateString()) {
                throw new InvalidArgumentException(__('The :attribute must be within the selected fiscal year (:from to :to).', [
                    'attribute' => $key, 'from' => $fiscalStart->toDateString(), 'to' => $fiscalEnd->toDateString(),
                ]));
            }
        }
        if ($start > $end) {
            throw new InvalidArgumentException(__('Start date cannot be greater than end date.'));
        }

        $subjectIds = $subject->getAllDescendantIds();
        $closingDocumentId = $fiscalYear->closing_document_id;

        $base = fn () => Transaction::query()
            ->join('documents', 'documents.id', '=', 'transactions.document_id')
            ->where('documents.fiscal_year_id', $fiscalYear->id)
            ->whereIn('transactions.subject_id', $subjectIds)
            ->when($closingDocumentId, fn ($q) => $q->where('documents.id', '!=', $closingDocumentId));

        $openingBalance = (float) $base()
            ->where('documents.date', '<', $start)
            ->sum('transactions.value');

        $period = fn () => $base()
            ->whereBetween('documents.date', [$start, $end])
            ->orderBy('documents.date')->orderBy('documents.number')->orderBy('transactions.id');

        $totals = $period()->reorder()->selectRaw('COUNT(*) as entries, COALESCE(SUM(CASE WHEN transactions.value < 0 THEN -transactions.value ELSE 0 END), 0) as total_debit, COALESCE(SUM(CASE WHEN transactions.value > 0 THEN transactions.value ELSE 0 END), 0) as total_credit')->first();
        $totalEntries = (int) $totals->entries;
        $totalDebit = round((float) $totals->total_debit, 2);
        $totalCredit = round((float) $totals->total_credit, 2);

        $balanceBeforePage = $openingBalance;
        if ($page > 1) {
            $balanceBeforePage += (float) DB::query()
                ->fromSub($period()->select('transactions.value')->limit(($page - 1) * $limit), 'previous_entries')
                ->sum('previous_entries.value');
        }

        $rows = $period()
            ->select('transactions.id', 'transactions.value', 'transactions.desc', 'documents.id as document_id', 'documents.number as document_number', 'documents.date as document_date', 'documents.title as document_title')
            ->forPage($page, $limit)
            ->get();

        $running = $balanceBeforePage;
        $entries = $rows->map(function ($row) use (&$running): array {
            $value = (float) $row->value;
            $running += $value;
            $date = Carbon::parse($row->document_date)->toDateString();

            return [
                'transaction_id' => (int) $row->id,
                'document_id' => (int) $row->document_id,
                'document_number' => $row->document_number,
                'date' => $date,
                'jalali_date' => (gregorian_to_jalali_date($date, '/', '-') ?: null),
                'document_title' => $row->document_title,
                'description' => $row->desc,
                'debit' => $value < 0 ? round(-$value, 2) : 0.0,
                'credit' => $value > 0 ? round($value, 2) : 0.0,
                'running_balance' => BalanceFormatter::describe($running),
            ];
        })->values()->all();

        $lastPage = max(1, (int) ceil($totalEntries / $limit));
        $closing = $openingBalance + $totalCredit - $totalDebit;

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => $currency,
            'subject' => [
                'id' => (int) $subject->id,
                'code' => (string) $subject->code,
                'name' => (string) $subject->name,
            ],
            'start_date' => $start,
            'end_date' => $end,
            'opening_balance' => BalanceFormatter::describe($openingBalance),
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'closing_balance' => BalanceFormatter::describe($closing),
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total' => $totalEntries,
                'last_page' => $lastPage,
            ],
            'entries' => $entries,
            'human_summary' => $totalEntries === 0
                ? __('No ledger entries found for :name between :from and :to.', ['name' => $subject->name, 'from' => $start, 'to' => $end])
                : __('Found :total ledger entries for :name (showing page :page of :last_page).', ['total' => $totalEntries, 'name' => $subject->name, 'page' => $page, 'last_page' => $lastPage]),
        ]);
    }

    private function resolveSubject(array $arguments): Subject
    {
        if (isset($arguments['subject_id'])) {
            $subject = Subject::query()->find((int) $arguments['subject_id']);
        } else {
            $bankAccount = BankAccount::query()->find((int) $arguments['bank_account_id']);
            $subject = $bankAccount?->subject_id ? Subject::query()->find((int) $bankAccount->subject_id) : null;
        }

        if (! $subject) {
            throw new InvalidArgumentException(__('Account not found in the selected fiscal year.'));
        }

        return $subject;
    }
}
