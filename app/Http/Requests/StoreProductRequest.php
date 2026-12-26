<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['nullable', Rule::unique('products', 'code')->where('fiscal_year_id', getActiveFiscalYear())],
            'external_sku' => ['nullable', 'string', 'max:100', Rule::unique('products', 'external_sku')->where('fiscal_year_id', getActiveFiscalYear())],
            'name' => 'required|max:20|string|regex:/^[\w\d\s\-\:\.]*$/u',
            'group' => 'required|exists:product_groups,id|integer',
            'location' => 'nullable|max:50|string|regex:/^[\w\d\s]*$/u',
            'quantity' => [
                'nullable',
                'string',
                'regex:/^(\d{1,3}(,\d{3})*|\d+)(\\.\\d+)?$/',
            ],
            'quantity_warning' => [
                'nullable',
                'string',
                'regex:/^(\d{1,3}(,\d{3})*|\d+)(\\.\\d+)?$/',
            ],
            'selling_price' => [
                'nullable',
                'string',
                'regex:/^(\d{1,3}(,\d{3})*|\d+)(\\.\\d+)?$/',
            ],
            'discount_formula' => 'nullable|max:100|string|regex:/^[\w\d\s\-\:\.]*$/u',
            'description' => 'nullable|max:150|string|regex:/^[\w\d\s]*$/u',
            'vat' => 'nullable|numeric|min:0|max:100',
            'weight' => 'required|numeric|min:0|max:999999999999999.999|decimal:0,3',
            'sstid' => 'nullable|string',
            'measurement_unit' => 'nullable|string|max:30',
            'websites' => 'nullable|array',
            'websites.*.link' => 'required|url',
            'oversell' => ['required', 'boolean'],
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'oversell' => $this->boolean('oversell') ? 1 : 0,
            'weight' => toEnglish($this->input('weight') ?: 0),
        ]);
    }

    /**
     * Get the validated data with proper type casting.
     */
    public function getValidatedData(): array
    {
        $validatedData = $this->validated();

        if (empty($validatedData['code'])) {
            $maxCode = Product::where('fiscal_year_id', getActiveFiscalYear())->whereRaw('code REGEXP "^[0-9]+$"')
                ->selectRaw('MAX(CAST(code AS UNSIGNED)) AS max_code')->value('max_code');

            $validatedData['code'] = ($maxCode ?: 0) + 1;
        }
        $validatedData['selling_price'] = convertToFloat(empty($validatedData['selling_price']) ? 0 : $validatedData['selling_price']);
        $validatedData['quantity_warning'] = convertToFloat(empty($validatedData['quantity_warning']) ? 0 : str_replace(',', '', $validatedData['quantity_warning']));
        $validatedData['quantity'] = convertToFloat(empty($validatedData['quantity']) ? 0 : str_replace(',', '', $validatedData['quantity']));
        $validatedData['vat'] = convertToFloat(empty($validatedData['vat']) ? 0 : $validatedData['vat']);
        $validatedData['sstid'] = empty($validatedData['sstid']) ? null : $validatedData['sstid'];

        return $validatedData;
    }
}
