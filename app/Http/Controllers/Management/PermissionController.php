<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Services\WorkspaceAccessManagement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionController extends Controller
{
    public $searchRules = [
        'search' => 'nullable | string',
    ];

    public $messages = [];

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $validated = Validator::make($request->all(), $this->searchRules, $this->messages)->validate();

        $query = (new WorkspaceAccessManagement($request->user()))->permissions()->withCount('roles')->orderBy('name');
        if (isset($validated['search']) and $search = $validated['search']) {
            $query->where('name', 'like', "%{$search}%");
        }
        $permissions = $query->paginate(20)->withQueryString();

        return view('management.permission.index', [
            'permissions' => $permissions,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $roles = (new WorkspaceAccessManagement($request->user()))->roles()->orderBy('name')->get();

        return view('management.permission.create', [
            'permission' => null,
            'roles' => $roles,
            'syncedRoles' => collect(old('roles')),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        DB::transaction(function () use ($request) {
            $data = $this->validatePermission($request);
            $roles = $this->lockEditableRoles($request, $data['roles']);
            $permission = Permission::create(['name' => $data['name'], 'guard_name' => 'web']);
            $permission->syncRoles($roles);
        });

        return redirect(route('permissions.index'))
            ->with('success', __('Permission create successfully.'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Permission $permission)
    {
        $this->authorizePermission($request, $permission);

        return view('management.permission.create', [
            'permission' => $permission,
            'roles' => (new WorkspaceAccessManagement($request->user()))->roles()->orderBy('name')->get(),
            'syncedRoles' => $permission->roles()->pluck('id'),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Permission $permission)
    {
        DB::transaction(function () use ($request, $permission) {
            Permission::query()->whereKey($permission->id)->lockForUpdate()->firstOrFail();
            $this->authorizePermission($request, $permission);
            $data = $this->validatePermission($request, $permission);
            $roles = $this->lockEditableRoles($request, $data['roles'], $permission);
            $permission->update(['name' => $data['name']]);
            $permission->syncRoles($roles);
        });

        return redirect()->route('permissions.index')->with('success', __('Permission updated successfully'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Permission $permission)
    {
        DB::transaction(function () use ($request, $permission) {
            Permission::query()->whereKey($permission->id)->lockForUpdate()->firstOrFail();
            $this->lockEditableRoles($request, [], $permission);
            $permission->delete();
        });

        return redirect()->route('permissions.index')->with('success', __('Permission deleted successfully.'));
    }

    private function authorizePermission(Request $request, Permission $permission): void
    {
        $access = new WorkspaceAccessManagement($request->user());
        abort_unless($access->permissions()->whereKey($permission->id)->exists(), 403);
    }

    private function lockEditableRoles(Request $request, array $requested, ?Permission $permission = null)
    {
        $existing = $permission?->roles()->pluck('roles.id')->all() ?? [];
        Role::query()->whereKey(array_merge($existing, $requested))->orderBy('id')->lockForUpdate()->get();
        if ($permission) {
            $this->authorizePermission($request, $permission);
        }

        $roles = (new WorkspaceAccessManagement($request->user()))->roles()->whereKey($requested)->get();
        if ($roles->count() !== count($requested)) {
            throw ValidationException::withMessages(['roles' => __('The selected role is invalid.')]);
        }

        return $roles;
    }

    private function validatePermission(Request $request, ?Permission $permission = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('permissions')->ignore($permission)],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'integer', 'distinct', 'exists:roles,id'],
        ]);

        if (! (new WorkspaceAccessManagement($request->user()))->mayGrant($data['name'])) {
            throw ValidationException::withMessages(['name' => __('You may only assign roles and fiscal years available to you.')]);
        }

        return $data;
    }
}
