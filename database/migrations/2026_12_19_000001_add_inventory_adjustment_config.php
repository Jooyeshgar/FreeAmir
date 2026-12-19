<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('fiscal_years')->orderBy('id')->pluck('id')->each(function (int $fiscalYearId): void {
            $subjectId = DB::table('subjects')->where('fiscal_year_id', $fiscalYearId)->where('code', '040008')->value('id');

            if (! $subjectId) {
                return;
            }

            DB::table('configs')->insertOrIgnore(
                ['key' => 'inventory_adjustment', 'fiscal_year_id' => $fiscalYearId, 'value' => (string) $subjectId, 'desc' => 'ضایعات سند', 'type' => 3, 'category' => 1],
            );
        });
    }

    public function down(): void
    {
        DB::table('configs')->where('key', 'inventory_adjustment')->delete();
    }
};
