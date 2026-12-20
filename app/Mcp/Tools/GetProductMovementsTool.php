<?php

namespace App\Mcp\Tools;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Mcp\Support\ContextResolver;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Response;

class GetProductMovementsTool extends AccountingTool
{
    protected string $name = 'get_product_movements';

    protected string $description = 'List invoices and approved inventory adjustments for one product (by product ID or exact product code) in a date range: per movement date, invoice number, type, quantity, unit price, discount, amount, stock before/after and cost of goods after. Only approved, partially paid and paid invoices count. Void invoices appear by default and include the original invoice number as returned_invoice_number when available. Type filters select the displayed movements while stock balances still account for all stock events. For company-wide stock, a zero or missing invoice_items.quantity_at that disagrees with the running balance uses the running balance and is marked as reconstructed; a zero that agrees is marked zero_snapshot. Stock is assumed constant between movements. With group_by=month it also returns per Jalali month purchases, sales and returns, the number of days the product was in stock, and sales per day in stock. days_counted is the number of days evaluated (through today), not the full period length. Stock days and normalized rates use dates through today. Monthly purchase/sales/return figures only cover the requested types; net sales and sales rates always use all sales and sales returns and also deduct approved voids on their void date, so a void of a sale from an earlier month can make the net sales of the void month negative. Amounts use the selected company currency.';

    protected array $permissionGroups = [['invoices.show']];

    private const MOVEMENT_TYPES = [InvoiceType::BUY, InvoiceType::SELL, InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID];

    private const ADJUSTMENT_TYPE = 'inventory_adjustment';

    private function movementTypes(): array
    {
        return [...array_map(fn (InvoiceType $type) => $type->valueName(), self::MOVEMENT_TYPES), self::ADJUSTMENT_TYPE];
    }

