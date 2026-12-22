<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::transaction(function (): void {
            // The seeded role name depends on the locale the installation was seeded with.
            $roles = Role::query()
                ->where('guard_name', 'web')
                ->whereIn('name', ['Employee', 'کارمند'])
                ->whereHas('permissions', fn ($query) => $query->where('name', 'attendance.attendance-logs.*'))
                ->get();

            foreach ($roles as $role) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => 'attendance.attendance-logs.show', 'guard_name' => 'web']));
                $role->revokePermissionTo('attendance.attendance-logs.*');
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Restoring the wildcard would expose other employees' attendance logs again.
    }
};
