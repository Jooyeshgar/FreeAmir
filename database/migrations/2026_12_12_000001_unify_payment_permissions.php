<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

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

            $permissionTable = config('permission.table_names.permissions', 'permissions');
            $legacyPaymentPermissions = DB::table($permissionTable)
                ->where(function ($query): void {
                    $query->where('name', 'like', 'invoices.payments.%')
                        ->orWhereIn('name', ['invoices.*', 'payments.index.*', 'payments.change-status.*']);
                })
                ->get();

            foreach ($legacyPaymentPermissions as $legacyPermission) {
                foreach ($this->replacementPermissions($legacyPermission->name) as $replacementName) {
                    $this->copyPermissionRecord($legacyPermission, $replacementName);
                }

                if ($legacyPermission->name !== 'invoices.*') {
                    DB::table($permissionTable)->where('id', $legacyPermission->id)->delete();
                }
            }

            $this->mapLegacyTokenAbilities();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Grants and token abilities may now rely on the unified payment names.
    }

    private function replacementPermissions(string $name): array
    {
        if ($name === 'invoices.*') {
            return self::INVOICE_PAYMENT_PERMISSIONS;
        }

        if (! str_starts_with($name, 'invoices.payments.')) {
            return [Str::beforeLast($name, '.*')];
        }

        $actionList = Str::after($name, 'invoices.payments.');
        if (str_contains($actionList, '.')) {
            return [];
        }

        $actions = explode(',', $actionList);

        return array_filter(self::INVOICE_PAYMENT_PERMISSIONS, fn (string $permission) => in_array('*', $actions, true)
            || in_array(Str::after($permission, 'payments.'), $actions, true));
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
                if (! is_string($ability) || ! str_starts_with($ability, 'invoices.payments.')) {
                    $mappedAbilities[] = $ability;
                }

                if (! is_string($ability) || $ability === '*') {
                    continue;
                }

                foreach (self::INVOICE_PAYMENT_PERMISSIONS as $permission) {
                    if (Str::is($ability, 'invoices.'.$permission)) {
                        $mappedAbilities[] = $permission;
                    }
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
