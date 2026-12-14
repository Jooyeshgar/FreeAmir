<?php

namespace App\Http\Requests\Api;

use App\Http\Controllers\Api\Concerns\NormalizesDates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDocumentRequest extends FormRequest
{
    use NormalizesDates;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $date = trim((string) $this->input('date'));

        if ($date !== '' && $this->isValidApiDate($date)) {
            $gregorian = $this->normalizeApiDate($date);

            if ($gregorian !== null) {
                $this->merge(['date' => $gregorian]);
            }
        }

        parent::prepareForValidation();
    }

    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'min:3', 'max:255'],
            'number' => [
                'nullable',
                'decimal:0,2',
                Rule::unique('documents', 'number')->where('fiscal_year_id', getActiveFiscalYear()),
            ],
            'date' => ['required', 'string', $this->apiDateFilterRule(), 'date_format:Y-m-d'],
            'transactions' => ['required', 'array', 'min:2'],
            'transactions.*.subject_id' => [
                'required',
                'integer',
                Rule::exists('subjects', 'id')->where('fiscal_year_id', getActiveFiscalYear()),
            ],
            'transactions.*.value' => ['required', 'decimal:0,2'],
            'transactions.*.desc' => ['nullable', 'string'],
            'ledger_confirmation' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $transactions = $this->input('transactions');

            if (! is_array($transactions)) {
                return;
            }

            $sum = collect($transactions)->sum(fn ($t) => (float) ($t['value'] ?? 0));

            if (round($sum, 2) != 0) {
                $validator->errors()->add(
                    'transactions',
                    __('The sum of amounts must be zero (debit negative, credit positive).')
                );
            }
        });
    }
}
