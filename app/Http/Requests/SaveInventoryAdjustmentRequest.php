<?php

namespace App\Http\Requests;

use App\Enums\InventoryAdjustment;
use App\Enums\SubjectType;
use App\Models\Subject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveInventoryAdjustmentRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->has('transactions') && $this->has('product_id')) {
            $this->merge(['transactions' => [$this->only(['product_id', 'quantity'])]]);
        }

        $rows = $this->input('transactions');
        if (is_array($rows)) {
            foreach ($rows as &$row) {
                if (is_array($row) && is_string($row['quantity'] ?? null)) {
                    $row['quantity'] = toEnglish($row['quantity']);
                }
            }
            $this->merge(['transactions' => $rows]);
        }
    }

    public function rules(): array
    {
        $year = getActiveFiscalYear();

        return [
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('fiscal_year_id', $year)],
            'reason' => ['required', Rule::enum(InventoryAdjustment::class)->only(InventoryAdjustment::reasons())],
            'destination' => ['required', Rule::enum(InventoryAdjustment::class)->only(InventoryAdjustment::destinations())],
            'description' => ['nullable', 'string', 'max:2000'],
            'transactions' => ['required', 'array', 'min:1', 'max:100'],
            'transactions.*' => ['required', 'array:product_id,quantity,desc'],
            'transactions.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('fiscal_year_id', $year)],
            'transactions.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:99999999.99'],
            'transactions.*.desc' => ['nullable', 'string', 'max:2000'],
            'expense_subject_id' => [
                'exclude_unless:destination,'.InventoryAdjustment::LOSS->value, 'required', 'integer',
                Rule::exists('subjects', 'id')->where(fn ($query) => $query
                    ->where('fiscal_year_id', $year)
                    ->where('is_permanent', false)
                    ->whereIn('type', [SubjectType::DEBTOR->value, SubjectType::BOTH->value])),
            ],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $id = $this->input('expense_subject_id');
            if ($id && (int) $this->input('destination') === InventoryAdjustment::LOSS->value
                && ! $validator->errors()->has('expense_subject_id') && Subject::find($id)?->children()->exists()) {
                $validator->errors()->add('expense_subject_id', __('Select a valid expense account for this loss.'));
            }
        }];
    }
}
