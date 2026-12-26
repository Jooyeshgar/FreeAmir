<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Scopes\FiscalYearScope;
use Illuminate\Support\Collection;

class CostOfGoodsService
{
    public static function averageCostOnDate(Product $product, string $date): float
    {
        return self::costFromHistory($product, $date, self::averageCostHistory($product));
    }

    public static function costFromHistory(Product $product, string $date, array $history): float
    {
        foreach (array_reverse($history, true) as $movementDate => $cost) {
            if ($movementDate <= $date) {
                return $cost;
            }
        }

        return $history === [] ? (float) $product->average_cost : 0.0;
    }

    public static function averageCostHistory(Product $product): array
    {
        $items = InvoiceItem::query()
            ->where('itemable_type', Product::class)
            ->where('itemable_id', $product->id)
            ->whereHas('invoice', fn ($query) => $query
                ->where('fiscal_year_id', $product->fiscal_year_id)
                ->where('status', InvoiceStatus::APPROVED)
                ->where('invoice_type', '!=', InvoiceType::INVENTORY_ADJUSTMENT))
            ->with('invoice')
            ->get();

        $losses = InventoryAdjustment::query()->approvedLosses()
            ->where('product_id', $product->id)
            ->where('fiscal_year_id', $product->fiscal_year_id)
            ->with('invoice.items')
            ->get();

        return self::movementHistory($items, $losses);
    }

    public static function movementHistory(Collection $items, Collection $losses): array
    {
        $events = $items->map(fn (InvoiceItem $item) => [
            'date' => $item->invoice->date->toDateString(),
            'document' => $item->invoice->document_id ?? $item->invoice_id,
            'id' => $item->id,
            'cost' => (float) $item->cog_after,
        ])->concat($losses->map(fn (InventoryAdjustment $loss) => [
            'date' => $loss->invoice->date->toDateString(),
            'document' => $loss->invoice->document_id ?? $loss->invoice_id,
            'id' => $loss->id,
            'cost' => round($loss->productAverageAfterLoss(), 2),
        ]))->sortBy([['date', 'asc'], ['document', 'asc'], ['id', 'asc']]);

        return $events->pluck('cost', 'date')->all();
    }

    /**
     * Update the average cost of products based on invoice items and ancillary costs.
     *
     * This method calculates and updates the average cost for each product in an invoice by considering:
     * - The base cost from the invoice item (excluding VAT)
     * - Associated ancillary costs allocated to the product
     * - The previous cost of goods (COG) from the last invoice containing the product
     *
     * The average cost is calculated using the weighted average formula:
     * Average Cost = (Total Costs + Previous COG * Available Quantity) / (Available Quantity + New Quantity)
     *
     * @param  Invoice  $invoice  The invoice containing the items whose products need cost updates
     * @return void
     *
     * @throws \Exception May throw exceptions related to database operations during save
     */
    public static function updateProductsAverageCost(Invoice $invoice, ?int $reversedDocumentId = null)
    {
        if ($invoice->invoice_type === InvoiceType::SELL) {
            return;
        }

        foreach ($invoice->items as $invoiceItem) {
            if ($invoiceItem->itemable_type !== Product::class) {
                continue;
            }

            $product = $invoiceItem->itemable;

            if ($invoice->invoice_type === InvoiceType::BEGINNING_INVENTORY) {
                self::updateBeginningInventoryAverageCost($invoice, $invoiceItem, $product);

                continue;
            }

            $isReturnBuy = $invoice->invoice_type === InvoiceType::RETURN_BUY;

            if ($isReturnBuy && ! $invoice->status->isApproved()) {
                self::restoreAverageCostAfterUnapprovingReturnBuy($invoice, $invoiceItem, $product);

                continue;
            }

            $previousInvoice = $isReturnBuy ? $invoice->getReturnedInvoice() : self::getPreviousInvoice($invoice, $product->id);

            $loss = $isReturnBuy ? null : self::latestLossAfter($previousInvoice, $invoice, $product->id, $reversedDocumentId);
            if ($loss && ! $invoice->status->isApproved()) {
                $product->average_cost = $loss->productAverageAfterLoss();
                $product->save();

                continue;
            }

            $inputs = self::resolveCostCalculationInputs($invoice, $invoiceItem, $previousInvoice);
            if ($inputs === null) {
                $product->average_cost = 0;
                $product->save();

                continue;
            }

            $sign = $isReturnBuy ? -1 : 1;

            $baseCost = $sign * $inputs['baseCost'];
            $availableQuantity = $inputs['availableQuantity'];
            $newQuantity = $sign * $inputs['newQuantity'];
            $ancillaryCosts = $isReturnBuy ? $invoice->getReturnedInvoice()?->ancillaryCosts : $inputs['ancillaryCosts'];

            $sumAncillaryCosts = self::sumApprovedAncillaryCostsForProduct($ancillaryCosts, $product->id);
            $ancillaryCostsValue = $isReturnBuy ? ($sumAncillaryCosts / $invoiceItem->quantity_at) * $newQuantity : $sumAncillaryCosts;

            $totalCosts = $baseCost;
            $totalCosts += $ancillaryCostsValue;
            $totalCosts += $loss
                ? round($loss->productAverageAfterLoss(), 2) * $availableQuantity
                : self::sumPreviousCogContribution($invoice, $previousInvoice, $product->id, $availableQuantity);

            $denominator = $availableQuantity + $newQuantity;
            $product->average_cost = $denominator > 0 ? ($totalCosts / $denominator) : 0;
            $product->save();
        }
    }

