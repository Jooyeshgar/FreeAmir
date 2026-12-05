<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cheques', function (Blueprint $table) {
            $table->string('sayad_number', 16)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('cheques')->whereNull('sayad_number')->exists()) {
            throw new RuntimeException('Cannot require a Sayad number while cheques without one exist.');
        }

        Schema::table('cheques', function (Blueprint $table) {
            $table->string('sayad_number', 16)->nullable(false)->change();
        });
    }
};
