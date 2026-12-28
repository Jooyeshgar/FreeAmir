<?php

namespace App\Services;

use App\DTO\InvoiceStatusDecision;
use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Models\AncillaryCost;
use App\Models\AncillaryCostItem;
use App\Models\Config;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryAdjustmentService
{
    public function __construct(private readonly FiscalYearMutationGuard $fiscalYearGuard) {}

    public function hasValuationRoundingDifference(Invoice $invoice): bool
    {
        $lines = $invoice->inventoryAdjustments()->with('product')->get();
        foreach ($lines as $line) {
            if (! $line->product) {
                continue;
            }

            $product = $line->product;
            $quantity = (float) $line->quantity;
            $average = (float) $product->average_cost;
            $unitCost = $line->manual_unit_cost === true
                ? (float) $line->unit_cost
                : CostOfGoodsService::averageCostOnDate($product, $invoice->date->toDateString());
            $valueAfter = round((float) $product->quantity * $average, 2) - round($quantity * $unitCost, 2);
            if (abs(WarehouseService::stockValueRoundingDifference((float) $product->quantity - $quantity, $valueAfter)) >= 0.005) {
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
            $details = collect($data)->only(['warehouse_id', 'reason'])->all()
                + ['destination' => InventoryAdjustmentReason::LOSS];

            $invoice ??= new Invoice([
                'number' => $data['number'] ?? app(InvoiceNumberService::class)->nextNumber(InvoiceType::INVENTORY_ADJUSTMENT, $fiscalYear->id),
                'invoice_type' => InvoiceType::INVENTORY_ADJUSTMENT,
                'fiscal_year_id' => $fiscalYear->id,
                'creator_id' => $user->id,
                'status' => InvoiceStatus::PENDING,
                'vat' => 0,
            ]);
            if (isset($data['number'])) {
                if (Invoice::where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)
                    ->where('number', $data['number'])->when($invoice->exists, fn ($query) => $query->whereKeyNot($invoice->id))->exists()) {
                    throw ValidationException::withMessages(['number' => __('This invoice number has already been used for this company.')]);
                }
                $invoice->number = $data['number'];
            }
            $rows = array_values($data['transactions']);
            $products = Product::whereKey(array_column($rows, 'product_id'))->get()->keyBy('id');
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
                $line->recovery_cost = $row['recovery_cost'] ?? 0;
                $line->manual_unit_cost = $line->unit_cost !== null;
                $line->save();
                $primary ??= $line;
                $price = (float) ($line->unit_cost ?? CostOfGoodsService::averageCostOnDate($products[$line->product_id], $invoice->date->toDateString()));
                self::ensureRecoveryWithinCost($line, $price, "transactions.{$index}.recovery_cost");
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

    public static function createItem(Invoice $invoice, InventoryAdjustment $line, ?string $description, float $price, float $quantityBefore = 0): void
    {
        $invoice->items()->create([
            'itemable_type' => Product::class,
            'itemable_id' => $line->product_id,
            'quantity' => $line->quantity,
            'quantity_at' => $quantityBefore,
            'unit_price' => $price,
            'amount' => self::expenseAmount($line, $price),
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

    private static function ensureRecoveryWithinCost(InventoryAdjustment $line, float $unitCost, string $field): void
    {
        if (round((float) $line->recovery_cost, 2) > round($unitCost, 2)) {
            throw ValidationException::withMessages([$field => __('The recovery cost cannot exceed the unit cost.')]);
        }
    }

    private static function expenseAmount(InventoryAdjustment $line, float $unitCost): float
    {
        $inventoryAmount = self::lineAmount($line, $unitCost);
        $recoveryAmount = self::lineAmount($line, (float) $line->recovery_cost);

        return round($inventoryAmount - $recoveryAmount, 2);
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

            $lines = $invoice->inventoryAdjustments()->lockForUpdate()->get();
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

    /** Reverse an approved adjustment as part of an atomic conflict-resolution batch. */
    public function reverseConflictDependent(
        Invoice $invoice,
        array $ignoredInvoiceIds = [],
        array $ignoredCostIds = [],
        array $ignoredTransferIds = [],
        bool $deferRecalculation = false,
    ): void {
        self::authorizeStatusChange(InvoiceStatus::UNAPPROVED);

        DB::transaction(function () use ($invoice, $ignoredInvoiceIds, $ignoredCostIds, $ignoredTransferIds, $deferRecalculation): void {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($invoice->fiscal_year_id);
            $this->fiscalYearGuard->ensureOpen($fiscalYear);
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if (! $invoice->status->isApproved()) {
                return;
            }

            $lines = $invoice->inventoryAdjustments()->lockForUpdate()->get();
            $products = Product::whereKey($lines->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $this->reverse(
                $invoice,
                $lines,
                $products,
                InvoiceStatus::APPROVED_INACTIVE,
                $ignoredInvoiceIds,
                $ignoredCostIds,
                $ignoredTransferIds,
                $deferRecalculation
            );
        }, 5);
    }

    private function post(Invoice $invoice, Collection $lines, Collection $products, User $user): void
    {
        $primary = $lines->firstOrFail();
        $date = $invoice->date->toDateString();
        if (WarehouseTransfer::query()->where('is_active', true)->whereIn('product_id', $products->keys())->whereDate('transferred_at', '>', $date)->exists()) {
            throw ValidationException::withMessages(['status' => __('The adjustment date must follow subsequent warehouse transfers.')]);
        }
        $approvedAt = now();
        $items = $invoice->items()->get()->keyBy('itemable_id');
        $transactions = [];
        $lossDescriptions = [];
        foreach ($lines as $line) {
            $product = $products[$line->product_id];
            $item = $items[$line->product_id];
            $quantityBefore = $product->quantity;

            $lossDescription = __('Inventory loss ":product" due to ":reason"', [
                'product' => $product->name,
                'reason' => $line->reason->label(),
            ]);
            $lossDescriptions[] = $lossDescription;
            array_push($transactions, ...$this->postLoss($line, $product, $user, $lossDescription));

            $line->destination = InventoryAdjustmentReason::LOSS;
            $line->approver()->associate($user);
            $line->approved_at = $approvedAt;
            $line->save();
            $item->update([
                'quantity_at' => $quantityBefore,
                'unit_price' => $line->unit_cost,
                'amount' => self::expenseAmount($line, (float) $line->unit_cost),
            ]);
        }

        $document = DocumentService::createDocument($user, [
            'title' => mb_substr(implode(' · ', $lossDescriptions), 0, 255),
            'date' => $date,
            'fiscal_year_id' => $invoice->fiscal_year_id,
            'documentable' => $primary,
            'approved_at' => $approvedAt,
            'approver_id' => $user->id,
        ], $transactions);

        $invoice->forceFill([
            'status' => InvoiceStatus::APPROVED,
            'approver_id' => $user->id,
            'document_id' => $document->id,
            'amount' => $this->invoiceAmount($invoice),
        ])->save();
    }

    private function lossAccounts(): array
    {
        $ids = Config::whereIn('key', ['inventory_adjustment', 'scrap_inventory'])->pluck('value', 'key');
        $subjects = Subject::withExists('children')->whereKey($ids->values()->all())->get()->keyBy('id');
        $expense = $subjects->get($ids->get('inventory_adjustment'));
        $scrap = $subjects->get($ids->get('scrap_inventory'));

        return [$expense, $scrap, $scrap && Product::where('inventory_subject_id', $scrap->id)->exists()];
    }

    /** Validate and price a loss without writing stock. Previews pass a copy of the line. */
    private function prepareLoss(InventoryAdjustment $line, Product $product, ?WarehouseProductStock $stock, float $averageCost,
        ?Subject $expense, ?Subject $scrap, bool $scrapUsedByProduct): array
    {
        $quantity = (float) $line->quantity;
        if ($stock === null || (float) $stock->quantity < $quantity || (float) $product->quantity < $quantity) {
            throw ValidationException::withMessages(['quantity' => __('The source warehouse does not have enough stock.')]);
        }

        if ($expense === null || ! $product->inventorySubject || $expense->is($product->inventorySubject) || $expense->is_permanent
            || ! in_array($expense->type, [SubjectType::DEBTOR, SubjectType::BOTH], true) || $expense->children_exists) {
            throw ValidationException::withMessages(['expense_subject_id' => __('Select a valid expense account for this loss.')]);
        }

        $this->resolvePostingUnitCost($line, $averageCost);
        self::ensureRecoveryWithinCost($line, (float) $line->unit_cost, 'recovery_cost');
        $amount = self::lineAmount($line, (float) $line->unit_cost);
        $recoveryAmount = self::lineAmount($line, (float) $line->recovery_cost);
        $expenseAmount = round($amount - $recoveryAmount, 2);

        $recoverySubject = null;
        if ($recoveryAmount > 0) {
            $recoverySubject = $scrap;
            if ($recoverySubject === null || $recoverySubject->is($product->inventorySubject) || ! $recoverySubject->is_permanent
                || ! in_array($recoverySubject->type, [SubjectType::DEBTOR, SubjectType::BOTH], true) || $recoverySubject->children_exists
                || $scrapUsedByProduct) {
                throw ValidationException::withMessages(['recovery_cost' => __('Select a valid scrap inventory account for the recovery cost.')]);
            }
        }

        $line->product_cost_before = $product->average_cost ?? 0;
        $productAverage = WarehouseService::remainingAverageCost((float) $product->quantity, (float) $product->average_cost, $quantity, (float) $line->unit_cost);

        return [$amount, $expenseAmount, $recoveryAmount, $recoverySubject, $productAverage];
    }

    private function postLoss(InventoryAdjustment $line, Product $product, User $user, string $description): array
    {
        $stock = $this->lockStocks($line)->get($line->warehouse_id);
        [$expense, $scrap, $scrapUsedByProduct] = $this->lossAccounts();
        [$amount, $expenseAmount, $recoveryAmount, $recoverySubject, $productAverage] = $this->prepareLoss(
            $line, $product, $stock, CostOfGoodsService::averageCostOnDate($product, $line->invoice->date->toDateString()),
            $expense, $scrap, $scrapUsedByProduct
        );
        $quantity = (float) $line->quantity;
        $stock->quantity = (float) $stock->quantity - $quantity;
        $stock->save();
        $product->quantity = (float) $product->quantity - $quantity;
        $product->average_cost = $productAverage;
        $product->save();

        $transactions = [
            ['subject_id' => $expense->id, 'value' => -$expenseAmount, 'desc' => mb_substr($description, 0, 500), 'user_id' => $user->id],
            ['subject_id' => $product->inventory_subject_id, 'value' => $amount, 'desc' => mb_substr($description, 0, 500), 'user_id' => $user->id],
        ];
        if ($recoverySubject) {
            $transactions[] = ['subject_id' => $recoverySubject->id, 'value' => -$recoveryAmount, 'desc' => mb_substr($description, 0, 500), 'user_id' => $user->id];
        }

        return $transactions;
    }

    private function reverse(
        Invoice $invoice,
        Collection $lines,
        Collection $products,
        InvoiceStatus $status,
        array $ignoredInvoiceIds = [],
        array $ignoredCostIds = [],
        array $ignoredTransferIds = [],
        bool $deferRecalculation = false,
    ): void {
        $document = $invoice->document;
        foreach ($lines as $line) {
            if ($this->hasLaterExternalMovements($line, $document, $ignoredInvoiceIds, $ignoredCostIds, $ignoredTransferIds)) {
                throw ValidationException::withMessages(['status' => __('This invoice cannot be unapproved after subsequent stock movements for this product.')]);
            }
        }
        $invoice->forceFill(['status' => $status, 'approver_id' => null, 'document_id' => null])->save();
        foreach ($lines as $line) {
            $line->forceFill([
                'unit_cost' => $line->manual_unit_cost === false ? null : $line->unit_cost,
                'approved_at' => null,
                'approver_id' => null,
                'product_cost_before' => null,
            ])->save();
            if (! $deferRecalculation) {
                ProductService::recalculateQuantity($products[$line->product_id]);
            }
        }
        if ($document) {
            DocumentService::deleteInventoryAdjustmentPosting($lines->firstOrFail(), $document);
        }
    }

    private function resolvePostingUnitCost(InventoryAdjustment $line, float $averageCost): void
    {
        if ($line->manual_unit_cost === null && $line->unit_cost !== null && (float) $line->unit_cost !== $averageCost) {
            throw ValidationException::withMessages(['unit_cost' => __('Edit this draft to confirm its unit cost because the product average has changed.')]);
        }

        if ($line->manual_unit_cost !== true) {
            $line->manual_unit_cost = false;
            $line->unit_cost = $averageCost;
        }
    }

    private function lockStocks(InventoryAdjustment $line): Collection
    {
        return WarehouseProductStock::query()
            ->where('product_id', $line->product_id)
            ->where('warehouse_id', $line->warehouse_id)
            ->orderBy('warehouse_id')->lockForUpdate()->get()->keyBy('warehouse_id');
    }

    private function hasLaterExternalMovements(
        InventoryAdjustment $line,
        ?Document $document,
        array $ignoredInvoiceIds = [],
        array $ignoredCostIds = [],
        array $ignoredTransferIds = [],
    ): bool {
        $at = $line->approved_at;

        // Effective dates drive invoice conflicts. Also check actual posting order,
        // since a later posting can carry an earlier effective date.
        return Invoice::query()->whereKeyNot($line->invoice_id)->where('status', InvoiceStatus::APPROVED)
            ->when($ignoredInvoiceIds, fn ($query, $ids) => $query->whereNotIn('id', $ids))
            ->whereHas('items', fn ($items) => $items->where('itemable_type', Product::class)
                ->where('itemable_id', $line->product_id))
            ->whereHas('document', fn ($documents) => $documents->where('created_at', '>', $at)
                ->when($document, fn ($query) => $query->orWhere(fn ($sameTime) => $sameTime
                    ->where('created_at', $at)->where('id', '>', $document->id))))
            ->exists()
            || AncillaryCost::query()->where('status', InvoiceStatus::APPROVED)
                ->when($ignoredCostIds, fn ($query, $ids) => $query->whereNotIn('id', $ids))
                ->whereHas('items', fn ($items) => $items->where('product_id', $line->product_id))
                ->whereHas('document', fn ($documents) => $documents->where('updated_at', '>', $at)
                    ->orWhere(fn ($sameTime) => $sameTime->where('updated_at', $at)
                        ->when($document, fn ($query) => $query->where('id', '>', $document->id))))
                ->exists()
            || InventoryAdjustment::query()->where('product_id', $line->product_id)->where('invoice_id', '!=', $line->invoice_id)
                ->when($ignoredInvoiceIds, fn ($query, $ids) => $query->whereNotIn('invoice_id', $ids))
                ->where(fn ($query) => $query->where('approved_at', '>', $at)
                    ->orWhere(fn ($sameTime) => $sameTime->where('approved_at', $at)
                        ->where(function ($order) use ($document, $line) {
                            if ($document) {
                                $order->whereHas('invoice', fn ($invoice) => $invoice->where('document_id', '>', $document->id))
                                    ->orWhere(fn ($legacy) => $legacy->where('id', '>', $line->id)
                                        ->whereHas('invoice', fn ($invoice) => $invoice->whereNull('document_id')));
                            } else {
                                $order->where('id', '>', $line->id);
                            }
                        })))
                ->exists()
            || WarehouseTransfer::query()->where('is_active', true)->where('product_id', $line->product_id)
                ->when($ignoredTransferIds, fn ($query, $ids) => $query->whereNotIn('id', $ids))
                ->where(WarehouseService::postedAfterDocument($at, $document?->id ?? 0))
                ->exists();
    }

    /** Load each kind of movement once for all products on the page. */
    public function evaluateActions(Collection $invoices, FiscalYear $year): void
    {
        if ($invoices->isEmpty()) {
            return;
        }
        $invoices->loadMissing(['inventoryAdjustments.product.inventorySubject', 'document']);
        $ids = $invoices->flatMap->inventoryAdjustments->pluck('product_id')->unique();
        $stocks = WarehouseProductStock::whereIn('product_id', $ids)->get()->groupBy('product_id');
        $transfers = WarehouseTransfer::where('is_active', true)->whereIn('product_id', $ids)->get()->groupBy('product_id');
        $items = InvoiceItem::where('itemable_type', Product::class)->whereIn('itemable_id', $ids)
            ->whereHas('invoice')->with('invoice.document')->get()->groupBy('itemable_id');
        $losses = InventoryAdjustment::approvedLosses()->whereIn('product_id', $ids)->with('invoice.items')->get()->groupBy('product_id');
        $costs = AncillaryCostItem::whereIn('product_id', $ids)->whereHas('ancillaryCost')
            ->with(['ancillaryCost.invoice', 'ancillaryCost.document'])->get()->groupBy('product_id');
        $opening = Invoice::where('invoice_type', InvoiceType::BEGINNING_INVENTORY)
            ->where('status', InvoiceStatus::APPROVED)->max('date');
        $accounts = $this->lossAccounts();
        $history = [];

        foreach ($invoices as $invoice) {
            $decision = new InvoiceStatusDecision;
            $invoice->changeStatusValidation = $decision;
            $posted = $invoice->status->isApproved();
            $date = $invoice->date->toDateString();
            if (! $posted && ! $invoice->date->betweenIncluded(...$year->range())) {
                $decision->addMessage('error', __('The approval date must be within the selected fiscal year.'));
            }
            if (! $posted && $opening && $date <= substr($opening, 0, 10)) {
                $decision->addMessage('error', __('invoices.status_change.movement_date_must_follow_opening'));
            }
            if ($posted && $invoice->document && ($invoice->document->documentable_type !== InventoryAdjustment::class
                || (int) $invoice->document->documentable_id !== $invoice->inventoryAdjustments->first()?->id)) {
                $decision->addMessage('error', __('This document is managed by its inventory adjustment.'));
            }

            $related = $invoice->inventoryAdjustments->flatMap(fn ($line) => $items->get($line->product_id, collect())->pluck('invoice'))
                ->unique('id')->sortBy('id')->values();
            $key = [$invoice->date, $invoice->id];
            $subsequent = $related->filter(fn ($other) => $other->status->isApproved() && [$other->date, $other->id] > $key);
            if (! $posted) {
                $prior = $related->filter(fn ($other) => ! $other->status->isApproved() && [$other->date, $other->id] < $key);
                InvoiceService::addInvoiceDependencyMessage($decision, 'prior_unapproved_buy', $prior);
            }
            InvoiceService::addInvoiceDependencyMessage($decision, 'subsequent_approved', $subsequent);

            foreach ($invoice->inventoryAdjustments as $line) {
                $id = $line->product_id;
                $movements = $items->get($id, collect());
                $productLosses = $losses->get($id, collect());
                $this->dependencies($decision, $invoice, $line, $movements->pluck('invoice'),
                    $costs->get($id, collect())->pluck('ancillaryCost'), $transfers->get($id, collect()), $productLosses, $subsequent->isNotEmpty());
                if ($posted) {
                    continue;
                }

                $history[$id] ??= CostOfGoodsService::movementHistory(
                    $movements->filter(fn ($item) => $item->invoice->status->isApproved() && $item->invoice->invoice_type !== InvoiceType::INVENTORY_ADJUSTMENT),
                    $productLosses
                );
                $stock = $stocks->get($id)?->firstWhere('warehouse_id', $line->warehouse_id);
                $product = $line->product;
                $preview = clone $line;
                try {
                    $this->prepareLoss($preview, $product, $stock, CostOfGoodsService::costFromHistory($product, $date, $history[$id]), ...$accounts);
                    $value = round($product->quantity * $product->average_cost, 2) - round($line->quantity * $preview->unit_cost, 2);
                    if (abs(WarehouseService::stockValueRoundingDifference($product->quantity - $line->quantity, $value)) >= 0.005) {
                        $decision->addMessage('warning', __('Average cost rounding may cause a small difference in inventory value.'));
                    }
                } catch (ValidationException $error) {
                    $decision->addMessage('error', $product->name.' — '.collect($error->errors())->flatten()->first());
                }
            }
            $decision->conflicts = $decision->conflicts->unique(fn ($entry) => $entry::class.':'.$entry->id)->values();
            $decision->messages = $decision->messages->unique('text')->values();
        }
    }

    private function dependencies(InvoiceStatusDecision $decision, Invoice $invoice, InventoryAdjustment $line,
        BaseCollection $invoices, BaseCollection $costs, BaseCollection $transfers, BaseCollection $losses, bool $hasSubsequentInvoice): void
    {
        $at = $line->approved_at;
        $key = [$invoice->date, $invoice->id];
        $posting = [$at, $invoice->document_id];
        $external = false;
        foreach ($invoices as $other) {
            if ($other->is($invoice)) {
                continue;
            }
            if ($at && $other->status->isApproved() && $other->document && [$other->document->created_at, $other->document_id] > $posting) {
                $external = true;
            }
        }
        foreach ($costs as $cost) {
            $parent = [$cost->invoice->date, $cost->invoice_id];
            if ($at) {
                if ($cost->status->isApproved() && $cost->document && [$cost->document->updated_at, $cost->document_id] > $posting) {
                    $external = true;
                }
            } elseif ($cost->status->isApproved() && $parent > $key) {
                $decision->addMessage('error', __('invoices.status_change.blocked_by_subsequent_ancillary_cost_approved', ['ancillary_costs' => $cost->id]));
                $decision->addConflict($cost);
            } elseif (! $cost->status->isApproved() && $parent < $key) {
                $decision->addMessage('warning', __('invoices.status_change.prior_ancillary_cost_unapproved', ['ancillary_costs' => $cost->id]));
                $decision->addConflict($cost);
            }
        }
        if (! $at && $transfers->contains(fn ($transfer) => $transfer->transferred_at->gt($invoice->date))) {
            $decision->addMessage('error', __('The adjustment date must follow subsequent warehouse transfers.'));
        }
        if ($at && ! $hasSubsequentInvoice && ($external || $losses->contains(function ($loss) use ($invoice, $line, $at) {
            // Draft line IDs can be assigned in a different order from approval documents.
            if ($loss->invoice_id === $invoice->id) {
                return false;
            }

            if ($invoice->document_id !== null && $loss->invoice->document_id !== null) {
                return [$loss->approved_at, $loss->invoice->document_id] > [$at, $invoice->document_id];
            }

            return [$loss->approved_at, $loss->id] > [$at, $line->id];
        })
            || $transfers->contains(fn ($transfer) => WarehouseService::postedAt($transfer) > $at || (WarehouseService::postedAt($transfer) == $at
                && ($transfer->last_document_id === null || $transfer->last_document_id >= $invoice->document_id))))) {
            $decision->addMessage('error', __('This invoice cannot be unapproved after subsequent stock movements for this product.'));
        }
    }
}
