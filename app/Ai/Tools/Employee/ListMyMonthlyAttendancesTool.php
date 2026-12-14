<?php

namespace App\Ai\Tools\Employee;

use App\Models\Employee;
use App\Models\MonthlyAttendance;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ListMyMonthlyAttendancesTool extends EmployeeTool
{
    public function name(): string
    {
        return 'list_my_monthly_attendances';
    }

    public function permission(): string
    {
        return 'employee-portal.monthly-attendances';
    }

    public function description(): string
    {
        return 'List the logged-in employee\'s own monthly attendance summaries, newest first: work/present/absent days, overtime, undertime, mission, paid and unpaid leave hours, earned paid leave and remote work. Time values are minutes plus HH:MM. Salary amounts are not available here.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->integer()->min(1)->max(12)->description('Optional Jalali month number.'),
            'limit' => $schema->integer()->min(1)->max(24)->description('Maximum rows (default 12).'),
        ];
    }

    protected function run(Request $request, Employee $employee): array
    {
        $arguments = $request->all();
        $query = MonthlyAttendance::where('employee_id', $employee->id)->orderByDesc('year')->orderByDesc('month');

        if (! empty($arguments['month'])) {
            $query->where('month', (int) $arguments['month']);
        }

        $rows = $query->limit(max(1, min(24, (int) ($arguments['limit'] ?? 12))))->get();

        return [
            'count' => $rows->count(),
            'months' => $rows->map(fn (MonthlyAttendance $row) => [
                'year' => $row->year,
                'month' => $row->month,
                'month_name' => MonthlyAttendance::MONTH_NAMES[$row->month] ?? (string) $row->month,
                'work_days' => $row->work_days,
                'present_days' => $row->present_days,
                'absent_days' => $row->absent_days,
                'overtime' => $this->minutes($row->overtime),
                'undertime' => $this->minutes($row->undertime),
                'mission' => $this->minutes($row->mission),
                'paid_leave' => $this->minutes($row->paid_leave),
                'earned_paid_leave' => $this->minutes($row->earned_paid_leave),
                'unpaid_leave' => $this->minutes($row->unpaid_leave),
                'unpaid_leave_days' => $row->unpaid_leave_days,
                'remote_work' => $this->minutes($row->remote_work),
            ])->all(),
        ];
    }
}
