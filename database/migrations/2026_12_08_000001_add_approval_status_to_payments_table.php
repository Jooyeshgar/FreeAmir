<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedTinyInteger('status')->default(1)->after('document_id');
            $table->timestamp('invoice_unapproved_at')->nullable()->after('status');
        });

        DB::table('payments')->whereNotNull('document_id')->update(['status' => 2]);
        DB::table('payments')->whereNull('document_id')->update(['status' => 3]);

        DB::table('permissions')->insertOrIgnore([
            ['name' => 'payments.index', 'guard_name' => 'web'],
            ['name' => 'payments.change-status', 'guard_name' => 'web'],
        ]);
    }

    public function down(): void
    {
        // Keep permissions that may have been assigned to roles.
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['status', 'invoice_unapproved_at']);
        });
    }
};
