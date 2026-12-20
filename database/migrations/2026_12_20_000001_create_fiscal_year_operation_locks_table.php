<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_year_operation_locks', function (Blueprint $table) {
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 32);
            $table->primary(['fiscal_year_id', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_year_operation_locks');
    }
};
