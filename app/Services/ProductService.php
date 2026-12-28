<?php

namespace App\Services;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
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
        // Only stock operations may change the total of an existing product.
        unset($data['websites'], $data['quantity']);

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
                $change = $changes[$item->itemable_id][$warehouseId] ?? 0;
                $changes[$item->itemable_id][$warehouseId] = $change + $quantity;
            }
        }

        ksort($changes);
        foreach ($changes as $productId => $warehouses) {
            $product = Product::findOrFail($productId);
            ksort($warehouses);
            $productDelta = 0.0;

            foreach ($warehouses as $warehouseId => $change) {
                if ($change == 0) {
                    continue;
                }

                self::adjustForInvoice($product, (int) $warehouseId, $change, true);
                $productDelta += $change;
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
                Product::findOrFail($productId), $warehouseIds, $fallbackWarehouseId, $sale, $void
            ));
    }

    private static function reconcileLegacyWarehouseBalances(Product $product, array $warehouseIds, int $fallbackWarehouseId, Invoice $sale, Invoice $void): void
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
        $transfers = WarehouseTransfer::query()->where('is_active', true)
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
        }

        $saleItems = $sale->items->where('itemable_type', Product::class)->where('itemable_id', $product->id);
        $saleQuantity = $sale->status->isApproved() ? (float) $saleItems->sum('quantity') : 0.0;
        $voidItems = $void->items->where('itemable_type', Product::class)->where('itemable_id', $product->id);
        $voidQuantity = $void->status->isApproved() ? (float) $voidItems->sum('quantity') : 0.0;
        foreach ($stocks as $warehouseId => $stock) {
            $newReturn = $warehouseId === (int) $void->warehouse_id ? $voidQuantity : 0.0;
            $afterSaleMove = $quantities[$warehouseId] - ($warehouseId === (int) $sale->warehouse_id ? $saleQuantity : 0.0);
            $quantity = $afterSaleMove + $newReturn;
            self::ensureWarehouseQuantityAvailable($product, $quantity);

            $stock->update(['quantity' => $quantity]);
        }
    }

    private static function adjustForInvoice(Product $product, ?int $warehouseId, float $quantity, bool $incoming, bool $reverse = false): void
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
            ['quantity' => 0]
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
    public static function recalculateAllQuantities(?bool &$ambiguous = null): array
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        $processed = 0;
        $failed = [];
        $ambiguous = false;

        Product::query()->orderBy('code')->get()->each(function (Product $product) use (&$processed, &$failed, &$ambiguous): void {
            try {
                $productAmbiguous = false;
                self::recalculateQuantity($product, ambiguous: $productAmbiguous);
                $ambiguous = $ambiguous || $productAmbiguous;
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

    public static function recalculateQuantity(Product $product, bool $validateOnly = false, ?Invoice $postingInvoice = null, ?WarehouseTransfer $postingTransfer = null, ?bool &$ambiguous = null, bool $allowExistingTransferShortages = false, bool $warehouseOnly = false): float
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($product);

        return FiscalYearOperationLockService::transaction((int) $product->fiscal_year_id, function () use ($product, $validateOnly, $postingInvoice, $postingTransfer, &$ambiguous, $allowExistingTransferShortages, $warehouseOnly): float {
            $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $stocks = WarehouseProductStock::query()
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('warehouse_id');
            $invoices = Invoice::withoutGlobalScopes()
                ->where('status', InvoiceStatus::APPROVED)
                ->where('invoice_type', '!=', InvoiceType::INVENTORY_ADJUSTMENT)
                ->whereHas('items', function ($query) use ($product) {
                    $query->where('itemable_type', Product::class)->where('itemable_id', $product->id);
                })
                ->with(['items' => function ($query) use ($product) {
                    $query->where('itemable_type', Product::class)->where('itemable_id', $product->id);
                }, 'document' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'created_at'), 'ancillaryCosts.items', 'ancillaryCosts.document'])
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

            $transfers = WarehouseTransfer::withoutGlobalScopes()->where('is_active', true)
                ->where('product_id', $product->id)
                ->where('fiscal_year_id', $product->fiscal_year_id)
                ->orderBy('transferred_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $events = $events->concat($transfers->map(fn (WarehouseTransfer $transfer) => [
                'key' => [$transfer->transferred_at->toDateString(), WarehouseService::postedAt($transfer)->getTimestamp(), 1, $transfer->id],
                'invoice' => null,
                'adjustment' => null,
                'transfer' => $transfer,
            ]))->sortBy('key')->values();
            $ambiguous = $events->groupBy(fn (array $event) => $event['key'][0])->contains(fn ($sameDay) => $sameDay->count() > 1);

            if (! $validateOnly && ! $warehouseOnly) {
                $quantity = 0.0;
                $averageCost = 0.0;
                // Valuation follows the effective date and accounting document ID.
                foreach ($events->filter(fn ($event) => $event['invoice'] !== null)->sortBy(fn ($event) => [
                    $event['key'][0],
                    $event['invoice']->document_id ?? $event['invoice']->id,
                ]) as $event) {
                    $adjustment = $event['adjustment'] ?? null;
                    $invoice = $event['invoice'];
                    foreach ($invoice->items as $item) {
                        $item->update(['quantity_at' => $quantity]);
                        if ($adjustment instanceof InventoryAdjustment) {
                            if ($adjustment->destination === InventoryAdjustmentReason::LOSS) {
                                $averageCost = WarehouseService::remainingAverageCost($quantity, $averageCost, (float) $adjustment->quantity, (float) $adjustment->unit_cost);
                                $quantity = round($quantity - (float) $adjustment->quantity, 2);
                            }

                            continue;
                        }
                        $itemQuantity = (float) $item->quantity;
                        $incoming = in_array($invoice->invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY], true);
                        $delta = $incoming ? $itemQuantity : -$itemQuantity;
                        if ($invoice->invoice_type !== InvoiceType::SELL) {
                            $unitCost = self::invoiceItemIncomingUnitCost($invoice, $item);
                            $productUnitCost = in_array($invoice->invoice_type, [InvoiceType::RETURN_SELL, InvoiceType::RETURN_BUY], true)
                                ? ($itemQuantity > 0 ? ((float) $item->amount - (float) $item->vat) / $itemQuantity : 0.0)
                                : $unitCost;
                            if ($invoice->invoice_type === InvoiceType::RETURN_BUY) {
                                $ancillaryCost = (float) $invoice->getReturnedInvoice()?->ancillaryCosts
                                    ?->where('status', InvoiceStatus::APPROVED)->flatMap->items->where('product_id', $product->id)->sum('amount');
                                $productUnitCost += $quantity > 0 ? $ancillaryCost / $quantity : 0.0;
                            }
                            $productValue = $quantity * $averageCost + $delta * $productUnitCost;
                            $averageCost = $quantity + $delta > 0 ? round(max(0.0, $productValue / ($quantity + $delta)), 2) : 0.0;
                        }
                        $quantity = round($quantity + $delta, 2);
                    }
                }

            }

            $initialQuantities = array_fill_keys($stocks->keys()->all(), 0.0);
            $fallbackWarehouseId = self::fallbackWarehouseId($product->fiscal_year_id);
            $warehouseIds = Warehouse::where('fiscal_year_id', $product->fiscal_year_id)->pluck('id');
            $approvedShortages = null;
            if ($postingInvoice || $postingTransfer) {
                // Capture existing invoice shortages before testing the proposed movement.
                $history = $events->reject(fn (array $event) => ($postingInvoice && $event['invoice']?->is($postingInvoice))
                    || ($postingTransfer && $event['transfer']?->is($postingTransfer)));
                [, $approvedShortages] = self::replayWarehouseQuantities($history, $initialQuantities, $fallbackWarehouseId, $warehouseIds);
                if ($postingInvoice && $product->oversell) {
                    $approvedShortages[$postingInvoice->id] = INF;
                }
            }

            [$warehouseQuantities] = self::replayWarehouseQuantities($events, $initialQuantities, $fallbackWarehouseId, $warehouseIds, $approvedShortages, $allowExistingTransferShortages);

            if ($validateOnly) {
                return (float) $product->quantity;
            }

            if ($warehouseOnly && round(array_sum($warehouseQuantities), 2) !== round((float) $product->quantity, 2)) {
                throw ValidationException::withMessages(['quantity' => __('The destination warehouse does not have enough stock to delete this transfer.')]);
            }

            foreach ($warehouseQuantities as $warehouseId => $warehouseQuantity) {
                $stock = $stocks->get($warehouseId) ?? new WarehouseProductStock([
                    'warehouse_id' => $warehouseId,
                    'product_id' => $product->id,
                ]);
                $stock->quantity = $warehouseQuantity;
                $stock->save();
            }

            if ($warehouseOnly) {
                return (float) $product->quantity;
            }

            $product->quantity = $quantity;
            $product->average_cost = $averageCost;
            $product->save();

            return $quantity;
        });
    }

    private static function replayWarehouseQuantities(Collection $events, array $warehouseQuantities, ?int $fallbackWarehouseId, Collection $warehouseIds, ?array $approvedShortages = null, bool $allowExistingTransferShortages = false): array
    {
        $shortages = [];
        foreach ($events->groupBy(fn (array $event) => $event['key'][0].' '.$event['key'][1]) as $pending) {
            // Satisfy feasible movements within the same posting second before replaying shortages.
            while ($pending->isNotEmpty()) {
                $shortage = fn (array $event): float => self::warehouseMovementShortage($event, $warehouseQuantities, $fallbackWarehouseId);
                $index = $pending->search(fn (array $event) => $shortage($event) <= 0);
                if ($index === false) {
                    $index = $pending->search(fn (array $event) => ! $event['transfer'] && ! $event['adjustment']
                        && ($approvedShortages === null || $shortage($event) <= ($approvedShortages[$event['invoice']->id] ?? 0)));
                    if ($index === false && $allowExistingTransferShortages && $approvedShortages === null) {
                        // Transfer removal must be possible even when other active transfers lack stock.
                        $index = $pending->search(fn (array $event) => $event['transfer'] !== null);
                    }
                    if ($index === false) {
                        throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
                    }

                    $event = $pending->get($index);
                    if ($event['invoice']) {
                        $shortages[$event['invoice']->id] = $shortage($event);
                    }
                }

                $event = $pending->pull($index);
                $adjustment = $event['adjustment'];
                $transfer = $event['transfer'];
                if ($adjustment || $transfer) {
                    $sourceId = $adjustment?->warehouse_id ?? $transfer->from_warehouse_id;
                    $destinationId = $transfer?->to_warehouse_id;
                    $loss = $adjustment !== null;
                    $movementQuantity = (float) ($adjustment?->quantity ?? $transfer->quantity);
                    $sourceQuantity = $warehouseQuantities[$sourceId] ?? 0.0;
                    $warehouseQuantities[$sourceId] = round($sourceQuantity - $movementQuantity, 2);
                    if (! $loss) {
                        $destinationQuantity = $warehouseQuantities[$destinationId] ?? 0.0;
                        $warehouseQuantities[$destinationId] = round($destinationQuantity + $movementQuantity, 2);
                    }

                    continue;
                }

                $invoice = $event['invoice'];
                $warehouseId = $invoice->warehouse_id ?? $fallbackWarehouseId;
                if (! $warehouseIds->contains($warehouseId)) {
                    throw ValidationException::withMessages(['warehouse_id' => __('The selected warehouse is invalid.')]);
                }
                $incoming = in_array($invoice->invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY], true);
                foreach ($invoice->items as $item) {
                    $itemQuantity = (float) $item->quantity;
                    $delta = $incoming ? $itemQuantity : -$itemQuantity;
                    $warehouseQuantity = $warehouseQuantities[$warehouseId] ?? 0.0;
                    $warehouseQuantities[$warehouseId] = round($warehouseQuantity + $delta, 2);
                }
            }
        }

        return [$warehouseQuantities, $shortages];
    }

    private static function warehouseMovementShortage(array $event, array $warehouseQuantities, ?int $fallbackWarehouseId): float
    {
        if ($event['adjustment']) {
            $adjustment = $event['adjustment'];

            return (float) $adjustment->quantity - ($warehouseQuantities[$adjustment->warehouse_id] ?? 0.0);
        }

        if ($event['transfer']) {
            $transfer = $event['transfer'];

            return (float) $transfer->quantity - ($warehouseQuantities[$transfer->from_warehouse_id] ?? 0.0);
        }

        $invoice = $event['invoice'];
        if (! in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true)) {
            return 0.0;
        }

        $warehouseId = $invoice->warehouse_id ?? $fallbackWarehouseId;

        return round((float) $invoice->items->sum('quantity') - ($warehouseQuantities[$warehouseId] ?? 0.0), 2);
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
