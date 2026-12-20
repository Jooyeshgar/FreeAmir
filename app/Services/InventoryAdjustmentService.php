<?php

namespace App\Services;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Models\AncillaryCost;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryAdjustmentService
{
    public function __construct(private readonly FiscalYearMutationGuard $fiscalYearGuard, private readonly WarehouseService $warehouseService) {}

    /**
     * Record a warehouse movement that has already been applied to stock.
     *
     * @param  array{stock_before: numeric, source_stock_before: numeric, destination_stock_before: numeric, source_cost_before: numeric, destination_cost_before: numeric}|null  $stockSnapshot
     */
    public static function recordWarehouseTransfer(
        WarehouseTransfer $transfer,
        InventoryAdjustmentReason $reason = InventoryAdjustmentReason::TRANSFER,
        ?array $stockSnapshot = null,
    ): InventoryAdjustment {
        return DB::transaction(function () use ($transfer, $reason, $stockSnapshot): InventoryAdjustment {
            FiscalYear::query()->whereKey($transfer->fiscal_year_id)->lockForUpdate()->firstOrFail();
            $existing = InventoryAdjustment::withoutGlobalScopes()->where('warehouse_transfer_id', $transfer->id)->first();
            if ($existing) {
                return $existing;
            }

            $invoice = new Invoice([
                'number' => app(InvoiceNumberService::class)->nextNumber(InvoiceType::INVENTORY_ADJUSTMENT, $transfer->fiscal_year_id),
                'invoice_type' => InvoiceType::INVENTORY_ADJUSTMENT,
                'fiscal_year_id' => $transfer->fiscal_year_id,
                'warehouse_id' => $transfer->from_warehouse_id,
                'date' => $transfer->transferred_at,
                'description' => $transfer->description,
                'creator_id' => $transfer->transferred_by,
                'status' => InvoiceStatus::APPROVED,
                'vat' => 0,
            ]);
            $invoice->forceFill([
                'approver_id' => $transfer->transferred_by,
                'created_at' => $transfer->created_at,
                'updated_at' => $transfer->updated_at,
            ])->saveQuietly();

            $line = new InventoryAdjustment;
            $line->forceFill([
                'invoice_id' => $invoice->id,
                'fiscal_year_id' => $transfer->fiscal_year_id,
                'product_id' => $transfer->product_id,
                'warehouse_id' => $transfer->from_warehouse_id,
                'warehouse_transfer_id' => $transfer->id,
                'destination_warehouse_id' => $transfer->to_warehouse_id,
                'reason' => $reason,
                'destination' => InventoryAdjustmentReason::TRANSFER,
                'quantity' => $transfer->quantity,
                'unit_cost' => $transfer->unit_cost,
                'stock_before' => $stockSnapshot['stock_before'] ?? null,
                'source_stock_before' => $stockSnapshot['source_stock_before'] ?? null,
                'destination_stock_before' => $stockSnapshot['destination_stock_before'] ?? null,
                'source_cost_before' => $stockSnapshot['source_cost_before'] ?? null,
                'destination_cost_before' => $stockSnapshot['destination_cost_before'] ?? null,
                'approver_id' => $transfer->transferred_by,
                'approved_at' => $transfer->created_at ?? $transfer->transferred_at,
                'created_at' => $transfer->created_at,
                'updated_at' => $transfer->updated_at,
            ])->save();

            self::createItem($invoice, $line, null, (float) $transfer->unit_cost);
            $invoice->update(['amount' => $invoice->items()->sum('amount')]);

            return $line;
        }, 5);
    }

