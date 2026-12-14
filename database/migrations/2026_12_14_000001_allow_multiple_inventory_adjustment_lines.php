<?php

use App\Models\Product;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_adjustments', function (Blueprint $table) {
            $table->unique(['invoice_id', 'product_id']);
        });
        Schema::table('inventory_adjustments', function (Blueprint $table) {
            $table->dropUnique(['invoice_id']);
        });

        DB::table('inventory_adjustments')->whereNotNull('invoice_id')->chunkById(500, function ($adjustments) {
            DB::table('invoice_items')->insert($adjustments->map(fn ($line) => [
                'invoice_id' => $line->invoice_id,
                'itemable_type' => Product::class,
                'itemable_id' => $line->product_id,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_cost ?? 0,
                'discount' => 0,
                'vat' => 0,
                'amount' => round($line->quantity * ($line->unit_cost ?? 0), 2),
                'quantity_at' => $line->stock_before ?? 0,
                'created_at' => $line->created_at,
                'updated_at' => $line->updated_at,
            ])->all());
        });
    }

    public function down(): void
    {
        // Restoring the unique invoice key fails safely if multi-product invoices exist.
        Schema::table('inventory_adjustments', function (Blueprint $table) {
            $table->unique('invoice_id');
        });
        Schema::table('inventory_adjustments', function (Blueprint $table) {
            $table->dropUnique(['invoice_id', 'product_id']);
        });

        DB::table('invoice_items')->whereIn('invoice_id', DB::table('inventory_adjustments')->select('invoice_id'))->delete();
    }
};
