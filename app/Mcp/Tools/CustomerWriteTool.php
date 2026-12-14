<?php

namespace App\Mcp\Tools;

use App\Models\Customer;
use Illuminate\Contracts\JsonSchema\JsonSchema;

abstract class CustomerWriteTool extends AccountingTool
{
    protected bool $readOnlyHint = false;

    private const PROFILE_FIELDS = [
        'phone' => 15,
        'company_phone' => 15,
        'mobile' => 15,
        'email' => 64,
        'personal_code' => 15,
        'economic_code' => 20,
        'registration_number' => 20,
        'postal_code' => 15,
        'address' => 100,
        'description' => 150,
    ];

    protected function profileSchema(JsonSchema $schema): array
    {
        $fields = [];
        foreach (self::PROFILE_FIELDS as $field => $limit) {
            $fields[$field] = $schema->string()->max($limit)->nullable();
        }

        $fields['phone']->description('Customer contact landline digits.');
        $fields['company_phone']->description('Company telephone digits, stored separately from phone.');
        $fields['personal_code']->description('Personal ID, or the national ID of a legal entity.');
        $fields['economic_code']->description('Economic code for the customer.');
        $fields['registration_number']->description('Company registration number.');

        return $fields;
    }

    protected function profileArgumentRules(): array
    {
        $rules = [];
        foreach (self::PROFILE_FIELDS as $field => $limit) {
            $rules[$field] = ['sometimes', 'nullable', 'string', 'max:'.$limit];
        }
        $rules['email'][] = 'email';

        return $rules;
    }

    protected function profileData(array $arguments): array
    {
        $data = array_intersect_key($arguments, self::PROFILE_FIELDS);

        return array_combine(
            array_map(fn (string $field) => match ($field) {
                'economic_code' => 'ecnmcs_code',
                'description' => 'desc',
                default => $field,
            }, array_keys($data)),
            $data,
        );
    }

    protected function customerResult(Customer $customer, string $message): array
    {
        return [
            'id' => $customer->id,
            'fiscal_year_id' => $customer->fiscal_year_id,
            'name' => $customer->name,
            'group_id' => $customer->group_id,
            'type' => $customer->type?->valueName(),
            'phone' => $customer->phone,
            'company_phone' => $customer->company_phone,
            'mobile' => $customer->mobile,
            'email' => $customer->email,
            'personal_code' => $customer->personal_code,
            'economic_code' => $customer->ecnmcs_code,
            'registration_number' => $customer->registration_number,
            'subject_id' => $customer->subject_id,
            'message' => $message,
        ];
    }
}