    public function hasValuationRoundingDifference(Invoice $invoice): bool
    {
        $lines = $invoice->inventoryAdjustments()->with('product')->get();
        $warehouseStocks = WarehouseProductStock::query()
            ->whereIn('product_id', $lines->pluck('product_id')->unique())
            ->get()
            ->keyBy(fn (WarehouseProductStock $stock) => $stock->product_id.':'.$stock->warehouse_id);
        $damagedWarehouseId = Warehouse::query()
            ->where('fiscal_year_id', $invoice->fiscal_year_id)
            ->where('code', 'DAMAGED')
            ->value('id');

        foreach ($lines as $line) {
            $product = $line->product;
            if (! $product) {
                continue;
            }

            $quantity = (float) $line->quantity;
            $source = $warehouseStocks->get($product->id.':'.$line->warehouse_id);
            $sourceQuantity = (float) ($source?->quantity ?? 0);
            $sourceAverage = (float) ($source?->average_cost ?? $product->average_cost ?? 0);
            $unitCost = $line->manual_unit_cost === true
                ? (float) ($line->unit_cost ?? 0)
                : $sourceAverage;
            $sourceValueAfter = round($sourceQuantity * $sourceAverage, 2) - round($quantity * $unitCost, 2);

            if (abs(WarehouseService::stockValueRoundingDifference($sourceQuantity - $quantity, $sourceValueAfter)) >= 0.005) {
                return true;
            }

            if ($line->destination === InventoryAdjustmentReason::LOSS) {
                $productQuantity = (float) ($line->stock_before ?? $product->quantity);
                $productAverage = (float) ($line->product_cost_before ?? $product->average_cost ?? 0);
                $productValueAfter = round($productQuantity * $productAverage, 2) - round($quantity * $unitCost, 2);

                if (abs(WarehouseService::stockValueRoundingDifference($productQuantity - $quantity, $productValueAfter)) >= 0.005) {
                    return true;
                }

                continue;
            }

            $destinationId = $line->destination_warehouse_id;
            if ($line->destination === InventoryAdjustmentReason::DAMAGED_WAREHOUSE) {
                $destinationId = $damagedWarehouseId;
            }

            if (! $destinationId) {
                continue;
            }

            $destination = $warehouseStocks->get($product->id.':'.$destinationId);
            $destinationQuantity = (float) ($destination?->quantity ?? 0);
            $destinationAverage = (float) ($destination?->average_cost ?? $product->average_cost ?? 0);
            $destinationValueAfter = round($destinationQuantity * $destinationAverage, 2) + round($quantity * $unitCost, 2);

            if (abs(WarehouseService::stockValueRoundingDifference($destinationQuantity + $quantity, $destinationValueAfter)) >= 0.005) {
                return true;
            }
        }

        return false;
    }

    public function saveDraft(?InventoryAdjustment $adjustment, User $user, array $data): array
    {
        return DB::transaction(function () use ($adjustment, $user, $data): array {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail(getActiveFiscalYear());
            $this->fiscalYearGuard->ensureOpen($fiscalYear);
            if (! Carbon::parse($data['date'])->betweenIncluded(...$fiscalYear->range())) {
                throw ValidationException::withMessages(['date' => __('Provide an invoice date within the selected fiscal year.')]);
            }

            $invoice = $adjustment?->invoice()->lockForUpdate()->firstOrFail();
            $primary = $invoice?->inventoryAdjustment()->firstOrFail();
            if ($invoice?->status->isApproved()) {
                throw ValidationException::withMessages(['invoice' => __('Unapprove the invoice first to edit')]);
            }

            $replacedPath = isset($data['attachment_path']) ? $primary?->attachment_path : null;
            $details = collect($data)->only(['warehouse_id', 'reason', 'destination', 'expense_subject_id', 'destination_warehouse_id'])->all()
                + ['expense_subject_id' => null, 'destination_warehouse_id' => null];

            $invoice ??= new Invoice([
                'number' => app(InvoiceNumberService::class)->nextNumber(InvoiceType::INVENTORY_ADJUSTMENT, $fiscalYear->id),
                'invoice_type' => InvoiceType::INVENTORY_ADJUSTMENT,
                'fiscal_year_id' => $fiscalYear->id,
                'creator_id' => $user->id,
                'status' => InvoiceStatus::PENDING,
                'vat' => 0,
            ]);
            $rows = array_values($data['transactions']);
            $products = Product::whereKey(array_column($rows, 'product_id'))->get()->keyBy('id');
            $warehouseCosts = WarehouseProductStock::query()->where('warehouse_id', $data['warehouse_id'])
                ->whereIn('product_id', $products->keys())->pluck('average_cost', 'product_id');
            $invoice->fill([
                'warehouse_id' => $data['warehouse_id'],
                'date' => $data['date'],
                'description' => $data['description'] ?? null,
            ])->save();

            if ($primary) {
                $invoice->inventoryAdjustments()->whereKeyNot($primary->id)->delete();
            }
            $invoice->items()->delete();
            foreach ($rows as $index => $row) {
                $line = $index === 0 && $primary ? $primary : new InventoryAdjustment;
                $line->fill($details + [
                    'product_id' => $row['product_id'],
                    'quantity' => $row['quantity'],
                ]);
                if (! $line->exists) {
                    $line->fiscal_year_id = $fiscalYear->id;
                    $line->invoice()->associate($invoice);
                }
                if ($index === 0 && isset($data['attachment_path'])) {
                    $line->forceFill(collect($data)->only(['attachment_path', 'attachment_name'])->all());
                }
                $line->unit_cost = $row['unit_cost'] ?? null;
                $line->manual_unit_cost = $line->unit_cost !== null;
                $line->save();
                $primary ??= $line;
                $price = (float) ($line->unit_cost ?? $warehouseCosts->get($line->product_id) ?? $products[$line->product_id]->average_cost);
                self::createItem($invoice, $line, $row['desc'] ?? null, $price);
            }
            $invoice->update(['amount' => $this->invoiceAmount($invoice)]);

            return [$primary, $replacedPath];
        }, 5);
    }

