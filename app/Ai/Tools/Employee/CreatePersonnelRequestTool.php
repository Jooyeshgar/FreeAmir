<?php

namespace App\Ai\Tools\Employee;

use App\Enums\PersonnelRequestType;
use App\Models\Employee;
use App\Services\PersonnelRequestService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class CreatePersonnelRequestTool extends EmployeeTool
{
    public function name(): string
    {
        return 'create_my_personnel_request';
    }

    public function permission(): string
    {
        return 'employee-portal.personnel-requests.store';
    }

    public function description(): string
    {
        return 'Submit a personnel request (leave, sick leave, leave without pay, mission, overtime order, remote work, other) for the logged-in employee. It is created as pending; a manager approves or rejects it later. Only call after the employee explicitly confirmed the type, date and times. Daily types (LEAVE_DAILY, LEAVE_WITHOUT_PAY, MISSION_DAILY) automatically use the shift hours of that day, so start_time and end_time are optional for them. Hourly types require start_time and end_time (HH:MM, 24-hour) inside the work shift.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'request_type' => $schema->string()->enum(PersonnelRequestType::valueNames())->required()->description('LEAVE_HOURLY, LEAVE_DAILY, SICK_LEAVE, LEAVE_WITHOUT_PAY, LEAVE_WITHOUT_PAY_HOURLY, MISSION_HOURLY, MISSION_DAILY, OVERTIME_ORDER, REMOTE_WORK or OTHER.'),
            'request_date' => $schema->string()->required()->description('Request date, Jalali (1405/02/10) or Gregorian (2026-05-01).'),
            'start_time' => $schema->string()->description('Start time HH:MM (required for hourly types).'),
            'end_time' => $schema->string()->description('End time HH:MM (required for hourly types).'),
            'reason' => $schema->string()->max(1000)->description('Optional reason.'),
        ];
    }

    protected function run(Request $request, Employee $employee): array
    {
        $arguments = $request->all();
        $type = PersonnelRequestType::tryFromName((string) ($arguments['request_type'] ?? ''));

        if ($type === null) {
            return ['error' => __('Invalid request type.').' '.implode(', ', PersonnelRequestType::valueNames())];
        }

        $service = app(PersonnelRequestService::class);
        $date = $this->toGregorianDate((string) ($arguments['request_date'] ?? ''), 'request_date');

        if (! $service->isDailyType($type) && (empty($arguments['start_time']) || empty($arguments['end_time']))) {
            return ['error' => __('start_time and end_time are required for this request type.')];
        }

        $personnelRequest = $service->create(
            $employee,
            $type,
            $date,
            (string) ($arguments['start_time'] ?? '00:00'),
            (string) ($arguments['end_time'] ?? '00:00'),
            isset($arguments['reason']) ? (string) $arguments['reason'] : null,
        );

        return [
            'created' => true,
            'id' => $personnelRequest->id,
            'type_label' => $type->label(),
            'date' => $date,
            'date_jalali' => $this->jalali($date),
            'start_time' => $personnelRequest->start_date->format('H:i'),
            'end_time' => $personnelRequest->end_date->format('H:i'),
            'status' => $personnelRequest->status->valueName(),
        ];
    }
}
