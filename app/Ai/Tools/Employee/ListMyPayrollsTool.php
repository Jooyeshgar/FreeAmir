<?php

namespace App\Ai\Tools\Employee;

use App\Models\Employee;
use App\Models\MonthlyAttendance;
use App\Models\Payroll;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ListMyPayrollsTool extends EmployeeTool
{
    public function name(): string
    {
        return 'list_my_payrolls';
    }

    public function permission(): string
    {
        return 'employee-portal.payrolls';
    }

    public function description(): string
    {
        return 'List the logged-in employee\'s own payslips (period, status and issue date only). Salary amounts and payslip details are intentionally not available: tell the employee to open the payslip in the employee portal to see them.';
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
        $query = Payroll::where('employee_id', $employee->id)->orderByDesc('year')->orderByDesc('month');

        if (! empty($arguments['month'])) {
            $query->where('month', (int) $arguments['month']);
        }

        $payrolls = $query->limit(max(1, min(24, (int) ($arguments['limit'] ?? 12))))->get();

        return [
            'count' => $payrolls->count(),
            'payrolls' => $payrolls->map(fn (Payroll $payroll) => [
                'id' => $payroll->id,
                'year' => $payroll->year,
                'month' => $payroll->month,
                'month_name' => MonthlyAttendance::MONTH_NAMES[$payroll->month] ?? (string) $payroll->month,
                'status' => $payroll->status?->valueName(),
                'status_label' => $payroll->status?->label(),
                'issue_date' => $payroll->issue_date?->toDateString(),
                'issue_date_jalali' => $this->jalali($payroll->issue_date),
            ])->all(),
            'note' => __('Salary amounts are not shown here. Open the payslip in the employee portal for details.'),
        ];
    }
}
