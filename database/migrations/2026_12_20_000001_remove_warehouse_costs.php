<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_product_stocks', function (Blueprint $table) {
            $table->dropColumn('average_cost');
        });

        Schema::table('warehouse_transfers', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_product_stocks', function (Blueprint $table) {
            $table->decimal('average_cost', 18, 2)->default(0);
        });

        Schema::table('warehouse_transfers', function (Blueprint $table) {
            $table->decimal('unit_cost', 18, 2)->default(0);
        });
    }
};