    private static function updateBeginningInventoryAverageCost(Invoice $invoice, InvoiceItem $invoiceItem, Product $product): void
    {
        $quantity = (float) $invoiceItem->quantity;
        $baseCost = (float) $invoiceItem->amount - (float) ($invoiceItem->vat ?? 0);

        if ($invoice->status->isApproved()) {
            $quantityBefore = max(0.0, (float) $product->quantity - $quantity);
            $quantityAfter = $quantityBefore + $quantity;
            $valueAfter = ($quantityBefore * (float) $product->average_cost) + $baseCost;
            $product->average_cost = $quantityAfter > 0 ? $valueAfter / $quantityAfter : 0;
        } else {
            $quantityBefore = max(0.0, (float) $product->quantity);
            $quantityAfter = $quantityBefore + $quantity;
            $valueBefore = ((float) $invoiceItem->cog_after * $quantityAfter) - $baseCost;
            $product->average_cost = $quantityBefore > 0 ? max(0.0, $valueBefore / $quantityBefore) : 0;
        }

        $product->save();
    }

    private static function restoreAverageCostAfterUnapprovingReturnBuy(Invoice $invoice, InvoiceItem $invoiceItem, Product $product): void
    {
        $restoredQuantity = (float) $product->quantity;
        $currentQuantity = max(0.0, $restoredQuantity - (float) $invoiceItem->quantity);

        $returnedInvoice = $invoice->getReturnedInvoice();
        $ancillaryCosts = $returnedInvoice?->ancillaryCosts;
        $sumAncillaryCosts = self::sumApprovedAncillaryCostsForProduct($ancillaryCosts, $product->id);
        $quantityBeforeReturn = (float) $invoiceItem->quantity_at;
        $ancillaryCostPerUnit = $quantityBeforeReturn > 0 ? ($sumAncillaryCosts / $quantityBeforeReturn) : 0.0;

        $restoredValue = ((float) $product->average_cost * $currentQuantity)
            + ((float) $invoiceItem->amount - (float) ($invoiceItem->vat ?? 0))
            + ($ancillaryCostPerUnit * (float) $invoiceItem->quantity);

        $product->average_cost = $restoredQuantity > 0 ? ($restoredValue / $restoredQuantity) : 0;
        $product->save();
    }

