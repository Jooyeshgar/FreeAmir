<?php

namespace App\Ai\Tools\Employee;

use App\Models\AttendanceLog;
use App\Models\Employee;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ListMyAttendanceLogsTool extends EmployeeTool
{
    public function name(): string
    {
        return 'list_my_attendance_logs';
    }

    public function permission(): string
    {
        return 'employee-portal.attendance-logs';
    }

    public function description(): string
    {
        return 'List the logged-in employee\'s own daily attendance logs, newest first (entry/exit time and minutes worked, delay, early leave, overtime, mission, leave, remote work). Dates may be Jalali (1405/02/10) or Gregorian (2026-05-01).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date_from' => $schema->string()->description('Optional start date, inclusive.'),
            'date_to' => $schema->string()->description('Optional end date, inclusive.'),
            'limit' => $schema->integer()->min(1)->max(62)->description('Maximum rows (default 31).'),
        ];
    }

    protected function run(Request $request, Employee $employee): array
    {
        $arguments = $request->all();
        $query = AttendanceLog::where('employee_id', $employee->id)->orderByDesc('log_date');

        if (! empty($arguments['date_from'])) {
            $query->whereDate('log_date', '>=', $this->toGregorianDate((string) $arguments['date_from'], 'date_from'));
        }
        if (! empty($arguments['date_to'])) {
            $query->whereDate('log_date', '<=', $this->toGregorianDate((string) $arguments['date_to'], 'date_to'));
        }

        $logs = $query->limit(max(1, min(62, (int) ($arguments['limit'] ?? 31))))->get();

        return [
            'count' => $logs->count(),
            'logs' => $logs->map(fn (AttendanceLog $log) => [
                'date' => $log->log_date->toDateString(),
                'date_jalali' => $this->jalali($log->log_date),
                'entry_time' => $log->entry_time,
                'exit_time' => $log->exit_time,
                'worked' => $this->minutes($log->worked),
                'delay' => $this->minutes($log->delay),
                'early_leave' => $this->minutes($log->early_leave),
                'overtime' => $this->minutes($log->overtime),
                'mission' => $this->minutes($log->mission),
                'paid_leave' => $this->minutes($log->paid_leave),
                'unpaid_leave' => $this->minutes($log->unpaid_leave),
                'remote_work' => $this->minutes($log->remote_work),
                'is_holiday' => (bool) $log->is_holiday,
            ])->all(),
        ];
    }
}
