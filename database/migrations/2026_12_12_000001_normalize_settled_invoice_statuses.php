<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The legacy partial and full payment states both represented approved invoices.
        foreach (['invoices', 'ancillary_costs'] as $table) {
            DB::table($table)->whereIn('status', [8, 9])->update(['status' => 3]);
        }
    }

    public function down(): void
    {
        // Approved is also a valid lifecycle state in older releases.
    }
};
