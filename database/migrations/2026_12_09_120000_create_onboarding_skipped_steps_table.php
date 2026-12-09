<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_skipped_steps', function (Blueprint $table) {
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('step', 20);
            $table->primary(['fiscal_year_id', 'user_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_skipped_steps');
    }
};
