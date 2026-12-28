<?php

namespace App\Http\Requests;

use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\WarehouseProductStock;
use App\Services\InvoiceNumberService;
use App\Services\InvoiceService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class StoreInvoiceRequest extends FormRequest
{
    private const DECIMAL_18_2_MAX = '9999999999999999.99';

    private const DECIMAL_10_2_MAX = '99999999.99';

    private ?string $numberOrderWarning = null;

    private ?string $numberOrderToken = null;

    /** The date exactly as submitted (Jalali in Persian locale), so a warning redirect refills the form with it instead of the converted Gregorian value. */
    private mixed $submittedDate = null;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        if (! auth()->check()) {
            return false;
        }

        $invoice = $this->routeInvoice();

        return ! $invoice?->isSentToMoadian() || InvoiceService::canEditSentToMoadian($invoice, auth()->user());
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(
            redirect()->back()->with('error', __('Editing is not allowed for invoices sent to Moadian.'))
        );
    }

    private function routeInvoice(): ?Invoice
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice ? $invoice : null;
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->routeInvoice() && ($invoiceType = $this->route('invoice_type'))) {
            $this->merge(['invoice_type' => $invoiceType]);
        }

        $isBeginningInventory = $this->effectiveInvoiceType() === InvoiceType::BEGINNING_INVENTORY->valueName();

        $this->submittedDate = $this->input('date');

        // Normalize top-level scalars
        $this->merge([
            'date' => convertToGregorian($this->input('date')),
            'invoice_id' => convertToInt($this->input('invoice_id')),
            'invoice_number' => convertToInt($this->input('invoice_number')),
            'subtractions' => convertToFloat($this->input('subtraction', 0)),
            'customer_id' => $isBeginningInventory ? null : convertToInt($this->input('customer_id')),
            'include_last_years_invoices' => $this->boolean('include_last_years_invoices'),
        ]);

        $returnedInvoiceId = $this->boolean('include_last_years_invoices') ? null : $this->input('returned_invoice_id');
        if ($returnedInvoiceId) {
            $this->merge([
                'returned_invoice_id' => convertToInt($returnedInvoiceId),
            ]);
        } elseif ($this->boolean('include_last_years_invoices')) {
            $this->merge(['returned_invoice_id' => null]);
        }

        if (! $isBeginningInventory && $this->filled('document_number')) {
            $documentNumber = str_replace('/', '.', $this->input('document_number'));

            $this->merge([
                'document_number' => convertToFloat($documentNumber),
            ]);
        } elseif (! $isBeginningInventory) {
            $this->merge(['document_number' => null]);
        }

        // Normalize transactions numeric fields and ids
        if ($this->has('transactions') && is_array($this->input('transactions'))) {
            $transactions = collect($this->input('transactions'))
                ->map(function ($t) {
                    return [
                        'item_id' => explode('-', $t['item_id'])[1] ?? null,
                        'item_type' => explode('-', $t['item_id'])[0] ?? null,
                        'vat' => isset($t['vat']) ? convertToFloat($t['vat']) : null,
                        'desc' => $t['desc'] ?? null,
                        'quantity' => isset($t['quantity']) ? convertToFloat($t['quantity']) : 1,
                        'discount' => convertToFloat($t['discount'] ?? $t['off'] ?? 0),
                        'unit' => isset($t['unit']) ? convertToFloat($t['unit']) : null,
                        'total' => isset($t['total']) ? convertToFloat($t['total']) : null,
                    ];
                });

            $invoiceType = $this->effectiveInvoiceType();
            if (in_array($invoiceType, ['return_sell', 'return_buy'])) {
                $transactions = $transactions->filter(fn ($t) => ($t['quantity'] ?? 0) > 0);
            }

            $this->merge(['transactions' => $transactions->values()->toArray()]);
        }

        $this->merge([
            'warehouse_id' => ! $this->isServicePurchase() && $this->filled('warehouse_id')
                ? convertToInt($this->input('warehouse_id'))
                : null,
        ]);
    }

    /**
     * Validate warehouse quantity for "Sell" invoice type and check for duplicate items.
     */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            $transactions = $this->input('transactions', []);
            $invoiceType = $this->effectiveInvoiceType();
            $inputDate = $this->input('date');
            $invoice = $this->routeInvoice();
            $isApproved = $this->has('approve')
                || ($invoice?->status->isApproved() && InvoiceService::canEditSentToMoadian($invoice, $this->user()));

            if (! $validator->errors()->hasAny(['invoice_number', 'date', 'invoice_type']) && $inputDate && $this->input('invoice_number') && in_array($invoiceType, InvoiceType::valueNames(), true)) {
                $numbers = app(InvoiceNumberService::class);
                $conflict = $numbers->orderConflict(
                    $invoiceType,
                    (int) $this->input('invoice_number'),
                    (string) $inputDate,
                    getActiveFiscalYear(),
                    $invoice instanceof Invoice ? $invoice->id : null,
                );
                if ($conflict?->type === 'warning' && $this->canConfirmNumberOrder()) {
                    $token = $numbers->confirmationToken((string) $invoiceType, (int) $this->input('invoice_number'), (string) $inputDate, $invoice instanceof Invoice ? $invoice->id : null);
                    if (! hash_equals($token, (string) $this->input('confirm_number_order'))) {
                        $this->numberOrderWarning = $conflict->text;
                        $this->numberOrderToken = $token;
                    }
                } elseif ($conflict !== null) {
                    $validator->errors()->add('invoice_number', $conflict->text);
                }
            }

            foreach ($transactions as $index => $transaction) {
                $quantity = (float) ($transaction['quantity'] ?? 0);
                $unitPrice = (float) ($transaction['unit'] ?? 0);
                $itemDiscount = (float) ($transaction['discount'] ?? 0);
                $lineAmount = $quantity * $unitPrice;

                if ($lineAmount > (float) self::DECIMAL_18_2_MAX) {
                    $validator->errors()->add(
                        "transactions.{$index}.total",
                        __('The calculated line total may not be greater than :max.', ['max' => self::DECIMAL_18_2_MAX])
                    );
                }

                if ($itemDiscount > $lineAmount) {
                    $validator->errors()->add(
                        "transactions.{$index}.discount",
                        __('The discount may not be greater than the calculated line amount.')
                    );
                }
            }

            if (in_array($invoiceType, ['return_sell', 'return_buy']) && ! $this->boolean('include_last_years_invoices')) {
                $returnedInvoiceId = $this->input('returned_invoice_id');
                $returnedInvoice = Invoice::find($returnedInvoiceId);

                // To return an invoice, a valid invoice must be provided
                if (! $returnedInvoice) {
                    $validator->errors()->add(
                        'returned_invoice_id',
                        __('The returned invoice ID is invalid.')
                    );

                    return;
                }

                // Input invoice type must match the returned invoice type
                if ($invoiceType === 'return_sell' && $returnedInvoice->invoice_type !== InvoiceType::SELL) {
                    $validator->errors()->add(
                        'returned_invoice_id',
                        __('The returned invoice must be a sell invoice for a return sell type.')
                    );
                } elseif ($invoiceType === 'return_buy' && $returnedInvoice->invoice_type !== InvoiceType::BUY) {
                    $validator->errors()->add(
                        'returned_invoice_id',
                        __('The returned invoice must be a buy invoice for a return buy type.')
                    );
                }

                // Can not return an invoice before its date
                if ($inputDate < $returnedInvoice->date) {
                    $validator->errors()->add(
                        'date',
                        __('The invoice date must be after or equal to the returned invoice date: :date.', ['date' => $returnedInvoice->date->format('Y-m-d')])
                    );
                }

                $lastReturnedInvoicesQuery = Invoice::where('returned_invoice_id', $returnedInvoiceId);
                if ($invoice) {
                    $lastReturnedInvoicesQuery->whereNot('id', $invoice->id);
                }
                $lastReturnedInvoices = $lastReturnedInvoicesQuery->get();

                foreach ($transactions as $index => $transaction) {
                    $originalItem = $returnedInvoice->items()
                        ->where('itemable_type', $transaction['item_type'] === 'product' ? Product::class : Service::class)
                        ->where('itemable_id', $transaction['item_id'])->first();

                    if (! $originalItem) {
                        continue;
                    }

                    $sumLastReturnedInvoiceItems = 0;
                    foreach ($lastReturnedInvoices as $lastReturnedInvoice) {
                        $returnedInvoiceItem = $lastReturnedInvoice->items()
                            ->where('itemable_type', $transaction['item_type'] === 'product' ? Product::class : Service::class)
                            ->where('itemable_id', $transaction['item_id'])->first();

                        $sumLastReturnedInvoiceItems += $returnedInvoiceItem?->quantity ?? 0;
                    }
                    if ($originalItem->quantity < $transaction['quantity'] + $sumLastReturnedInvoiceItems) {
                        $validator->errors()->add(
                            "transactions.{$index}.quantity",
                            __('The addition quantity for item')." '{$originalItem->itemable->name}' ".__('and its last returned invoice items cannot exceed the original related invoice item quantity of :quantity.', ['quantity' => $originalItem->quantity])
                        );
                    }
                }

                // Prevent full return of all items in a sales return invoice
                if ($invoiceType === 'return_sell') {
                    $makeItemKey = fn (string $type, int|string $id): string => "{$type}:{$id}";

                    $submittedItems = collect($transactions)->mapWithKeys(
                        fn ($transaction) => [
                            $makeItemKey(
                                $transaction['item_type'],
                                $transaction['item_id']
                            ) => (float) $transaction['quantity'],
                        ]
                    );

                    $originalItems = $returnedInvoice->items->mapWithKeys(
                        function ($item) use ($makeItemKey) {
                            $itemType = $item->itemable_type === Product::class ? 'product' : 'service';

                            return [
                                $makeItemKey(
                                    $itemType,
                                    $item->itemable_id
                                ) => (float) $item->quantity,
                            ];
                        }
                    );

                    $isFullReturnSell = $originalItems->count() === $submittedItems->count()
                        && $originalItems->every(
                            fn ($quantity, $itemKey) => $submittedItems->get($itemKey) === $quantity
                        );

                    if ($isFullReturnSell) {
                        $validator->errors()->add(
                            'transactions',
                            __('To return a sales invoice, reduce the quantity of at least one item or remove an item. Returning all items with their original quantities is equivalent to voiding the sales invoice, so you must void it.')
                        );
                    }
                }
            }

            if (! in_array($invoiceType, InvoiceType::valueNames(), true)) {
                return;
            }

            $productIds = [];
            $serviceIds = [];

            foreach ($transactions as $index => $transaction) {
                $itemId = $transaction['item_id'];
                $itemType = $transaction['item_type'];

                // Products must be unique in transactions
                if ($itemType === 'product') {
                    if (in_array($itemId, $productIds)) {
                        $validator->errors()->add(
                            "transactions.{$index}.item_id",
                            __('Each product must be unique in the transaction list.')
                        );
                    } else {
                        $productIds[] = $itemId;
                    }
                }

                // Services must be unique in transactions
                if ($itemType === 'service') {
                    if (in_array($itemId, $serviceIds)) {
                        $validator->errors()->add(
                            "transactions.{$index}.item_id",
                            __('Each service must be unique in the transaction list.')
                        );
                    } else {
                        $serviceIds[] = $itemId;
                    }
                }

                // Product quantity Check in warehouse
                if ($transaction['item_type'] === 'product'
                    && isset($transaction['item_id'])
                    && $this->filled('warehouse_id')
                    && $transaction['quantity']
                    && $isApproved
                    && in_array($invoiceType, ['sell', 'return_buy'], true)) {
                    $product = Product::find($transaction['item_id']);

                    if (! $product) {
                        continue;
                    }

                    $availableQuantity = (float) WarehouseProductStock::query()
                        ->where('product_id', $product->id)
                        ->where('warehouse_id', $this->input('warehouse_id'))
                        ->value('quantity');

                    if ($invoice && $invoice->status->isApproved()) {
                        $oldItem = $invoice->items()
                            ->where('itemable_type', Product::class)
                            ->where('itemable_id', $transaction['item_id'])
                            ->first();

                        if ($oldItem
                            && (int) $invoice->warehouse_id === (int) $this->input('warehouse_id')
                            && in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true)) {
                            $availableQuantity += (float) $oldItem->quantity;
                        }
                    }

                    if ($transaction['quantity'] > $availableQuantity && ! $product->oversell) {
                        $validator->errors()->add(
                            "transactions.{$index}.quantity",
                            "{$availableQuantity} ".__('item(s) of')." '{$product->name}' ".__('are available.')
                        );
                    }

                }
            }
        });

        return $validator;
    }

    protected function passedValidation(): void
    {
        if ($this->numberOrderWarning !== null) {
            throw new HttpResponseException(redirect($this->getRedirectUrl())
                ->withInput(array_replace($this->except($this->dontFlash), ['date' => $this->submittedDate]))
                ->with('number_order_warning', $this->numberOrderWarning)
                ->with('number_order_token', $this->numberOrderToken)
                ->with('number_order_approve', $this->has('approve')));
        }
    }

    private function canConfirmNumberOrder(): bool
    {
        return ! $this->expectsJson() && $this->routeIs('invoices.store', 'invoices.update');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $invoice = $this->route('invoice');
        $isEditing = $invoice !== null;
        $invoiceType = $this->effectiveInvoiceType();
        $isReturnInvoice = in_array($invoiceType, [InvoiceType::RETURN_BUY->valueName(), InvoiceType::RETURN_SELL->valueName()], true);
        $isBeginningInventory = $invoiceType === InvoiceType::BEGINNING_INVENTORY->valueName();

        $rules = [
            'title' => 'nullable|string|min:2|max:255',
            'description' => 'nullable|string',
            'date' => 'required|date',

            'invoice_type' => ['required', Rule::in($isEditing ? [$invoiceType] : array_diff(InvoiceType::valueNames(), [InvoiceType::INVENTORY_ADJUSTMENT->valueName()]))],
            'customer_id' => Rule::when(! $isBeginningInventory, ['required', 'exists:customers,id', 'integer'], ['nullable']),
            'invoice_id' => Rule::when($invoice !== null, ['required', 'integer', 'exists:invoices,id']),
            'external_reference_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'include_last_years_invoices' => 'nullable|boolean',
            'returned_invoice_id' => 'nullable|integer|exists:invoices,id',
            'document_number' => [
                Rule::requiredIf(! $isBeginningInventory),
                'nullable',
                'decimal:0,2',
                Rule::unique('documents', 'number')
                    ->where(function ($query) {
                        return $query->where('fiscal_year_id', getActiveFiscalYear());
                    })
                    ->ignore($isEditing ? $invoice->document_id : null),
            ],
            'invoice_number' => [
                'required',
                'integer',
                Rule::unique('invoices', 'number')
                    ->where(function ($query) {
                        return $query->where('fiscal_year_id', getActiveFiscalYear())
                            ->where('invoice_type', InvoiceType::fromName($this->effectiveInvoiceType()));
                    })
                    ->ignore($isEditing ? $invoice->id : null),
            ],

            'subtractions' => $isBeginningInventory ? 'nullable|in:0' : 'nullable|numeric|min:0|max:'.self::DECIMAL_10_2_MAX,

            'warehouse_id' => [
                Rule::requiredIf(! $this->isServicePurchase()),
                'nullable',
                'integer',
                Rule::exists('warehouses', 'id')->where('fiscal_year_id', getActiveFiscalYear()),
            ],

            'transactions' => 'required|array|min:1',

            'transactions.*.item_id' => [
                'required',
                'integer',
                function ($attribute, $value, $fail) {
                    preg_match('/transactions\.(\d+)\.item_id/', $attribute, $matches);
                    $index = $matches[1] ?? null;
                    $type = $this->input("transactions.$index.item_type");

                    if ($type === 'product' && ! Product::where('id', $value)->exists()) {
                        $fail(__('The selected product is invalid.'));
                    } elseif ($type === 'service' && ! Service::where('id', $value)->exists()) {
                        $fail(__('The selected service is invalid.'));
                    }
                },
            ],

            'transactions.*.item_type' => $isBeginningInventory ? 'required|string|in:product' : 'required|string|in:product,service',
            'transactions.*.vat' => $isBeginningInventory
                ? 'nullable|numeric|in:0'
                : ($isReturnInvoice || $isEditing
                ? 'required|numeric|min:0|max:'.self::DECIMAL_18_2_MAX
                : 'required|numeric|min:0|max:100'),
            'transactions.*.desc' => 'nullable|string|max:500',
            'transactions.*.quantity' => ($isReturnInvoice ? 'required|numeric|min:0|max:' : 'required|numeric|min:1|max:').self::DECIMAL_18_2_MAX,
            'transactions.*.discount' => $isBeginningInventory ? 'nullable|numeric|in:0' : 'required|numeric|min:0|max:'.self::DECIMAL_18_2_MAX,
            'transactions.*.unit' => 'required|numeric|min:0|max:'.self::DECIMAL_18_2_MAX,
            'transactions.*.total' => 'required|numeric|min:0|max:'.self::DECIMAL_18_2_MAX,
        ];

        return $rules;
    }

    public function attributes(): array
    {
        $attributes = ['transactions' => __('Invoice items')];

        if ($this->isPurchase()) {
            $attributes['customer_id'] = __('Supplier');
        }

        return $attributes;
    }

    private function isServicePurchase(): bool
    {
        if (! $this->isPurchase()) {
            return false;
        }

        $transactions = collect($this->input('transactions'));

        return $transactions->isNotEmpty() && $transactions->every(
            fn ($transaction) => ($transaction['item_type'] ?? null) === 'service'
        );
    }

    private function isPurchase(): bool
    {
        return in_array($this->effectiveInvoiceType(), ['buy', 'return_buy'], true);
    }

    private function effectiveInvoiceType(): ?string
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice ? $invoice->invoice_type->valueName() : $this->input('invoice_type');
    }
}
