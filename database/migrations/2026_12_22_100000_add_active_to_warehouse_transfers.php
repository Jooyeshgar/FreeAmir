<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('last_document_id')->nullable();
            $table->timestamp('reactivated_at')->nullable();
            $table->unsignedBigInteger('posting_order')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_transfers', fn (Blueprint $table) => $table->dropColumn(['is_active', 'last_document_id', 'reactivated_at', 'posting_order']));
    }
};
