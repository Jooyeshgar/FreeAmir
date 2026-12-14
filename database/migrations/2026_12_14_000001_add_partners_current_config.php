<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('companies')->orderBy('id')->pluck('id')->each(function (int $companyId): void {
            $subjectId = DB::table('subjects')->where('company_id', $companyId)->where('code', '068')->whereNull('parent_id')->value('id');

            if (! $subjectId) {
                return;
            }

            DB::table('configs')->updateOrInsert(
                ['key' => 'partners_current', 'company_id' => $companyId],
                ['value' => (string) $subjectId, 'desc' => 'جاری شرکا', 'type' => 3, 'category' => 1],
            );
        });
    }

    public function down(): void
    {
        DB::table('configs')->where('key', 'partners_current')->delete();
    }
};
