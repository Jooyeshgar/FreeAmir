<?php

namespace App\Mcp\Tools;

use App\Http\Requests\StoreBankAccountRequest;
use App\Models\FiscalYear;
use App\Services\BankAccountService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

class CreateBankAccountTool extends AccountingTool
{
    protected string $name = 'create_bank_account';

    protected string $description = 'Create a bank account and its accounting subject under the banks parent in the selected authorized open fiscal year, with the same validation as the bank account form. Find bank_id with list_bank_accounts (include_banks) and check for an existing account first. Not idempotent: an account number already used in the fiscal year is rejected.';

    protected array $permissionGroups = [['bank-accounts.store']];

    protected bool $readOnlyHint = false;

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'name' => $schema->string()->max(20)->description('Account title (letters, digits and spaces).')->required(),
            'bank_id' => $schema->integer()->min(1)->description('Bank ID in the selected fiscal year.')->required(),
            'number' => $schema->string()->max(40)->description('Account number.')->required(),
            'type' => $schema->integer()->enum([1, 2, 3, 4])->description('1 current, 2 savings, 3 interest-free loan, 4 other.')->required(),
            'iban' => $schema->string()->max(34),
            'owner' => $schema->string()->max(100),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:20'],
            'bank_id' => ['required', 'integer', 'min:1'],
            'number' => ['required', 'string', 'max:40'],
            'type' => ['required', 'integer', 'in:1,2,3,4'],
            'iban' => ['nullable', 'string', 'max:34'],
            'owner' => ['nullable', 'string', 'max:100'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        unset($arguments['fiscal_year_id']);
        $request = $this->validateFormRequest(StoreBankAccountRequest::class, $arguments);
        $account = app(BankAccountService::class)->create($request->validated());

        return $this->success($account->only(['id', 'name', 'number', 'subject_id']) + ['fiscal_year_id' => (int) $fiscalYear->id]);
    }
}
