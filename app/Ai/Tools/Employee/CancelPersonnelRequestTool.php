<?php

namespace App\Ai\Tools\Employee;

use App\Models\Employee;
use App\Models\PersonnelRequest;
use App\Services\PersonnelRequestService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class CancelPersonnelRequestTool extends EmployeeTool
{
    public function name(): string
    {
        return 'cancel_my_personnel_request';
    }

    public function permission(): string
    {
        return 'employee-portal.personnel-requests.destroy';
    }

    public function description(): string
    {
        return 'Cancel (delete) one of the logged-in employee\'s own personnel requests. Only requests that are still pending can be cancelled. Find the id with list_my_personnel_requests and confirm with the employee first.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->integer()->min(1)->required()->description('Personnel request ID.'),
        ];
    }

    protected function run(Request $request, Employee $employee): array
    {
        $personnelRequest = PersonnelRequest::where('employee_id', $employee->id)->find((int) $request->all()['request_id']);

        if ($personnelRequest === null) {
            return ['error' => __('Personnel request not found.')];
        }

        app(PersonnelRequestService::class)->delete($employee, $personnelRequest);

        return ['cancelled' => true, 'id' => (int) $request->all()['request_id']];
    }
}
