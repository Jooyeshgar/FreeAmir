<?php

namespace App\Mcp\Tools;

use App\Enums\CustomerType;
use App\Http\Requests\StoreCustomerRequest;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Services\CustomerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class CreateCustomerTool extends CustomerWriteTool
{
    protected string $name = 'create_customer';

    protected string $description = 'Create a customer or account party in the selected authorized open fiscal year. For a legal entity, use type legal_entity and provide its national ID (personal_code), economic_code, registration_number, and company telephone (phone) when available.';

    protected array $permissionGroups = [['customers.store']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'name' => $schema->string()->min(1)->max(100)->required(),
            'group_id' => $schema->integer()->min(1)->description('Optional customer group ID. Defaults to the first customer group in the selected fiscal year.'),
            'type' => $schema->string()->enum(CustomerType::valueNames())->description('Optional customer type. Defaults to individual.'),
            ...$this->profileSchema($schema),
            'subject_code' => $schema->string()->max(20),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:100'],
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'type' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', CustomerType::valueNames())],
            ...$this->profileArgumentRules(),
            'subject_code' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $yearId = (int) $arguments['fiscal_year_id'];
        $groupId = $arguments['group_id'] ?? CustomerGroup::where('fiscal_year_id', $yearId)->orderBy('id')->value('id');
        if (! $groupId) {
            throw ValidationException::withMessages(['group_id' => __('No customer group found for this fiscal year.')]);
        }

        $group = CustomerGroup::query()->find($groupId);
        if (! $group || (int) $group->fiscal_year_id !== $yearId) {
            throw ValidationException::withMessages(['group_id' => __('The selected customer group is invalid.')]);
        }

        $request = $this->validateFormRequest(StoreCustomerRequest::class, [
            'name' => $arguments['name'],
            'group_id' => (int) $groupId,
            'type' => $arguments['type'] ?? 'individual',
            ...$this->profileData($arguments + [
                'phone' => null,
                'mobile' => null,
                'email' => null,
                'personal_code' => null,
                'postal_code' => null,
                'address' => null,
                'description' => null,
            ]),
            'subject_code' => $arguments['subject_code'] ?? null,
        ]);

        $customer = app(CustomerService::class)->create($request->validated());

        return $this->success($this->customerResult($customer, __('Customer created successfully.')));
    }
}
