<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('destination_warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('expense_subject_id')->nullable()->constrained('subjects')->restrictOnDelete();
            $table->foreignId('warehouse_transfer_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('reason');
            $table->unsignedTinyInteger('destination');
            $table->decimal('quantity', 18, 2);
            $table->decimal('unit_cost', 18, 2)->nullable();
            $table->boolean('manual_unit_cost')->nullable()->default(false);
            $table->decimal('product_cost_before', 18, 2)->nullable();
            $table->decimal('stock_before', 18, 2)->nullable();
            $table->decimal('source_stock_before', 18, 2)->nullable();
            $table->decimal('destination_stock_before', 18, 2)->nullable();
            $table->decimal('source_cost_before', 18, 2)->nullable();
            $table->decimal('destination_cost_before', 18, 2)->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['invoice_id', 'product_id']);
            $table->index(['fiscal_year_id', 'product_id', 'approved_at'], 'inventory_adjustments_product_approval_index');
        });

        Permission::findOrCreate('inventory_adjustment.*', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::table('fiscal_years')->orderBy('id')->pluck('id')->each(function (int $fiscalYearId): void {
            $subjectId = DB::table('subjects')->where('fiscal_year_id', $fiscalYearId)->where('code', '040008')->value('id');

            if (! $subjectId) {
                return;
            }

            DB::table('configs')->insertOrIgnore(
                ['key' => 'inventory_adjustment', 'fiscal_year_id' => $fiscalYearId, 'value' => (string) $subjectId, 'desc' => 'ضایعات کالا', 'type' => 3, 'category' => 1],
            );
        });
    }

    public function down(): void
    {
        DB::table('configs')->where('key', 'inventory_adjustment')->delete();
        Schema::dropIfExists('inventory_adjustments');
    }
};
