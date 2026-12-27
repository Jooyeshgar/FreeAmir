<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_mcp_servers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('url', 500);
            $table->text('secret_credentials')->nullable();
            $table->char('secret_scope_key_fingerprint', 64)->nullable()->unique('external_mcp_servers_scope_key_fingerprint_unique');
            $table->boolean('enabled')->default(true);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('external_mcp_tools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained('external_mcp_servers')->cascadeOnDelete();
            $table->string('name');
            $table->char('name_hash', 64);
            $table->text('description')->nullable();
            $table->json('input_schema');
            $table->boolean('enabled')->default(true);
            $table->unique(['server_id', 'name_hash']);
            $table->timestamps();
        });

        Schema::create('external_mcp_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained('external_mcp_servers')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->unique(['server_id', 'user_id', 'fiscal_year_id']);
            $table->timestamps();
        });

        Schema::create('ai_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->text('content');
            $table->timestamps();
            $table->index(['user_id', 'fiscal_year_id']);
        });

        Permission::findOrCreate('copy_mcp_grants', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'copy_mcp_grants')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('ai_memories');
        Schema::dropIfExists('external_mcp_grants');
        Schema::dropIfExists('external_mcp_tools');
        Schema::dropIfExists('external_mcp_servers');
    }
};