    // Invoice stock snapshots, invoice quantities and transfer quantities store two decimal places.
    private const STOCK_QUANTITY_SCALE = 2;

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->min(1)->description('Product ID (provide product_id or code).'),
            'code' => $schema->string()->max(50)->description('Exact product code (provide product_id or code).'),
            'types' => $schema->array()->items($schema->string()->enum($this->movementTypes()))->description('Movement types to include. Defaults to all types.'),
            'period' => $schema->string()->description('Reporting period: current_month, previous_month, or fiscal_year (default).')->enum(['current_month', 'previous_month', 'fiscal_year']),
            'month' => $schema->integer()->min(1)->max(12)->description('Jalali month number from 1 to 12 in the selected fiscal year.'),
            'jalali_from' => $schema->string()->description('Optional Jalali range start, YYYY/MM/DD. Requires jalali_to; overrides period and month. The range must overlap the selected fiscal year.'),
            'jalali_to' => $schema->string()->description('Optional Jalali range end, YYYY/MM/DD (inclusive). Requires jalali_from.'),
            'warehouse_id' => $schema->integer()->min(1)->description('Optional warehouse ID. Stock is then computed for that warehouse only (rebuilt from its invoices and warehouse transfers); defaults to total across warehouses.'),
            'group_by' => $schema->string()->description('Set to month to add Jalali monthly totals for the requested range, with days in stock and sales per day in stock calculated through today.')->enum(['month']),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'fiscal_year_id' => $schema->integer()->min(1)->description('Optional authorized fiscal year ID.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'product_id' => ['required_without:arguments.code', 'integer', 'min:1'],
            'code' => ['required_without:arguments.product_id', 'string', 'max:50'],
            'types' => ['sometimes', 'array', 'min:1'],
            'types.*' => ['string', 'in:'.implode(',', $this->movementTypes())],
            'period' => ['sometimes', 'string', 'in:current_month,previous_month,fiscal_year'],
            'month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'jalali_from' => ['required_with:arguments.jalali_to', 'string', 'regex:#^\d{4}[/-]\d{1,2}[/-]\d{1,2}$#'],
            'jalali_to' => ['required_with:arguments.jalali_from', 'string', 'regex:#^\d{4}[/-]\d{1,2}[/-]\d{1,2}$#'],
            'warehouse_id' => ['sometimes', 'integer', 'min:1'],
            'group_by' => ['sometimes', 'string', 'in:month'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $contextBlock = ContextResolver::getCurrentContext($fiscalYear);
        $currency = $contextBlock['active_fiscal_year']['currency'];

        $productQuery = Product::query()->where('fiscal_year_id', $fiscalYear->id);
        if (isset($arguments['product_id'])) {
            $productQuery->where('id', (int) $arguments['product_id']);
        }
        if (isset($arguments['code'])) {
            $productQuery->where('code', trim((string) $arguments['code']));
        }
        $product = $productQuery->first();
        if (! $product) {
            return $this->error(__('Product not found in the selected fiscal year.'));
        }

        $warehouseId = isset($arguments['warehouse_id']) ? (int) $arguments['warehouse_id'] : null;
        if ($warehouseId !== null && ! Warehouse::query()->where('fiscal_year_id', $fiscalYear->id)->whereKey($warehouseId)->exists()) {
            return $this->error(__('Warehouse not found in the selected fiscal year.'));
        }

        $types = array_values(array_unique($arguments['types'] ?? $this->movementTypes()));

        $fiscalYearPeriod = ContextResolver::resolvePeriod([], $fiscalYear);
        [$start, $end, $periodMode] = $this->resolveRange($arguments, $fiscalYear, $fiscalYearPeriod);

        $events = $this->stockEvents($product, $warehouseId);
        $movements = [];
        $reconstructed = false;
        $balance = 0.0;
        $timeline = [];
        $voids = [];
        $netSales = [];
        foreach ($events as $event) {
            if ($event['kind'] === 'transfer') {
                $before = $event['ambiguous'] ? $balance : ($event['stock_before'] ?? $balance);
                $after = round($before + $event['delta'], self::STOCK_QUANTITY_SCALE);
                $timeline[] = [$event['date'], $before, $after, $event['delta'], $event['ambiguous']];
                $balance = $after;

                continue;
            }

            if ($event['kind'] === 'adjustment') {
                $adjustment = $event['adjustment'];
                // A snapshot on an unordered day may already include other movements from that day.
                $before = $event['ambiguous'] ? $balance : ($event['stock_before'] ?? $balance);
                $after = round($before + $event['delta'], self::STOCK_QUANTITY_SCALE);
                $timeline[] = [$event['date'], $before, $after, $event['delta'], $event['ambiguous']];
                $balance = $after;

                if ($event['date'] >= $start && $event['date'] <= $end && in_array(self::ADJUSTMENT_TYPE, $types, true)) {
                    $movements[] = [
                        'date' => $event['date'],
                        'jalali_date' => gregorian_to_jalali_date($event['date'], '/', '-') ?: null,
                        'adjustment_id' => $adjustment->id,
                        'invoice_id' => $adjustment->invoice_id,
                        'invoice_number' => $adjustment->invoice->number,
                        'document_id' => $adjustment->invoice->document_id,
                        'type' => __('Inventory Adjustment'),
                        'type_code' => self::ADJUSTMENT_TYPE,
                        'reason' => $adjustment->reason->value,
                        'destination' => $adjustment->destination->value,
                        'warehouse_id' => $adjustment->warehouse_id,
                        'destination_warehouse_id' => $adjustment->destination_warehouse_id,
                        'quantity' => (float) $adjustment->quantity,
                        'stock_delta' => $event['delta'],
                        'unit_cost' => (float) $adjustment->unit_cost,
                        'amount' => round((float) $adjustment->unit_cost * (float) $adjustment->quantity, 2),
                        'stock_before' => $event['ambiguous'] ? null : $before,
                        'stock_after' => $event['ambiguous'] ? null : $after,
                        'stock_source' => $event['ambiguous'] ? 'ambiguous' : ($event['stock_before'] === null ? 'reconstructed' : 'recorded'),
                    ];
                }

                continue;
            }

            $item = $event['item'];
            $invoice = $event['invoice'];
            $delta = $event['delta'];
            $stored = (float) $item->quantity_at;
            // Legacy rows default to zero, so a zero value cannot establish snapshot provenance.
            $useStored = ! $event['ambiguous'] && $warehouseId === null && $stored !== 0.0;
            // A stored zero that agrees with the running balance (typical restock into empty stock) gives the
            // same value either way, so it is reliable and does not count as a reconstruction.
            $zeroSnapshot = $warehouseId === null && ! $useStored && $balance === 0.0;
            $before = $useStored ? $stored : $balance;
            $after = round($before + $delta, self::STOCK_QUANTITY_SCALE);
            $balance = $after;
            $timeline[] = [$event['date'], $before, $after, $delta, $event['ambiguous']];

            if (! $useStored && ! $zeroSnapshot) {
                $reconstructed = true;
            }
            if ($invoice->invoice_type === InvoiceType::VOID) {
                // Approved voids reverse sales on their own date, regardless of the requested movement types.
                $voids[] = ['date' => $event['date'], 'quantity' => (float) $item->quantity, 'amount' => (float) $item->amount];
            }
            if ($event['date'] >= $start && $event['date'] <= $end && in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_SELL], true)) {
                // Net sales always use every sale and sales return, regardless of the requested types.
                $netSales[] = ['date' => $event['date'], 'sign' => $invoice->invoice_type === InvoiceType::SELL ? 1 : -1, 'quantity' => (float) $item->quantity, 'amount' => (float) $item->amount];
            }
            if ($event['date'] < $start || $event['date'] > $end || ! in_array($invoice->invoice_type->valueName(), $types, true)) {
                continue;
            }

            $movement = [
                'date' => $event['date'],
                'jalali_date' => gregorian_to_jalali_date($event['date'], '/', '-') ?: null,
                'invoice_id' => (int) $invoice->id,
                'invoice_number' => $invoice->number,
                'type' => $invoice->invoice_type->label(),
                'type_code' => $invoice->invoice_type->valueName(),
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'amount' => (float) $item->amount,
                'stock_before' => $event['ambiguous'] ? null : $before,
                'stock_after' => $event['ambiguous'] ? null : $after,
                // Sales returns and voids can store the original sale's item cost.
                'cog_after' => in_array($invoice->invoice_type, [InvoiceType::RETURN_SELL, InvoiceType::VOID], true) ? null : (float) $item->cog_after,
                'stock_source' => $event['ambiguous'] ? 'ambiguous' : ($useStored ? 'recorded' : ($zeroSnapshot ? 'zero_snapshot' : 'reconstructed')),
            ];
            if ($invoice->invoice_type === InvoiceType::VOID) {
                $movement['returned_invoice_number'] = $invoice->voidedInvoice?->number;
            }
            $movements[] = $movement;
        }

