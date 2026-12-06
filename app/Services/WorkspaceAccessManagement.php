<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class WorkspaceAccessManagement
{
    public function __construct(private readonly User $actor)
    {
        abort_unless($actor->fiscalYears()->exists(), 403);
    }

    public function roles(): Builder
    {
        $years = $this->actor->fiscalYears()->select('fiscal_years.id');

        return Role::query()->where('guard_name', 'web')->where('name', '!=', 'Super-Admin')
            ->whereDoesntHave('users', function (Builder $users) use ($years) {
                $users->whereDoesntHave('fiscalYears')
                    ->orWhereHas('fiscalYears', fn (Builder $query) => $query->whereNotIn('fiscal_years.id', $years));
            })
            ->whereDoesntHave('permissions', fn (Builder $query) => $query->whereNotIn('permissions.id', $this->grantablePermissions()->modelKeys()));
    }

    public function permissions(): Builder
    {
        $years = $this->actor->fiscalYears()->select('fiscal_years.id');

        return Permission::query()->whereKey($this->grantablePermissions()->modelKeys())
            ->whereDoesntHave('roles', fn (Builder $query) => $query->whereNotIn('roles.id', $this->roles()->select('roles.id')))
            ->whereDoesntHave('users', function (Builder $users) use ($years) {
                $users->whereDoesntHave('fiscalYears')
                    ->orWhereHas('fiscalYears', fn (Builder $query) => $query->whereNotIn('fiscal_years.id', $years));
            });
    }

    public function grantablePermissions()
    {
        return Permission::query()->where('guard_name', 'web')->orderBy('name')->get()
            ->filter(fn (Permission $permission) => $this->mayGrant($permission->name));
    }

    public function mayGrant(string $permission): bool
    {
        if (! preg_match('/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*(?:\.\*)?\z/i', $permission)) {
            return false;
        }

        $resource = strtok(strtolower($permission), '.');
        if (in_array($resource, ['access-super-admin-panel', 'update-global-configs', 'management', 'impersonation'], true)
            || strtolower($permission) === 'users.impersonate') {
            return false;
        }

        return $this->actor->can($permission);
    }
}
