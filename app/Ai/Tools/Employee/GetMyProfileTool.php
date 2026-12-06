<?php

namespace App\Ai\Tools\Employee;

use App\Models\Employee;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class GetMyProfileTool extends EmployeeTool
{
    public function name(): string
    {
        return 'get_my_employee_profile';
    }

    public function permission(): string
    {
        return 'employee-portal.employee.show';
    }

    public function description(): string
    {
        return 'Return the logged-in employee\'s own profile: name, personnel code, work shift hours and the remaining paid leave balance (minutes and HH:MM). Use it to answer "how much leave do I have left".';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, Employee $employee): array
    {
        $shift = $employee->workShift;

        return [
            'name' => trim($employee->first_name.' '.$employee->last_name),
            'code' => $employee->code,
            'work_shift' => $shift ? [
                'name' => $shift->name ?? null,
                'start_time' => $shift->start_time,
                'end_time' => $shift->end_time,
                'float_minutes' => (int) $shift->float,
            ] : null,
            'remaining_paid_leave' => $this->minutes($employee->leave_remain),
        ];
    }
}
