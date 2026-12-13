<?php

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\WildcardPermissionNotProperlyFormatted;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\WildcardPermission;

return new class extends Migration
{
    private const INVOICE_PAYMENT_PERMISSIONS = [
        'payments.store',
        'payments.search-subjects',
        'payments.store-cheque',
        'payments.update',
        'payments.destroy',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $this->ensurePermission('payments.*', 'web');

            // Keep the original grants for a release rollback against the same database.
            foreach (Permission::all(['id', 'name', 'guard_name']) as $legacyPermission) {
                foreach ($this->replacementPermissions($legacyPermission) as $replacementName) {
                    $this->copyPermissionRecord($legacyPermission, $replacementName);
                }
            }

            $this->mapLegacyTokenAbilities();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Both releases can still use their respective grants and token abilities.
    }

    private function replacementPermissions(Permission $permission): array
    {
        $record = (new User)
            ->setRelation('permissions', new Collection([$permission]))
            ->setRelation('roles', new Collection);
        $matcher = app(config('permission.wildcard_permission', WildcardPermission::class), ['record' => $record]);

        try {
            $index = $matcher->getIndex();
        } catch (WildcardPermissionNotProperlyFormatted) {
            return [];
        }

        return array_filter(self::INVOICE_PAYMENT_PERMISSIONS, fn (string $action) => $matcher->implies('invoices.'.$action, $permission->guard_name, $index)
            && ! $matcher->implies($action, $permission->guard_name, $index));
    }

    private function copyPermissionRecord(Permission $legacyPermission, string $replacementName): void
    {
        $replacementId = $this->ensurePermission($replacementName, $legacyPermission->guard_name);
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $permissionPivot = $columnNames['permission_pivot_key'] ?? 'permission_id';

        $this->copyAssignments($tableNames['role_has_permissions'], $permissionPivot, $legacyPermission->id, $replacementId);
        $this->copyAssignments($tableNames['model_has_permissions'], $permissionPivot, $legacyPermission->id, $replacementId);
    }

    private function ensurePermission(string $name, string $guardName): int
    {
        $permissionTable = config('permission.table_names.permissions', 'permissions');
        $now = now();

        DB::table($permissionTable)->insertOrIgnore([
            'name' => $name,
            'guard_name' => $guardName,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table($permissionTable)
            ->where('name', $name)
            ->where('guard_name', $guardName)
            ->value('id');
    }

    private function copyAssignments(string $table, string $permissionPivot, int $legacyId, int $replacementId): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach (DB::table($table)->where($permissionPivot, $legacyId)->get() as $assignment) {
            $attributes = (array) $assignment;
            $attributes[$permissionPivot] = $replacementId;
            DB::table($table)->insertOrIgnore($attributes);
        }
    }

    private function mapLegacyTokenAbilities(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        $tokens = DB::table('personal_access_tokens')->whereNotNull('abilities')->select('id', 'abilities');

        foreach ($tokens->lazyById() as $token) {
            $abilities = json_decode($token->abilities, true);

            if (! is_array($abilities)) {
                continue;
            }

            $mappedAbilities = $abilities;
            $patterns = array_filter($abilities, 'is_string');

            foreach (self::INVOICE_PAYMENT_PERMISSIONS as $permission) {
                if (Str::is($patterns, 'invoices.'.$permission) && ! Str::is($patterns, $permission)) {
                    $mappedAbilities[] = $permission;
                }
            }

            if ($mappedAbilities !== $abilities) {
                DB::table('personal_access_tokens')->where('id', $token->id)->update([
                    'abilities' => json_encode($mappedAbilities, JSON_THROW_ON_ERROR),
                ]);
            }
        }
    }
};
