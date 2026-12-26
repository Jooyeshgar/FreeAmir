<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'services'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('measurement_unit', 30)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['products', 'services'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('measurement_unit');
            });
        }
    }
};
