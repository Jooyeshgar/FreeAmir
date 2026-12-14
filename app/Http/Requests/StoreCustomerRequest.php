<?php

namespace App\Http\Requests;

use App\Enums\CustomerType;
use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $subjectCode = $this->input('subject_code');

        $this->merge([
            'rep_via_email' => $this->has('rep_via_email'),
            'subject_code' => filled($subjectCode)
                ? preg_replace('/[\s\/]+/u', '', toEnglish((string) $subjectCode))
                : null,
        ]);
    }

    public function rules(): array
    {
        /** @var Customer|null $customer */
        $customer = $this->route('customer');

        return [
            ...self::profileRules($customer, $this->input('group_id')),
            'fax' => 'nullable|string',
            'web_page' => 'nullable|max:50|string|regex:/^[\w\d\s]*$/u',
            'responsible' => 'nullable|string|max:50',
            'connector' => 'nullable|string|max:50',
            'group_id' => 'required|exists:customer_groups,id|integer',
            'subject_code' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]+$/'],
            'rep_via_email' => 'boolean',
            'acc_name_1' => 'nullable|string|max:50|regex:/^[\w\d\s]*$/u',
            'acc_no_1' => 'nullable|string|max:30|regex:/^[\w\d\s]*$/u',
            'acc_bank_1' => 'nullable|string|max:50|regex:/^[\w\d\s]*$/u',
            'acc_name_2' => 'nullable|string|max:50|regex:/^[\w\d\s]*$/u',
            'acc_no_2' => 'nullable|string|max:30|regex:/^[\w\d\s]*$/u',
            'acc_bank_2' => 'nullable|string|max:50|regex:/^[\w\d\s]*$/u',
        ];
    }

    public static function profileRules(?Customer $customer, mixed $groupId): array
    {
        $customerId = $customer?->id;

        return [
            'name' => [
                'required',
                'max:100',
                'string',
                'regex:/^[\w\d\s\x{200C}]*$/u',
                Rule::unique('customers', 'name')
                    ->where('group_id', $groupId)
                    ->ignore($customerId),
            ],
            'phone' => [
                'nullable',
                'string',
                'max:15',
                'regex:/^\d+$/',
                Rule::unique('customers', 'phone')
                    ->where('fiscal_year_id', getActiveFiscalYear())
                    ->ignore($customerId),
            ],
            'company_phone' => ['nullable', 'string', 'max:15', 'regex:/\A[0-9]+\z/'],
            'mobile' => [
                'nullable',
                'string',
                'max:15',
                'regex:/^09\d{9}$/',
                Rule::unique('customers', 'mobile')
                    ->where('fiscal_year_id', getActiveFiscalYear())
                    ->ignore($customerId),
            ],
            'address' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:15',
            'email' => 'nullable|email|max:64',
            'ecnmcs_code' => 'nullable|string|max:20',
            'registration_number' => 'nullable|string|max:20',
            'personal_code' => 'nullable|string|max:15',
            'desc' => 'nullable|string|max:150',
            'type' => ['required', Rule::in(CustomerType::valueNames())],
        ];
    }

    public function validated($key = null, $default = null)
    {
        $data = parent::validated($key, $default);

        if ($key !== null) {
            return $data;
        }

        if (isset($data['type'])) {
            $data['type'] = CustomerType::fromName($data['type']);
        }

        return $data;
    }
}
