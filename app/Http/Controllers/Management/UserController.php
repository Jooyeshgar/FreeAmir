<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\User;
use App\Models\WorkShift;
use App\Models\WorkSite;
use App\Notifications\UserVerificationNotification;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\Services\ImpersonateManager;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function __construct() {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $actor = auth()->user();
        $isManagementUserIndex = $request->session()->get('interface_mode') === 'management' && $actor->can('access-super-admin-panel');

        $users = User::query()
            ->unless($actor->can('access-super-admin-panel'), function ($query) use ($actor) {
                $fiscalYearIds = $actor->fiscalYears()->pluck('fiscal_years.id');

                $query->whereHas('fiscalYears', fn ($query) => $query->where('fiscal_years.id', getActiveFiscalYear()))
                    ->whereDoesntHave('fiscalYears', fn ($query) => $query->whereNotIn('fiscal_years.id', $fiscalYearIds));
            })
            ->unless($isManagementUserIndex, fn ($query) => $query
                ->whereDoesntHave('roles', fn ($query) => $query->where('name', 'Super-Admin'))
                ->whereDoesntHave('permissions', fn ($query) => $query->where('name', 'access-super-admin-panel'))
                ->whereDoesntHave('roles.permissions', fn ($query) => $query->where('name', 'access-super-admin-panel')))
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = trim((string) $request->input('search'));

                $query->where(fn ($query) => $query
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%"));
            })
            ->when($request->input('verification') === 'verified', fn ($query) => $query->whereNotNull('email_verified_at'))
            ->when($request->input('verification') === 'pending', fn ($query) => $query->whereNull('email_verified_at'))
            ->with(['employee', 'roles:id,name'])
            ->withCount('fiscalYears')
            ->latest()
            ->paginate(12)
            ->withQueryString();

        $view = $isManagementUserIndex ? 'users.index' : 'users.workspace-index';

        return view($view, compact('users'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $roles = $this->assignableRoles();
        $fiscalYears = $this->assignableFiscalYears();

        return view('users.create', compact('roles', 'fiscalYears'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'password_confirmation' => 'required|string|min:8',
            'role' => 'required|array|min:1',
            'role.*' => 'required|string|exists:roles,name',
            'fiscal_year' => 'required|array|min:1',
            'fiscal_year.*' => 'required|integer|exists:fiscal_years,id',
        ]);

        $this->validateAssignments($request);

        DB::transaction(function () use ($request, &$user) {
            $role = $this->rolesWithInheritance(array_values($request->role));
            $fiscalYear = array_values($request->fiscal_year);
            $user = new User;
            $user->name = $request->input('name');
            $user->email = $request->input('email');
            $user->password = bcrypt($request->input('password'));
            $user->save();

            $user->syncRoles($role);
            $user->fiscalYears()->sync($fiscalYear);
        });

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $exception) {
            Log::error('Management user verification notification could not be sent.', ['user_id' => $user->id, 'exception' => $exception]);

            return redirect()->route('users.index')->with('error', UserVerificationNotification::failureMessage(
                $exception,
                __('The verification notification could not be sent. Please try again later.'),
            ));
        }

        return redirect()->route('users.index')->with('success', __('User created successfully!'));
    }

    /**
     * Display the specified resource.
     */
    public function show(User $user)
    {
        abort_unless(auth()->user()->can('access-super-admin-panel'), 403);

        $this->ensureUserAccess($user);
        $user->load([
            'roles:id,name',
            'fiscalYears' => fn ($query) => $query->orderByDesc('year'),
        ]);

        return view('users.show', compact('user'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(User $user)
    {
        $this->ensureUserRoleManagementAccess($user);
        $this->ensureUserAccess($user);

        $roles = $this->assignableRoles();
        $fiscalYears = $this->assignableFiscalYears();
        $linkedEmployee = null;
        $employees = collect();
        if (config('active-fiscal-year-id') !== null) {
            $linkedEmployee = $user->employee;
            $employees = $linkedEmployee ? collect([$linkedEmployee]) : Employee::whereNull('user_id')->get();
        }

        return view('users.edit', compact('user', 'roles', 'fiscalYears', 'employees', 'linkedEmployee'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, User $user)
    {
        $this->ensureUserRoleManagementAccess($user);
        $this->ensureUserAccess($user);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,'.$user->id,
            'password' => 'nullable|string|min:8|confirmed',
            'password_confirmation' => 'nullable|string|min:8',
            'employee_id' => 'nullable|integer',
            'role' => 'required|array|min:1',
            'role.*' => 'required|string|exists:roles,name',
            'fiscal_year' => 'required|array|min:1',
            'fiscal_year.*' => 'required|integer|exists:fiscal_years,id',
        ]);

        $this->validateAssignments($request);
        $this->ensureOwnAdminRoleIsKept($request, $user);

        DB::transaction(function () use ($request, $user) {
            if ($request->filled('employee_id')) {
                $this->linkEmployee($user, (int) $request->employee_id);
            }
            $user->name = $request->input('name');
            $user->email = $request->input('email');
            $role = $this->rolesWithInheritance(array_values($request->role));
            $fiscalYear = array_values($request->fiscal_year);

            if ($request->input('password')) {
                $user->password = bcrypt($request->input('password'));
            }

            $user->save();

            $user->syncRoles($role);
            $user->fiscalYears()->sync($fiscalYear);
        });

        return redirect()->route('users.index')->with('success', __('User updated successfully!'));
    }

    private function linkEmployee(User $user, int $employeeId): void
    {
        if (config('active-fiscal-year-id') === null) {
            throw ValidationException::withMessages(['employee_id' => __('The selected employee is unavailable.')]);
        }

        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        $currentEmployee = $user->employee()->first();
        if ($currentEmployee?->id === $employeeId) {
            return;
        }

        if ($currentEmployee) {
            throw ValidationException::withMessages(['employee_id' => __('The user is already linked to an employee.')]);
        }

        $employee = Employee::whereKey($employeeId)->lockForUpdate()->first();
        if (! $employee) {
            throw ValidationException::withMessages(['employee_id' => __('The selected employee is unavailable.')]);
        }

        if ($employee->user_id !== null) {
            throw ValidationException::withMessages(['employee_id' => __('The selected employee is already assigned to another user.')]);
        }

        $employee->update(['user_id' => $user->id]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(User $user)
    {
        $this->ensureUserRoleManagementAccess($user);
        $this->ensureUserAccess($user);

        $user->delete();

        return redirect()->route('users.index')->with('success', __('User deleted successfully!'));
    }

    public function impersonate(Request $request, User $user, ImpersonateManager $impersonateManager): RedirectResponse
    {
        $actor = $request->user();

        abort_if($impersonateManager->isImpersonating(), 403);
        abort_if($actor->is($user), 403);
        abort_unless($actor->canImpersonateUser($user), 403);

        $this->ensureUserAccess($user);

        if (! $actor->impersonate($user)) {
            $impersonateManager->clear();
            abort(500, __('Unable to start impersonation.'));
        }

        $request->session()->regenerate();

        return redirect()->to($this->impersonationLandingPage($user))->with('success', __('You are now impersonating :name.', ['name' => $user->name]));
    }

    public function verify(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->can('access-super-admin-panel'), 403);

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return back()->with('success', __('User verified successfully.'));
    }

    public function leaveImpersonation(Request $request, ImpersonateManager $impersonateManager): RedirectResponse
    {
        abort_unless($impersonateManager->isImpersonating(), 403);
        abort_unless($impersonateManager->leave(), 500, __('Unable to stop impersonation.'));

        $request->session()->regenerate();

        if ($request->user()->can('access-super-admin-panel')) {
            $request->session()->put('interface_mode', 'management');
        }

        return redirect()->route('users.index')->with('success', __('Impersonation ended.'));
    }

    public function createEmployee(Request $request, User $user): RedirectResponse
    {
        $this->ensureUserAccess($user);

        $fiscalYearId = getActiveFiscalYear();

        $existingEmployee = $user->employee()->first();
        if ($existingEmployee) {
            return redirect()->route('hr.employees.show', $existingEmployee);
        }

        $workSite = WorkSite::query()->orderBy('id')->first();
        $workShift = WorkShift::query()->orderBy('id')->first();

        if (! $workSite || ! $workShift) {
            return redirect()->route('users.index')
                ->with('error', __('Please create a work site and work shift first.'));
        }

        [$firstName, $lastName] = $this->splitName($user->name);

        $employee = Employee::create([
            'fiscal_year_id' => $fiscalYearId,
            'code' => $this->uniqueEmployeeCode($user->id),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'work_site_id' => $workSite->id,
            'work_shift_id' => $workShift->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        return redirect()->route('hr.employees.show', $employee)
            ->with('success', __('Employee created successfully.'));
    }

    private function assignableRoles()
    {
        return Role::query()
            ->when(! auth()->user()->hasRole('Super-Admin'), fn ($query) => $query->where('name', '!=', 'Super-Admin'))
            ->get();
    }

    /**
     * @param  array<int, string>  $roles
     * @return array<int, string>
     */
    private function rolesWithInheritance(array $roles): array
    {
        if (in_array('Super-Admin', $roles, true)) {
            $roles[] = Role::firstOrCreate(['name' => __('Admin')])->name;
        }

        return array_values(array_unique($roles));
    }

    private function assignableFiscalYears()
    {
        $user = auth()->user();

        return ($user->can('access-super-admin-panel') ? FiscalYear::query() : $user->fiscalYears())->get();
    }

    private function validateAssignments(Request $request): void
    {
        $allowedRoles = $this->assignableRoles()->pluck('name');
        $allowedFiscalYears = $this->assignableFiscalYears()->pluck('id')->map(fn ($id) => (string) $id);

        $invalidRoles = collect($request->input('role', []))->diff($allowedRoles);
        $invalidFiscalYears = collect($request->input('fiscal_year', []))->map(fn ($id) => (string) $id)->diff($allowedFiscalYears);

        if ($invalidRoles->isNotEmpty() || $invalidFiscalYears->isNotEmpty()) {
            $errors = [];

            if ($invalidRoles->isNotEmpty()) {
                $errors['role'] = __('You may only assign roles and fiscal years available to you.');
            }

            if ($invalidFiscalYears->isNotEmpty()) {
                $errors['fiscal_year'] = __('You may only assign roles and fiscal years available to you.');
            }

            throw ValidationException::withMessages($errors);
        }
    }

    private function ensureUserAccess(User $user): void
    {
        $actor = auth()->user();

        if ($actor->can('access-super-admin-panel')) {
            return;
        }

        $fiscalYearIds = $actor->fiscalYears()->pluck('fiscal_years.id');
        $hasActiveFiscalYear = $user->fiscalYears()->where('fiscal_years.id', getActiveFiscalYear())->exists();
        $hasInaccessibleFiscalYear = $user->fiscalYears()->whereNotIn('fiscal_years.id', $fiscalYearIds)->exists();

        abort_unless($hasActiveFiscalYear && ! $hasInaccessibleFiscalYear, 403);
    }

    /**
     * An administrator who drops their own admin role locks themselves out of user management.
     */
    private function ensureOwnAdminRoleIsKept(Request $request, User $user): void
    {
        if (! $user->is(auth()->user())) {
            return;
        }

        // The role is stored in the seeding locale, which can differ from the current session's locale.
        $adminRoles = collect(['Super-Admin', __('Admin', [], 'fa'), __('Admin', [], 'en')]);
        $newRoles = $this->rolesWithInheritance(array_values($request->input('role', [])));

        if ($user->roles()->pluck('name')->intersect($adminRoles)->diff($newRoles)->isNotEmpty()) {
            throw ValidationException::withMessages(['role' => __('You cannot remove your own admin role.')]);
        }
    }

    private function ensureUserRoleManagementAccess(User $user): void
    {
        abort_if($user->hasRole('Super-Admin') && ! auth()->user()->hasRole('Super-Admin'), 403);
    }

    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name));
        $firstName = $parts[0] ?? '';
        $lastName = trim(implode(' ', array_slice($parts ?? [], 1)));

        if ($lastName === '') {
            $lastName = $firstName;
        }

        return [$firstName, $lastName];
    }

    private function impersonationLandingPage(User $user): string
    {
        if ($user->fiscalYears()->exists() && $user->can('home')) {
            return route('home');
        }

        if ($user->employee && $user->can('employee-portal.dashboard')) {
            return route('employee-portal.dashboard');
        }

        return route('about');
    }

    private function uniqueEmployeeCode(int $userId): string
    {
        $base = 'EMP-'.$userId;
        $code = $base;
        $counter = 1;

        while (Employee::withoutGlobalScopes()->where('code', $code)->exists()) {
            $code = Str::limit($base.'-'.$counter, 20, '');
            $counter++;
        }

        return $code;
    }
}
