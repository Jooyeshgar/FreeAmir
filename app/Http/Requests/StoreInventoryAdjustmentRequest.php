<?php

namespace App\Http\Requests;

use App\Enums\InventoryAdjustment as AdjustmentOption;
use App\Enums\SubjectType;
use App\Models\Config;
use App\Models\Subject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreInventoryAdjustmentRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $rows = $this->input('transactions');
        if (! $this->has('transactions') && $this->has('product_id')) {
            $rows = [$this->only(['product_id', 'quantity'])];
        }
        if (is_array($rows)) {
            foreach ($rows as $index => $row) {
                if (is_array($row) && is_string($row['quantity'] ?? null)) {
                    $rows[$index]['quantity'] = toEnglish($row['quantity']);
                }
            }
        }

        $this->merge([
            'transactions' => $rows,
            'expense_subject_id' => Config::where('key', 'inventory_adjustment')->value('value'),
        ]);
    }

    public function rules(): array
    {
        $year = getActiveFiscalYear();

        return [
            'date' => ['required', 'string'],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('fiscal_year_id', $year)],
            'reason' => ['required', Rule::enum(AdjustmentOption::class)->only(AdjustmentOption::reasons())],
            'destination' => ['required', Rule::enum(AdjustmentOption::class)->only(AdjustmentOption::destinations())],
            'description' => ['nullable', 'string', 'max:2000'],
            'transactions' => ['required', 'array', 'min:1', 'max:100'],
            'transactions.*' => ['required', 'array:product_id,quantity,desc'],
            'transactions.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('fiscal_year_id', $year)],
            'transactions.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:99999999.99'],
            'transactions.*.desc' => ['nullable', 'string', 'max:2000'],
            'expense_subject_id' => [
                'exclude_unless:destination,'.AdjustmentOption::LOSS->value, 'required', 'integer',
                Rule::exists('subjects', 'id')->where(fn ($query) => $query
                    ->where('fiscal_year_id', $year)
                    ->where('is_permanent', false)
                    ->whereIn('type', [SubjectType::DEBTOR->value, SubjectType::BOTH->value])),
            ],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ];
    }

    public function draftData(): array
    {
        $data = $this->validated();
        $data['date'] = jalaliInputToGregorian($data['date']);

        return $data;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ((int) $this->input('destination') === AdjustmentOption::LOSS->value
                && ! $validator->errors()->has('expense_subject_id')
                && Subject::find($this->input('expense_subject_id'))?->children()->exists()) {
                $validator->errors()->add('expense_subject_id', __('Select a valid expense account for this loss.'));
            }
        }];
    }
}
