<?php

namespace App\Ai\Tools\Employee;

use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Models\Employee;
use App\Models\PersonnelRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ListMyPersonnelRequestsTool extends EmployeeTool
{
    public function name(): string
    {
        return 'list_my_personnel_requests';
    }

    public function permission(): string
    {
        return 'employee-portal.personnel-requests.index';
    }

    public function description(): string
    {
        return 'List the logged-in employee\'s own personnel requests (leave, mission, overtime order, remote work, other), newest first, with id, type, date, start/end time, duration, reason and status (pending, approved, rejected).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['pending', 'approved', 'rejected'])->description('Optional status filter.'),
            'type' => $schema->string()->enum(PersonnelRequestType::valueNames())->description('Optional request type filter.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum rows (default 15).'),
        ];
    }

    protected function run(Request $request, Employee $employee): array
    {
        $arguments = $request->all();
        $query = PersonnelRequest::where('employee_id', $employee->id)->orderByDesc('start_date');

        if (! empty($arguments['status']) && ($status = PersonnelRequestStatus::tryFromName($arguments['status']))) {
            $query->where('status', $status);
        }
        if (! empty($arguments['type']) && in_array($arguments['type'], PersonnelRequestType::valueNames(), true)) {
            $query->where('request_type', PersonnelRequestType::fromName($arguments['type']));
        }

        $rows = $query->limit(max(1, min(50, (int) ($arguments['limit'] ?? 15))))->get();

        return [
            'count' => $rows->count(),
            'requests' => $rows->map(fn (PersonnelRequest $row) => [
                'id' => $row->id,
                'type' => $row->request_type->valueName(),
                'type_label' => $row->request_type->label(),
                'date' => $row->start_date?->toDateString(),
                'date_jalali' => $this->jalali($row->start_date),
                'start_time' => $row->start_date?->format('H:i'),
                'end_time' => $row->end_date?->format('H:i'),
                'duration' => $this->minutes($row->durationMinutes()),
                'reason' => $row->reason,
                'status' => $row->status?->valueName(),
                'status_label' => $row->status?->label(),
            ])->all(),
        ];
    }
}
