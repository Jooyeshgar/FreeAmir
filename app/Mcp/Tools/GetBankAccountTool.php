<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BalanceFormatter;
use App\Models\BankAccount;
use App\Models\FiscalYear;
use App\Services\SubjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class GetBankAccountTool extends AccountingTool
{
    protected string $name = 'get_bank_account';

    protected string $description = 'Get one bank account of the selected authorized fiscal year by id: bank, title, account number, IBAN, type, owner, accounting subject and current ledger balance (the closing document is excluded). Read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['bank-accounts.index', 'bank-accounts.show']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'id' => $schema->integer()->min(1)->description('Bank account ID from list_bank_accounts.')->required(),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'id' => ['required', 'integer', 'min:1'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $account = BankAccount::query()->with(['bank', 'subject'])->find($arguments['id']);
        if (! $account) {
            throw ValidationException::withMessages(['id' => __('The selected bank account is invalid.')]);
        }

        $balance = $account->subject_id
            ? BalanceFormatter::describe(SubjectService::sumSubjects(
                [$account->subject_id],
                $fiscalYear->closing_document_id ? (int) $fiscalYear->closing_document_id : null,
            )[$account->subject_id] ?? 0)
            : ['balance' => null, 'balance_status' => null, 'balance_status_code' => null];

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => (string) ($fiscalYear->company?->currency ?: 'Rial'),
            'id' => (int) $account->id,
            'name' => (string) $account->name,
            'bank_id' => $account->bank_id !== null ? (int) $account->bank_id : null,
            'bank_name' => $account->bank?->name,
            'account_number' => $account->number !== null ? (string) $account->number : null,
            'iban' => $account->iban ?: null,
            'account_type' => $account->type?->valueName(),
            'owner' => $account->owner ?: null,
            'subject_id' => $account->subject_id ? (int) $account->subject_id : null,
            'subject_code' => $account->subject?->code,
        ] + $balance);
    }
}
