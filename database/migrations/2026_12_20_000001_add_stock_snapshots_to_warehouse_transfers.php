<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table) {
            $table->decimal('stock_before', 18, 2)->nullable();
            $table->decimal('source_stock_before', 18, 2)->nullable();
            $table->decimal('destination_stock_before', 18, 2)->nullable();
            $table->decimal('source_cost_before', 18, 2)->nullable();
            $table->decimal('destination_cost_before', 18, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table) {
            $table->dropColumn(['stock_before', 'source_stock_before', 'destination_stock_before', 'source_cost_before', 'destination_cost_before']);
        });
    }
};
