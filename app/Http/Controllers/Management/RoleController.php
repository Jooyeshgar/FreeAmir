<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Services\WorkspaceAccessManagement;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public $searchRules = [
        'search' => 'nullable | string',
    ];

    public $messages = [];

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index(Request $request)
    {
        $validated = Validator::make($request->all(), $this->searchRules, $this->messages)->validate();
        $query = (new WorkspaceAccessManagement($request->user()))->roles()
            ->withCount(['permissions', 'users'])
            ->orderBy('id', 'desc');

        if (isset($validated['search']) && $search = $validated['search']) {
            $query->where('name', 'like', "%{$search}%");
        }

        $roles = $query->paginate(20)->withQueryString();

        return view('management.roles.index', [
            'roles' => $roles,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $permissions = (new WorkspaceAccessManagement($request->user()))->grantablePermissions();

        return view('management.roles.create', [
            'role' => null,
            'permissions' => $permissions,
            'syncedPerms' => collect(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        DB::transaction(function () use ($request) {
            $data = $this->validateRole($request);
            $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
            $role->syncPermissions(Permission::findMany($data['permissions'] ?? []));
        });

        return redirect(route('roles.index'))
            ->with('success', __('Role created successfully.'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Role $role)
    {
        abort_unless((new WorkspaceAccessManagement($request->user()))->roles()->whereKey($role->id)->exists(), 403);
        $permissions = (new WorkspaceAccessManagement($request->user()))->grantablePermissions();
        $syncedPerms = $role->permissions()->pluck('id');

        return view('management.roles.create', [
            'role' => $role,
            'permissions' => $permissions,
            'syncedPerms' => $syncedPerms,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Role $role)
    {
        DB::transaction(function () use ($request, $role) {
            $this->lockEditableRole($request, $role);
            $data = $this->validateRole($request, $role);
            $role->update(['name' => $data['name']]);
            $role->syncPermissions(Permission::findMany($data['permissions'] ?? []));
        });

        return redirect()->route('roles.index')->with('success', __('Role updated successfully.'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Role $role)
    {
        DB::transaction(function () use ($request, $role) {
            $this->lockEditableRole($request, $role);
            $role->delete();
        });

        return redirect()->route('roles.index')->with('success', __('Role deleted successfully.'));
    }

    private function lockEditableRole(Request $request, Role $role): void
    {
        Role::query()->whereKey($role->id)->lockForUpdate()->firstOrFail();
        abort_unless((new WorkspaceAccessManagement($request->user()))->roles()->whereKey($role->id)->exists(), 403);
    }

    private function validateRole(Request $request, ?Role $role = null): array
    {
        $access = new WorkspaceAccessManagement($request->user());

        return $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:255', 'not_regex:/^super-admin$/i', Rule::unique('roles')->ignore($role)],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['required', 'integer', Rule::in($access->grantablePermissions()->modelKeys())],
        ]);
    }
}