    /**
     * @return array{baseCost: float, availableQuantity: float, newQuantity: float, ancillaryCosts: mixed}|null
     */
    private static function resolveCostCalculationInputs(Invoice $invoice, InvoiceItem $invoiceItem, ?Invoice $previousInvoice): ?array
    {
        // Voiding a sell invoice fully reverses the sale, so inventory returns at the
        // original COG snapshot stored on the sell item rather than the selling price.
        if ($invoice->status->isApproved() && $invoice->invoice_type === InvoiceType::VOID) {
            return [
                'baseCost' => (float) $invoiceItem->cog_after * (float) $invoiceItem->quantity,
                'availableQuantity' => (float) self::sumQuantityApprovedPreviousInvoices($invoice, $invoiceItem),
                'newQuantity' => (float) $invoiceItem->quantity,
                'ancillaryCosts' => collect(),
            ];
        }

        // use current invoice item and invoice ancillary costs.
        if ($invoice->status->isApproved()) {
            return [
                'baseCost' => (float) $invoiceItem->amount - (float) ($invoiceItem->vat ?? 0),
                'availableQuantity' => (float) self::sumQuantityApprovedPreviousInvoices($invoice, $invoiceItem),
                'newQuantity' => (float) $invoiceItem->quantity,
                'ancillaryCosts' => $invoice->ancillaryCosts,
            ];
        }

        // fall back to previous invoice snapshot; if none exists, caller resets avg cost.
        if (! $previousInvoice) {
            return null;
        }

        $previousInvoiceItem = $previousInvoice->items->where('itemable_id', $invoiceItem->itemable_id)->first();
        if (! $previousInvoiceItem) {
            return null;
        }

        if ($previousInvoice->invoice_type === InvoiceType::BEGINNING_INVENTORY) {
            $quantityAfterBeginningInventory = (float) $previousInvoiceItem->quantity_at + (float) $previousInvoiceItem->quantity;

            return [
                'baseCost' => (float) $previousInvoiceItem->cog_after * $quantityAfterBeginningInventory,
                'availableQuantity' => 0.0,
                'newQuantity' => $quantityAfterBeginningInventory,
                'ancillaryCosts' => collect(),
            ];
        }

        return [
            'baseCost' => (float) $previousInvoiceItem->amount - (float) ($previousInvoiceItem->vat ?? 0),
            'availableQuantity' => $previousInvoiceItem->quantity_at,
            'newQuantity' => (float) $previousInvoiceItem->quantity,
            'ancillaryCosts' => $previousInvoice->ancillaryCosts,
        ];
    }

    private static function sumQuantityApprovedPreviousInvoices(Invoice $invoice, InvoiceItem $invoiceItem): float
    {
        $buildQuery = function (array $invoiceTypes) use ($invoice, $invoiceItem) {
            return Invoice::whereIn('invoice_type', $invoiceTypes)
                ->where('status', InvoiceStatus::APPROVED)
                ->where(function ($q) use ($invoice) {
                    $q->where('date', '<', $invoice->date)
                        ->orWhere(function ($q2) use ($invoice) {
                            $q2->where('date', $invoice->date)
                                ->where('id', '<', $invoice->id);
                        });
                })
                ->whereHas('items', function ($query) use ($invoiceItem) {
                    $query->where('itemable_id', $invoiceItem->itemable_id)
                        ->where('itemable_type', Product::class);
                })
                ->with(['items' => function ($query) use ($invoiceItem) {
                    $query->where('itemable_id', $invoiceItem->itemable_id)
                        ->where('itemable_type', Product::class);
                }])
                ->get()
                ->flatMap->items
                ->sum('quantity');
        };

        $totalIncomingQuantity = (float) $buildQuery([InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY]);
        $totalOutgoingQuantity = (float) $buildQuery([InvoiceType::SELL, InvoiceType::RETURN_BUY]);

        $lossQuantity = InventoryAdjustment::query()->approvedLosses()
            ->where('product_id', $invoiceItem->itemable_id)
            ->whereHas('invoice', fn ($query) => $query->whereDate('date', '<', $invoice->date->toDateString())
                ->orWhere(fn ($sameDay) => $sameDay->whereDate('date', $invoice->date->toDateString())
                    ->where('document_id', '<', $invoice->document_id)))
            ->sum('quantity');

        return $totalIncomingQuantity - $totalOutgoingQuantity - (float) $lossQuantity;
    }

