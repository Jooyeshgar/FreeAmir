<?php

namespace App\Services;

use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Enums\ThursdayStatus;
use App\Models\AttendanceLog;
use App\Models\Employee;
use App\Models\PersonnelRequest;
use App\Models\PublicHoliday;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Personnel request rules shared by HR, the employee portal and the AI assistant.
 */
class PersonnelRequestService
{
    public const FLEXIBLE_TIME_REGEX = '/^(\d{1,2}):(\d{1,2})$/';

    public function __construct(private readonly AttendanceService $attendanceService) {}

    /**
     * Normalize flexible time inputs like 7:3 to 07:03.
     */
    public function normalizeFlexibleTime(string $time, string $field): string
    {
        if (! preg_match(self::FLEXIBLE_TIME_REGEX, $time, $matches) || (int) $matches[1] > 23 || (int) $matches[2] > 59) {
            throw ValidationException::withMessages([
                $field => __('The :attribute format is invalid.', ['attribute' => $field]),
            ]);
        }

        return sprintf('%02d:%02d', (int) $matches[1], (int) $matches[2]);
    }

    /**
     * Daily requests always cover the employee's shift for that day.
     *
     * @return array{start: string, end: string}
     */
    public function shiftTimes(Employee $employee, string $gregorianDate): array
    {
        return $this->attendanceService->shiftTimesForDate($employee->workShift, Carbon::parse($gregorianDate));
    }

    public function isDailyType(PersonnelRequestType $type): bool
    {
        return in_array($type, [PersonnelRequestType::LEAVE_DAILY, PersonnelRequestType::LEAVE_WITHOUT_PAY, PersonnelRequestType::MISSION_DAILY], true);
    }

    public function create(
        Employee $employee,
        PersonnelRequestType $type,
        string $gregorianDate,
        string $startTime,
        string $endTime,
        ?string $reason,
    ): PersonnelRequest {
        app(FiscalYearMutationGuard::class)->ensureOpen($employee);

        [$start, $end] = $this->resolveRange($employee, $type, $gregorianDate, $startTime, $endTime);

        return PersonnelRequest::create([
            'employee_id' => $employee->id,
            'fiscal_year_id' => getActiveFiscalYear(),
            'request_type' => $type,
            'start_date' => $start,
            'end_date' => $end,
            'reason' => $reason,
            'status' => PersonnelRequestStatus::PENDING,
        ]);
    }

    public function update(
        Employee $employee,
        PersonnelRequest $personnelRequest,
        PersonnelRequestType $type,
        string $gregorianDate,
        string $startTime,
        string $endTime,
        ?string $reason,
    ): PersonnelRequest {
        return DB::transaction(function () use ($employee, $personnelRequest, $type, $gregorianDate, $startTime, $endTime, $reason): PersonnelRequest {
            $lockedRequest = PersonnelRequest::lockForUpdate()->findOrFail($personnelRequest->id);
            app(FiscalYearMutationGuard::class)->ensureOpen($lockedRequest);
            $this->ensureEditable($employee, $lockedRequest, __('Only pending requests can be edited.'));

            [$start, $end] = $this->resolveRange($employee, $type, $gregorianDate, $startTime, $endTime);

            $lockedRequest->update([
                'request_type' => $type,
                'start_date' => $start,
                'end_date' => $end,
                'reason' => $reason,
            ]);

            return $lockedRequest;
        });
    }

    public function delete(Employee $employee, PersonnelRequest $personnelRequest): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($personnelRequest);
        $this->ensureEditable($employee, $personnelRequest, __('Only pending requests can be deleted.'));

