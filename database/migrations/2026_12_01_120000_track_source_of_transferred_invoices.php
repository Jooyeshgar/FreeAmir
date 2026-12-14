<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('transferred_from_invoice_id')->nullable();
            $table->index(['fiscal_year_id', 'transferred_from_invoice_id'], 'invoices_transfer_source_index');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('invoices_transfer_source_index');
            $table->dropColumn('transferred_from_invoice_id');
        });
    }
};
