<?php

namespace App\Http\Controllers;

use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Enums\ThursdayStatus;
use App\Models\AttendanceLog;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\MonthlyAttendance;
use App\Models\Payroll;
use App\Models\PersonnelRequest;
use App\Models\PublicHoliday;
use App\Services\AttendanceService;
use App\Services\FiscalYearMutationGuard;
use App\Services\PersonnelRequestService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmployeePortalController extends Controller
{
    private const FLEXIBLE_TIME_REGEX = '/^(\d{1,2}):(\d{1,2})$/';

    public function __construct(
        private readonly AttendanceService $attendanceService,
        private readonly PersonnelRequestService $personnelRequestService,
    ) {}

    /**
     * Return the employee record for the currently authenticated user.
     */
    private function currentEmployee()
    {
        return auth()->user()->employee;
    }

    /**
     * Validate personnel request payload and normalize flexible H:i inputs.
     */
    private function validatePersonnelRequestInput(Request $request): array
    {
        $validated = $request->validate([
            'request_type' => ['required', 'string', 'in:'.implode(',', PersonnelRequestType::valueNames())],
            'request_date' => ['required', 'string'],
            'start_time' => ['required', 'regex:'.self::FLEXIBLE_TIME_REGEX],
            'end_time' => ['required', 'regex:'.self::FLEXIBLE_TIME_REGEX],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated['start_time'] = $this->personnelRequestService->normalizeFlexibleTime($validated['start_time'], 'start_time');
        $validated['end_time'] = $this->personnelRequestService->normalizeFlexibleTime($validated['end_time'], 'end_time');

        return $validated;
    }

    public function employeeShow(): View
    {
        $employee = $this->currentEmployee();

        $activeFiscalYear = FiscalYear::find(getActiveFiscalYear());
        $fiscalYearClosed = $activeFiscalYear?->isClosed() ?? false;
        $remainingPaidLeave = $this->attendanceService->remainingPaidLeaveIncludingCurrentMonth($employee, $activeFiscalYear);

        return view('employee-portal.employee', compact('fiscalYearClosed', 'employee', 'remainingPaidLeave'));
    }

    public function changeEmployeeInformation(): View
    {
        $employee = $this->currentEmployee();

        return view('employee-portal.change-employee-information', compact('employee'));
    }

    public function updateEmployeeInformation(Request $request): RedirectResponse
    {
        $employee = $this->currentEmployee();

        app(FiscalYearMutationGuard::class)->ensureOpen($employee);

        if ($request->integer('employee_id') != auth()->user()->employee->id) {
            abort(403, __('You do not have access to change this employee information.'));
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email,'.$employee->user->id],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ]);

        $employee->update([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
        ]);

        $userData = [
            'name' => $validated['first_name'].' '.$validated['last_name'],
            'email' => $validated['email'],
        ];

        if (! empty($validated['password'])) {
            $userData['password'] = bcrypt($validated['password']);
        }

        $employee->user->update($userData);

        return redirect()->route('employee-portal.employee.show')->with('success', __('Your information has been updated successfully.'));
    }

    /**
     * Employee self-service dashboard.
     */
    public function dashboard(): View
    {
        $employee = $this->currentEmployee();

        $recentLogs = $employee->attendanceLogs()
            ->orderByDesc('log_date')
            ->limit(5)
            ->get();

        $requestsCount = $employee->personnelRequests()
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->mapWithKeys(fn ($count, $status) => [PersonnelRequestStatus::tryFromName($status)?->valueName() => $count])
            ->toArray();

        $lastMonthlyAttendance = $employee->monthlyAttendances()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        $lastPayroll = $employee->payrolls()->orderByDesc('year', 'desc')->orderByDesc('month', 'desc')->first();

        return view('employee-portal.dashboard', compact('employee', 'recentLogs', 'requestsCount', 'lastMonthlyAttendance', 'lastPayroll'));
    }

    /**
     * List attendance logs for the current employee.
     */
    public function attendanceLogs(Request $request): View
    {
        $employee = $this->currentEmployee();

        $query = AttendanceLog::where('employee_id', $employee->id)
            ->orderBy('log_date', 'desc');

        if ($request->filled('date_from')) {
            $query->whereDate('log_date', '>=', Carbon::createFromFormat('Y/m/d', jalali_to_gregorian_date($request->date_from))->format('Y-m-d'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('log_date', '<=', Carbon::createFromFormat('Y/m/d', jalali_to_gregorian_date($request->date_to))->format('Y-m-d'));
        }

        if ($request->filled('is_manual')) {
            $query->where('is_manual', (bool) $request->is_manual);
        }

        $attendanceLogs = $query->paginate(30)->withQueryString();

        return view('employee-portal.attendance-logs', compact('attendanceLogs', 'employee'));
    }

    /**
     * List monthly attendances for the current employee.
     */
    public function monthlyAttendances(Request $request): View
    {
        $employee = $this->currentEmployee();

        $query = MonthlyAttendance::where('employee_id', $employee->id)->orderByDesc('month');

        if ($request->filled('month')) {
            $query->where('month', $request->integer('month'));
        }

        $monthlyAttendances = $query->paginate(15)->withQueryString();

        return view('employee-portal.monthly-attendances', compact('monthlyAttendances', 'employee'));
    }

    /**
     * Show a single monthly attendance detail for the current employee.
     */
    public function monthlyAttendanceShow(MonthlyAttendance $monthlyAttendance): View
    {
        $employee = $this->currentEmployee();

        if ($monthlyAttendance->employee_id !== $employee->id) {
            abort(403, __('You do not have access to view this monthly attendance.'));
        }

        $monthlyAttendance->load(['logs' => fn ($q) => $q->orderBy('log_date')]);

        $start = $monthlyAttendance->start_date->copy();
        $end = $start->copy()->addDays($monthlyAttendance->duration - 1);
        $holidayDates = PublicHoliday::withoutGlobalScopes()
            ->where('fiscal_year_id', $monthlyAttendance->fiscal_year_id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->pluck('date')
            ->map(fn ($d) => $d instanceof Carbon ? $d->toDateString() : (string) $d)
            ->flip()
            ->toArray();

        $workShift = $monthlyAttendance->employee?->workShift;
        $thursdayIsHoliday = $workShift?->thursday_status === ThursdayStatus::HOLIDAY;

        $logsByDate = $monthlyAttendance->logs->keyBy(fn ($log) => $log->log_date->toDateString());
        $allDays = collect();
        for ($i = 0; $i < $monthlyAttendance->duration; $i++) {
            $date = $start->copy()->addDays($i);
            $dateKey = $date->toDateString();
            $allDays->push(
                $logsByDate->has($dateKey)
                    ? $logsByDate->get($dateKey)
                    : (object) [
                        'log_date' => $date,
                        '_placeholder' => true,
                        '_is_friday' => $date->dayOfWeek === Carbon::FRIDAY,
                        '_is_holiday' => isset($holidayDates[$dateKey])
                            || ($thursdayIsHoliday && $date->dayOfWeek === Carbon::THURSDAY),
                    ]
            );
        }

        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;

        return view('monthly-attendances.show', compact('fiscalYearClosed', 'monthlyAttendance', 'allDays'))
            ->with('isAdminView', false)
            ->with('backRoute', route('employee-portal.monthly-attendances'));
    }

    /**
     * List payrolls for the current employee.
     */
    public function payrolls(Request $request): View
    {
        $employee = $this->currentEmployee();

        $query = Payroll::where('employee_id', $employee->id)->orderByDesc('month');

        if ($request->filled('month')) {
            $query->where('month', $request->integer('month'));
        }

        $payrolls = $query->paginate(15)->withQueryString();

        return view('employee-portal.payrolls', compact('payrolls', 'employee'));
    }

    /**
     * Show payroll detail for the current employee.
     */
    public function payrollShow(Payroll $payroll): View
    {
        $employee = $this->currentEmployee();

        if ($payroll->employee_id !== $employee->id) {
            abort(403, __('You do not have access to view this payroll.'));
        }

        $payroll->load(['employee', 'decree.benefits.element', 'monthlyAttendance', 'items.element']);

        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;

        return view('payrolls.show', compact('fiscalYearClosed', 'payroll'))
            ->with('isEmployeeView', true);
    }

    /**
     * List personnel requests for the current employee.
     */
    public function personnelRequests(Request $request): View
    {
        $employee = $this->currentEmployee();

        $tab = $request->get('tab', 'leaves');

        $types = match ($tab) {
            'missions' => PersonnelRequestType::missionTypes(),
            'work_orders' => PersonnelRequestType::workOrderTypes(),
            'other' => PersonnelRequestType::otherTypes(),
            default => PersonnelRequestType::leaveTypes(),
        };

        $typeValues = array_map(fn ($t) => $t->value, $types);

        $personnelRequests = PersonnelRequest::where('employee_id', $employee->id)
            ->whereIn('request_type', $typeValues)
            ->orderBy('start_date', 'desc')
            ->paginate(15)
            ->withQueryString();

        $pendingCounts = [
            'leaves' => PersonnelRequest::where('employee_id', $employee->id)
                ->whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::leaveTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
            'missions' => PersonnelRequest::where('employee_id', $employee->id)
                ->whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::missionTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
            'work_orders' => PersonnelRequest::where('employee_id', $employee->id)
                ->whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::workOrderTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
            'other' => PersonnelRequest::where('employee_id', $employee->id)
                ->whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::otherTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
        ];

        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;

        return view('employee-portal.personnel-requests.index', compact(
            'fiscalYearClosed',
            'personnelRequests',
            'pendingCounts',
            'employee',
            'tab'
        ));
    }

    /**
     * Show form to create a new personnel request.
     * Accepts an optional ?tab= query param to pre-filter available request types.
     */
    public function createPersonnelRequest(Request $request): View
    {
        $tab = $request->get('tab', 'leaves');

        $cases = match ($tab) {
            'missions' => PersonnelRequestType::missionTypes(),
            'work_orders' => PersonnelRequestType::workOrderTypes(),
            'other' => PersonnelRequestType::otherTypes(),
            default => PersonnelRequestType::leaveTypes(),
        };

        $requestTypes = array_column(
            array_map(fn ($case) => ['value' => $case->valueName(), 'label' => $case->label()], $cases),
            'label',
            'value'
        );

        $title = match ($tab) {
            'missions' => __('New Mission Request'),
            'work_orders' => __('New Work Order Request'),
            'other' => __('New Other Request'),
            default => __('New Leave Request'),
        };

        $currentRequestType = old('request_type', $request->input('request_type') ?? array_key_first($requestTypes));

        return view('employee-portal.personnel-requests.create', compact('requestTypes', 'tab', 'title', 'currentRequestType'));
    }

    /**
     * Store a new personnel request submitted by the current employee.
     */
    public function storePersonnelRequest(Request $request): RedirectResponse
    {
        $employee = $this->currentEmployee();

        app(FiscalYearMutationGuard::class)->ensureOpen($employee);

        $this->applyDailyRequestShiftTimes($request, $employee);

        $validated = $this->validatePersonnelRequestInput($request);

        $this->personnelRequestService->create(
            $employee,
            PersonnelRequestType::fromName($validated['request_type']),
            str_replace('/', '-', convertToGregorian($validated['request_date'])),
            $validated['start_time'],
            $validated['end_time'],
            $validated['reason'] ?? null,
        );

        $tab = $request->get('tab', 'leaves');

        if ($request->input('submit_action') === 'create_new') {
            return redirect()->route('employee-portal.personnel-requests.create', [
                'tab' => $tab,
                'request_type' => $request->input('request_type'),
            ])->with('success', __('Personnel request created successfully.'));
        }

        return redirect()->route('employee-portal.personnel-requests.index', ['tab' => $tab])
            ->with('success', __('Your request has been submitted successfully.'));
    }

    /**
     * Show form to edit an existing personnel request.
     * Accepts an optional ?tab= query param to pre-filter available request types.
     */
    public function editPersonnelRequest(Request $request, PersonnelRequest $personnelRequest): View
    {
        if (! $personnelRequest->status?->isPending()) {
            abort(403, __('Only pending requests can be edited.'));
        }

        $employee = $this->currentEmployee();

        if ($employee->id !== $personnelRequest->employee_id && ! $employee?->user->can('edit', $personnelRequest)) {
            abort(403, __('You do not have permission to edit this personnel request.'));
        }

        $tab = $request->get('tab', 'leaves');

        $cases = match ($tab) {
            'missions' => PersonnelRequestType::missionTypes(),
            'work_orders' => PersonnelRequestType::workOrderTypes(),
            'other' => PersonnelRequestType::otherTypes(),
            default => PersonnelRequestType::leaveTypes(),
        };

        $requestTypes = array_column(
            array_map(fn ($case) => ['value' => $case->valueName(), 'label' => $case->label()], $cases),
            'label',
            'value'
        );

        $title = match ($tab) {
            'missions' => __('Edit Mission Request'),
            'work_orders' => __('Edit Work Order Request'),
            'other' => __('Edit Other Request'),
            default => __('Edit Leave Request'),
        };

        $currentRequestType = old('request_type', $personnelRequest->request_type->valueName());

        return view('employee-portal.personnel-requests.edit', compact('personnelRequest', 'requestTypes', 'tab', 'title', 'currentRequestType'));
    }

    /**
     * Update an existing personnel request submitted by the current employee.
     */
    public function updatePersonnelRequest(Request $request, PersonnelRequest $personnelRequest): RedirectResponse
    {
        $employee = $this->currentEmployee();

        $this->applyDailyRequestShiftTimes($request, $employee);

        $validated = $this->validatePersonnelRequestInput($request);

        $this->personnelRequestService->update(
            $employee,
            $personnelRequest,
            PersonnelRequestType::fromName($validated['request_type']),
            str_replace('/', '-', convertToGregorian($validated['request_date'])),
            $validated['start_time'],
            $validated['end_time'],
            $validated['reason'] ?? null,
        );

        $tab = $request->get('tab', 'leaves');

        return redirect()->route('employee-portal.personnel-requests.index', ['tab' => $tab])
            ->with('success', __('Your request has been updated successfully.'));
    }

    public function destroyPersonnelRequest(Request $request, PersonnelRequest $personnelRequest): RedirectResponse
    {
        $this->personnelRequestService->delete($this->currentEmployee(), $personnelRequest);

        $tab = $request->get('tab', 'leaves');

        return redirect()->route('employee-portal.personnel-requests.index', ['tab' => $tab])
            ->with('success', __('Your request has been deleted successfully.'));
    }

    private function applyDailyRequestShiftTimes(Request $request, ?Employee $employee): void
    {
        if ($employee === null || ! $request->filled('request_date') || ! in_array($request->input('request_type'), ['LEAVE_DAILY', 'LEAVE_WITHOUT_PAY', 'MISSION_DAILY'], true)) {
            return;
        }

        $gregorianDate = str_replace('/', '-', convertToGregorian($request->input('request_date')));
        $times = $this->attendanceService->shiftTimesForDate($employee->workShift, Carbon::parse($gregorianDate));

        $request->merge([
            'start_time' => $times['start'],
            'end_time' => $times['end'],
        ]);
    }
}
