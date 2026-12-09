<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\StoreInvoiceRequest as SharedStoreInvoiceRequest;
use App\Models\Customer;
use Illuminate\Validation\Rule;

class StoreInvoiceRequest extends SharedStoreInvoiceRequest
{
    /**
     * Adapt the API payload onto the shared web form contract:
     * items[] become transactions[] with composite item ids and Gregorian
     * Y-m-d dates are converted to Jalali for the shared normalizer.
     */
    protected function prepareForValidation(): void
    {
        $gregorianDate = null;

        if ($this->filled('date')) {
            // The calendar is detected from the value itself, so Jalali and
            // Gregorian inputs behave identically in every locale and an
            // invalid date is rejected before any record is written.
            $gregorianDate = jalaliInputToGregorian($this->input('date'), 'date');
        }

        if (is_array($this->input('items'))
            && collect($this->input('items'))->every(fn ($item) => is_array($item))) {
            $this->merge([
                'transactions' => collect($this->input('items'))->map(fn (array $item) => [
                    'item_id' => ($item['item_type'] ?? '').'-'.($item['item_id'] ?? ''),
                    'quantity' => $item['quantity'] ?? null,
                    'unit' => $item['unit_price'] ?? null,
                    'discount' => $item['unit_discount'] ?? 0,
                    'vat' => $item['vat'] ?? null,
                    'desc' => $item['description'] ?? null,
                    'total' => (float) ($item['quantity'] ?? 0) * (float) ($item['unit_price'] ?? 0),
                ])->all(),
            ]);
        }

        if (! $this->boolean('approve')) {
            $this->request->remove('approve');
        }

        parent::prepareForValidation();

        // The shared normalizer converts the date with the active locale; the
        // value-based Gregorian result is re-pinned here to stay independent
        // of the application language.
        if ($gregorianDate !== null) {
            $this->merge(['date' => $gregorianDate]);
        }
    }

    /**
     * Validate the API item fields on the original payload, before the
     * prepareForValidation transformation maps them onto the shared
     * transactions format.
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['array'],
            'items.*.item_type' => ['required', 'string', Rule::in(['product', 'service'])],
            'items.*.item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.unit_discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.vat' => ['required', 'numeric', 'min:0'],
        ]);
    }

    public function withValidator($validator)
    {
        parent::withValidator($validator);

        $validator->after(function ($validator) {
            $customerId = $this->input('customer_id');

            if ($customerId && ! Customer::query()->whereKey($customerId)->exists()) {
                $validator->errors()->add('customer_id', __('The selected customer is invalid.'));
            }
        });

        return $validator;
    }
}
