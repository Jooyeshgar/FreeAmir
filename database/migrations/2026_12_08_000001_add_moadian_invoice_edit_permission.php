<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        Permission::findOrCreate('moadian.edit-sent-invoices', 'web');
    }

    public function down(): void
    {
        // The permission may already have existed. Preserve any role and user assignments.
    }
};