    private static function latestLossAfter(?Invoice $previousInvoice, Invoice $invoice, int $productId, ?int $reversedDocumentId): ?InventoryAdjustment
    {
        $postingId = $invoice->document_id ?? $reversedDocumentId;

        return InventoryAdjustment::withoutGlobalScope(FiscalYearScope::class)->approvedLosses()
            ->where('inventory_adjustments.fiscal_year_id', $invoice->fiscal_year_id)
            ->join('invoices', 'invoices.id', '=', 'inventory_adjustments.invoice_id')
            ->where('inventory_adjustments.product_id', $productId)
            ->whereNotNull('inventory_adjustments.product_cost_before')
            ->where(function ($query) use ($invoice, $postingId) {
                $date = $invoice->date->toDateString();
                $query->whereDate('invoices.date', '<', $date)
                    ->orWhere(fn ($sameDay) => $sameDay->whereDate('invoices.date', $date)
                        ->where($postingId === null ? 'invoices.id' : 'invoices.document_id', '<', $postingId ?? $invoice->id));
            })
            ->when($previousInvoice, function ($query, Invoice $previous) {
                $date = $previous->date->toDateString();
                $query->where(fn ($later) => $later->whereDate('invoices.date', '>', $date)
                    ->orWhere(fn ($sameDay) => $sameDay->whereDate('invoices.date', $date)
                        ->where($previous->document_id === null ? 'invoices.id' : 'invoices.document_id', '>', $previous->document_id ?? $previous->id)));
            })
            ->orderByDesc('invoices.date')
            ->orderByDesc('invoices.document_id')
            ->first(['inventory_adjustments.*']);
    }

    private static function sumApprovedAncillaryCostsForProduct($ancillaryCosts, int $productId): float
    {
        if ($ancillaryCosts === null || $ancillaryCosts->isEmpty()) {
            return 0.0;
        }

        $ancillaryCosts->loadMissing('items');

        // without VAT
        return (float) $ancillaryCosts->where('status', InvoiceStatus::APPROVED)->flatMap->items->where('product_id', $productId)->sum('amount');
    }

    private static function sumPreviousCogContribution(Invoice $invoice, ?Invoice $previousInvoice, int $productId, float $availableQuantity): float
    {
        if (! $previousInvoice) {
            return 0.0;
        }

        // Incoming invoice recalculations need the historical COG snapshot. A return buy
        // removes value from the current inventory pool, so it keeps the current average.
        if ($invoice->status->isApproved()) {
            $previousInvoiceItem = $previousInvoice->items->where('itemable_id', $productId)->first();

            if (! $previousInvoiceItem) {
                return 0.0;
            }

            $previousAverageCost = $invoice->invoice_type === InvoiceType::RETURN_BUY
                ? (float) $previousInvoiceItem->itemable->average_cost
                : (float) $previousInvoiceItem->cog_after;

            return $previousAverageCost * $availableQuantity;
        }

        // Unapproved calculation uses the previous one of previous invoice item's COG.
        $previousPreviousInvoice = self::getPreviousInvoice($previousInvoice, $productId);
        $loss = self::latestLossAfter($previousPreviousInvoice, $previousInvoice, $productId, null);
        if ($loss) {
            return round($loss->productAverageAfterLoss(), 2) * $availableQuantity;
        }

        if (! $previousPreviousInvoice) {
            return 0.0;
        }

        $previousPreviousInvoiceItem = $previousPreviousInvoice->items->where('itemable_id', $productId)->first();

        return $previousPreviousInvoiceItem ? (float) $previousPreviousInvoiceItem->cog_after * $availableQuantity : 0.0;
    }