        $data = [
            'context' => $contextBlock,
            'currency' => $currency,
            'product' => ['id' => (int) $product->id, 'code' => $product->code, 'name' => $product->name],
            'warehouse_id' => $warehouseId,
            'period' => ['mode' => $periodMode, 'start_date' => $start, 'end_date' => $end],
            'filter_applied' => [
                'types' => $types,
                'status_codes' => [InvoiceStatus::APPROVED->valueName()],
            ],
            'stock_reconstructed' => $reconstructed,
            'stock_note' => __('Stock is assumed constant between inventory movements. Rows with stock_source=reconstructed use the cumulative stock history. Rows with stock_source=zero_snapshot have a stored zero that agrees with the cumulative history. Rows with stock_source=ambiguous have no reliable order for movements on the same date.'),
            'movements' => $movements,
        ];

        if (($arguments['group_by'] ?? null) === 'month') {
            $data['monthly'] = $this->monthly($fiscalYear, $start, $end, $movements, $timeline, $voids, $netSales);
        }

        $data['human_summary'] = __('Product :name (code :code): :count movements between :start and :end.', [
            'name' => $product->name,
            'code' => $product->code ?: '-',
            'count' => count($movements),
            'start' => $start,
            'end' => $end,
        ]);

        return $this->success($data);
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function resolveRange(array $arguments, FiscalYear $fiscalYear, array $fiscalYearPeriod): array
    {
        if (isset($arguments['jalali_from'])) {
            $start = $this->jalaliToGregorian($arguments['jalali_from']);
            $end = $this->jalaliToGregorian($arguments['jalali_to']);
            if ($start > $end) {
                throw new InvalidArgumentException(__('The start date must not be after the end date.'));
            }
            $mode = 'custom';
        } else {
            $period = ContextResolver::resolvePeriod($arguments, $fiscalYear);
            $start = $period['start_date'];
            $end = $period['end_date'];
            $mode = $period['mode'];
        }

        // Invoices are scoped to the fiscal year, so clamp the range to it.
        $start = max($start, $fiscalYearPeriod['start_date']);
        $end = min($end, $fiscalYearPeriod['end_date']);
        if ($start > $end) {
            throw new InvalidArgumentException(__('The date range must overlap the selected fiscal year.'));
        }

        return [$start, $end, $mode];
    }