        $personnelRequest->delete();
    }

    public function validateHourlyLeaveApproval(PersonnelRequest $personnelRequest): void
    {
        $hourlyLeaveTypes = [
            PersonnelRequestType::LEAVE_HOURLY,
            PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY,
        ];

        $isHourlyLeave = in_array($personnelRequest->request_type, $hourlyLeaveTypes, true);
        if (! $isHourlyLeave && $personnelRequest->request_type !== PersonnelRequestType::MISSION_HOURLY) {
            return;
        }

        if ($personnelRequest->start_date === null || $personnelRequest->end_date === null) {
            return;
        }

        $employee = Employee::with('workShift')->find($personnelRequest->employee_id);
        $workShift = $employee?->workShift;
        $float = max(0, (int) ($workShift?->float ?? 0));

        if ($float === 0) {
            return;
        }

        $logDate = $personnelRequest->start_date->copy()->startOfDay();
        $isFriday = $logDate->dayOfWeek === Carbon::FRIDAY;
        $isThursday = $logDate->dayOfWeek === Carbon::THURSDAY;
        $thursdayIsHoliday = $workShift?->thursday_status === ThursdayStatus::HOLIDAY;
        $isHoliday = PublicHoliday::whereDate('date', $logDate->toDateString())->exists();

        if ($isFriday || $isHoliday || ($isThursday && $thursdayIsHoliday)) {
            return;
        }

        $shiftTimes = $this->attendanceService->shiftTimesForDate($workShift, $logDate);
        $shiftStart = $this->minuteOfDay($shiftTimes['start']);
        $shiftEnd = $this->minuteOfDay($shiftTimes['end']);
        $floatCutoff = $shiftStart + $float;

        $requestStart = $this->minuteOfDay($personnelRequest->start_date->format('H:i'));
        $requestEnd = $this->minuteOfDay($personnelRequest->end_date->format('H:i'));

        if ($isHourlyLeave && $requestStart < $shiftStart) {
            return;
        }

        $requiresClockData = $isHourlyLeave && $requestStart < $floatCutoff;
        $log = AttendanceLog::where('employee_id', $personnelRequest->employee_id)
            ->whereDate('log_date', $logDate->toDateString())
            ->first();

        if ($log === null || $log->entry_time === null || $log->exit_time === null) {
            if (! $requiresClockData) {
                return;
            }

            throw ValidationException::withMessages([
                'status' => __('Entry and exit times must be recorded before approving shift-start hourly leave.'),
            ]);
        }

        $entry = $this->minuteOfDay((string) $log->entry_time);
        $exit = $this->minuteOfDay((string) $log->exit_time);

        if (! $requiresClockData && $requestStart >= $entry) {
            return;
        }

        $availableExitFloat = min($float, max(0, $exit - $shiftEnd), max(0, $entry - $shiftStart));
        $expectedStart = $shiftStart + $availableExitFloat;
        $approvedRequests = $employee->personnelRequests()
            ->where('id', '!=', $personnelRequest->id)
            ->whereIn('request_type', [
                PersonnelRequestType::LEAVE_HOURLY->value,
                PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY->value,
                PersonnelRequestType::MISSION_HOURLY->value,
            ])
            ->approved()
            ->coveringDate($logDate->toDateString())
            ->orderBy('start_date')
            ->get();

        $approvedWindows = $approvedRequests->map(fn (PersonnelRequest $request) => [
            $this->minuteOfDay($request->start_date->format('H:i')),
            $this->minuteOfDay($request->end_date->format('H:i')),
        ])->all();
        $projectedWindows = [...$approvedWindows, [$requestStart, $requestEnd]];

        foreach ($approvedRequests->prepend($personnelRequest) as $request) {
            $start = $this->minuteOfDay($request->start_date->format('H:i'));
            $end = $this->minuteOfDay($request->end_date->format('H:i'));

            if (! in_array($request->request_type, $hourlyLeaveTypes, true) || $start < $shiftStart || $start >= $floatCutoff) {
                continue;
            }

            $coveredBefore = $this->coveredMinutes($end, $entry, $approvedWindows);
            $coveredAfter = $this->coveredMinutes($end, $entry, $projectedWindows);
            $isCurrentRequest = $request->is($personnelRequest);

            if (! $isCurrentRequest && $coveredAfter === $coveredBefore) {
                continue;
            }

            if ($start >= $expectedStart) {
                continue;
            }

            $startFormatted = sprintf('%02d:%02d', intdiv($start, 60), $start % 60);
            $expectedStartFormatted = sprintf('%02d:%02d', intdiv($expectedStart, 60), $expectedStart % 60);
            $endFormatted = sprintf('%02d:%02d', intdiv($end, 60), $end % 60);
            if ($isCurrentRequest && $expectedStart >= $end) {
                $message = __('Shift-start hourly leave conflicts with flexible working hours. No valid leave duration remains. Please delete this request.');
            } elseif ($isCurrentRequest && $request->status?->isRejected()) {
                $message = __('Shift-start hourly leave conflicts with flexible working hours. Please delete this rejected request and register a new leave from :time to :end.', [
                    'time' => localizeNumber($expectedStartFormatted),
                    'end' => localizeNumber($endFormatted),
                ]);
            } elseif ($isCurrentRequest) {
                $message = __('Shift-start hourly leave conflicts with flexible working hours. Please change the leave start time to :time.', [
                    'time' => localizeNumber($expectedStartFormatted),
                ]);
            } elseif ($expectedStart >= $end) {
                $message = __('Approving this request conflicts with an already approved shift-start hourly leave from :start to :end. Reject and delete the previous leave.', [
                    'start' => localizeNumber($startFormatted),
                    'end' => localizeNumber($endFormatted),
                ]);
            } else {
                $message = __('Approving this request conflicts with an already approved shift-start hourly leave from :start to :end. Reject the previous leave and replace it with a leave from :time to :end.', [
                    'start' => localizeNumber($startFormatted),
                    'end' => localizeNumber($endFormatted),
                    'time' => localizeNumber($expectedStartFormatted),
                ]);
            }

            throw ValidationException::withMessages([
                'start_time' => $message,
            ]);
        }
    }

    private function minuteOfDay(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }

    private function coveredMinutes(int $gapStart, int $gapEnd, array $windows): int
    {
        usort($windows, fn ($a, $b) => $a[0] <=> $b[0]);
        $covered = 0;
        $cursor = $gapStart;

        foreach ($windows as [$start, $end]) {
            $start = max($cursor, $start);
            $end = min($gapEnd, $end);

            if ($start < $end) {
                $covered += $end - $start;
                $cursor = $end;
            }
        }

        return $covered;
    }

    private function ensureEditable(Employee $employee, PersonnelRequest $personnelRequest, string $pendingMessage): void
    {
        if (! $personnelRequest->status?->isPending()) {
            throw ValidationException::withMessages(['status' => $pendingMessage]);
        }

        if ($personnelRequest->employee_id !== $employee->id) {
            throw ValidationException::withMessages(['employee_id' => __('Invalid employee_id.')]);
        }
    }

    /**
     * @return array{0: string, 1: string} start and end datetimes
     */
    private function resolveRange(Employee $employee, PersonnelRequestType $type, string $gregorianDate, string $startTime, string $endTime): array
    {
        if ($this->isDailyType($type)) {
            $times = $this->shiftTimes($employee, $gregorianDate);
            $startTime = $times['start'];
            $endTime = $times['end'];
        }

        $startTime = $this->normalizeFlexibleTime($startTime, 'start_time');
        $endTime = $this->normalizeFlexibleTime($endTime, 'end_time');

        $start = $gregorianDate.' '.$startTime;
        $end = $gregorianDate.' '.$endTime;

        if (strtotime($end) < strtotime($start)) {
            throw ValidationException::withMessages([
                'end_time' => __('End time must be after or equal to start time.'),
            ]);
        }

        $this->attendanceService->validateHourlyLeaveWithinShift($employee, $type, $gregorianDate, $startTime, $endTime);

        return [$start, $end];
    }
}
