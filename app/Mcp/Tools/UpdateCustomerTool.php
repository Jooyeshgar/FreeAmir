<?php

namespace App\Mcp\Tools;

use App\Enums\CustomerType;
use App\Http\Requests\StoreCustomerRequest;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Services\CustomerService;
use App\Services\FiscalYearMutationGuard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class UpdateCustomerTool extends CustomerWriteTool
{
    protected string $name = 'update_customer';

    protected string $description = 'Update the identity or contact details of an existing customer in the selected authorized open fiscal year. Provide customer_id and the fields to change. To convert an individual to a legal entity, set type to legal_entity and supply its national ID (personal_code), economic_code, registration_number, and company telephone (phone) when available. Omitted fields keep their values. Send null to clear a nullable field.';

    protected array $permissionGroups = [['customers.update']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'customer_id' => $schema->integer()->min(1)->required(),
            'name' => $schema->string()->min(1)->max(100),
            'type' => $schema->string()->enum(CustomerType::valueNames()),
            ...$this->profileSchema($schema),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'customer_id' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'type' => ['sometimes', 'required', Rule::in(CustomerType::valueNames())],
            ...$this->profileArgumentRules(),
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $data = array_intersect_key($arguments, ['name' => true, 'type' => true]) + $this->profileData($arguments);
        if ($data === []) {
            throw ValidationException::withMessages(['arguments' => __('Provide at least one customer field to update.')]);
        }

        return DB::transaction(function () use ($arguments, $fiscalYear, $data) {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);

            $customer = Customer::query()
                ->where('fiscal_year_id', $fiscalYear->id)
                ->lockForUpdate()
                ->find($arguments['customer_id']);

            if (! $customer) {
                return $this->error(__('Customer not found in the selected fiscal year.'));
            }

            $rules = StoreCustomerRequest::profileRules($customer, $customer->group_id);
            $validated = Validator::make($data, array_intersect_key($rules, $data))->validate();
            if (isset($validated['type'])) {
                $validated['type'] = CustomerType::fromName($validated['type']);
            }

            $customer = app(CustomerService::class)->update($customer, $validated);

            return $this->success($this->customerResult($customer, __('Customer updated successfully.')));
        });
    }
}
