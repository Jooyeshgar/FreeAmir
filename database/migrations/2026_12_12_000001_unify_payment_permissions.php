<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $this->ensurePermission('payments.*', 'web');

            // Invoices.* previously included invoice payment operations.
            $this->copyPermission('invoices.*', 'payments.*', false);

            $permissionTable = config('permission.table_names.permissions', 'permissions');
            $legacyPaymentPermissions = DB::table($permissionTable)
                ->where(function ($query): void {
                    $query->where('name', 'like', 'invoices.payments.%')
                        ->orWhereIn('name', ['payments.index.*', 'payments.change-status.*']);
                })
                ->get();

            foreach ($legacyPaymentPermissions as $legacyPermission) {
                $replacementName = str_starts_with($legacyPermission->name, 'invoices.payments.')
                    ? 'payments.'.substr($legacyPermission->name, strlen('invoices.payments.'))
                    : substr($legacyPermission->name, 0, -2);

                $this->copyPermissionRecord($legacyPermission, $replacementName);
                DB::table($permissionTable)->where('id', $legacyPermission->id)->delete();
            }

            $this->mapLegacyTokenAbilities();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Grants and token abilities may now rely on the unified payment names.
    }

    private function copyPermission(string $name, string $replacementName, bool $deleteLegacy): void
    {
        $permissionTable = config('permission.table_names.permissions', 'permissions');
        $legacyPermissions = DB::table($permissionTable)->where('name', $name)->get();

        foreach ($legacyPermissions as $legacyPermission) {
            $this->copyPermissionRecord($legacyPermission, $replacementName);

            if ($deleteLegacy) {
                DB::table($permissionTable)->where('id', $legacyPermission->id)->delete();
            }
        }
    }

    private function copyPermissionRecord(object $legacyPermission, string $replacementName): void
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

        foreach (DB::table('personal_access_tokens')->whereNotNull('abilities')->get(['id', 'abilities']) as $token) {
            $abilities = json_decode($token->abilities, true);

            if (! is_array($abilities)) {
                continue;
            }

            $mappedAbilities = [];

            foreach ($abilities as $ability) {
                if ($ability === 'invoices.*') {
                    $mappedAbilities[] = $ability;
                    $mappedAbilities[] = 'payments.*';
                } elseif (is_string($ability) && str_starts_with($ability, 'invoices.payments.')) {
                    $mappedAbilities[] = 'payments.'.substr($ability, strlen('invoices.payments.'));
                } elseif (in_array($ability, ['payments.index.*', 'payments.change-status.*'], true)) {
                    $mappedAbilities[] = substr($ability, 0, -2);
                } else {
                    $mappedAbilities[] = $ability;
                }
            }

            $mappedAbilities = array_values(array_unique($mappedAbilities));

            if ($mappedAbilities !== $abilities) {
                DB::table('personal_access_tokens')->where('id', $token->id)->update([
                    'abilities' => json_encode($mappedAbilities, JSON_THROW_ON_ERROR),
                ]);
            }
        }
    }
};