    private function jalaliToGregorian(string $jalali): string
    {
        [$y, $m, $d] = array_map('intval', preg_split('#[/-]#', $jalali));
        if ($m < 1 || $m > 12 || $d < 1 || $d > getDaysInJalaliMonth($y, $m)) {
            throw new InvalidArgumentException(__('Invalid Jalali date: :date', ['date' => $jalali]));
        }
        $g = jalali_to_gregorian($y, $m, $d);

        return sprintf('%04d-%02d-%02d', $g[0], $g[1], $g[2]);
    }

    /**
     * Chronological stock-affecting events of the product (all counted invoice types, plus warehouse
     * transfers when a warehouse filter is applied).
     *
     * @return array<int, array<string, mixed>>
     */
    private function stockEvents(Product $product, ?int $warehouseId): array
    {
        $invoices = Invoice::query()
            ->withCasts(['number' => 'decimal:2'])
            ->where('status', InvoiceStatus::APPROVED)
            ->whereIn('invoice_type', array_map(fn (InvoiceType $type) => $type->value, [
                InvoiceType::BUY, InvoiceType::SELL, InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY,
            ]))
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->with('document:id,created_at')
            ->with(['voidedInvoice' => fn ($query) => $query->select('id', 'number')->withCasts(['number' => 'decimal:2'])])
            ->whereHas('items', fn ($query) => $query->where('itemable_type', Product::class)->where('itemable_id', $product->id))
            ->with(['items' => fn ($query) => $query->where('itemable_type', Product::class)->where('itemable_id', $product->id)->orderBy('id')])
            ->get();

        $events = [];
        foreach ($invoices as $invoice) {
            $type = $invoice->invoice_type;
            $sign = in_array($type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true) ? -1 : 1;
            $date = $invoice->date->toDateString();
            $postedAt = $invoice->document?->created_at;
            foreach ($invoice->items as $item) {
                $events[$date][] = [
                    'kind' => 'invoice',
                    'date' => $date,
                    'posting_time' => $postedAt?->toDateString() === $date ? $postedAt->format('H:i:s') : null,
                    'document_id' => $invoice->document?->id,
                    'id' => (int) $invoice->id,
                    'item_id' => (int) $item->id,
                    'invoice' => $invoice,
                    'item' => $item,
                    'delta' => $sign * (float) $item->quantity,
                ];
            }
        }

        $adjustments = InventoryAdjustment::query()->where('product_id', $product->id)->whereNotNull('approved_at')
            ->with(['invoice' => fn ($query) => $query->select('id', 'number', 'date', 'document_id')->withCasts(['number' => 'decimal:2'])])->get();
        foreach ($adjustments as $adjustment) {
            $destinationId = $adjustment->destination_warehouse_id;
            if ($warehouseId !== null && $warehouseId !== $adjustment->warehouse_id && $warehouseId !== $destinationId) {
                continue;
            }

            $isLoss = $adjustment->destination === InventoryAdjustmentReason::LOSS;
            $delta = match (true) {
                $warehouseId === null => $isLoss ? -(float) $adjustment->quantity : 0.0,
                $warehouseId === $destinationId => (float) $adjustment->quantity,
                default => -(float) $adjustment->quantity,
            };
            $before = match (true) {
                $warehouseId === null => $adjustment->stock_before,
                $warehouseId === $destinationId => $adjustment->destination_stock_before,
                default => $adjustment->source_stock_before,
            };
            $date = $adjustment->invoice->date->toDateString();
            $events[$date][] = [
                'kind' => 'adjustment',
                'date' => $date,
                'posting_time' => $adjustment->approved_at->toDateString() === $date ? $adjustment->approved_at->format('H:i:s') : null,
                'document_id' => $adjustment->invoice->document_id,
                'id' => $adjustment->id,
                'item_id' => 0,
                'delta' => $delta,
                'stock_before' => $before === null ? null : (float) $before,
                'adjustment' => $adjustment,
            ];
        }

        if ($warehouseId !== null) {
            $transfers = WarehouseTransfer::query()
                ->where('product_id', $product->id)
                ->where(fn ($query) => $query->where('from_warehouse_id', $warehouseId)->orWhere('to_warehouse_id', $warehouseId))
                ->get();
            foreach ($transfers as $transfer) {
                $date = $transfer->transferred_at->toDateString();
                $postedAt = $transfer->created_at;
                $isDestination = (int) $transfer->to_warehouse_id === $warehouseId;
                $before = $isDestination ? $transfer->destination_stock_before : $transfer->source_stock_before;
                $events[$date][] = [
                    'kind' => 'transfer',
                    'date' => $date,
                    'posting_time' => $postedAt?->toDateString() === $date ? $postedAt->format('H:i:s') : null,
                    'document_id' => null,
                    'id' => (int) $transfer->id,
                    'item_id' => 0,
                    'delta' => ($isDestination ? 1 : -1) * (float) $transfer->quantity,
                    'stock_before' => $before === null ? null : (float) $before,
                ];
            }
        }

        ksort($events);
        $ordered = [];
        foreach ($events as $dayEvents) {
            $dayEvents = collect($dayEvents);
            $mixed = $dayEvents->pluck('kind')->unique()->count() > 1;
            $sort = ['kind', 'id', 'item_id'];
            $ambiguous = false;
            if ($mixed && $dayEvents->every(fn ($event) => $event['document_id'] !== null)) {
                $sort = ['document_id', 'id', 'item_id'];
            } elseif ($mixed) {
                // Effective-day timestamps order transfers relative to documents unless they tie.
                $ambiguous = $dayEvents->contains('posting_time', null)
                    || $dayEvents->groupBy('posting_time')->contains(fn ($group) => $group->pluck('kind')->unique()->count() > 1
                        && $group->contains('document_id', null));
                if (! $ambiguous) {
                    $sort = ['posting_time', 'document_id', 'id', 'item_id'];
                }
            }
            foreach ($dayEvents->sortBy($sort) as $event) {
                $ordered[] = $event + ['ambiguous' => $ambiguous];
            }
        }

        return $ordered;
    }

