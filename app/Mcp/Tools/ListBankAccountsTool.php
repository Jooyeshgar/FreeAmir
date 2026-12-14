<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BalanceFormatter;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\SubjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

class ListBankAccountsTool extends AccountingTool
{
    protected string $name = 'list_bank_accounts';

    protected string $description = 'List the bank accounts and cash boxes (صندوق) of the selected authorized fiscal year with their current ledger balance: bank name, account title, account number, IBAN, accounting subject code, balance and debtor/creditor status. balance is always a positive amount; balance_status_code says whether it is debtor (money held, for bank and cash accounts), creditor or settled. Cash boxes are the accounting subjects under the cash balances parent subject; bank-type subjects without a bank account record are listed with kind bank_subject, and a bank account without an accounting subject has a null balance (unknown, not zero). The closing document is excluded from balances. Requires bank account list and detail access; read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['bank-accounts.index', 'bank-accounts.show']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID whose balances are returned.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'type' => $schema->string()->enum(['all', 'bank', 'cash_box'])->description('Which accounts to list: all (default), bank (bank accounts only) or cash_box (cash boxes only).'),
            'query' => $schema->string()->max(255)->description('Optional search text matching account title, account number, IBAN, bank name or subject code.'),
            'include_banks' => $schema->boolean()->description('Set true to also return the banks (id and name) of the selected fiscal year matching query. Use bank ids to create a bank account.'),
            'page' => $schema->integer()->min(1)->description('Page number (default: 1).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum number of accounts per page (default: 20, max: 50).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'type' => ['sometimes', 'string', 'in:all,bank,cash_box'],
            'query' => ['sometimes', 'nullable', 'string', 'max:255'],
            'include_banks' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $currency = (string) ($fiscalYear->company?->currency ?: 'Rial');
        $type = $arguments['type'] ?? 'all';
        $search = isset($arguments['query']) ? mb_strtolower(trim((string) $arguments['query'])) : '';
        $limit = isset($arguments['limit']) ? max(1, min(50, (int) $arguments['limit'])) : 20;
        $page = isset($arguments['page']) ? max(1, (int) $arguments['page']) : 1;

        $accounts = collect();

        if ($type !== 'cash_box') {
            $bankAccounts = BankAccount::query()->with('bank')->orderBy('name')->orderBy('id')->get();
            $subjects = Subject::query()->whereIn('id', $bankAccounts->pluck('subject_id')->filter()->all())->get()->keyBy('id');

            foreach ($bankAccounts as $bankAccount) {
                $subject = $subjects->get($bankAccount->subject_id);
                $accounts->push([
                    'kind' => 'bank_account',
                    'id' => (int) $bankAccount->id,
                    'name' => (string) $bankAccount->name,
                    'bank_id' => $bankAccount->bank_id !== null ? (int) $bankAccount->bank_id : null,
                    'bank_name' => $bankAccount->bank?->name,
                    'account_number' => $bankAccount->number !== null ? (string) $bankAccount->number : null,
                    'iban' => $bankAccount->iban ?: null,
                    'account_type' => $bankAccount->type?->valueName(),
                    'owner' => $bankAccount->owner ?: null,
                    'subject_id' => $subject ? (int) $subject->id : null,
                    'subject_code' => $subject?->code,
                    '_subject' => $subject,
                ]);
            }

            // Bank-type subjects without a bank account record, as the company overview also counts them.
            if (config('amir.bank')) {
                $linked = $bankAccounts->pluck('subject_id')->filter()->all();
                $bankSubjects = Subject::query()->where('parent_id', (int) config('amir.bank'))->whereNotIn('id', $linked)->orderBy('code')->orderBy('id')->get();

                foreach ($bankSubjects as $bankSubject) {
                    $accounts->push($this->subjectRow('bank_subject', $bankSubject));
                }
            }
        }

        if ($type !== 'bank' && config('amir.cash_book')) {
            $cashBoxes = Subject::query()->where('parent_id', (int) config('amir.cash_book'))->orderBy('code')->orderBy('id')->get();

            foreach ($cashBoxes as $cashBox) {
                $accounts->push($this->subjectRow('cash_box', $cashBox));
            }
        }

        if ($search !== '') {
            $accounts = $accounts->filter(fn (array $account): bool => collect([$account['name'], $account['account_number'], $account['iban'], $account['bank_name'], $account['subject_code']])
                ->contains(fn ($value) => $value !== null && str_contains(mb_strtolower((string) $value), $search)))->values();
        }

        $total = $accounts->count();
        $lastPage = max(1, (int) ceil($total / $limit));

        $pageAccounts = $accounts->forPage($page, $limit)->values();
        $sums = SubjectService::sumSubjects(
            $pageAccounts->pluck('subject_id')->filter()->all(),
            $fiscalYear->closing_document_id ? (int) $fiscalYear->closing_document_id : null,
        );

        $items = $pageAccounts->map(function (array $account) use ($sums): array {
            unset($account['_subject']);

            if ($account['subject_id'] === null) {
                // A bank account without an accounting subject has no ledger: do not report it as a settled zero.
                return $account + ['balance' => null, 'balance_status' => null, 'balance_status_code' => null];
            }

            return $account + BalanceFormatter::describe($sums[$account['subject_id']] ?? 0);
        })->all();

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => $currency,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total' => $total,
                'last_page' => $lastPage,
            ],
            'accounts' => $items,
            'banks' => ($arguments['include_banks'] ?? false)
                ? Bank::query()->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))->orderBy('id')->limit(30)->get(['id', 'name'])->all()
                : null,
            'human_summary' => $total === 0
                ? __('No bank accounts or cash boxes found in fiscal year :year.', ['year' => $fiscalYear->year])
                : __('Found :total bank accounts and cash boxes (showing page :page of :last_page).', ['total' => $total, 'page' => $page, 'last_page' => $lastPage]),
        ]);
    }

    private function subjectRow(string $kind, Subject $subject): array
    {
        return [
            'kind' => $kind,
            'id' => (int) $subject->id,
            'name' => (string) $subject->name,
            'bank_id' => null,
            'bank_name' => null,
            'account_number' => null,
            'iban' => null,
            'account_type' => null,
            'owner' => null,
            'subject_id' => (int) $subject->id,
            'subject_code' => $subject->code,
            '_subject' => $subject,
        ];
    }
}
