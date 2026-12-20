<?php

namespace App\Services;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\AncillaryCost;
use App\Models\AncillaryCostItem;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductService
{
    public function __construct(private readonly SubjectService $subjectService) {}

    /**
     * Shared product search/filter used by both the REST API and the MCP read tools.
     */
    public static function searchQuery(array $filters = []): Builder
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $groupId = isset($filters['group_id']) && $filters['group_id'] !== null && $filters['group_id'] !== '' ? (int) $filters['group_id'] : null;

        $query = Product::query()
            ->with('productGroup:id,name');

        if ($groupId !== null && $groupId > 0) {
            $query->where('group', $groupId);
        }

        $externalSku = isset($filters['external_sku']) && $filters['external_sku'] !== null
            ? trim((string) $filters['external_sku'])
            : '';
        if ($externalSku !== '') {
            $query->where('external_sku', $externalSku);
        }

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($search, $escaped) {
                $q->where('name', 'like', "%{$escaped}%")
                    ->orWhere('code', 'like', "%{$escaped}%")
                    ->orWhere('external_sku', 'like', "%{$escaped}%");

                if (ctype_digit($search) && (int) $search > 0) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        return $query->orderBy('code')->orderBy('id');
    }

    public static function formatSummary(Product $product): array
    {
        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'code' => $product->code !== null ? (string) $product->code : null,
            'external_sku' => $product->external_sku,
            'group_id' => $product->group !== null ? (int) $product->group : null,
            'group_name' => $product->productGroup?->name,
            'selling_price' => (float) ($product->selling_price ?? 0),
            'vat' => (float) ($product->vat ?? 0),
            'quantity' => (float) ($product->quantity ?? 0),
            'quantity_warning' => (float) ($product->quantity_warning ?? 0),
            'oversell' => (bool) $product->oversell,
            'location' => $product->location,
            'description' => $product->description,
        ];
    }

    public static function formatDetail(Product $product, string $currency): array
    {
        $warehouseStocks = $product->warehouseStocks->map(fn ($stock): array => [
            'warehouse_id' => (int) $stock->warehouse_id,
            'warehouse_name' => $stock->warehouse?->name,
            'quantity' => (float) ($stock->quantity ?? 0),
            'average_cost' => (float) ($stock->average_cost ?? 0),
        ])->values()->all();

        return array_merge(self::formatSummary($product), [
            'sstid' => $product->sstid,
            'average_cost' => (float) ($product->average_cost ?? 0),
            'weight' => $product->weight !== null ? (float) $product->weight : null,
            'warehouse_stocks' => $warehouseStocks,
        ]);
    }

    /**
     * Link a product that has no warehouse yet to a warehouse with a zero-quantity stock row.
     * Opening quantity and cost are entered afterwards through a beginning-inventory invoice.
     */
    public function assignWarehouse(Product $product, int $warehouseId): WarehouseProductStock
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($product->fiscal_year_id);

        return DB::transaction(function () use ($product, $warehouseId): WarehouseProductStock {
            Product::whereKey($product->id)->lockForUpdate()->first();

            $warehouse = Warehouse::where('fiscal_year_id', $product->fiscal_year_id)->find($warehouseId);
            if (! $warehouse) {
                throw ValidationException::withMessages(['warehouse_id' => __('The selected warehouse is invalid.')]);
            }

            if (WarehouseProductStock::where('product_id', $product->id)->exists()) {
                throw ValidationException::withMessages(['warehouse_id' => __('This product is already linked to a warehouse.')]);
            }

            return WarehouseProductStock::create([
                'warehouse_id' => $warehouse->id,
                'product_id' => $product->id,
                'quantity' => 0,
                'average_cost' => 0,
            ]);
        });
    }

    public function create(array $data): Product
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($data['fiscal_year_id'] ?? getActiveFiscalYear());

        $websites = $data['websites'] ?? [];
        unset($data['websites']);

        $data['fiscal_year_id'] ??= getActiveFiscalYear();
        $data['average_cost'] ??= 0;

        return DB::transaction(function () use ($data, $websites): Product {
            $product = Product::create($data);

            $this->syncSubjects($product);
            $this->syncWebsites($product, $websites);

            return $product;
        });
    }

    /**
     * Create a product from the API payload, reusing an existing product with
     * the same identity (code/name/sstid) and refusing conflicting code reuse.
     * When a product is reused, its stored group, price and VAT win and the
     * submitted values are ignored. The transaction does not fully prevent
     * concurrent duplicates; a unique constraint is still needed for that.
     *
     * @return array{product: Product, reused: bool}|array{conflict: string}
     */
    public function storeReusable(array $data): array
    {
        return DB::transaction(function () use ($data): array {
            $name = trim((string) $data['name']);
            $code = trim((string) $data['code']);
            $sstid = trim((string) ($data['sstid'] ?? ''));
            $group = (int) $data['group'];

            $existingByCode = Product::query()->where('code', $code)->lockForUpdate()->first();

            if ($existingByCode) {
                $sameIdentity = trim((string) $existingByCode->name) === $name
                    && trim((string) ($existingByCode->sstid ?? '')) === $sstid;

                if ($sameIdentity) {
                    return ['product' => $existingByCode, 'reused' => true];
                }

                return ['conflict' => 'code'];
            }

            $identityQuery = Product::query()
                ->where('name', $name)
                ->where('group', $group);

            if ($sstid !== '') {
                $identityQuery->where('sstid', $sstid);
            } else {
                $identityQuery->where(function ($q) {
                    $q->whereNull('sstid')->orWhere('sstid', '');
                });
            }

            $existingByIdentity = $identityQuery->lockForUpdate()->first();

            if ($existingByIdentity) {
                return ['product' => $existingByIdentity, 'reused' => true];
            }

            $product = $this->create([
                'name' => $name,
                'code' => $code,
                'sstid' => $sstid !== '' ? $sstid : null,
                'group' => $group,
                'location' => $data['location'] ?? null,
                'quantity' => $data['quantity'] ?? 0,
                'quantity_warning' => $data['quantity_warning'] ?? 0,
                'oversell' => $data['oversell'] ?? 0,
                'selling_price' => $data['selling_price'] ?? 0,
                'discount_formula' => $data['discount_formula'] ?? null,
                'description' => $data['description'] ?? null,
                'vat' => $data['vat'] ?? 0,
                'average_cost' => $data['average_cost'] ?? 0,
            ]);

            return ['product' => $product, 'reused' => false];
        });
    }

    public function update(Product $product, array $data): Product
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($product, $data['fiscal_year_id'] ?? null);

        $websites = $data['websites'] ?? null;
        unset($data['websites']);

        $product->fill($data);
        $product->save();

        $this->syncSubjects($product);

        if ($websites !== null) {
            $this->syncWebsites($product, $websites);
        }

        return $product;
    }

    public function delete(Product $product): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($product);

        if (InventoryAdjustment::query()->where('product_id', $product->id)->exists()) {
            throw ValidationException::withMessages(['product' => __('A product with adjustments cannot be deleted.')]);
        }

        $product->productWebsites()->delete();
        $product->delete();
        $this->deleteSubjects($product);
    }

    public function deleteSubjects(Product $product): void
    {
        $product->incomeSubject?->delete();
        $product->salesReturnsSubject?->delete();
        $product->cogsSubject?->delete();
        $product->inventorySubject?->delete();
    }

    public static function addProductsQuantities(array $invoiceItems, InvoiceType $invoice_type, bool $adjustWarehouse = true): void
    {
        foreach ($invoiceItems as $invoiceItem) {
            // When editing an existing invoice, itemable_type is set to Product::class or Service::class.
            // When creating a new invoice, itemable_type is set to the string 'product' or 'service'.
            if (! in_array($invoiceItem['itemable_type'], [Product::class, 'product'], true)) {
                continue;
            }
            $product = Product::find($invoiceItem['itemable_id']);
            if (! $product) {
                continue;
            }

            $incoming = in_array($invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::BEGINNING_INVENTORY], true) || $invoice_type->isVoid();
            if ($adjustWarehouse) {
                self::adjustForInvoice($product, self::resolveWarehouseId($invoiceItem, $product), (float) $invoiceItem['quantity'], $incoming);
            }

            if ($incoming) {
                $product->quantity += $invoiceItem['quantity'];
            } elseif ($invoice_type === InvoiceType::SELL || $invoice_type === InvoiceType::RETURN_BUY) {
                $product->quantity -= $invoiceItem['quantity'];
            }
            $product->save();
        }
    }

    public static function subProductsQuantities(array $invoiceItems, InvoiceType $invoice_type): void
    {
        foreach ($invoiceItems as $invoiceItem) {
            // itemable_type cannot be 'product' when unapproving invoices
            if ($invoiceItem['itemable_type'] !== Product::class) {
                continue;
            }

            $product = Product::find($invoiceItem['itemable_id']);

            if (! $product) {
                continue;
            }

            self::adjustForInvoice(
                $product,
                self::resolveWarehouseId($invoiceItem, $product),
                (float) $invoiceItem['quantity'],
                in_array($invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::BEGINNING_INVENTORY], true) || $invoice_type->isVoid(),
                true
            );

            if (in_array($invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::BEGINNING_INVENTORY], true) || $invoice_type->isVoid()) {
                $product->quantity -= $invoiceItem['quantity'];
            } elseif ($invoice_type === InvoiceType::SELL || $invoice_type === InvoiceType::RETURN_BUY) {
                $product->quantity += $invoiceItem['quantity'];
            }

            $product->save();
        }
    }

    public static function replaceSalesReturnStock(Invoice $original, Invoice $replacement): void
    {
        $changes = [];

        foreach ([[$original, -1], [$replacement, 1]] as [$invoice, $direction]) {
            foreach ($invoice->items->where('itemable_type', Product::class) as $item) {
                $quantity = (float) $item->quantity * $direction;
                $warehouseId = $invoice->warehouse_id ?? self::fallbackWarehouseId($invoice->fiscal_year_id);
                $change = $changes[$item->itemable_id][$warehouseId] ?? ['quantity' => 0, 'value' => 0];
                $changes[$item->itemable_id][$warehouseId] = [
                    'quantity' => $change['quantity'] + $quantity,
                    'value' => $change['value'] + $quantity * self::invoiceItemIncomingUnitCost($invoice, $item),
                ];
            }
        }

        ksort($changes);
        foreach ($changes as $productId => $warehouses) {
            $product = Product::findOrFail($productId);
            ksort($warehouses);
            $productDelta = 0.0;

            foreach ($warehouses as $warehouseId => $change) {
                if ($change['quantity'] == 0 && $change['value'] == 0) {
                    continue;
                }

                self::adjustForInvoice($product, (int) $warehouseId, $change['quantity'], true, valueDelta: $change['value']);
                $productDelta += $change['quantity'];
            }

            if ($productDelta != 0) {
                $product->increment('quantity', $productDelta);
            }
        }
    }

    public static function assignWarehouseToLegacySale(Invoice $sale, Invoice $void, ?Invoice $previousVoid = null): void
    {
        $fallbackWarehouseId = self::fallbackWarehouseId($sale->fiscal_year_id);
        $sale->update(['warehouse_id' => $void->warehouse_id]);
        $warehouseIds = collect([$void->warehouse_id, $previousVoid?->warehouse_id, $fallbackWarehouseId])
            ->filter()->unique()->sort()->values()->all();
        $sale->items->where('itemable_type', Product::class)->pluck('itemable_id')->unique()->sort()
            ->each(fn ($productId) => self::reconcileLegacyWarehouseBalances(
                Product::findOrFail($productId), $warehouseIds, $fallbackWarehouseId, $sale, $void, $previousVoid
            ));
    }

    private static function reconcileLegacyWarehouseBalances(Product $product, array $warehouseIds, int $fallbackWarehouseId, Invoice $sale, Invoice $void, ?Invoice $previousVoid): void
    {
        $stocks = collect($warehouseIds)->mapWithKeys(function (int $warehouseId) use ($product) {
            $key = ['product_id' => $product->id, 'warehouse_id' => $warehouseId];
            WarehouseProductStock::query()->firstOrCreate($key);

            return [$warehouseId => WarehouseProductStock::query()->where($key)->lockForUpdate()->firstOrFail()];
        });

        $productItems = fn ($query) => $query->where('itemable_type', Product::class)->where('itemable_id', $product->id);
        $invoices = Invoice::query()
            ->where('fiscal_year_id', $product->fiscal_year_id)
            ->where('invoice_type', '!=', InvoiceType::INVENTORY_ADJUSTMENT)
            ->where(fn ($query) => $query->whereIn('warehouse_id', $warehouseIds)->orWhereNull('warehouse_id'))
            ->where('status', InvoiceStatus::APPROVED)
            ->whereKeyNot([$sale->id, $void->id])
            ->whereHas('items', $productItems)
            ->with(['items' => $productItems])
            ->lockForUpdate()->get();
        $transfers = WarehouseTransfer::query()
            ->where('fiscal_year_id', $product->fiscal_year_id)
            ->where('product_id', $product->id)
            ->where(fn ($query) => $query->whereIn('from_warehouse_id', $warehouseIds)->orWhereIn('to_warehouse_id', $warehouseIds))
            ->lockForUpdate()->get();

        // Rebuild quantities in case an older recalculation omitted warehouse-less invoices.
        $quantities = array_fill_keys($warehouseIds, 0.0);
        foreach ($invoices as $invoice) {
            $warehouseId = $invoice->warehouse_id ?? $fallbackWarehouseId;
            $outgoing = in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true);
            $quantities[$warehouseId] += ($outgoing ? -1 : 1) * (float) $invoice->items->sum('quantity');
        }
        foreach ($transfers as $transfer) {
            if (isset($quantities[$transfer->from_warehouse_id])) {
                $quantities[$transfer->from_warehouse_id] -= (float) $transfer->quantity;
            }
            if (isset($quantities[$transfer->to_warehouse_id])) {
                $quantities[$transfer->to_warehouse_id] += (float) $transfer->quantity;
            }
        }

        $adjustments = InventoryAdjustment::query()->whereNotNull('approved_at')
            ->where('product_id', $product->id)->with('invoice')->get();
        foreach ($adjustments as $adjustment) {
            if (isset($quantities[$adjustment->warehouse_id])) {
                $quantities[$adjustment->warehouse_id] -= (float) $adjustment->quantity;
            }
            if ($adjustment->destination !== InventoryAdjustmentReason::LOSS && isset($quantities[$adjustment->destination_warehouse_id])) {
                $quantities[$adjustment->destination_warehouse_id] += (float) $adjustment->quantity;
            }
        }

        $saleItems = $sale->items->where('itemable_type', Product::class)->where('itemable_id', $product->id);
        $saleQuantity = $sale->status->isApproved() ? (float) $saleItems->sum('quantity') : 0.0;
        $voidItems = $void->items->where('itemable_type', Product::class)->where('itemable_id', $product->id);
        $voidQuantity = $void->status->isApproved() ? (float) $voidItems->sum('quantity') : 0.0;
        $voidValue = $voidItems->sum(fn (InvoiceItem $item) => (float) $item->quantity * self::invoiceItemIncomingUnitCost($void, $item));
        $previousWarehouseId = $previousVoid?->status->isApproved()
            ? (int) ($previousVoid->warehouse_id ?? $fallbackWarehouseId)
            : null;

        $saleWarehouseCosts = null;
        if ($previousVoid === null && $saleQuantity > 0
            && ! $adjustments->contains(fn (InventoryAdjustment $adjustment) => $adjustment->invoice->date->toDateString() >= $sale->date->toDateString())) {
            $saleWarehouseCosts = [];
            foreach (array_unique([$fallbackWarehouseId, (int) $sale->warehouse_id]) as $warehouseId) {
                $currentQuantity = $quantities[$warehouseId]
                    - ($warehouseId === $fallbackWarehouseId ? $saleQuantity : 0.0);
                $saleWarehouseCosts[$warehouseId] = self::averageCostBeforeLegacySale(
                    $warehouseId,
                    $sale,
                    (float) $stocks[$warehouseId]->average_cost,
                    $currentQuantity,
                    $invoices,
                    $transfers,
                    $fallbackWarehouseId,
                    $warehouseId === $fallbackWarehouseId
                );
                if ($saleWarehouseCosts[$warehouseId] === null) {
                    $saleWarehouseCosts = null;
                    break;
                }
            }
        }

        foreach ($stocks as $warehouseId => $stock) {
            $previousReturn = $warehouseId === $previousWarehouseId ? $voidQuantity : 0.0;
            $newReturn = $warehouseId === (int) $void->warehouse_id ? $voidQuantity : 0.0;
            $beforeSaleMove = $quantities[$warehouseId] - ($warehouseId === $fallbackWarehouseId ? $saleQuantity : 0.0);
            $afterSaleMove = $quantities[$warehouseId] - ($warehouseId === (int) $sale->warehouse_id ? $saleQuantity : 0.0);
            $quantity = $afterSaleMove + $newReturn;
            self::ensureWarehouseQuantityAvailable($product, $quantity);

            $averageCost = (float) $stock->average_cost;
            $previousReturnWasValued = $previousReturn > 0 && $previousVoid?->warehouse_id !== null;
            $unvaluedReturnNeedsCost = $previousReturn > 0 && ! $previousReturnWasValued;
            if ($saleWarehouseCosts !== null) {
                $currentQuantity = $quantities[$warehouseId]
                    - ($warehouseId === $fallbackWarehouseId ? $saleQuantity : 0.0);
                $currentValue = $currentQuantity * $averageCost;
                $valueDelta = 0.0;
                if ($warehouseId === $fallbackWarehouseId) {
                    $valueDelta += $saleQuantity * $saleWarehouseCosts[$fallbackWarehouseId];
                }
                if ($warehouseId === (int) $sale->warehouse_id) {
                    $valueDelta -= $saleQuantity * $saleWarehouseCosts[$warehouseId];
                }
                if ($newReturn > 0) {
                    $valueDelta += $voidValue;
                }
                $averageCost = $quantity > 0 ? max(0.0, $currentValue + $valueDelta) / $quantity : 0.0;
            } elseif ($beforeSaleMove !== $afterSaleMove || $previousReturn !== $newReturn || $unvaluedReturnNeedsCost) {
                // Transfers do not record a cross-table posting order or historical unit cost.
                // Keep the posted-average fallback for histories that cannot be replayed safely.
                if ($previousReturnWasValued) {
                    $valueWithoutReturn = max(0.0, ($beforeSaleMove + $previousReturn) * $averageCost - $voidValue);
                    $averageCost = $beforeSaleMove > 0 ? $valueWithoutReturn / $beforeSaleMove : 0.0;
                }
                if ($newReturn > 0 && $quantity > 0) {
                    $available = max(0.0, $afterSaleMove);
                    $averageCost = ($available * $averageCost + ($quantity - $available) * ($voidValue / $newReturn)) / $quantity;
                }
            }

            $stock->update(['quantity' => $quantity, 'average_cost' => $quantity > 0 ? $averageCost : 0]);
        }
    }

    private static function averageCostBeforeLegacySale(int $warehouseId, Invoice $sale, float $currentAverageCost, float $currentQuantity, Collection $invoices, Collection $transfers, int $fallbackWarehouseId, bool $saleWasPostedHere): ?float
    {
        $saleDate = $sale->date->toDateString();
        if ($transfers->contains(fn (WarehouseTransfer $transfer) => $transfer->transferred_at->toDateString() >= $saleDate)) {
            return null;
        }

        $laterInvoices = $invoices->filter(function (Invoice $invoice) use ($sale, $saleDate, $warehouseId, $fallbackWarehouseId): bool {
            $invoiceDate = $invoice->date->toDateString();
            $isLater = $invoiceDate > $saleDate || ($invoiceDate === $saleDate && $invoice->id > $sale->id);
            $invoiceWarehouseId = (int) ($invoice->warehouse_id ?? $fallbackWarehouseId);

            return $isLater && $invoiceWarehouseId === $warehouseId;
        })->sort(function (Invoice $left, Invoice $right): int {
            $dateOrder = strcmp($right->date->toDateString(), $left->date->toDateString());

            return $dateOrder !== 0 ? $dateOrder : $right->id <=> $left->id;
        });

        foreach ($laterInvoices as $invoice) {
            $incoming = in_array($invoice->invoice_type, [
                InvoiceType::BUY,
                InvoiceType::RETURN_SELL,
                InvoiceType::VOID,
                InvoiceType::BEGINNING_INVENTORY,
            ], true);

            foreach ($invoice->items->where('itemable_type', Product::class)->sortByDesc('id') as $item) {
                $itemQuantity = (float) $item->quantity;
                if (! $incoming) {
                    if ($currentQuantity <= 0) {
                        return null;
                    }

                    $currentQuantity += $itemQuantity;

                    continue;
                }

                $quantityBefore = $currentQuantity - $itemQuantity;
                if ($quantityBefore < 0) {
                    return null;
                }
                if ($quantityBefore === 0.0) {
                    $currentAverageCost = 0.0;
                } else {
                    $valueBefore = $currentQuantity * $currentAverageCost
                        - $itemQuantity * self::invoiceItemIncomingUnitCost($invoice, $item);
                    if ($valueBefore < 0) {
                        return null;
                    }
                    $currentAverageCost = $valueBefore / $quantityBefore;
                }
                $currentQuantity = $quantityBefore;
            }
        }

        if ($saleWasPostedHere && $currentQuantity <= 0) {
            return null;
        }

        return max(0.0, $currentAverageCost);
    }

    private static function adjustForInvoice(Product $product, ?int $warehouseId, float $quantity, bool $incoming, bool $reverse = false, ?float $valueDelta = null): void
    {
        $warehouse = $warehouseId ? Warehouse::findOrFail($warehouseId) : null;
        if (! $warehouse) {
            throw ValidationException::withMessages(['warehouse_id' => __('The selected warehouse is invalid.')]);
        }

        if ((int) $warehouse->fiscal_year_id !== (int) $product->fiscal_year_id) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('The selected warehouse is invalid.'),
            ]);
        }

        WarehouseProductStock::firstOrCreate(
            ['product_id' => $product->id, 'warehouse_id' => $warehouse->id],
            ['quantity' => 0, 'average_cost' => $product->average_cost ?? 0]
        );

        $stock = WarehouseProductStock::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)
            ->lockForUpdate()
            ->firstOrFail();

        $delta = $incoming ? $quantity : -$quantity;

        if ($reverse) {
            $delta *= -1;
        }

        $quantityBefore = (float) $stock->quantity;
        $quantityAfter = $quantityBefore + $delta;
        self::ensureWarehouseQuantityAvailable($product, $quantityAfter);

        if ($valueDelta !== null) {
            $value = $quantityBefore * (float) $stock->average_cost + $valueDelta;
            $stock->average_cost = $quantityAfter > 0 ? max(0.0, $value / $quantityAfter) : 0;
        }

        $stock->quantity = $quantityAfter;
        $stock->save();
    }

    private static function ensureWarehouseQuantityAvailable(Product $product, float $quantity): void
    {
        if (! $product->oversell && $quantity < 0) {
            throw ValidationException::withMessages([
                'quantity' => __('The selected warehouse does not have enough stock for product :name (code: :code).', [
                    'name' => $product->name,
                    'code' => $product->code,
                ]),
            ]);
        }
    }

    private static function resolveWarehouseId(array $invoiceItem, Product $product): ?int
    {
        if (isset($invoiceItem['warehouse_id'])) {
            return (int) $invoiceItem['warehouse_id'];
        }

        $invoiceWarehouseId = isset($invoiceItem['invoice_id']) ? Invoice::query()->whereKey($invoiceItem['invoice_id'])->value('warehouse_id') : null;

        return $invoiceWarehouseId ?? self::fallbackWarehouseId($product->fiscal_year_id);
    }

    private static function fallbackWarehouseId(int $fiscalYearId): ?int
    {
        return Warehouse::query()->where('fiscal_year_id', $fiscalYearId)->orderBy('id')->value('id');
    }

    public static function adjustWarehouseAverageCostForAncillaryCost(AncillaryCost $ancillaryCost, bool $reverse = false): void
    {
        $ancillaryCost->loadMissing('items', 'invoice.items');

        foreach ($ancillaryCost->items as $ancillaryCostItem) {
            $warehouseId = $ancillaryCost->invoice->warehouse_id;
            $invoiceItems = $ancillaryCost->invoice->items
                ->filter(fn (InvoiceItem $item) => $item->itemable_type === Product::class
                    && (int) $item->itemable_id === (int) $ancillaryCostItem->product_id);
            $totalQuantity = (float) $invoiceItems->sum('quantity');

            if (! $warehouseId || $totalQuantity <= 0) {
                continue;
            }

            foreach ($invoiceItems as $invoiceItem) {
                $stock = WarehouseProductStock::query()
                    ->where('product_id', $ancillaryCostItem->product_id)
                    ->where('warehouse_id', $warehouseId)
                    ->lockForUpdate()
                    ->first();

                if (! $stock || (float) $stock->quantity <= 0) {
                    continue;
                }

                $allocation = (float) $ancillaryCostItem->amount
                    * ((float) $invoiceItem->quantity / $totalQuantity);
                $costDelta = $allocation * ($reverse ? -1 : 1);
                $stockValue = ((float) $stock->quantity * (float) $stock->average_cost) + $costDelta;
                $stock->average_cost = max(0.0, $stockValue / (float) $stock->quantity);
                $stock->save();
            }
        }
    }

    public static function updateWarehouseAverageCosts(Invoice $invoice): void
    {
        $invoice->loadMissing('items.itemable', 'ancillaryCosts.items');

        foreach ($invoice->items as $invoiceItem) {
            if ($invoiceItem->itemable_type !== Product::class || ! $invoice->warehouse_id) {
                continue;
            }

            $stock = WarehouseProductStock::query()
                ->where('product_id', $invoiceItem->itemable_id)
                ->where('warehouse_id', $invoice->warehouse_id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                continue;
            }

            $quantity = (float) $invoiceItem->quantity;
            $stockQuantity = (float) $stock->quantity;
            $incomingUnitCost = self::invoiceItemIncomingUnitCost($invoice, $invoiceItem);

            if ($invoice->status->isApproved()) {
                if (in_array($invoice->invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY], true)) {
                    $quantityBefore = max(0.0, $stockQuantity - $quantity);
                    $stock->average_cost = $stockQuantity > 0
                        ? (($quantityBefore * (float) $stock->average_cost) + ($quantity * $incomingUnitCost)) / $stockQuantity
                        : 0;
                } elseif ($stockQuantity <= 0) {
                    $stock->average_cost = 0;
                }
            } elseif (in_array($invoice->invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY], true)) {
                $quantityBeforeReversal = $stockQuantity + $quantity;
                $remainingValue = ($quantityBeforeReversal * (float) $stock->average_cost) - ($quantity * $incomingUnitCost);
                $stock->average_cost = $stockQuantity > 0 ? max(0.0, $remainingValue / $stockQuantity) : 0;
            } elseif ($invoice->invoice_type === InvoiceType::RETURN_BUY) {
                $quantityBeforeReversal = max(0.0, $stockQuantity - $quantity);
                $stock->average_cost = $stockQuantity > 0
                    ? (($quantityBeforeReversal * (float) $stock->average_cost) + ($quantity * $incomingUnitCost)) / $stockQuantity
                    : 0;
            }

            $stock->save();
        }
    }

    private static function invoiceItemIncomingUnitCost(Invoice $invoice, InvoiceItem $invoiceItem): float
    {
        if (in_array($invoice->invoice_type, [InvoiceType::RETURN_SELL, InvoiceType::RETURN_BUY, InvoiceType::VOID], true)) {
            $originalItem = InvoiceItem::query()
                ->where('invoice_id', $invoice->returned_invoice_id)
                ->where('itemable_type', Product::class)
                ->where('itemable_id', $invoiceItem->itemable_id)
                ->first();

            return (float) ($originalItem?->cog_after ?? $invoiceItem->cog_after);
        }

        $baseCost = (float) $invoiceItem->amount - (float) ($invoiceItem->vat ?? 0);
        $ancillaryCost = (float) $invoice->ancillaryCosts
            ->where('status', InvoiceStatus::APPROVED)
            ->flatMap->items
            ->where('product_id', $invoiceItem->itemable_id)
            ->sum('amount');

        return (float) $invoiceItem->quantity > 0
            ? ($baseCost + $ancillaryCost) / (float) $invoiceItem->quantity
            : 0;
    }

    /**
     * Recalculate the stock of every product in the active fiscal year, one transaction per product.
     *
     * A closed-year error from the per-product guard stops the run; any other failure is isolated and reported by product name.
     *
     * @return array{processed: int, failed: list<string>}
     */
    public static function recalculateAllQuantities(): array
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        $processed = 0;
        $failed = [];

        Product::query()->orderBy('code')->get()->each(function (Product $product) use (&$processed, &$failed): void {
            try {
                self::recalculateQuantity($product);
                $processed++;
            } catch (ValidationException $e) {
                if ($e->validator->errors()->has('fiscal_year')) {
                    throw $e;
                }

                $failed[] = $product->name;
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $product->name;
            }
        });

        return ['processed' => $processed, 'failed' => $failed];
    }

    public static function recalculateQuantity(Product $product): float
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($product);

        return DB::transaction(function () use ($product): float {
            $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $stocks = WarehouseProductStock::query()
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('warehouse_id');
            $storedWarehouseQuantities = $stocks->mapWithKeys(fn (WarehouseProductStock $stock) => [
                $stock->warehouse_id => (float) $stock->quantity,
            ]);

            $invoices = Invoice::withoutGlobalScopes()
                ->where('status', InvoiceStatus::APPROVED)
                ->where('invoice_type', '!=', InvoiceType::INVENTORY_ADJUSTMENT)
                ->whereHas('items', function ($query) use ($product) {
                    $query->where('itemable_type', Product::class)->where('itemable_id', $product->id);
                })
                ->with(['items' => function ($query) use ($product) {
                    $query->where('itemable_type', Product::class)->where('itemable_id', $product->id);
                }, 'document' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'created_at')])
                ->orderBy('date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $adjustments = InventoryAdjustment::withoutGlobalScopes()
                ->where('fiscal_year_id', $product->fiscal_year_id)
                ->where('product_id', $product->id)
                ->whereNotNull('approved_at')
                ->whereHas('invoice', fn ($query) => $query->withoutGlobalScopes()->where('status', InvoiceStatus::APPROVED))
                ->with([
                    'invoice' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'date', 'document_id', 'warehouse_id', 'invoice_type'),
                    'invoice.items' => fn ($query) => $query->where('itemable_type', Product::class)
                        ->where('itemable_id', $product->id),
                    'invoice.document' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'created_at'),
                ])
                ->get();

            // Document and warehouse-transfer IDs belong to different sequences.
            $eventKey = fn (Invoice $invoice) => [
                $invoice->date->toDateString(),
                ($invoice->document?->created_at ?? $invoice->date)->getTimestamp(),
                0,
                $invoice->document_id ?? $invoice->id,
            ];
            $events = $invoices->map(fn (Invoice $invoice) => [
                'key' => $eventKey($invoice),
                'invoice' => $invoice,
                'adjustment' => null,
                'transfer' => null,
            ])->concat($adjustments->map(fn (InventoryAdjustment $adjustment) => [
                'key' => [$adjustment->invoice->date->toDateString(), $adjustment->approved_at->getTimestamp(), $adjustment->destination === InventoryAdjustmentReason::LOSS ? 0 : 2, $adjustment->invoice->document_id ?? $adjustment->id],
                'invoice' => $adjustment->invoice,
                'adjustment' => $adjustment,
                'transfer' => null,
            ]))->sortBy('key')->values();

            $transfers = WarehouseTransfer::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('fiscal_year_id', $product->fiscal_year_id)
                ->orderBy('transferred_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $events = $events->concat($transfers->map(fn (WarehouseTransfer $transfer) => [
                'key' => [$transfer->transferred_at->toDateString(), ($transfer->created_at ?? $transfer->transferred_at)->getTimestamp(), 1, $transfer->id],
                'invoice' => null,
                'adjustment' => null,
                'transfer' => $transfer,
            ]))->sortBy('key')->values();

            $invoiceItemSign = fn (Invoice $invoice): int => match ($invoice->invoice_type) {
                InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY => 1,
                InvoiceType::SELL, InvoiceType::RETURN_BUY => -1,
            };
            $eventQuantityDeltas = [];
            $eventWarehouseDeltas = [];
            $warehouseAnchors = [];

            foreach ($events as $eventIndex => $event) {
                $quantityDelta = 0.0;
                $warehouseDeltas = [];
                $adjustment = $event['adjustment'];
                $transfer = $event['transfer'];

                if ($adjustment) {
                    if ($adjustment->destination === InventoryAdjustmentReason::LOSS) {
                        $quantityDelta = -(float) $adjustment->quantity;
                        $warehouseDeltas[$adjustment->warehouse_id] = $quantityDelta;
                        if ($adjustment->source_stock_before !== null
                            && (! isset($warehouseAnchors[$adjustment->warehouse_id]) || $warehouseAnchors[$adjustment->warehouse_id]['kind'] === 'transfer')) {
                            $warehouseAnchors[$adjustment->warehouse_id] = [
                                'index' => $eventIndex,
                                'quantity' => (float) $adjustment->source_stock_before,
                                'kind' => 'loss',
                            ];
                        }
                    } else {
                        $warehouseDeltas[$adjustment->warehouse_id] = -(float) $adjustment->quantity;
                        $warehouseDeltas[$adjustment->destination_warehouse_id] = (float) $adjustment->quantity;
                        if ($adjustment->source_stock_before !== null) {
                            $warehouseAnchors[$adjustment->warehouse_id] ??= [
                                'index' => $eventIndex,
                                'quantity' => (float) $adjustment->source_stock_before,
                                'kind' => 'transfer',
                            ];
                        }
                        if ($adjustment->destination_stock_before !== null) {
                            $warehouseAnchors[$adjustment->destination_warehouse_id] ??= [
                                'index' => $eventIndex,
                                'quantity' => (float) $adjustment->destination_stock_before,
                                'kind' => 'transfer',
                            ];
                        }
                    }
                } elseif ($event['invoice']) {
                    $invoice = $event['invoice'];
                    $warehouseId = $invoice->warehouse_id ?? self::fallbackWarehouseId($product->fiscal_year_id);
                    foreach ($invoice->items as $item) {
                        $delta = $invoiceItemSign($invoice) * (float) $item->quantity;
                        $quantityDelta += $delta;
                        if ($warehouseId) {
                            $warehouseDeltas[$warehouseId] = ($warehouseDeltas[$warehouseId] ?? 0.0) + $delta;
                        }
                    }
                } elseif ($transfer) {
                    $warehouseDeltas[$transfer->from_warehouse_id] = -(float) $transfer->quantity;
                    $warehouseDeltas[$transfer->to_warehouse_id] = (float) $transfer->quantity;
                    if ($transfer->source_stock_before !== null) {
                        $warehouseAnchors[$transfer->from_warehouse_id] ??= [
                            'index' => $eventIndex,
                            'quantity' => (float) $transfer->source_stock_before,
                            'kind' => 'transfer',
                        ];
                    }
                    if ($transfer->destination_stock_before !== null) {
                        $warehouseAnchors[$transfer->to_warehouse_id] ??= [
                            'index' => $eventIndex,
                            'quantity' => (float) $transfer->destination_stock_before,
                            'kind' => 'transfer',
                        ];
                    }
                }

                $eventQuantityDeltas[$eventIndex] = $quantityDelta;
                $eventWarehouseDeltas[$eventIndex] = $warehouseDeltas;
            }

            $anchorIndex = $events->search(fn (array $event) => $event['adjustment']?->destination === InventoryAdjustmentReason::LOSS
                    && $event['adjustment']->stock_before !== null
            );
            if ($anchorIndex === false) {
                $transferAnchorIndex = $events->search(fn (array $event) => ($event['transfer']?->stock_before ?? $event['adjustment']?->stock_before) !== null
                );
                if ($transferAnchorIndex !== false) {
                    $anchorDate = $events[$transferAnchorIndex]['key'][0];
                    // A legacy transfer may have been recorded with an effective date that
                    // differs from its posting time. A same-day quantity movement makes
                    // its global opening balance ambiguous.
                    $hasAmbiguousQuantityMovement = collect($eventQuantityDeltas)->contains(
                        fn (float $delta, int $eventIndex) => $eventIndex !== $transferAnchorIndex
                            && $events[$eventIndex]['key'][0] === $anchorDate
                            && $delta !== 0.0
                    );
                    if (! $hasAmbiguousQuantityMovement) {
                        $anchorIndex = $transferAnchorIndex;
                    }
                }
            }
            $quantity = 0.0;
            if ($anchorIndex !== false) {
                $quantity = (float) ($events[$anchorIndex]['adjustment']?->stock_before ?? $events[$anchorIndex]['transfer']->stock_before);
                foreach ($events->keys()->takeUntil(fn ($index) => $index === $anchorIndex) as $eventIndex) {
                    $quantity -= $eventQuantityDeltas[$eventIndex];
                }
            }

            $warehouseIds = collect(array_keys($eventWarehouseDeltas))
                ->flatMap(fn ($eventIndex) => array_keys($eventWarehouseDeltas[$eventIndex]))
                ->merge($storedWarehouseQuantities->keys())
                ->unique();
            $warehouseQuantities = [];
            $unresolvedWarehouses = [];
            $openingQuantity = round($quantity, 2);
            foreach ($warehouseIds as $warehouseId) {
                // Complete movement history establishes a zero opening balance in every warehouse.
                if ($openingQuantity === 0.0) {
                    $warehouseQuantities[$warehouseId] = 0.0;

                    continue;
                }

                $anchor = $warehouseAnchors[$warehouseId] ?? null;
                if ($anchor) {
                    $anchorKey = $events[$anchor['index']]['key'];
                    $ambiguousOrder = collect($eventWarehouseDeltas)->contains(
                        fn (array $deltas, int $eventIndex) => $eventIndex !== $anchor['index']
                            && array_slice($events[$eventIndex]['key'], 0, 2) === array_slice($anchorKey, 0, 2)
                            && $events[$eventIndex]['key'][2] !== $anchorKey[2]
                            && ($deltas[$warehouseId] ?? 0.0) !== 0.0
                    );
                    if ($ambiguousOrder) {
                        $anchor = null;
                    }
                }

                if ($anchor) {
                    $priorDelta = collect($eventWarehouseDeltas)->take($anchor['index'])->sum(fn (array $deltas) => $deltas[$warehouseId] ?? 0.0);
                    $warehouseQuantities[$warehouseId] = round($anchor['quantity'] - $priorDelta, 2);
                } else {
                    $totalDelta = collect($eventWarehouseDeltas)->sum(fn (array $deltas) => $deltas[$warehouseId] ?? 0.0);
                    $unresolvedWarehouses[$warehouseId] = round(($storedWarehouseQuantities[$warehouseId] ?? 0.0) - $totalDelta, 2);
                }
            }

            // Legacy stock may predate the first invoice.
            // Only retain an unrecorded opening balance when the product's independently reconstructed opening quantity supports it.
            $remainingOpening = round($openingQuantity - array_sum($warehouseQuantities), 2);
            if ($remainingOpening === 0.0) {
                $warehouseQuantities += array_fill_keys(array_keys($unresolvedWarehouses), 0.0);
            } elseif (count($unresolvedWarehouses) === 1 && $remainingOpening > 0) {
                $warehouseQuantities[array_key_first($unresolvedWarehouses)] = $remainingOpening;
            } elseif ($remainingOpening > 0 && round(array_sum($unresolvedWarehouses), 2) === $remainingOpening && min($unresolvedWarehouses) >= 0) {
                $warehouseQuantities += $unresolvedWarehouses;
            } else {
                throw ValidationException::withMessages(['quantity' => __('The opening warehouse quantities cannot be reconciled with product history.')]);
            }

            if ($warehouseQuantities !== [] && min($warehouseQuantities) < 0) {
                throw ValidationException::withMessages(['quantity' => __('The opening warehouse quantities cannot be reconciled with product history.')]);
            }

            $fallbackWarehouseId = self::fallbackWarehouseId($product->fiscal_year_id);
            foreach ($events as $eventIndex => $event) {
                if ($event['invoice'] && ! $event['adjustment']) {
                    $invoice = $event['invoice'];
                    $sign = $invoiceItemSign($invoice);
                    $warehouseId = $invoice->warehouse_id ?? $fallbackWarehouseId;
                    foreach ($invoice->items as $item) {
                        $item->quantity_at = $quantity;
                        $item->save();

                        $delta = $sign * (float) $item->quantity;
                        $quantity += $delta;
                        if ($warehouseId) {
                            $warehouseQuantities[$warehouseId] = ($warehouseQuantities[$warehouseId] ?? 0.0) + $delta;
                        }
                    }

                    continue;
                }

                $adjustment = $event['adjustment'];
                if (! $adjustment) {
                    continue;
                }
                $quantityBeforeAdjustment = $adjustment->stock_before ?? $quantity;
                $adjustment->invoice->items->each(function ($item) use ($quantityBeforeAdjustment): void {
                    $item->quantity_at = $quantityBeforeAdjustment;
                    $item->save();
                });

                $quantity += $eventQuantityDeltas[$eventIndex];
                foreach ($eventWarehouseDeltas[$eventIndex] as $warehouseId => $delta) {
                    $warehouseQuantities[$warehouseId] = ($warehouseQuantities[$warehouseId] ?? 0.0) + $delta;
                }
            }

            foreach ($events as $eventIndex => $event) {
                if (! $event['invoice'] && ! $event['adjustment']) {
                    foreach ($eventWarehouseDeltas[$eventIndex] as $warehouseId => $delta) {
                        $warehouseQuantities[$warehouseId] = ($warehouseQuantities[$warehouseId] ?? 0.0) + $delta;
                    }
                }
            }

            foreach ($warehouseQuantities as $warehouseId => $warehouseQuantity) {
                $stock = $stocks->get($warehouseId);
                if (! $stock) {
                    $stock = WarehouseProductStock::query()->firstOrCreate(
                        ['warehouse_id' => $warehouseId, 'product_id' => $product->id],
                        ['quantity' => 0, 'average_cost' => $product->average_cost ?? 0]
                    );
                    $stocks->put($warehouseId, $stock);
                }

                $stock->quantity = $warehouseQuantity;
                $stock->save();
            }

            $product->quantity = $quantity;
            $product->save();

            return $quantity;
        });
    }

    protected function syncSubjects(Product $product): void
    {
        $product->loadMissing('productGroup', 'incomeSubject', 'salesReturnsSubject', 'cogsSubject', 'inventorySubject');

        $group = $product->productGroup;
        $fiscalYearId = $product->fiscal_year_id ?? $group?->fiscal_year_id ?? getActiveFiscalYear();

        if (! $fiscalYearId) {
            throw new \RuntimeException('Unable to determine fiscal year for product subject synchronization.');
        }

        $subjectConfigs = [
            'income_subject_id' => [
                'relation' => 'incomeSubject',
                'parent_column' => 'income_subject_id',
            ],
            'sales_returns_subject_id' => [
                'relation' => 'salesReturnsSubject',
                'parent_column' => 'sales_returns_subject_id',
            ],
            'cogs_subject_id' => [
                'relation' => 'cogsSubject',
                'parent_column' => 'cogs_subject_id',
            ],
            'inventory_subject_id' => [
                'relation' => 'inventorySubject',
                'parent_column' => 'inventory_subject_id',
            ],
        ];

        $updatedIds = [];

        foreach ($subjectConfigs as $column => $settings) {
            $relation = $settings['relation'];
            $subject = $product->$relation;
            $parentId = $group?->{$settings['parent_column']} ?? null;
            $targetName = $product->name;

            if (! $subject) {
                $subject = $this->subjectService->createSubject([
                    'name' => $targetName,
                    'parent_id' => $parentId,
                    'fiscal_year_id' => $fiscalYearId,
                ]);
            }

            $needsSave = false;

            if ($subject->name !== $targetName) {
                $subject->name = $targetName;
                $needsSave = true;
            }

            $normalizedParentId = $parentId ?: null;
            if ($subject->parent_id !== $normalizedParentId) {
                $subject->parent_id = $normalizedParentId;
                $needsSave = true;
            }

            if ($subject->subjectable_id !== $product->id || $subject->subjectable_type !== $product->getMorphClass()) {
                $subject->subjectable()->associate($product);
                $needsSave = true;
            }

            if ($needsSave) {
                $subject->save();
            }

            $product->setRelation($relation, $subject);
            $updatedIds[$column] = $subject->id;
        }

        $dirtyIds = [];

        foreach ($updatedIds as $column => $id) {
            if ($id !== $product->$column) {
                $dirtyIds[$column] = $id;
            }
        }

        if ($dirtyIds) {
            $product->updateQuietly($dirtyIds);
        }
    }

    protected function syncWebsites(Product $product, array $websites): void
    {
        $product->productWebsites()->delete();

        $prepared = [];

        foreach ($websites as $website) {
            $link = $website['link'] ?? null;

            if (filled($link)) {
                $prepared[] = ['link' => $link];
            }
        }

        if (! empty($prepared)) {
            $product->productWebsites()->createMany($prepared);
        }
    }

    public function unapprovedQuantity(Product $product)
    {
        $sum = fn ($type) => $product->invoiceItems()
            ->whereHas('invoice', fn ($q) => $q->where('invoice_type', $type)
                ->where('status', '!=', InvoiceStatus::APPROVED)
            )
            ->sum('quantity');

        return $sum(InvoiceType::BUY) - $sum(InvoiceType::SELL);
    }

    public function totalSellCount(Product $product)
    {
        return $product->invoiceItems()
            ->whereHas('invoice', fn ($q) => $q->where('invoice_type', InvoiceType::SELL)
                ->where('status', InvoiceStatus::APPROVED)
            )
            ->sum('quantity');
    }

    public function lastApprovedBuyInvoiceItemCOG(Product $product)
    {
        $item = $product->invoiceItems()
            ->whereHas('invoice', fn ($q) => $q->where('invoice_type', InvoiceType::BUY)
                ->where('status', InvoiceStatus::APPROVED)
            )
            ->with('invoice:id,date')
            ->get()
            ->sortByDesc(fn ($item) => $item->invoice->date)
            ->first();

        if (! $item) {
            return 0;
        }

        $itemPrice = $item->unit_price ?? 0;

        $ancillaryCostsSum = AncillaryCostItem::whereHas('ancillaryCost', function ($q) use ($item) {
            $q->where('invoice_id', $item->invoice_id)
                ->where('status', InvoiceStatus::APPROVED);
        })
            ->where('product_id', $product->id)
            ->sum('amount');

        return $itemPrice + ($ancillaryCostsSum / $item->quantity);
    }

    public function totalCOGS(Product $product): float
    {
        return $this->subjectService->sumSubject($product->cogsSubject);
    }

    public function totalSell(Product $product): float
    {
        return $this->subjectService->sumSubject($product->incomeSubject);
    }
}
