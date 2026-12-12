<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\AncillaryCost;
use App\Models\AncillaryCostItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductService
{
    public function __construct(private readonly SubjectService $subjectService) {}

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
            ->where(fn ($query) => $query->whereIn('warehouse_id', $warehouseIds)->orWhereNull('warehouse_id'))
            ->whereIn('status', InvoiceStatus::approvedOrSettled())
            ->whereHas('items', $productItems)
            ->with(['items' => fn ($query) => $productItems($query)->orderBy('id'), 'ancillaryCosts.items', 'document'])
            ->lockForUpdate()->get();
        $transfers = WarehouseTransfer::query()
            ->where('fiscal_year_id', $product->fiscal_year_id)
            ->where('product_id', $product->id)
            ->where(fn ($query) => $query->whereIn('from_warehouse_id', $warehouseIds)->orWhereIn('to_warehouse_id', $warehouseIds))
            ->lockForUpdate()->get();

        $before = $invoices->toBase()->map(function (Invoice $invoice) use ($sale, $void, $previousVoid) {
            if ($invoice->is($sale)) {
                $invoice = clone $invoice;
                $invoice->warehouse_id = null;
            } elseif ($invoice->is($void)) {
                return $previousVoid === null ? null : (clone $invoice)->setRawAttributes($previousVoid->getAttributes());
            }

            return $invoice;
        })->filter();
        $after = self::replayWarehouseMovements($stocks, $invoices->toBase()->concat($transfers), $fallbackWarehouseId);
        $before = self::replayWarehouseMovements($stocks, $before->concat($transfers), $fallbackWarehouseId);

        foreach ($stocks as $warehouseId => $stock) {
            $quantity = (float) $after[$warehouseId]->quantity;
            self::ensureWarehouseQuantityAvailable($product, $quantity);
            // Same-second postings can lack a shared sequence. Apply the change in cost to the posted balance so unchanged history cannot reprice stock.
            $costChange = (float) $after[$warehouseId]->average_cost - (float) $before[$warehouseId]->average_cost;
            $stock->update([
                'quantity' => $quantity,
                'average_cost' => $quantity > 0 ? max(0, (float) $stock->average_cost + $costChange) : 0,
            ]);
        }
    }

    private static function replayWarehouseMovements(Collection $stocks, Collection $movements, int $fallbackWarehouseId): Collection
    {
        $balances = $stocks->map(fn (WarehouseProductStock $stock) => (clone $stock)->fill(['quantity' => 0, 'average_cost' => 0]));

        $movements = $movements->sortBy(fn (Invoice|WarehouseTransfer $movement) => $movement instanceof Invoice
            ? [$movement->date->toDateString(), ($movement->document?->created_at ?? $movement->created_at)?->timestamp, 0, $movement->id]
            : [$movement->transferred_at->toDateString(), $movement->created_at?->timestamp, 1, $movement->id]);
        foreach ($movements as $movement) {
            if ($movement instanceof WarehouseTransfer) {
                if ($source = $balances->get($movement->from_warehouse_id)) {
                    $source->quantity = (float) $source->quantity - (float) $movement->quantity;
                }
                if ($destination = $balances->get($movement->to_warehouse_id)) {
                    self::applyWarehouseMovement($destination, (float) $movement->quantity, (float) $movement->unit_cost);
                }

                continue;
            }

            $stock = $balances->get($movement->warehouse_id ?? $fallbackWarehouseId);
            $outgoing = in_array($movement->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_BUY], true);
            foreach ($movement->items as $item) {
                $quantity = (float) $item->quantity;
                if ($movement->warehouse_id === null) {
                    // Legacy posting adjusted the fallback quantity without updating its average cost.
                    $stock->quantity = (float) $stock->quantity + ($outgoing ? -$quantity : $quantity);
                } else {
                    self::applyWarehouseMovement($stock, $outgoing ? -$quantity : $quantity, $outgoing ? 0 : self::invoiceItemIncomingUnitCost($movement, $item));
                }
            }
        }

        return $balances;
    }

    private static function applyWarehouseMovement(WarehouseProductStock $stock, float $quantity, float $incomingUnitCost = 0): void
    {
        $before = (float) $stock->quantity;
        $after = $before + $quantity;
        if ($after <= 0) {
            $stock->average_cost = 0;
        } elseif ($quantity > 0) {
            $available = max(0, $before);
            $stock->average_cost = ($available * (float) $stock->average_cost + ($after - $available) * $incomingUnitCost) / $after;
        }
        $stock->quantity = $after;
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

            if ($invoice->status->isApprovedOrSettled()) {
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
            $stocks = WarehouseProductStock::query()
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('warehouse_id');

            foreach ($stocks as $stock) {
                $stock->quantity = 0;
                $stock->save();
            }

            $invoices = Invoice::withoutGlobalScopes()
                ->where(function ($query) {
                    $query->whereIn('status', InvoiceStatus::approvedOrSettled());
                })
                ->whereHas('items', function ($query) use ($product) {
                    $query->where('itemable_type', Product::class)->where('itemable_id', $product->id);
                })
                ->with(['items' => function ($query) use ($product) {
                    $query->where('itemable_type', Product::class)->where('itemable_id', $product->id);
                }])
                ->orderBy('date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $quantity = 0.0;
            $warehouseQuantities = [];
            $fallbackWarehouseId = self::fallbackWarehouseId($product->fiscal_year_id);

            foreach ($invoices as $invoice) {
                foreach ($invoice->items as $item) {
                    $warehouseId = $invoice->warehouse_id ?? $fallbackWarehouseId;
                    $item->quantity_at = $quantity;
                    $item->save();

                    $sign = match ($invoice->invoice_type) {
                        InvoiceType::BUY, InvoiceType::RETURN_SELL, InvoiceType::VOID, InvoiceType::BEGINNING_INVENTORY => 1,
                        InvoiceType::SELL, InvoiceType::RETURN_BUY => -1,
                    };

                    $quantity += $sign * (float) $item->quantity;
                    if ($warehouseId) {
                        $warehouseQuantities[$warehouseId] = ($warehouseQuantities[$warehouseId] ?? 0.0) + ($sign * (float) $item->quantity);
                    }
                }
            }

            $transfers = WarehouseTransfer::withoutGlobalScopes()->where('product_id', $product->id)->where('fiscal_year_id', $product->fiscal_year_id)
                ->orderBy('transferred_at')->orderBy('id')->lockForUpdate()->get();

            foreach ($transfers as $transfer) {
                $transferQuantity = (float) $transfer->quantity;

                if ($transfer->from_warehouse_id) {
                    $warehouseQuantities[$transfer->from_warehouse_id] = ($warehouseQuantities[$transfer->from_warehouse_id] ?? 0.0) - $transferQuantity;
                }

                if ($transfer->to_warehouse_id) {
                    $warehouseQuantities[$transfer->to_warehouse_id] = ($warehouseQuantities[$transfer->to_warehouse_id] ?? 0.0) + $transferQuantity;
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
                ->whereNotIn('status', InvoiceStatus::approvedOrSettled())
            )
            ->sum('quantity');

        return $sum(InvoiceType::BUY) - $sum(InvoiceType::SELL);
    }

    public function totalSellCount(Product $product)
    {
        return $product->invoiceItems()
            ->whereHas('invoice', fn ($q) => $q->where('invoice_type', InvoiceType::SELL)
                ->whereIn('status', InvoiceStatus::approvedOrSettled())
            )
            ->sum('quantity');
    }

    public function lastApprovedBuyInvoiceItemCOG(Product $product)
    {
        $item = $product->invoiceItems()
            ->whereHas('invoice', fn ($q) => $q->where('invoice_type', InvoiceType::BUY)
                ->whereIn('status', InvoiceStatus::approvedOrSettled())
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