    public function deleteDraft(InventoryAdjustment $adjustment): array
    {
        return DB::transaction(function () use ($adjustment): array {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($adjustment->fiscal_year_id);
            $this->fiscalYearGuard->ensureOpen($fiscalYear);
            $invoice = $adjustment->invoice()->lockForUpdate()->firstOrFail();
            $lines = $invoice->inventoryAdjustments();

            if ($invoice->status->isApproved() || $lines->whereNotNull('approved_at')->exists()) {
                throw ValidationException::withMessages(['invoice' => __('Unapprove the invoice before deleting it.')]);
            }

            $attachmentPaths = $invoice->inventoryAdjustments()->whereNotNull('attachment_path')->pluck('attachment_path')->all();
            $invoice->inventoryAdjustments()->delete();
            app(ActivityLogService::class)->deleteModels($invoice->items()->getQuery());
            $invoice->delete();

            return $attachmentPaths;
        }, 5);
    }

    public static function createItem(Invoice $invoice, InventoryAdjustment $line, ?string $description, float $price): void
    {
        $invoice->items()->create([
            'itemable_type' => Product::class,
            'itemable_id' => $line->product_id,
            'quantity' => $line->quantity,
            'quantity_at' => $line->stock_before ?? 0,
            'unit_price' => $price,
            'amount' => self::lineAmount($line, $price),
            'description' => $description,
            'discount' => 0,
            'vat' => 0,
        ]);
    }

    private static function lineAmount(InventoryAdjustment $line, float $price): float
    {
        $amount = round((float) $line->quantity * $price, 2);
        if ($amount < 0 || $amount > 999999999999.99) {
            throw ValidationException::withMessages(['quantity' => __('The inventory adjustment amount is outside the supported range.')]);
        }

        return $amount;
    }

    private function invoiceAmount(Invoice $invoice): float
    {
        return (float) $invoice->items()->sum('amount');
    }

    public static function canChangeStatus(InvoiceStatus $status, ?User $user = null): bool
    {
        $ability = $status->isApproved() ? 'inventory_adjustment.approve' : 'inventory_adjustment.unapprove';

        return ($user ?? auth()->user())?->canAny([$ability, 'inventory_adjustment.*']) ?? false;
    }

    public static function authorizeStatusChange(InvoiceStatus $status, ?User $user = null): void
    {
        abort_unless(self::canChangeStatus($status, $user), 403);
    }

