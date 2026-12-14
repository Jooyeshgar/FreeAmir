<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_token_usages', function (Blueprint $table) {
            $table->uuid('stream_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('ai_token_usages', function (Blueprint $table) {
            $table->dropUnique(['stream_id']);
            $table->dropColumn('stream_id');
        });
    }
};
