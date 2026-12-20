<?php

use App\Enums\SubjectType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_adjustments', function (Blueprint $table) {
            $table->decimal('recovery_cost', 18, 2)->default(0);
        });

        DB::table('fiscal_years')->orderBy('id')->pluck('id')->each(function (int $fiscalYearId): void {
            $subjectId = DB::table('subjects')
                ->where('fiscal_year_id', $fiscalYearId)
                ->where('name', 'موجودی ضایعات')
                ->where('is_permanent', true)
                ->whereIn('type', [SubjectType::DEBTOR->value, SubjectType::BOTH->value])
                ->value('id');

            DB::table('configs')->insertOrIgnore([
                'key' => 'scrap_inventory',
                'fiscal_year_id' => $fiscalYearId,
                'value' => (string) ($subjectId ?? 0),
                'desc' => 'موجودی ضایعات',
                'type' => 3,
                'category' => 1,
            ]);
        });
    }

    public function down(): void
    {
        DB::table('configs')->where('key', 'scrap_inventory')->delete();

        Schema::table('inventory_adjustments', function (Blueprint $table) {
            $table->dropColumn('recovery_cost');
        });
    }
};