    public function changeStatus(Invoice $invoice, InvoiceStatus $status, ?User $user, bool $confirm = false): void
    {
        self::authorizeStatusChange($status, $user);

        DB::transaction(function () use ($invoice, $status, $user, $confirm): void {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($invoice->fiscal_year_id);
            $this->fiscalYearGuard->ensureOpen($fiscalYear);
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $currentlyPosted = $invoice->status->isApproved();

            if ($invoice->status === $status || ($status->isUnapproved() && ! $currentlyPosted)) {
                return;
            }

            if (! in_array($status, [InvoiceStatus::APPROVED, InvoiceStatus::UNAPPROVED, InvoiceStatus::APPROVED_INACTIVE], true)
                || ($status->isApprovedInactive() && ! $currentlyPosted)) {
                throw ValidationException::withMessages(['status' => __('Invalid status action.')]);
            }

            $lines = $invoice->inventoryAdjustments()->with('warehouseTransfer')->lockForUpdate()->get();
            $productIds = $lines->pluck('product_id');
            $products = Product::whereKey($productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $decision = InvoiceService::getChangeStatusDecision($invoice, $status);
            if ($decision->hasErrors()) {
                throw ValidationException::withMessages(['status' => $decision->messages->where('type', 'error')->pluck('text')->all()]);
            }

            if ($status->isApproved()) {
                if (! $confirm && $this->hasValuationRoundingDifference($invoice)) {
                    throw ValidationException::withMessages([
                        'inventory_adjustment_confirmation' => __('Average cost rounding may cause a small difference in inventory value.'),
                    ]);
                }
                if (! $invoice->date->betweenIncluded(...$fiscalYear->range())) {
                    throw ValidationException::withMessages(['fiscal_year' => __('The approval date must be within the selected fiscal year.')]);
                }
                $this->post($invoice, $lines, $products, $user ?? auth()->user());
            } else {
                $this->reverse($invoice, $lines, $products, $status);
            }
        }, 5);
    }

    private function post(Invoice $invoice, Collection $lines, Collection $products, User $user): void
    {
        $primary = $lines->firstOrFail();
        $date = $invoice->date->toDateString();
        if (WarehouseTransfer::query()->whereIn('product_id', $products->keys())->whereDate('transferred_at', '>', $date)->exists()) {
            throw ValidationException::withMessages(['status' => __('The adjustment date must follow subsequent warehouse transfers.')]);
        }
        $approvedAt = now();
        $isLoss = $primary->destination === InventoryAdjustmentReason::LOSS;
        $destination = match ($primary->destination) {
            InventoryAdjustmentReason::LOSS => null,
            InventoryAdjustmentReason::TRANSFER => Warehouse::find($primary->destination_warehouse_id),
            InventoryAdjustmentReason::DAMAGED_WAREHOUSE => Warehouse::query()->where('code', 'DAMAGED')->first(),
        };
        if (! $isLoss && $destination === null) {
            throw ValidationException::withMessages(['destination' => $primary->destination === InventoryAdjustmentReason::TRANSFER
                ? __('Select a destination warehouse for the transfer.')
                : __('The damaged warehouse is missing in this fiscal year.')]);
        }

        $title = __('Inventory Adjustment').' #'.(int) $invoice->number;
        $items = $invoice->items()->get()->keyBy('itemable_id');
        $transactions = [];
        $lossDescriptions = [];
        foreach ($lines as $line) {
            $product = $products[$line->product_id];
            $item = $items[$line->product_id];
            $line->stock_before = $product->quantity;
            $description = implode(' · ', array_filter([$product->name, $line->reason->label(), $item->description], fn ($value) => filled($value)));

            if ($destination) {
                $this->postTransfer($line, $product, $destination, $title.' · '.$description, $date);
            } else {
                $lossDescription = __('Inventory loss ":product" due to ":reason"', [
                    'product' => $product->name,
                    'reason' => $line->reason->label(),
                ]);
                $lossDescriptions[] = $lossDescription;
                array_push($transactions, ...$this->postLoss($line, $product, $user, $lossDescription));
            }

            $line->approver()->associate($user);
            $line->approved_at = $approvedAt;
            $line->save();
            $item->update([
                'quantity_at' => $line->stock_before,
                'unit_price' => $line->unit_cost,
                'amount' => self::lineAmount($line, (float) $line->unit_cost),
            ]);
        }

        $document = $isLoss ? DocumentService::createDocument($user, [
            'title' => mb_substr(implode(' · ', $lossDescriptions), 0, 255),
            'date' => $date,
            'fiscal_year_id' => $invoice->fiscal_year_id,
            'documentable' => $primary,
            'approved_at' => $approvedAt,
            'approver_id' => $user->id,
        ], $transactions) : null;

        $invoice->forceFill([
            'status' => InvoiceStatus::APPROVED,
            'approver_id' => $user->id,
            'document_id' => $document?->id,
            'amount' => $this->invoiceAmount($invoice),
        ])->save();
    }

    private function postTransfer(InventoryAdjustment $line, Product $product, Warehouse $destination, string $description, string $date): void
    {
        $stocks = $this->lockStocks($line, $destination->id);
        $source = $stocks->get($line->warehouse_id);
        $target = $stocks->get($destination->id);
        $line->source_cost_before = $source?->average_cost;
        $line->destination_cost_before = $target?->average_cost ?? $product->average_cost ?? 0;
        $line->source_stock_before = $source?->quantity ?? 0;
        $line->destination_stock_before = $target?->quantity ?? 0;
        $this->resolvePostingUnitCost($line, (float) ($source?->average_cost ?? $product->average_cost));

        $transfer = $this->warehouseService->transfer(
            $product, $line->warehouse, $destination, (float) $line->quantity, mb_substr($description, 0, 1000), $date,
            preserveSourceCost: true, adjustment: $line,
        );
        $line->unit_cost = $transfer->unit_cost;
        $line->destination_warehouse_id = $destination->id;
    }

    private function postLoss(InventoryAdjustment $line, Product $product, User $user, string $description): array
    {
        $stock = $this->lockStocks($line, null)->get($line->warehouse_id);
        $quantity = (float) $line->quantity;
        if ($stock === null || (float) $stock->quantity < $quantity || (float) $product->quantity < $quantity) {
            throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
        }

        $expense = $line->expenseSubject;
        if ($expense === null || ! $product->inventorySubject || $expense->is($product->inventorySubject) || $expense->is_permanent
            || ! in_array($expense->type, [SubjectType::DEBTOR, SubjectType::BOTH], true) || $expense->children()->exists()) {
            throw ValidationException::withMessages(['expense_subject_id' => __('Select a valid expense account for this loss.')]);
        }

        $line->source_stock_before = $stock->quantity;
        $line->source_cost_before = $stock->average_cost;
        $this->resolvePostingUnitCost($line, (float) $stock->average_cost);
        $amount = self::lineAmount($line, (float) $line->unit_cost);
        $line->product_cost_before = $product->average_cost ?? 0;
        $stock->average_cost = WarehouseService::remainingAverageCost((float) $stock->quantity, (float) $stock->average_cost, $quantity, (float) $line->unit_cost);
        $productAverage = WarehouseService::remainingAverageCost((float) $product->quantity, (float) $product->average_cost, $quantity, (float) $line->unit_cost);
        $stock->quantity = (float) $stock->quantity - $quantity;
        $stock->save();
        $product->quantity = (float) $line->stock_before - $quantity;
        $product->average_cost = $productAverage;
        $product->save();

        return [
            ['subject_id' => $expense->id, 'value' => -$amount, 'desc' => mb_substr($description, 0, 500), 'user_id' => $user->id],
            ['subject_id' => $product->inventory_subject_id, 'value' => $amount, 'desc' => mb_substr($description, 0, 500), 'user_id' => $user->id],
        ];
    }

    private function reverse(Invoice $invoice, Collection $lines, Collection $products, InvoiceStatus $status): void
    {
        $document = $invoice->document;
        foreach ($lines as $line) {
            $this->reverseLine($line, $products[$line->product_id], $document);
        }

        $invoice->forceFill(['status' => $status, 'approver_id' => null, 'document_id' => null])->save();
        if ($document) {
            DocumentService::deleteInventoryAdjustmentPosting($lines->firstOrFail(), $document);
        }
    }

    private function resolvePostingUnitCost(InventoryAdjustment $line, float $averageCost): void
    {
        if ($line->manual_unit_cost === null && $line->unit_cost !== null && (float) $line->unit_cost !== $averageCost) {
            throw ValidationException::withMessages(['unit_cost' => __('Edit this draft to confirm its unit cost because the warehouse average has changed.')]);
        }

        if ($line->manual_unit_cost !== true) {
            $line->manual_unit_cost = false;
            $line->unit_cost = $averageCost;
        }
    }

    private function reverseLine(InventoryAdjustment $line, Product $product, ?Document $document): void
    {
        $transfer = $line->warehouseTransfer;
        $stocks = $this->lockStocks($line, $transfer?->to_warehouse_id);
        $source = $stocks->get($line->warehouse_id);
        $destination = $stocks->get($transfer?->to_warehouse_id);
        $quantity = (float) $line->quantity;

        if (! $source || $this->hasLaterExternalMovements($line, $document)
            || (float) $source->quantity !== round((float) $line->source_stock_before - $quantity, 2)
            || (float) $product->quantity !== round((float) $line->stock_before - ($transfer ? 0 : $quantity), 2)
            || ($transfer && (! $destination || (float) $destination->quantity !== round((float) $line->destination_stock_before + $quantity, 2)))) {
            throw ValidationException::withMessages(['status' => __('This invoice cannot be unapproved after subsequent stock movements for this product.')]);
        }

        $source->quantity = $line->source_stock_before;
        $source->average_cost = $line->source_cost_before ?? $source->average_cost;
        if ($transfer) {
            if ($line->source_cost_before === null || $line->destination_cost_before === null) {
                throw ValidationException::withMessages(['status' => __('The original warehouse costs are unavailable for this transfer.')]);
            }

            $destination->quantity = $line->destination_stock_before;
            $destination->average_cost = $line->destination_cost_before;
            $destination->save();
        } else {
            $product->quantity = $line->stock_before;
            // Older postings never changed the product average.
            $product->average_cost = $line->product_cost_before ?? $product->average_cost;
            $product->save();
        }
        $source->save();

        $line->forceFill([
            'unit_cost' => $line->manual_unit_cost === false ? null : $line->unit_cost,
            'approved_at' => null,
            'approver_id' => null,
            'warehouse_transfer_id' => null,
            'stock_before' => null,
            'source_stock_before' => null,
            'destination_stock_before' => null,
            'product_cost_before' => null,
            'source_cost_before' => null,
            'destination_cost_before' => null,
        ])->save();

        $transfer?->delete();
    }

    private function lockStocks(InventoryAdjustment $line, ?int $destinationId): Collection
    {
        return WarehouseProductStock::query()
            ->where('product_id', $line->product_id)
            ->whereIn('warehouse_id', array_filter([$line->warehouse_id, $destinationId]))
            ->orderBy('warehouse_id')->lockForUpdate()->get()->keyBy('warehouse_id');
    }

    private function hasLaterExternalMovements(InventoryAdjustment $line, ?Document $document): bool
    {
        $at = $line->approved_at;

        // Effective dates drive invoice conflicts. Also check actual posting order,
        // since a later posting can carry an earlier effective date.
        return Invoice::query()->whereKeyNot($line->invoice_id)->where('status', InvoiceStatus::APPROVED)
            ->whereHas('items', fn ($items) => $items->where('itemable_type', Product::class)
                ->where('itemable_id', $line->product_id))
            ->whereHas('document', fn ($documents) => $documents->where('created_at', '>', $at)
                ->when($document, fn ($query) => $query->orWhere(fn ($sameTime) => $sameTime
                    ->where('created_at', $at)->where('id', '>', $document->id))))
            ->exists()
            || AncillaryCost::query()->where('status', InvoiceStatus::APPROVED)
                ->whereHas('items', fn ($items) => $items->where('product_id', $line->product_id))
                ->whereHas('document', fn ($documents) => $documents->where('updated_at', '>', $at)
                    ->orWhere(fn ($sameTime) => $sameTime->where('updated_at', $at)
                        ->when($document, fn ($query) => $query->where('id', '>', $document->id))))
                ->exists()
            || WarehouseTransfer::query()->where('product_id', $line->product_id)
                ->when($line->warehouse_transfer_id, fn ($transfers, $id) => $transfers->whereKeyNot($id))
                ->whereNotIn('id', InventoryAdjustment::query()->whereNotNull('stock_before')->whereNotNull('warehouse_transfer_id')->select('warehouse_transfer_id'))
                ->where('created_at', '>=', $at)->exists();
    }
}
