<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('fiscal_years')->orderBy('id')->pluck('id')->each(function (int $fiscalYearId): void {
            $subjectId = DB::table('subjects')->where('fiscal_year_id', $fiscalYearId)->where('code', '068')->whereNull('parent_id')->value('id');

            if (! $subjectId) {
                return;
            }

            DB::table('configs')->updateOrInsert(
                ['key' => 'partners_current', 'fiscal_year_id' => $fiscalYearId],
                ['value' => (string) $subjectId, 'desc' => 'جاری شرکا', 'type' => 3, 'category' => 1],
            );
        });
    }

    public function down(): void
    {
        DB::table('configs')->where('key', 'partners_current')->delete();
    }
};
