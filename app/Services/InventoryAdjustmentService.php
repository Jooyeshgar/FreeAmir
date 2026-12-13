<?php

namespace App\Services;

use App\Enums\InventoryAdjustment as AdjustmentOption;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryAdjustmentService
{
    public function __construct(private readonly FiscalYearMutationGuard $fiscalYearGuard, private readonly WarehouseService $warehouseService) {}

    /** @return array{InventoryAdjustment, ?string} */
    public function saveDraft(?InventoryAdjustment $adjustment, User $user, array $data): array
    {
        return DB::transaction(function () use ($adjustment, $user, $data): array {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail(getActiveFiscalYear());
            $this->fiscalYearGuard->ensureOpen($fiscalYear);

            if ($adjustment) {
                $adjustment = InventoryAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
                if ($adjustment->approved_at !== null) {
                    throw ValidationException::withMessages(['invoice' => __('Unapprove the invoice first to edit')]);
                }
            } else {
                $adjustment = new InventoryAdjustment;
                $adjustment->fiscal_year_id = $fiscalYear->id;
                $adjustment->creator_id = $user->id;
            }

            $replacedPath = isset($data['attachment_path']) ? $adjustment->attachment_path : null;
            $adjustment->fill($data + ['expense_subject_id' => null]);
            if (isset($data['attachment_path'])) {
                $adjustment->forceFill([
                    'attachment_path' => $data['attachment_path'],
                    'attachment_name' => $data['attachment_name'],
                ]);
            }

            $invoice = $adjustment->exists ? $adjustment->invoice : self::newInvoice($adjustment);
            $invoice->warehouse_id = $adjustment->warehouse_id;
            $invoice->save();
            $adjustment->invoice()->associate($invoice);
            $adjustment->save();

            return [$adjustment, $replacedPath];
        }, 5);
    }

    public static function newInvoice(InventoryAdjustment $adjustment, int|float|string|null $number = null): Invoice
    {
        return new Invoice([
            'number' => $number ?? app(InvoiceNumberService::class)->nextNumber(InvoiceType::INVENTORY_ADJUSTMENT, $adjustment->fiscal_year_id),
            'invoice_type' => InvoiceType::INVENTORY_ADJUSTMENT,
            'fiscal_year_id' => $adjustment->fiscal_year_id,
            'creator_id' => $adjustment->creator_id,
            'warehouse_id' => $adjustment->warehouse_id,
            'date' => $adjustment->approved_at ?? $adjustment->created_at ?? now(),
            'status' => $adjustment->approved_at ? InvoiceStatus::APPROVED : InvoiceStatus::PENDING,
            'vat' => 0,
            'amount' => round((float) $adjustment->quantity * (float) $adjustment->unit_cost, 2),
        ]);
    }

    public function approve(InventoryAdjustment $adjustment, User $user): void
    {
        DB::transaction(function () use ($adjustment, $user): void {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($adjustment->fiscal_year_id);
            $this->fiscalYearGuard->ensureOpen($fiscalYear);

            $adjustment = InventoryAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->approved_at !== null) {
                return;
            }

            $approvedAt = now();
            if (! $approvedAt->betweenIncluded(...$fiscalYear->range())) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('The approval date must be within the selected fiscal year.'),
                ]);
            }

            $product = $adjustment->product()->lockForUpdate()->firstOrFail();
            $quantity = (float) $adjustment->quantity;
            $adjustment->stock_before = $product->quantity;

            $document = null;
            if ($adjustment->destination === AdjustmentOption::DAMAGED_WAREHOUSE) {
                $destination = Warehouse::query()->where('code', 'DAMAGED')->first();
                if ($destination === null) {
                    throw ValidationException::withMessages([
                        'destination' => __('The damaged warehouse is missing in this fiscal year.'),
                    ]);
                }

                $stocks = $this->lockStocks($adjustment, $destination->id);
                $adjustment->source_cost_before = $stocks->get($adjustment->warehouse_id)?->average_cost;
                $adjustment->destination_cost_before = $stocks->get($destination->id)?->average_cost ?? $product->average_cost ?? 0;

                $transfer = $this->warehouseService->transfer(
                    $product, $adjustment->warehouse, $destination, $quantity,
                    __('Inventory Adjustment').' #'.(int) $adjustment->invoice->number.' · '.$adjustment->reason->label(),
                );
                $adjustment->warehouseTransfer()->associate($transfer);
                $adjustment->unit_cost = $transfer->unit_cost;
                $stocks = WarehouseProductStock::query()->where('product_id', $product->id)
                    ->whereIn('warehouse_id', [$adjustment->warehouse_id, $destination->id])->pluck('quantity', 'warehouse_id');
                $adjustment->source_stock_before = (float) $stocks[$adjustment->warehouse_id] + $quantity;
                $adjustment->destination_stock_before = (float) $stocks[$destination->id] - $quantity;
            } else {
                $document = $this->postLoss($adjustment, $product, $quantity, $user, $approvedAt->toDateString());
            }

            $adjustment->approver()->associate($user);
            $adjustment->approved_at = $approvedAt;
            $adjustment->save();
            $invoice = $adjustment->invoice;
            $invoice->forceFill([
                'date' => $approvedAt->toDateString(),
                'status' => InvoiceStatus::APPROVED,
                'approver_id' => $user->id,
                'document_id' => $document?->id,
                'amount' => round($quantity * (float) $adjustment->unit_cost, 2),
            ])->save();
        }, 5);
    }

    public function unapprove(InventoryAdjustment $adjustment): void
    {
        DB::transaction(function () use ($adjustment): void {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($adjustment->fiscal_year_id);
            $this->fiscalYearGuard->ensureOpen($fiscalYear);

            $adjustment = InventoryAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->approved_at === null) {
                return;
            }

            $product = $adjustment->product()->lockForUpdate()->firstOrFail();
            $transfer = $adjustment->warehouseTransfer;
            $stocks = $this->lockStocks($adjustment, $transfer?->to_warehouse_id);
            $source = $stocks->get($adjustment->warehouse_id);
            $destination = $stocks->get($transfer?->to_warehouse_id);
            $quantity = (float) $adjustment->quantity;
            $document = $adjustment->document;

            if (! $source || $this->hasLaterStockMovements($adjustment, $document)
                || (float) $source->quantity !== round((float) $adjustment->source_stock_before - $quantity, 2)
                || (float) $product->quantity !== round((float) $adjustment->stock_before - ($transfer ? 0 : $quantity), 2)
                || ($transfer && (! $destination || (float) $destination->quantity !== round((float) $adjustment->destination_stock_before + $quantity, 2)))) {
                throw ValidationException::withMessages(['status' => __('This invoice cannot be unapproved after subsequent stock movements for this product.')]);
            }

            if ($transfer && ($adjustment->source_cost_before === null || $adjustment->destination_cost_before === null)) {
                throw ValidationException::withMessages(['status' => __('The original warehouse costs are unavailable for this transfer.')]);
            }

            $source->quantity = $adjustment->source_stock_before;
            if ($transfer) {
                $source->average_cost = $adjustment->source_cost_before;
                $destination->quantity = $adjustment->destination_stock_before;
                $destination->average_cost = $adjustment->destination_cost_before;
                $destination->save();
            } else {
                $product->increment('quantity', $quantity);
            }
            $source->save();

            $adjustment->forceFill([
                'approved_at' => null,
                'approver_id' => null,
                'warehouse_transfer_id' => null,
                'unit_cost' => null,
                'stock_before' => null,
                'source_stock_before' => null,
                'destination_stock_before' => null,
                'source_cost_before' => null,
                'destination_cost_before' => null,
            ])->save();
            $adjustment->invoice->forceFill([
                'status' => InvoiceStatus::UNAPPROVED,
                'approver_id' => null,
                'document_id' => null,
                'amount' => 0,
            ])->save();

            $transfer?->delete();
            if ($document) {
                DocumentService::deleteInventoryAdjustmentPosting($adjustment, $document);
            }
        }, 5);
    }

    private function lockStocks(InventoryAdjustment $adjustment, ?int $destinationId): Collection
    {
        $warehouseIds = array_filter([$adjustment->warehouse_id, $destinationId]);

        return WarehouseProductStock::query()
            ->where('product_id', $adjustment->product_id)
            ->whereIn('warehouse_id', $warehouseIds)
            ->orderBy('warehouse_id')->lockForUpdate()->get()->keyBy('warehouse_id');
    }

    private function hasLaterStockMovements(InventoryAdjustment $adjustment, ?Document $posting): bool
    {
        $at = $adjustment->approved_at;

        return Invoice::query()
            ->where('invoice_type', '!=', InvoiceType::INVENTORY_ADJUSTMENT)
            ->whereIn('status', InvoiceStatus::approvedOrSettled())
            ->whereHas('items', fn ($items) => $items->where('itemable_type', Product::class)->where('itemable_id', $adjustment->product_id))
            ->where(fn ($invoices) => $invoices->whereDate('date', '>', $at)
                ->orWhereHas('document', fn ($documents) => $documents->where('updated_at', '>', $at)
                    ->orWhere(fn ($sameTime) => $sameTime->where('updated_at', $at)
                        ->when($posting, fn ($query) => $query->where('id', '>', $posting->id),
                            fn ($query) => $query->whereDate('invoices.date', $at)))))
            ->exists()
            || AncillaryCost::query()->where('status', InvoiceStatus::APPROVED)
                ->whereHas('items', fn ($items) => $items->where('product_id', $adjustment->product_id))
                ->whereHas('document', fn ($documents) => $documents->where('updated_at', '>', $at)
                    ->orWhere(fn ($sameTime) => $sameTime->where('updated_at', $at)
                        ->when($posting, fn ($query) => $query->where('id', '>', $posting->id))))
                ->exists()
            || InventoryAdjustment::query()->where('product_id', $adjustment->product_id)->whereKeyNot($adjustment->id)
                ->where('approved_at', '>=', $at)->exists()
            || WarehouseTransfer::query()->where('product_id', $adjustment->product_id)
                ->when($adjustment->warehouse_transfer_id, fn ($transfers, $id) => $transfers->whereKeyNot($id))
                ->where('created_at', '>=', $at)->exists();
    }

    private function postLoss(InventoryAdjustment $adjustment, Product $product, float $quantity, User $user, string $date): Document
    {
        $stock = WarehouseProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $adjustment->warehouse_id)->lockForUpdate()->first();

        if ($stock === null || (float) $stock->quantity < $quantity || (float) $product->quantity < $quantity) {
            throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
        }

        $expense = $adjustment->expenseSubject;
        if ($expense === null || ! $product->inventorySubject || $expense->is($product->inventorySubject) || $expense->is_permanent
            || ! in_array($expense->type, [SubjectType::DEBTOR, SubjectType::BOTH], true) || $expense->children()->exists()) {
            throw ValidationException::withMessages(['expense_subject_id' => __('Select a valid expense account for this loss.')]);
        }

        $adjustment->unit_cost = $product->average_cost ?? 0;
        $amount = round($quantity * (float) $adjustment->unit_cost, 2);
        if ($amount < 0 || $amount > 999999999999.99) {
            throw ValidationException::withMessages(['quantity' => __('The inventory adjustment amount is outside the supported range.')]);
        }

        $adjustment->source_stock_before = $stock->quantity;
        $description = $product->name.' · '.$adjustment->reason->label();

        $document = DocumentService::createDocument($user, [
            'title' => __('Inventory Adjustment').' #'.(int) $adjustment->invoice->number,
            'date' => $date,
            'fiscal_year_id' => $adjustment->fiscal_year_id,
            'documentable' => $adjustment,
            'approved_at' => $date,
            'approver_id' => $user->id,
        ], [
            ['subject_id' => $expense->id, 'value' => -$amount, 'desc' => $description, 'user_id' => $user->id],
            ['subject_id' => $product->inventory_subject_id, 'value' => $amount, 'desc' => $description, 'user_id' => $user->id],
        ]);

        $stock->decrement('quantity', $quantity);
        $product->decrement('quantity', $quantity);

        return $document;
    }
}
