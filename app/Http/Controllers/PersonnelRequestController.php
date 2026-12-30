<?php

namespace App\Http\Controllers;

use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\PersonnelRequest;
use App\Services\AttendanceService;
use App\Services\FiscalYearMutationGuard;
use App\Services\PersonnelRequestService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PersonnelRequestController extends Controller
{
    private const FLEXIBLE_TIME_REGEX = '/^(\d{1,2}):(\d{1,2})$/';

    public function __construct(private readonly AttendanceService $attendanceService, private readonly PersonnelRequestService $personnelRequestService) {}

    public function index(Request $request): View
    {
        $tab = $request->get('tab', 'leaves');
        $filters = $request->validate([
            'date_from' => ['nullable', 'string'],
            'date_to' => ['nullable', 'string'],
        ]);
        $dateFrom = $this->parseDateFilter($filters['date_from'] ?? null, 'date_from');
        $dateTo = $this->parseDateFilter($filters['date_to'] ?? null, 'date_to');

        $types = match ($tab) {
            'missions' => PersonnelRequestType::missionTypes(),
            'work_orders' => PersonnelRequestType::workOrderTypes(),
            'other' => PersonnelRequestType::otherTypes(),
            default => PersonnelRequestType::leaveTypes(),
        };

        $typeValues = array_map(fn ($t) => $t->value, $types);

        $query = PersonnelRequest::with(['employee', 'approvedBy'])
            ->whereIn('request_type', $typeValues)
            ->orderBy('start_date', 'desc');

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->employee_id);
        }

        if ($request->filled('status')) {
            $status = PersonnelRequestStatus::tryFromName($request->status);

            if ($status !== null) {
                $query->where('status', $status);
            }
        }

        if ($dateFrom !== null) {
            $query->whereDate('start_date', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate('start_date', '<=', $dateTo);
        }

        $hasDateFilter = $dateFrom !== null || $dateTo !== null;
        if ($hasDateFilter) {
            $query->orderByDesc('id');
        }

        $personnelRequests = $query->paginate(15)->withQueryString();
        $pageDurationMinutes = $hasDateFilter
            ? $personnelRequests->getCollection()->sum(fn (PersonnelRequest $personnelRequest) => $personnelRequest->durationMinutes())
            : null;

        // Pending counts per tab for badges
        $pendingCounts = [
            'leaves' => PersonnelRequest::whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::leaveTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
            'missions' => PersonnelRequest::whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::missionTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
            'work_orders' => PersonnelRequest::whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::workOrderTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
            'other' => PersonnelRequest::whereIn('request_type', array_map(fn ($t) => $t->value, PersonnelRequestType::otherTypes()))
                ->where('status', PersonnelRequestStatus::PENDING)->count(),
        ];

        $employees = Employee::orderBy('first_name')->get(['id', 'first_name', 'last_name']);

        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;
        $approvalBlockingReasons = [];
        if (! $fiscalYearClosed && $request->user()->can('hr.personnel-requests.approve')) {
            foreach ($personnelRequests as $personnelRequest) {
                if (! $personnelRequest->status?->isPending() && ! $personnelRequest->status?->isRejected()) {
                    continue;
                }

                try {
                    $this->personnelRequestService->validateHourlyLeaveApproval($personnelRequest);
                } catch (ValidationException $exception) {
                    $approvalBlockingReasons[$personnelRequest->id] = $exception->validator->errors()->first();
                }
            }
        }

        return view('personnel-requests.index', compact(
            'fiscalYearClosed',
            'approvalBlockingReasons',
            'personnelRequests',
            'pageDurationMinutes',
            'pendingCounts',
            'employees',
            'tab'
        ));
    }

    private function parseDateFilter(?string $date, string $field): ?string
    {
        if ($date === null) {
            return null;
        }

        $date = toEnglish(str_replace('-', '/', $date));

        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $date, $parts) || ! jcheckdate($parts[2], $parts[3], $parts[1])) {
            throw ValidationException::withMessages([
                $field => __('validation.date', ['attribute' => __("validation.attributes.$field")]),
            ]);
        }

        return jalali_to_gregorian_date($date, '-');
    }

    public function create(Request $request): View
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

        $employees = Employee::orderBy('first_name')->get(['id', 'first_name', 'last_name']);

        return view('personnel-requests.create', compact('employees', 'requestTypes', 'tab', 'title'));
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->filled('employee_id') && $request->filled('request_type') && $request->filled('request_date')) {
            $employee = Employee::query()->find((int) $request->employee_id);
            $this->applyDailyRequestShiftTimes($request, $employee);
        }

        $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'request_type' => ['required', 'string', 'in:'.implode(',', PersonnelRequestType::valueNames())],
            'request_date' => ['required', 'string'],
            'start_time' => ['required', 'regex:'.self::FLEXIBLE_TIME_REGEX],
            'end_time' => ['required', 'regex:'.self::FLEXIBLE_TIME_REGEX],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $employee = Employee::findOrFail($request->integer('employee_id'));
        app(FiscalYearMutationGuard::class)->ensureOpen($employee);

        $request->merge([
            'start_time' => $this->normalizeFlexibleTime($request->start_time, 'start_time'),
            'end_time' => $this->normalizeFlexibleTime($request->end_time, 'end_time'),
        ]);

        $gregorianDate = str_replace('/', '-', convertToGregorian($request->request_date));

        $startDatetime = $gregorianDate.' '.$request->start_time;
        $endDatetime = $gregorianDate.' '.$request->end_time;

        if (strtotime($endDatetime) < strtotime($startDatetime)) {
            throw ValidationException::withMessages([
                'end_time' => __('End time must be after or equal to start time.'),
            ]);
        }

        $employee = Employee::findOrFail($request->integer('employee_id'));
        $this->attendanceService->validateHourlyLeaveWithinShift(
            $employee,
            PersonnelRequestType::fromName($request->request_type),
            $gregorianDate,
            $request->start_time,
            $request->end_time,
        );

        PersonnelRequest::create([
            'employee_id' => $request->employee_id,
            'fiscal_year_id' => getActiveFiscalYear(),
            'request_type' => PersonnelRequestType::fromName($request->request_type),
            'start_date' => $startDatetime,
            'end_date' => $endDatetime,
            'reason' => $request->reason,
        ]);

        $tab = $request->get('tab', 'leaves');

        if ($request->input('submit_action') === 'create_new') {
            return redirect()->route('hr.personnel-requests.create', ['tab' => $tab])->with('success', __('Personnel request created successfully.'));
        }

        return redirect()->route('hr.personnel-requests.index', ['tab' => $tab])
            ->with('success', __('Personnel request created successfully.'));
    }

    public function show(PersonnelRequest $personnelRequest): View
    {
        $personnelRequest->load(['employee', 'approvedBy', 'payroll']);

        return view('personnel-requests.show', compact('personnelRequest'));
    }

    public function edit(Request $request, PersonnelRequest $personnelRequest): View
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
            'missions' => __('Edit Mission Request'),
            'work_orders' => __('Edit Work Order Request'),
            'other' => __('Edit Other Request'),
            default => __('Edit Leave Request'),
        };

        return view('personnel-requests.edit', compact('personnelRequest', 'tab', 'title', 'requestTypes'));
    }

    public function update(Request $request, PersonnelRequest $personnelRequest): RedirectResponse
    {
        $this->applyDailyRequestShiftTimes($request, $personnelRequest->employee);

        $validated = $request->validate([
            'request_type' => ['required', 'string', 'in:'.implode(',', PersonnelRequestType::valueNames())],
            'request_date' => ['required', 'string'],
            'start_time' => ['required', 'regex:'.self::FLEXIBLE_TIME_REGEX],
            'end_time' => ['required', 'regex:'.self::FLEXIBLE_TIME_REGEX],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->personnelRequestService->update(
            $personnelRequest->employee,
            $personnelRequest,
            PersonnelRequestType::fromName($validated['request_type']),
            str_replace('/', '-', convertToGregorian($validated['request_date'])),
            $validated['start_time'],
            $validated['end_time'],
            array_key_exists('reason', $validated) ? $validated['reason'] : $personnelRequest->reason,
        );

        $tab = $request->get('tab', 'leaves');

        return redirect()->route('hr.personnel-requests.index', ['tab' => $tab])
            ->with('success', __('Personnel request updated successfully.'));
    }

    public function destroy(Request $request, PersonnelRequest $personnelRequest): RedirectResponse
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($personnelRequest);

        $personnelRequest->delete();

        $tab = $request->get('tab', 'leaves');

        return redirect()->route('hr.personnel-requests.index', ['tab' => $tab])
            ->with('success', __('Personnel request deleted successfully.'));
    }

    public function approve(PersonnelRequest $personnelRequest): RedirectResponse
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($personnelRequest);

        return DB::transaction(function () use ($personnelRequest): RedirectResponse {
            Employee::whereKey($personnelRequest->employee_id)->lockForUpdate()->firstOrFail();
            $personnelRequest = PersonnelRequest::lockForUpdate()->findOrFail($personnelRequest->id);

            if ($personnelRequest->status?->isApproved()) {
                return redirect()->back()
                    ->with('info', __('Personnel request is already approved.'));
            }

            $this->personnelRequestService->validateHourlyLeaveApproval($personnelRequest);

            $personnelRequest->update([
                'status' => PersonnelRequestStatus::APPROVED,
                'approved_by' => auth()->user()->id,
            ]);

            $this->attendanceService->syncPersonnelRequestLogs($personnelRequest);

            return redirect()->back()
                ->with('success', __('Personnel request approved.'));
        });
    }

    public function reject(PersonnelRequest $personnelRequest): RedirectResponse
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($personnelRequest);

        $wasApproved = $personnelRequest->status?->isApproved();

        $personnelRequest->update([
            'status' => PersonnelRequestStatus::REJECTED,
            'approved_by' => auth()->user()->id,
        ]);

        if ($wasApproved) {
            $this->attendanceService->syncPersonnelRequestLogs($personnelRequest, true);
        }

        return redirect()->back()
            ->with('success', __('Personnel request rejected.'));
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

    private function normalizeFlexibleTime(string $time, string $field): string
    {
        if (! preg_match(self::FLEXIBLE_TIME_REGEX, $time, $matches)) {
            throw ValidationException::withMessages([
                $field => __('The :attribute format is invalid.', ['attribute' => $field]),
            ]);
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];

        if ($hour > 23 || $minute > 59) {
            throw ValidationException::withMessages([
                $field => __('The :attribute format is invalid.', ['attribute' => $field]),
            ]);
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }
}