    /**
     * Refresh product average cost after items are deleted from a buy invoice.
     *
     * This method resets the average cost of products to the cost from the previous buy invoice
     * before the given invoice date. It can handle both full invoice deletion and partial item deletion.
     *
     * @param  Invoice  $invoice  The invoice from which items were deleted
     * @param  array|null  $excludeItemIds  Optional array of item IDs to exclude (keep). If provided, only items NOT in this array will be processed.
     */
    public static function refreshProductCOGAfterItemsDeletion(Invoice $invoice, ?array $excludeItemIds = null): void
    {
        if ($invoice->invoice_type === InvoiceType::SELL) {
            return;
        }

        // Get items to process based on whether we're excluding certain items
        $itemsToProcess = $excludeItemIds !== null
            ? $invoice->items()->whereNotIn('id', $excludeItemIds)->get()
            : $invoice->items;

        $productIds = $itemsToProcess->where('itemable_type', Product::class)->pluck('itemable_id')->toArray();

        if (empty($productIds)) {
            return;
        }

        $products = Product::whereIn('id', $productIds)->get();

        foreach ($products as $product) {
            $lastInvoiceItem = InvoiceItem::whereHas('invoice', function ($query) use ($invoice, $product) {
                $query->whereIn('invoice_type', [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::RETURN_BUY, InvoiceType::VOID])
                    ->where('date', '<', $invoice->date)
                    ->whereHas('items', function ($q) use ($product) {
                        $q->where('itemable_type', Product::class)
                            ->where('itemable_id', $product->id);
                    })->orderByDesc('date');
            })->first();

            $product->average_cost = $lastInvoiceItem ? $lastInvoiceItem->cog_after : 0;
            $product->save();
        }
    }

    /**
     * Calculate gross profit for a sale invoice item.
     */
    public static function calculateGrossProfit(InvoiceItem $invoiceItem)
    {
        $sellingPrice = (float) $invoiceItem->unit_price;
        $cost = (float) ($invoiceItem->cog_after ?? 0);
        $quantity = (float) $invoiceItem->quantity;

        return ($sellingPrice - $cost) * $quantity;
    }

    /**
     * Get the total cost value of current inventory for a product.
     */
    public static function getInventoryValue(Product $product)
    {
        return (float) $product->quantity * (float) ($product->average_cost ?? 0);
    }

    private static function getPreviousInvoice(Invoice $invoice, $productId)
    {
        $allowedInvoiceTypes = match ($invoice->invoice_type) {
            InvoiceType::BUY => [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY],
            InvoiceType::RETURN_SELL => [InvoiceType::RETURN_SELL, InvoiceType::BUY, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY],
            InvoiceType::VOID => [InvoiceType::VOID, InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::BEGINNING_INVENTORY],
            InvoiceType::BEGINNING_INVENTORY => [InvoiceType::BEGINNING_INVENTORY, InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID],
            InvoiceType::SELL => [InvoiceType::SELL, InvoiceType::RETURN_BUY],
            InvoiceType::RETURN_BUY => [InvoiceType::RETURN_BUY, InvoiceType::SELL],
            default => [],
        };

        return Invoice::where('status', InvoiceStatus::APPROVED)
            ->where(function ($query) use ($invoice) {
                $query->where('date', '<', $invoice->date)
                    ->orWhere(function ($sameDateQuery) use ($invoice) {
                        $sameDateQuery->where('date', $invoice->date)
                            ->where('id', '<', $invoice->id);
                    });
            })
            ->whereIn('invoice_type', $allowedInvoiceTypes)
            ->whereHas('items', fn ($query) => $query->where('itemable_id', $productId)
                                                                            && $query->where('itemable_type', Product::class))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();
    }
}
