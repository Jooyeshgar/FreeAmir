<?php

namespace Database\Seeders;

use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Enums\ThursdayStatus;
use App\Models\AttendanceLog;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\PersonnelRequest;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class PersonnelRequestSeeder extends Seeder
{
    public function run(): void
    {
        $service = app(AttendanceService::class);
        $fiscalYearId = (int) getActiveFiscalYear();
        $demoEmployeeCode = 'DEMO-FL-'.$fiscalYearId;
        $employees = Employee::withoutGlobalScopes()->with('workShift')
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('code', '!=', $demoEmployeeCode)
            ->get();
        if ($employees->isEmpty()) {
            return;
        }

        $approver = User::withoutGlobalScopes()->whereHas('roles', fn ($q) => $q->where('name', 'Super-Admin'))->first();
        $approverId = $approver?->id;

        $template = [
            [
                'days_ago' => 45,
                'type' => PersonnelRequestType::LEAVE_DAILY,
                'status' => PersonnelRequestStatus::APPROVED,
                'daily' => true,
            ],
            [
                'days_ago' => 30,
                'type' => PersonnelRequestType::SICK_LEAVE,
                'status' => PersonnelRequestStatus::APPROVED,
                'daily' => true,
            ],
            [
                'days_ago' => 14,
                'type' => PersonnelRequestType::LEAVE_WITHOUT_PAY,
                'status' => PersonnelRequestStatus::REJECTED,
                'daily' => true,
            ],
            [
                'days_ago' => 7,
                'type' => PersonnelRequestType::LEAVE_HOURLY,
                'status' => PersonnelRequestStatus::PENDING,
                'daily' => false,
                'start_time' => '10:00',
                'end_time' => '12:00',
            ],
            [
                'days_ago' => 2,
                'type' => PersonnelRequestType::MISSION_DAILY,
                'status' => PersonnelRequestStatus::PENDING,
                'daily' => true,
            ],
        ];

        foreach ($employees as $employee) {
            foreach ($template as $i => $row) {
                $date = Carbon::now()->subDays($row['days_ago']);

                // Daily requests are single-day and follow the employee's shift, as when created through the UI.
                if ($row['daily']) {
                    $shift = $service->shiftTimesForDate($employee->workShift, $date);
                    $row['start_time'] = $shift['start'];
                    $row['end_time'] = $shift['end'];
                }

                [$startHour, $startMin] = array_map('intval', explode(':', $row['start_time']));
                [$endHour, $endMin] = array_map('intval', explode(':', $row['end_time']));

                $start = (clone $date)->setTime($startHour, $startMin, 0);
                $end = (clone $date)->setTime($endHour, $endMin, 0);

                $request = PersonnelRequest::withoutGlobalScopes()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'start_date' => $start,
                        'request_type' => $row['type']->value,
                    ],
                    [
                        'fiscal_year_id' => $employee->fiscal_year_id,
                        'end_date' => $end,
                        'reason' => __('Demo request').' #'.($i + 1),
                        'status' => $row['status'],
                        'approved_by' => $row['status']->isPending() ? null : $approverId,
                        'payroll_id' => null,
                    ]
                );

                if ($row['status']->isApproved()) {
                    $request->load('employee.workShift');
                    $service->syncPersonnelRequestLogs($request);
                }
            }
        }

        $this->seedFlexibleShiftExamples($service, $employees->first(), $demoEmployeeCode, $approverId);
    }

    private function seedFlexibleShiftExamples(AttendanceService $service, Employee $employee, string $demoEmployeeCode, ?int $approverId): void
    {
        $fiscalYearId = $employee->fiscal_year_id;
        $shift = WorkShift::updateOrCreate(
            ['fiscal_year_id' => $fiscalYearId, 'name' => 'شیفت آزمایشی شناوری'],
            [
                'start_time' => '07:30:00',
                'end_time' => '15:30:00',
                'float' => 60,
                'break' => 0,
                'thursday_status' => ThursdayStatus::FULL_DAY,
                'max_auto_overtime' => 120,
                'paid_leave' => 1200,
                'is_active' => true,
            ]
        );
        $demoEmployee = Employee::updateOrCreate(
            ['fiscal_year_id' => $fiscalYearId, 'code' => $demoEmployeeCode],
            [
                'first_name' => 'نمونه',
                'last_name' => 'شناوری',
                'work_site_id' => $employee->work_site_id,
                'work_shift_id' => $shift->id,
                'is_active' => true,
            ]
        );

        $paidLeave = PersonnelRequestType::LEAVE_HOURLY;
        $unpaidLeave = PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY;
        $pending = PersonnelRequestStatus::PENDING;
        $approved = PersonnelRequestStatus::APPROVED;
        $rejected = PersonnelRequestStatus::REJECTED;
        $examples = [
            [null, null, [
                [$paidLeave, $pending, '07:30', '10:00', 'مرخصی پیش از پایان شناوری بدون ساعت ورود و خروج'],
            ]],
            [null, null, [
                [$unpaidLeave, $pending, '08:30', '10:00', 'مرخصی از پایان شناوری بدون ساعت ورود و خروج'],
            ]],
            ['10:00', '15:30', [
                [$paidLeave, $pending, '07:30', '10:00', 'مرخصی سازگار با شناوری'],
            ]],
            ['10:00', '16:30', [
                [$unpaidLeave, $pending, '07:30', '09:00', 'مرخصی جزئی مغایر با شناوری؛ شروع صحیح ۰۸:۳۰'],
                [$unpaidLeave, $pending, '08:30', '10:00', 'مرخصی صحیح با خروج ۱۶:۳۰'],
            ]],
            ['10:00', '16:30', [
                [$paidLeave, $approved, '07:30', '08:30', 'مرخصی تأییدشده با خروج ۱۵:۳۰؛ پس از اصلاح خروج به ۱۶:۳۰ فاقد بازه معتبر است'],
                [$paidLeave, $pending, '08:30', '10:00', 'مرخصی نیازمند رد و حذف مرخصی قبلی'],
            ]],
            ['10:00', '16:30', [
                [$paidLeave, $approved, '07:30', '09:00', 'مرخصی تأییدشده با خروج ۱۵:۳۰؛ پس از اصلاح خروج به ۱۶:۳۰ نیازمند جایگزینی است'],
                [PersonnelRequestType::MISSION_HOURLY, $pending, '09:00', '10:00', 'مأموریت مغایر با مرخصی قبلی'],
            ]],
            ['09:45', '16:02', [
                [$paidLeave, $pending, '08:01', '09:45', 'مرخصی با یک دقیقه همپوشانی با شناوری؛ شروع صحیح ۰۸:۰۲'],
                [$paidLeave, $pending, '08:02', '09:45', 'مرخصی صحیح با خروج ۱۶:۰۲ و ۳۲ دقیقه شناوری'],
            ]],
            [null, '16:30', [
                [$paidLeave, $pending, '07:30', '10:00', 'فقط ساعت خروج ثبت شده؛ مرخصی ابتدای شیفت'],
                [$unpaidLeave, $pending, '08:30', '10:00', 'فقط ساعت خروج ثبت شده؛ مرخصی از پایان شناوری'],
            ]],
            ['09:45', null, [
                [$unpaidLeave, $pending, '07:45', '09:45', 'فقط ساعت ورود ثبت شده؛ مرخصی داخل شناوری'],
                [$paidLeave, $pending, '09:00', '09:45', 'فقط ساعت ورود ثبت شده؛ مرخصی بعد از شناوری'],
            ]],
            ['10:00', '15:29', [
                [$paidLeave, $pending, '07:30', '09:00', 'خروج زودتر از پایان شیفت؛ مرخصی جزئی از ۰۷:۳۰'],
            ]],
            ['10:00', '15:31', [
                [$unpaidLeave, $pending, '07:30', '10:00', 'یک دقیقه شناوری؛ شروع ۰۷:۳۰ نامعتبر'],
                [$unpaidLeave, $pending, '07:31', '10:00', 'یک دقیقه شناوری؛ شروع ۰۷:۳۱ معتبر'],
            ]],
            ['10:00', '15:45', [
                [$paidLeave, $pending, '07:44', '09:15', '۱۵ دقیقه شناوری؛ یک دقیقه همپوشانی با شناوری'],
                [$paidLeave, $pending, '07:45', '09:15', '۱۵ دقیقه شناوری؛ مرخصی جزئی معتبر با ۴۵ دقیقه فاصله تا ورود'],
            ]],
            ['10:00', '16:00', [
                [$paidLeave, $pending, '07:59', '08:00', '۳۰ دقیقه شناوری؛ بازه مرخصی کاملاً در شناوری'],
                [$unpaidLeave, $pending, '07:59', '09:00', '۳۰ دقیقه شناوری؛ شروع مرخصی یک دقیقه زودتر'],
                [$paidLeave, $pending, '08:00', '09:00', '۳۰ دقیقه شناوری؛ مرخصی معتبر با یک ساعت فاصله تا ورود'],
            ]],
            ['10:00', '16:29', [
                [$unpaidLeave, $pending, '08:28', '09:00', '۵۹ دقیقه شناوری؛ شروع ۰۸:۲۸ نامعتبر'],
                [$unpaidLeave, $pending, '08:29', '09:00', '۵۹ دقیقه شناوری؛ شروع ۰۸:۲۹ معتبر'],
            ]],
            ['10:00', '16:31', [
                [$paidLeave, $pending, '08:29', '10:00', 'خروج یک دقیقه بعد از پایان شناوری؛ شروع نامعتبر'],
                [$paidLeave, $pending, '08:30', '10:00', 'خروج یک دقیقه بعد از پایان شناوری؛ شروع معتبر'],
            ]],
            ['07:20', '16:30', [
                [$paidLeave, $pending, '07:30', '08:00', 'ورود قبل از شروع شیفت؛ مرخصی داخل ساعت حضور'],
            ]],
            ['08:00', '16:30', [
                [$unpaidLeave, $pending, '07:59', '08:15', 'ورود داخل شناوری؛ شروع مرخصی پیش از ورود'],
                [$unpaidLeave, $pending, '08:00', '08:15', 'ورود داخل شناوری؛ شروع مرخصی مساوی ورود'],
            ]],
            ['08:30', '16:00', [
                [$paidLeave, $pending, '07:59', '08:30', 'ورود دقیقاً پایان شناوری؛ مرخصی یک دقیقه زودتر'],
                [$paidLeave, $pending, '08:00', '08:30', 'ورود دقیقاً پایان شناوری؛ استفاده از ۳۰ دقیقه شناوری'],
            ]],
            ['08:31', '16:30', [
                [$paidLeave, $pending, '08:29', '08:30', 'ورود یک دقیقه پس از شناوری؛ مرخصی بدون بازه معتبر'],
                [$paidLeave, $pending, '08:30', '08:31', 'ورود یک دقیقه پس از شناوری؛ مرخصی معتبر یک دقیقه‌ای'],
            ]],
            ['10:00', '17:00', [
                [$paidLeave, $rejected, '08:29', '10:00', 'مرخصی ردشده مغایر با شناوری؛ نیازمند جایگزینی'],
                [$paidLeave, $rejected, '08:30', '10:00', 'مرخصی ردشده سازگار با شناوری؛ قابل تأیید'],
                [$unpaidLeave, $rejected, '07:30', '08:15', 'مرخصی ردشده کاملاً داخل شناوری؛ نیازمند حذف'],
            ]],
            ['10:00', '16:30', [
                [$paidLeave, $approved, '08:30', '09:00', 'مرخصی تأییدشده معتبر پس از شناوری'],
                [$unpaidLeave, $pending, '09:15', '09:45', 'مرخصی جزئی معتبر با فاصله از مرخصی قبلی و ورود'],
                [$paidLeave, $pending, '11:00', '12:00', 'مرخصی وسط شیفت پس از ورود'],
            ]],
            [null, null, [
                [PersonnelRequestType::MISSION_HOURLY, $pending, '07:30', '09:00', 'مأموریت مستقل بدون ساعت ورود و خروج'],
            ]],
            ['10:00', '16:30', [
                [$unpaidLeave, $pending, '07:30', '08:15', 'مرخصی پیش از شناوری؛ پس از اصلاح هیچ زمان معتبری ندارد'],
            ]],
            ['09:45', '16:02', [
                [$paidLeave, $pending, '08:02', '09:00', '۳۲ دقیقه شناوری؛ مرخصی معتبر با ۴۵ دقیقه فاصله تا ورود'],
                [$unpaidLeave, $rejected, '07:30', '09:00', '۳۲ دقیقه شناوری؛ مرخصی جزئی ردشده نیازمند جایگزینی'],
            ]],
        ];

        [$yearStart, $yearEnd] = FiscalYear::findOrFail($fiscalYearId)->range();
        $date = $demoEmployee->created_at->copy()->min($yearEnd)->startOfDay();
        $holidays = PublicHoliday::pluck('date')->map(fn ($holiday) => $holiday->toDateString())->all();

        foreach ($examples as [$entry, $exit, $requests]) {
            while ($date->isFriday() || in_array($date->toDateString(), $holidays, true)) {
                $date->subDay();
            }
            if ($date->lt($yearStart)) {
                break;
            }

            $log = AttendanceLog::updateOrCreate(
                ['employee_id' => $demoEmployee->id, 'log_date' => $date->toDateString()],
                [
                    'fiscal_year_id' => $fiscalYearId,
                    'entry_time' => $entry,
                    'exit_time' => $exit,
                    'paid_leave' => 0,
                    'unpaid_leave' => 0,
                    'mission' => 0,
                    'overtime' => 0,
                    'remote_work' => 0,
                ]
            );

            foreach ($requests as [$type, $status, $start, $end, $reason]) {
                PersonnelRequest::updateOrCreate(
                    [
                        'employee_id' => $demoEmployee->id,
                        'start_date' => $date->copy()->setTimeFromTimeString($start),
                        'request_type' => $type,
                    ],
                    [
                        'fiscal_year_id' => $fiscalYearId,
                        'end_date' => $date->copy()->setTimeFromTimeString($end),
                        'reason' => __('Demo request').' - '.$reason,
                        'status' => $status,
                        'approved_by' => $status->isApproved() ? $approverId : null,
                        'payroll_id' => null,
                    ]
                );
            }

            $service->recalculateLog($log);
            $date->subDay();
        }
    }
}
