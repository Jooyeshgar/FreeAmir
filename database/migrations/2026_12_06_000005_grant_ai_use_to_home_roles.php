<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Existing installs should not need a reseed: every role that can open the home page gets the
     * assistant permission. The assistant only exposes tools the user's own permissions allow.
     */
    public function up(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'ai.use', 'guard_name' => 'web']);

        $roleIds = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->whereIn('permissions.name', ['home', 'home.*'])
            ->pluck('role_has_permissions.role_id')
            ->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore([
                'permission_id' => $permission->id,
                'role_id' => $roleId,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally empty: the permission itself is removed by the migration that created it.
    }
};