    /**
     * @param  array<int, array<string, mixed>>  $movements
     * @param  array<int, array{0: string, 1: float, 2: float, 3: float, 4: bool}>  $timeline
     * @param  array<int, array{date: string, quantity: float, amount: float}>  $voids
     * @param  array<int, array{date: string, sign: int, quantity: float, amount: float}>  $netSales
     * @return array<int, array<string, mixed>>
     */
    private function monthly(FiscalYear $fiscalYear, string $start, string $end, array $movements, array $timeline, array $voids = [], array $netSales = []): array
    {
        $today = now()->format('Y-m-d');
        $rows = [];
        $index = 0;
        $balanceBefore = 0.0;
        $calendarTimezone = new DateTimeZone('UTC');

        for ($m = 1; $m <= 12; $m++) {
            $range = ContextResolver::getJalaliMonthGregorianRange((int) $fiscalYear->year, $m);
            $from = max($range['start'], $start);
            $to = min($range['end'], $end);
            if ($from > $to) {
                continue;
            }
            // Days that have not happened yet are neither in nor out of stock.
            $countTo = min($to, $today);

            $daysInStock = 0;
            $daysCounted = 0;
            $uncertainStockDays = false;
            $lastDay = new DateTimeImmutable($countTo, $calendarTimezone);
            for ($day = new DateTimeImmutable($from, $calendarTimezone); $day <= $lastDay; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                while (isset($timeline[$index]) && $timeline[$index][0] < $date) {
                    $balanceBefore = $timeline[$index][2];
                    $index++;
                }
                $opening = $balanceBefore;
                $hadStock = $opening > 0;
                $ambiguous = false;
                $incoming = 0.0;
                while (isset($timeline[$index]) && $timeline[$index][0] === $date) {
                    [, $before, $balanceBefore, $delta, $ambiguous] = $timeline[$index++];
                    $hadStock = $hadStock || $before > 0 || $balanceBefore > 0;
                    $incoming += max(0, $delta);
                }
                if ($ambiguous) {
                    $hadStock = $opening > 0 || $balanceBefore > 0;
                    $possiblePeak = round($opening + $incoming, self::STOCK_QUANTITY_SCALE);
                    $uncertainStockDays = $uncertainStockDays || (! $hadStock && $possiblePeak > 0);
                }
                $daysCounted++;
                if ($hadStock) {
                    $daysInStock++;
                }
            }

            $sum = ['buy' => [0.0, 0.0], 'return_buy' => [0.0, 0.0], 'sell' => [0.0, 0.0], 'return_sell' => [0.0, 0.0]];
            $netQuantity = $netAmount = $elapsedNetQuantity = $elapsedNetAmount = 0.0;
            foreach ($movements as $movement) {
                if ($movement['type_code'] === 'void' || $movement['date'] < $from || $movement['date'] > $to) {
                    continue;
                }

                $type = $movement['type_code'];
                if (isset($sum[$type])) {
                    $sum[$type][0] += $movement['quantity'];
                    $sum[$type][1] += $movement['amount'];
                }
            }
            foreach ($netSales as $sale) {
                if ($sale['date'] < $from || $sale['date'] > $to) {
                    continue;
                }
                $netQuantity += $sale['sign'] * $sale['quantity'];
                $netAmount += $sale['sign'] * $sale['amount'];
                if ($sale['date'] <= $countTo) {
                    $elapsedNetQuantity += $sale['sign'] * $sale['quantity'];
                    $elapsedNetAmount += $sale['sign'] * $sale['amount'];
                }
            }
            $voidQuantity = $voidAmount = $elapsedVoidQuantity = $elapsedVoidAmount = 0.0;
            foreach ($voids as $void) {
                if ($void['date'] < $from || $void['date'] > $to) {
                    continue;
                }
                $voidQuantity += $void['quantity'];
                $voidAmount += $void['amount'];
                if ($void['date'] <= $countTo) {
                    $elapsedVoidQuantity += $void['quantity'];
                    $elapsedVoidAmount += $void['amount'];
                }
            }
            $elapsedNetQuantity -= $elapsedVoidQuantity;
            $elapsedNetAmount -= $elapsedVoidAmount;

            $rows[] = [
                'month_number' => $m,
                'month_name' => __(ContextResolver::MONTH_NAMES[$m]),
                'start_date' => $from,
                'end_date' => $to,
                'days_counted' => $daysCounted,
                'days_in_stock' => $uncertainStockDays ? null : $daysInStock,
                'purchases_quantity' => $sum['buy'][0],
                'purchases_amount' => $sum['buy'][1],
                'purchase_returns_quantity' => $sum['return_buy'][0],
                'purchase_returns_amount' => $sum['return_buy'][1],
                'sales_quantity' => $sum['sell'][0],
                'sales_amount' => $sum['sell'][1],
                'sales_returns_quantity' => $sum['return_sell'][0],
                'sales_returns_amount' => $sum['return_sell'][1],
                'sales_voids_quantity' => $voidQuantity,
                'sales_voids_amount' => $voidAmount,
                'net_sales_quantity' => $netQuantity - $voidQuantity,
                'net_sales_amount' => $netAmount - $voidAmount,
                'sales_quantity_per_day_in_stock' => ! $uncertainStockDays && $daysInStock > 0 ? round($elapsedNetQuantity / $daysInStock, 4) : null,
                'sales_amount_per_day_in_stock' => ! $uncertainStockDays && $daysInStock > 0 ? round($elapsedNetAmount / $daysInStock, 2) : null,
            ];
        }

        return $rows;
    }
}
