<?php

use App\Enums\InventoryAdjustment as AdjustmentOption;
use App\Models\WarehouseTransfer;
use App\Services\InventoryAdjustmentService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        WarehouseTransfer::withoutGlobalScopes()
            ->whereDoesntHave('inventoryAdjustment', fn ($query) => $query->withoutGlobalScopes())
            ->eachById(fn (WarehouseTransfer $transfer) => InventoryAdjustmentService::recordWarehouseTransfer($transfer, AdjustmentOption::DEFECTIVE));
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $adjustments = DB::table('inventory_adjustments')->whereNotNull('warehouse_transfer_id')->whereNull('stock_before');
            $invoiceIds = $adjustments->pluck('invoice_id');
            $adjustments->delete();
            DB::table('invoice_items')->whereIn('invoice_id', $invoiceIds)->delete();
            DB::table('invoices')->whereIn('id', $invoiceIds)->delete();
        });
    }
};
