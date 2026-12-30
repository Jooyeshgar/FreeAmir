<?php

namespace App\Services;

use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Models\Employee;
use App\Models\PersonnelRequest;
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
