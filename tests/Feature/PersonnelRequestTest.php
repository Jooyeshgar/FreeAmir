<?php

namespace Tests\Feature;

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
use App\Models\WorkSite;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Database\Seeders\PersonnelRequestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PersonnelRequestTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected int $fiscalYearId;

    protected Employee $employee;

    protected WorkShift $workShift;

    protected function setUp(): void
    {
        parent::setUp();

        $fiscalYear = FiscalYear::factory()->create();
        $this->fiscalYearId = $fiscalYear->id;

        $this->user = User::factory()->create();
        $fiscalYear->users()->attach($this->user);

        $this->user->givePermissionTo(
            Permission::firstOrCreate(['name' => 'hr.personnel-requests.*'])
        );

        $this->actingAs($this->user);
        $this->withCookies(['active-fiscal-year-id' => $this->fiscalYearId]);

        $workSite = WorkSite::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $this->workShift = WorkShift::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'start_time' => '08:00',
            'end_time' => '17:00',
            'float' => 30,
        ]);

        $this->employee = Employee::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'work_site_id' => $workSite->id,
            'work_shift_id' => $this->workShift->id,
        ]);
    }

    private function makePersonnelRequest(array $overrides = []): PersonnelRequest
    {
        return PersonnelRequest::factory()->create(array_merge([
            'fiscal_year_id' => $this->fiscalYearId,
            'employee_id' => $this->employee->id,
            'request_type' => PersonnelRequestType::LEAVE_DAILY,
            'status' => PersonnelRequestStatus::PENDING,
        ], $overrides));
    }

    private function validPayload(array $overrides = []): array
    {
        $payload = array_merge([
            'employee_id' => $this->employee->id,
            'request_type' => PersonnelRequestType::LEAVE_HOURLY->valueName(),
            'request_date' => '1404/12/10',
            'start_time' => '08:00',
            'end_time' => '17:00',
            'reason' => 'Family matter',
            'status' => PersonnelRequestStatus::PENDING->valueName(),
            'tab' => 'leaves',
        ], $overrides);

        if ($payload['request_type'] instanceof PersonnelRequestType) {
            $payload['request_type'] = $payload['request_type']->valueName();
        }

        if ($payload['status'] instanceof PersonnelRequestStatus) {
            $payload['status'] = $payload['status']->valueName();
        }

        return $payload;
    }

    // ----------------------------------------------------------------
    // index
    // ----------------------------------------------------------------

    public function test_index_returns_200(): void
    {
        $response = $this->get(route('hr.personnel-requests.index'));

        $response->assertStatus(200);
    }

    public function test_index_lists_personnel_requests_for_active_company(): void
    {
        $this->makePersonnelRequest(['request_type' => PersonnelRequestType::LEAVE_DAILY]);
        $this->makePersonnelRequest(['request_type' => PersonnelRequestType::LEAVE_HOURLY]);

        $response = $this->get(route('hr.personnel-requests.index'));

        $response->assertStatus(200);
        $response->assertSee($this->employee->first_name);
    }

    public function test_index_tabs_filter_by_type_group(): void
    {
        $this->makePersonnelRequest(['request_type' => PersonnelRequestType::LEAVE_DAILY]);
        $this->makePersonnelRequest(['request_type' => PersonnelRequestType::MISSION_DAILY]);

        // Leaves tab (default)
        $response = $this->get(route('hr.personnel-requests.index', ['tab' => 'leaves']));
        $response->assertStatus(200);

        // Missions tab
        $response = $this->get(route('hr.personnel-requests.index', ['tab' => 'missions']));
        $response->assertStatus(200);

        // Work orders tab
        $response = $this->get(route('hr.personnel-requests.index', ['tab' => 'work_orders']));
        $response->assertStatus(200);

        // Other tab
        $response = $this->get(route('hr.personnel-requests.index', ['tab' => 'other']));
        $response->assertStatus(200);
    }

    public function test_index_shows_pending_badge_counts(): void
    {
        $this->makePersonnelRequest(['status' => PersonnelRequestStatus::PENDING, 'request_type' => PersonnelRequestType::LEAVE_DAILY]);
        $this->makePersonnelRequest(['status' => PersonnelRequestStatus::APPROVED, 'request_type' => PersonnelRequestType::LEAVE_DAILY]);

        $response = $this->get(route('hr.personnel-requests.index'));

        $response->assertStatus(200);
        // The pending count badge (1) must appear on the page
        $response->assertSee('1');
    }

    public function test_index_filters_by_status(): void
    {
        $this->makePersonnelRequest(['status' => PersonnelRequestStatus::PENDING]);
        $this->makePersonnelRequest(['status' => PersonnelRequestStatus::APPROVED]);

        $response = $this->get(route('hr.personnel-requests.index', ['tab' => 'leaves', 'status' => 'pending']));

        $response->assertStatus(200);
    }

    public function test_index_filters_by_employee(): void
    {
        $this->makePersonnelRequest();

        $response = $this->get(route('hr.personnel-requests.index', [
            'tab' => 'leaves',
            'employee_id' => $this->employee->id,
        ]));

        $response->assertStatus(200);
    }

    #[DataProvider('requestTabs')]
    public function test_index_totals_requests_matching_all_filters(string $tab, PersonnelRequestType $type): void
    {
        $otherEmployee = Employee::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $activeYear = FiscalYear::findOrFail($this->fiscalYearId);
        $otherYear = FiscalYear::factory()->create(['company_id' => $activeYear->company_id, 'year' => $activeYear->year + 1]);
        $onFromDate = ['start_date' => '2025-03-21 00:00:00', 'end_date' => '2025-03-21 00:30:59', 'request_type' => $type];
        $onToDate = ['start_date' => '2025-03-22 23:00:00', 'end_date' => '2025-03-22 23:59:59', 'request_type' => $type];

        $first = $this->makePersonnelRequest($onFromDate);
        $last = $this->makePersonnelRequest($onToDate);
        $this->makePersonnelRequest(array_replace($onFromDate, ['employee_id' => $otherEmployee->id]));
        $this->makePersonnelRequest(array_replace($onFromDate, ['status' => PersonnelRequestStatus::APPROVED]));
        $this->makePersonnelRequest(array_replace($onFromDate, ['fiscal_year_id' => $otherYear->id]));
        $this->makePersonnelRequest(array_replace($onFromDate, [
            'request_type' => $tab === 'leaves' ? PersonnelRequestType::OTHER : PersonnelRequestType::LEAVE_DAILY,
        ]));
        $this->makePersonnelRequest(['start_date' => '2025-03-20 23:00:00', 'end_date' => '2025-03-21 01:00:00', 'request_type' => $type]);
        $this->makePersonnelRequest(['start_date' => '2025-03-23 00:00:00', 'end_date' => '2025-03-23 01:00:00', 'request_type' => $type]);

        $this->get(route('hr.personnel-requests.index', [
            'tab' => $tab,
            'employee_id' => $this->employee->id,
            'status' => 'pending',
            'date_from' => '۱۴۰۴/۰۱/۰۱',
            'date_to' => '1404/01/02',
        ]))->assertOk()
            ->assertViewHas('personnelRequests', fn (LengthAwarePaginator $page) => $page->getCollection()->modelKeys() === [$last->id, $first->id])
            ->assertViewHas('pageDurationMinutes', 89)
            ->assertSee('name="date_from"', false)
            ->assertSee('name="date_to"', false)
            ->assertSeeInOrder(['<tfoot>', __('Total'), localizeNumber('01:29'), '</tfoot>'], false);
    }

    public static function requestTabs(): array
    {
        return [
            'leaves' => ['leaves', PersonnelRequestType::LEAVE_DAILY],
            'missions' => ['missions', PersonnelRequestType::MISSION_DAILY],
            'work orders' => ['work_orders', PersonnelRequestType::REMOTE_WORK],
            'other' => ['other', PersonnelRequestType::OTHER],
        ];
    }

    public function test_index_totals_only_the_current_page_with_a_from_date_and_no_employee_filter(): void
    {
        $otherEmployee = Employee::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $earliest = $this->makePersonnelRequest(['start_date' => '2025-03-21 08:00:00', 'end_date' => '2025-03-21 08:30:00']);
        $this->makePersonnelRequest(['start_date' => '2025-03-20 08:00:00', 'end_date' => '2025-03-20 08:30:00']);
        PersonnelRequest::factory()->count(15)->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'employee_id' => $otherEmployee->id,
            'request_type' => PersonnelRequestType::LEAVE_DAILY,
            'start_date' => '2025-03-22 08:00:00',
            'end_date' => '2025-03-22 10:05:00',
        ]);

        $firstPage = $this->get(route('hr.personnel-requests.index', ['date_from' => '1404/01/01']))
            ->assertOk()
            ->assertViewHas('pageDurationMinutes', 1875)
            ->assertSeeInOrder(['<tfoot>', localizeNumber('31:15'), '</tfoot>'], false);

        $nextPageUrl = $firstPage->viewData('personnelRequests')->nextPageUrl();
        $this->assertStringContainsString('date_from=1404%2F01%2F01', $nextPageUrl);
        $this->get($nextPageUrl)->assertOk()
            ->assertViewHas('personnelRequests', fn (LengthAwarePaginator $page) => $page->getCollection()->modelKeys() === [$earliest->id])
            ->assertViewHas('pageDurationMinutes', 30);
    }

    public function test_index_supports_only_a_to_date_and_hides_the_total_when_dates_are_cleared(): void
    {
        $this->makePersonnelRequest(['start_date' => '2025-03-21 08:00:00', 'end_date' => '2025-03-21 09:00:00']);
        $this->makePersonnelRequest(['start_date' => '2025-03-22 08:00:00', 'end_date' => '2025-03-22 10:00:00']);

        $this->get(route('hr.personnel-requests.index', ['date_to' => '1404/01/01']))
            ->assertOk()
            ->assertViewHas('pageDurationMinutes', 60);

        $this->get(route('hr.personnel-requests.index', ['date_to' => '1403/12/29']))
            ->assertOk()
            ->assertViewHas('pageDurationMinutes', 0)
            ->assertSeeInOrder(['<tfoot>', __('Total'), localizeNumber('00:00'), '</tfoot>'], false);

        $this->get(route('hr.personnel-requests.index', ['date_from' => '', 'date_to' => '']))
            ->assertOk()
            ->assertViewHas('personnelRequests', fn (LengthAwarePaginator $page) => $page->total() === 2)
            ->assertDontSee('<tfoot>', false);
    }

    public function test_index_rejects_an_invalid_jalali_date(): void
    {
        $this->get(route('hr.personnel-requests.index', ['date_from' => '1404/07/31']))
            ->assertSessionHasErrors('date_from');
    }

    // ----------------------------------------------------------------
    // create / store
    // ----------------------------------------------------------------

    public function test_create_returns_200(): void
    {
        $response = $this->get(route('hr.personnel-requests.create'));

        $response->assertStatus(200);
    }

    public function test_create_returns_200_with_tab_param(): void
    {
        foreach (['leaves', 'missions', 'work_orders', 'other'] as $tab) {
            $response = $this->get(route('hr.personnel-requests.create', ['tab' => $tab]));
            $response->assertStatus(200);
        }
    }

    public function test_store_creates_personnel_request_and_redirects(): void
    {
        $payload = $this->validPayload();

        $response = $this->post(route('hr.personnel-requests.store'), $payload);

        $response->assertRedirect(route('hr.personnel-requests.index', ['tab' => 'leaves']));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('personnel_requests', [
            'fiscal_year_id' => $this->fiscalYearId,
            'employee_id' => $this->employee->id,
            'request_type' => PersonnelRequestType::LEAVE_HOURLY->value,
            'status' => PersonnelRequestStatus::PENDING->value,
            'approved_by' => null,
        ]);
    }

    public function test_store_daily_mission_uses_shift_times_for_the_requested_date(): void
    {
        $this->workShift->update([
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'thursday_status' => ThursdayStatus::HALF_DAY,
            'thursday_exit_time' => '12:00:00',
        ]);

        $response = $this->post(route('hr.personnel-requests.store'), $this->validPayload([
            'request_type' => PersonnelRequestType::MISSION_DAILY,
            'request_date' => convertToJalali('2025-03-06', true),
            'start_time' => '',
            'end_time' => '',
            'tab' => 'missions',
        ]));

        $response->assertRedirect(route('hr.personnel-requests.index', ['tab' => 'missions']));
        $request = PersonnelRequest::query()->latest('id')->firstOrFail();

        $this->assertSame('2025-03-06 08:00:00', $request->start_date->format('Y-m-d H:i:s'));
        $this->assertSame('2025-03-06 12:00:00', $request->end_date->format('Y-m-d H:i:s'));
    }

    public function test_store_validates_required_fields(): void
    {
        $response = $this->post(route('hr.personnel-requests.store'), []);

        $response->assertSessionHasErrors(['employee_id', 'request_date', 'start_time', 'end_time']);
    }

    public function test_store_rejects_end_time_before_start_time(): void
    {
        $response = $this->post(route('hr.personnel-requests.store'), $this->validPayload([
            'start_time' => '17:00',
            'end_time' => '08:00',
        ]));
        $response->assertSessionHasErrors();
    }

    public function test_store_rejects_hourly_leave_start_before_work_shift(): void
    {
        $response = $this->post(route('hr.personnel-requests.store'), $this->validPayload([
            'start_time' => '07:59',
            'end_time' => '09:00',
        ]));

        $response->assertSessionHasErrors([
            'start_time' => __('Hourly leave must be within the employee\'s work shift, including float time.'),
        ]);
        $this->assertDatabaseCount('personnel_requests', 0);
    }

    public function test_store_accepts_flexible_time_format_and_normalizes_it(): void
    {
        $response = $this->post(route('hr.personnel-requests.store'), $this->validPayload([
            'start_time' => '8:3',
            'end_time' => '8:30',
        ]));

        $response->assertRedirect(route('hr.personnel-requests.index', ['tab' => 'leaves']));

        $personnelRequest = PersonnelRequest::query()->latest('id')->firstOrFail();

        $this->assertSame('08:03:00', $personnelRequest->start_date->format('H:i:s'));
        $this->assertSame('08:30:00', $personnelRequest->end_date->format('H:i:s'));
    }

    public function test_store_rejects_invalid_flexible_time_values(): void
    {
        $response = $this->post(route('hr.personnel-requests.store'), $this->validPayload([
            'start_time' => '7:99',
            'end_time' => '8:00',
        ]));

        $response->assertSessionHasErrors(['start_time']);
    }

    public function test_store_rejects_invalid_request_type(): void
    {
        $response = $this->post(route('hr.personnel-requests.store'), $this->validPayload([
            'request_type' => 10,
        ]));

        $response->assertSessionHasErrors(['request_type']);
    }

    public function test_store_rejects_nonexistent_employee(): void
    {
        $response = $this->post(route('hr.personnel-requests.store'), $this->validPayload([
            'employee_id' => 99999,
        ]));

        $response->assertSessionHasErrors(['employee_id']);
    }

    // ----------------------------------------------------------------
    // edit / update
    // ----------------------------------------------------------------

    public function test_edit_returns_200(): void
    {
        $personnelRequest = $this->makePersonnelRequest();

        $response = $this->get(route('hr.personnel-requests.edit', $personnelRequest));

        $response->assertStatus(200);
    }

    public function test_update_modifies_personnel_request_and_redirects(): void
    {
        $personnelRequest = $this->makePersonnelRequest();

        $response = $this->put(
            route('hr.personnel-requests.update', $personnelRequest),
            $this->validPayload([
                'reason' => 'Updated reason',
                'request_date' => '1405/12/01',
                'start_time' => '08:00',
                'end_time' => '10:00',
            ])
        );

        $response->assertRedirect(route('hr.personnel-requests.index', ['tab' => 'leaves']));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('personnel_requests', [
            'id' => $personnelRequest->id,
            'reason' => 'Updated reason',
        ]);
    }

    public function test_update_validates_required_fields(): void
    {
        $personnelRequest = $this->makePersonnelRequest();

        $response = $this->put(route('hr.personnel-requests.update', $personnelRequest), []);

        $response->assertSessionHasErrors(['request_date', 'start_time', 'end_time']);
    }

    public function test_update_rejects_end_time_before_start_time(): void
    {
        $personnelRequest = $this->makePersonnelRequest();

        $response = $this->put(
            route('hr.personnel-requests.update', $personnelRequest),
            $this->validPayload([
                'start_time' => '09:00',
                'end_time' => '08:00',
            ])
        );

        $response->assertSessionHasErrors(['end_time']);
    }

    public function test_update_rejects_hourly_leave_end_after_work_shift_flex_time(): void
    {
        $personnelRequest = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'reason' => 'Original reason',
        ]);

        $allowedResponse = $this->put(
            route('hr.personnel-requests.update', $personnelRequest),
            $this->validPayload([
                'start_time' => '16:00',
                'end_time' => '17:30',
                'reason' => 'Allowed at flex boundary',
            ])
        );

        $allowedResponse->assertSessionHasNoErrors();
        $this->assertSame('17:30:00', $personnelRequest->fresh()->end_date->format('H:i:s'));

        $rejectedResponse = $this->put(
            route('hr.personnel-requests.update', $personnelRequest),
            $this->validPayload([
                'start_time' => '16:00',
                'end_time' => '17:31',
                'reason' => 'Outside flex boundary',
            ])
        );

        $rejectedResponse->assertSessionHasErrors([
            'end_time' => __('Hourly leave must be within the employee\'s work shift, including float time.'),
        ]);
        $this->assertSame('Allowed at flex boundary', $personnelRequest->fresh()->reason);
    }

    public function test_update_accepts_flexible_time_format_and_normalizes_it(): void
    {
        $personnelRequest = $this->makePersonnelRequest();

        $response = $this->put(
            route('hr.personnel-requests.update', $personnelRequest),
            $this->validPayload([
                'start_time' => '9:5',
                'end_time' => '9:45',
            ])
        );

        $response->assertRedirect(route('hr.personnel-requests.index', ['tab' => 'leaves']));

        $personnelRequest->refresh();

        $this->assertSame('09:05:00', $personnelRequest->start_date->format('H:i:s'));
        $this->assertSame('09:45:00', $personnelRequest->end_date->format('H:i:s'));
    }

    // ----------------------------------------------------------------
    // destroy
    // ----------------------------------------------------------------

    public function test_destroy_deletes_personnel_request_and_redirects(): void
    {
        $personnelRequest = $this->makePersonnelRequest();

        $response = $this->delete(route('hr.personnel-requests.destroy', $personnelRequest));

        $response->assertRedirect(route('hr.personnel-requests.index', ['tab' => 'leaves']));
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('personnel_requests', ['id' => $personnelRequest->id]);
    }

    // ----------------------------------------------------------------
    // approve / reject
    // ----------------------------------------------------------------

    public function test_approve_changes_status_to_approved(): void
    {
        $personnelRequest = $this->makePersonnelRequest(['status' => PersonnelRequestStatus::PENDING]);

        $response = $this->patch(route('hr.personnel-requests.approve', $personnelRequest));

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('personnel_requests', [
            'id' => $personnelRequest->id,
            'status' => PersonnelRequestStatus::APPROVED->value,
        ]);
        // approved_by should be auto-set to the acting user's employee id (null here since test user has no employee)
        $this->assertDatabaseHas('personnel_requests', ['id' => $personnelRequest->id, 'status' => PersonnelRequestStatus::APPROVED->value]);
    }

    public function test_reject_changes_status_to_rejected(): void
    {
        $personnelRequest = $this->makePersonnelRequest(['status' => PersonnelRequestStatus::PENDING]);

        $response = $this->patch(route('hr.personnel-requests.reject', $personnelRequest));

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('personnel_requests', [
            'id' => $personnelRequest->id,
            'status' => PersonnelRequestStatus::REJECTED->value,
        ]);
        // approved_by should be auto-set to the acting user's employee id (null here since test user has no employee)
        $this->assertDatabaseHas('personnel_requests', ['id' => $personnelRequest->id, 'status' => PersonnelRequestStatus::REJECTED->value]);
    }

    public function test_approve_can_override_rejected_status(): void
    {
        $personnelRequest = $this->makePersonnelRequest(['status' => PersonnelRequestStatus::REJECTED]);

        $this->patch(route('hr.personnel-requests.approve', $personnelRequest));

        $this->assertDatabaseHas('personnel_requests', [
            'id' => $personnelRequest->id,
            'status' => PersonnelRequestStatus::APPROVED->value,
        ]);
    }

    public function test_reject_can_override_approved_status(): void
    {
        $personnelRequest = $this->makePersonnelRequest(['status' => PersonnelRequestStatus::APPROVED]);

        $this->patch(route('hr.personnel-requests.reject', $personnelRequest));

        $this->assertDatabaseHas('personnel_requests', [
            'id' => $personnelRequest->id,
            'status' => PersonnelRequestStatus::REJECTED->value,
        ]);
    }

    public function test_approve_sets_approved_by_to_current_user_employee(): void
    {
        $workSite = WorkSite::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $approverEmployee = Employee::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'work_site_id' => $workSite->id,
            'user_id' => $this->user->id,
        ]);

        $personnelRequest = $this->makePersonnelRequest(['status' => PersonnelRequestStatus::PENDING]);

        $this->patch(route('hr.personnel-requests.approve', $personnelRequest));

        $this->assertDatabaseHas('personnel_requests', [
            'id' => $personnelRequest->id,
            'status' => PersonnelRequestStatus::APPROVED->value,
            'approved_by' => $approverEmployee->user->id,
        ]);
    }

    public function test_reject_sets_approved_by_to_current_user_employee(): void
    {
        $workSite = WorkSite::factory()->create(['fiscal_year_id' => $this->fiscalYearId]);
        $approverEmployee = Employee::factory()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'work_site_id' => $workSite->id,
            'user_id' => $this->user->id,
        ]);

        $personnelRequest = $this->makePersonnelRequest(['status' => PersonnelRequestStatus::PENDING]);

        $this->patch(route('hr.personnel-requests.reject', $personnelRequest));

        $this->assertDatabaseHas('personnel_requests', [
            'id' => $personnelRequest->id,
            'status' => PersonnelRequestStatus::REJECTED->value,
            'approved_by' => $approverEmployee->user->id,
        ]);
    }

    private function configureFlexibleShift(array $overrides = []): void
    {
        $this->workShift->update(array_merge([
            'start_time' => '07:30:00',
            'end_time' => '15:30:00',
            'float' => 60,
            'thursday_status' => ThursdayStatus::FULL_DAY,
        ], $overrides));
    }

    private function makeAttendanceLog(string $date, ?string $entryTime, ?string $exitTime): AttendanceLog
    {
        return AttendanceLog::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'employee_id' => $this->employee->id,
            'log_date' => $date,
            'entry_time' => $entryTime,
            'exit_time' => $exitTime,
        ]);
    }

    private function assertApprovalControl(PersonnelRequest $personnelRequest, ?string $blockingReason = null, string $tab = 'leaves'): void
    {
        $date = convertToJalali($personnelRequest->start_date->toDateString(), true);
        $response = $this->get(route('hr.personnel-requests.index', [
            'tab' => $tab,
            'employee_id' => $personnelRequest->employee_id,
            'date_from' => $date,
            'date_to' => $date,
        ]))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $forms = $xpath->query('//form[@action="'.route('hr.personnel-requests.approve', $personnelRequest).'"]');
        $this->assertSame(1, $forms->length);
        $form = $forms->item(0);
        $button = $xpath->query('.//button[@type="submit"]', $form)->item(0);
        $this->assertSame($blockingReason !== null, $button->hasAttribute('disabled'));
        $this->assertSame($blockingReason ?? __('Approve'), $button->getAttribute('title'));
        $this->assertSame($blockingReason ?? '', $form->getAttribute('title'));
        if ($blockingReason !== null) {
            $this->assertSame('0', $form->getAttribute('tabindex'));
            $this->assertStringContainsString($blockingReason, $form->getAttribute('aria-label'));
            $this->assertStringContainsString('pointer-events-none', $button->getAttribute('class'));
        }
    }

    public function test_index_disables_float_conflicts_and_enables_approval_when_clock_data_allows_it(): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $early = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 10:00:00',
        ]);
        $cutoff = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY,
            'start_date' => $date.' 08:30:00',
            'end_date' => $date.' 10:00:00',
        ]);
        $missingClockData = __('Entry and exit times must be recorded before approving shift-start hourly leave.');
        $this->assertApprovalControl($early, $missingClockData);
        $this->assertApprovalControl($cutoff);

        $log = $this->makeAttendanceLog($date, '10:00', null);
        $this->assertApprovalControl($early, $missingClockData);
        $log->update(['exit_time' => '16:30']);
        $this->assertApprovalControl($early, __('Shift-start hourly leave conflicts with flexible working hours. Please change the leave start time to :time.', [
            'time' => localizeNumber('08:30'),
        ]));
        $this->assertApprovalControl($cutoff);

        $log->update(['exit_time' => '15:30']);
        $this->assertApprovalControl($early);
        $this->assertApprovalControl($cutoff);
        $this->assertSame(PersonnelRequestStatus::PENDING, $early->fresh()->status);
    }

    #[DataProvider('hourlyLeaveFloatApprovalCases')]
    public function test_approve_validates_shift_start_hourly_leave_against_exit_and_float(
        PersonnelRequestType $type,
        string $leaveStart,
        string $leaveEnd,
        string $entryTime,
        string $exitTime,
        ?string $expectedStart,
    ): void {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, $entryTime, $exitTime);

        $personnelRequest = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' '.$leaveStart.':00',
            'end_date' => $date.' '.$leaveEnd.':00',
            'status' => PersonnelRequestStatus::PENDING,
        ]);

        $indexUrl = route('hr.personnel-requests.index', ['tab' => 'leaves']);
        if ($expectedStart === null) {
            $this->assertApprovalControl($personnelRequest);
            $response = $this->from($indexUrl)->patch(route('hr.personnel-requests.approve', $personnelRequest));
            $response->assertRedirect($indexUrl);
            $response->assertSessionHasNoErrors();
            $response->assertSessionHas('success');
            $this->assertSame(PersonnelRequestStatus::APPROVED, $personnelRequest->fresh()->status);

            return;
        }

        $expectedMessage = __('Shift-start hourly leave conflicts with flexible working hours. Please change the leave start time to :time.', [
            'time' => localizeNumber($expectedStart),
        ]);

        $this->assertApprovalControl($personnelRequest, $expectedMessage);
        $response = $this->from($indexUrl)->patch(route('hr.personnel-requests.approve', $personnelRequest));
        $response->assertRedirect($indexUrl);
        $response->assertSessionHasErrors(['start_time' => $expectedMessage]);
        $personnelRequest->refresh();
        $this->assertSame(PersonnelRequestStatus::PENDING, $personnelRequest->status);
        $this->assertNull($personnelRequest->approved_by);
        $this->assertSame(0, $log->fresh()->paid_leave);
        $this->assertSame(0, $log->fresh()->unpaid_leave);

        $this->get($indexUrl)->assertOk()->assertSee($expectedMessage);
    }

    public static function hourlyLeaveFloatApprovalCases(): array
    {
        $cases = [];

        foreach ([
            'paid' => PersonnelRequestType::LEAVE_HOURLY,
            'unpaid' => PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY,
        ] as $label => $type) {
            $cases["{$label} 15:30 valid 07:30"] = [$type, '07:30', '10:00', '10:00', '15:30', null];
            $cases["{$label} 15:45 blocks 07:30"] = [$type, '07:30', '10:00', '10:00', '15:45', '07:45'];
            $cases["{$label} 15:45 valid 07:45"] = [$type, '07:45', '10:00', '10:00', '15:45', null];
            $cases["{$label} 16:00 blocks 07:30"] = [$type, '07:30', '10:00', '10:00', '16:00', '08:00'];
            $cases["{$label} 16:00 valid 08:00"] = [$type, '08:00', '10:00', '10:00', '16:00', null];
            $cases["{$label} 16:30 blocks 07:30"] = [$type, '07:30', '10:00', '10:00', '16:30', '08:30'];
            $cases["{$label} 16:30 valid 08:30"] = [$type, '08:30', '10:00', '10:00', '16:30', null];
            $cases["{$label} 17:00 blocks 07:30"] = [$type, '07:30', '10:00', '10:00', '17:00', '08:30'];
            $cases["{$label} 17:00 valid 08:30"] = [$type, '08:30', '10:00', '10:00', '17:00', null];
            $cases["{$label} 16:30 blocks partial 07:30–09:00"] = [$type, '07:30', '09:00', '10:00', '16:30', '08:30'];
            $cases["{$label} 16:30 allows partial 08:30–09:00"] = [$type, '08:30', '09:00', '10:00', '16:30', null];
            $cases["{$label} 16:02 blocks 08:01"] = [$type, '08:01', '09:45', '09:45', '16:02', '08:02'];
            $cases["{$label} 16:02 allows 08:02"] = [$type, '08:02', '09:45', '09:45', '16:02', null];
            $cases["{$label} exit before shift end"] = [$type, '07:30', '10:00', '10:00', '15:29', null];
            $cases["{$label} exit one minute after shift end blocks"] = [$type, '07:30', '10:00', '10:00', '15:31', '07:31'];
            $cases["{$label} entry before shift start"] = [$type, '07:30', '08:00', '07:20', '16:30', null];
            $cases["{$label} entry limits float to actual arrival"] = [$type, '07:59', '08:15', '08:00', '16:30', '08:00'];
            $cases["{$label} leave beginning at actual arrival"] = [$type, '08:00', '08:15', '08:00', '16:30', null];
            $cases["{$label} leave entirely after clocked entry"] = [$type, '11:00', '12:00', '10:00', '16:30', null];
            $cases["{$label} conflicting leave extends beyond clocked entry"] = [$type, '07:30', '10:30', '10:00', '16:30', '08:30'];
            $cases["{$label} evening leave begins after early exit"] = [$type, '14:45', '15:30', '07:30', '14:30', null];
        }

        return $cases;
    }

    public static function hourlyLeaveTypes(): array
    {
        return [
            'paid' => [PersonnelRequestType::LEAVE_HOURLY],
            'unpaid' => [PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY],
        ];
    }

    #[DataProvider('missingAttendanceLogCases')]
    public function test_approve_requires_entry_and_exit_times_for_shift_start_hourly_leave(
        PersonnelRequestType $type,
        bool $createLog,
        ?string $entryTime,
        ?string $exitTime,
    ): void {
        $this->configureFlexibleShift();
        $date = '2026-07-20';

        if ($createLog) {
            $this->makeAttendanceLog($date, $entryTime, $exitTime);
        }

        $personnelRequest = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 10:00:00',
            'status' => PersonnelRequestStatus::PENDING,
        ]);

        $message = __('Entry and exit times must be recorded before approving shift-start hourly leave.');
        $this->assertApprovalControl($personnelRequest, $message);
        $response = $this->patch(route('hr.personnel-requests.approve', $personnelRequest));
        $response->assertSessionHasErrors(['status' => $message]);
        $personnelRequest->refresh();
        $this->assertSame(PersonnelRequestStatus::PENDING, $personnelRequest->status);
        $this->assertNull($personnelRequest->approved_by);
    }

    public static function missingAttendanceLogCases(): array
    {
        return [
            'paid without log' => [PersonnelRequestType::LEAVE_HOURLY, false, null, null],
            'paid empty log' => [PersonnelRequestType::LEAVE_HOURLY, true, null, null],
            'paid without entry' => [PersonnelRequestType::LEAVE_HOURLY, true, null, '16:30'],
            'paid without exit' => [PersonnelRequestType::LEAVE_HOURLY, true, '10:00', null],
            'unpaid without log' => [PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY, false, null, null],
            'unpaid empty log' => [PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY, true, null, null],
            'unpaid without entry' => [PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY, true, null, '16:30'],
            'unpaid without exit' => [PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY, true, '10:00', null],
        ];
    }

    #[DataProvider('splitHourlyLeaveApprovalCases')]
    public function test_approve_validates_split_morning_leave_in_either_order(
        PersonnelRequestType $earlyType,
        PersonnelRequestType $lateType,
        bool $earlyFirst,
        bool $conflicting,
    ): void {
        $this->configureFlexibleShift(['max_auto_overtime' => 120]);
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '16:30');

        $early = $this->makePersonnelRequest([
            'request_type' => $earlyType,
            'start_date' => $date.($conflicting ? ' 07:30:00' : ' 08:30:00'),
            'end_date' => $date.' 09:00:00',
        ]);
        $late = $this->makePersonnelRequest([
            'request_type' => $lateType,
            'start_date' => $date.' 09:00:00',
            'end_date' => $date.' 10:00:00',
        ]);
        [$first, $second] = $earlyFirst ? [$early, $late] : [$late, $early];

        $approved = [];
        foreach ([$first, $second] as $request) {
            $tab = $request->request_type === PersonnelRequestType::MISSION_HOURLY ? 'missions' : 'leaves';
            $indexUrl = route('hr.personnel-requests.index', ['tab' => $tab]);
            if ($conflicting && $request->is($early)) {
                $message = __('Shift-start hourly leave conflicts with flexible working hours. Please change the leave start time to :time.', [
                    'time' => localizeNumber('08:30'),
                ]);
                $this->assertApprovalControl($request, $message, $tab);
                $this->from($indexUrl)->patch(route('hr.personnel-requests.approve', $request))
                    ->assertSessionHasErrors(['start_time' => $message]);
                $this->assertSame(PersonnelRequestStatus::PENDING, $request->fresh()->status);
                $this->assertNull($request->fresh()->approved_by);
                $this->get($indexUrl)->assertOk()->assertSee($message);
            } else {
                $this->assertApprovalControl($request, null, $tab);
                $this->from($indexUrl)->patch(route('hr.personnel-requests.approve', $request))->assertSessionHasNoErrors();
                $this->assertSame(PersonnelRequestStatus::APPROVED, $request->fresh()->status);
                $approved[] = $request;
            }
        }

        $paidMinutes = 0;
        $unpaidMinutes = 0;
        $missionMinutes = 0;
        foreach ($approved as $request) {
            match ($request->request_type) {
                PersonnelRequestType::LEAVE_HOURLY => $paidMinutes += $request->durationMinutes(),
                PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY => $unpaidMinutes += $request->durationMinutes(),
                PersonnelRequestType::MISSION_HOURLY => $missionMinutes += $request->durationMinutes(),
            };
        }

        $log->refresh();
        $this->assertSame($paidMinutes, $log->paid_leave);
        $this->assertSame($unpaidMinutes, $log->unpaid_leave);
        $this->assertSame($missionMinutes, $log->mission);
        if ($conflicting) {
            $this->assertSame(0, $log->auto_overtime);
        }
    }

    public static function splitHourlyLeaveApprovalCases(): array
    {
        $paid = PersonnelRequestType::LEAVE_HOURLY;
        $unpaid = PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY;
        $mission = PersonnelRequestType::MISSION_HOURLY;

        return [
            'paid then unpaid, early first, conflict' => [$paid, $unpaid, true, true],
            'unpaid then paid, late first, conflict' => [$unpaid, $paid, false, true],
            'paid then paid, early first, valid' => [$paid, $paid, true, false],
            'unpaid then unpaid, late first, valid' => [$unpaid, $unpaid, false, false],
            'paid then mission, early first, valid' => [$paid, $mission, true, false],
            'unpaid then mission, late first, conflict' => [$unpaid, $mission, false, true],
        ];
    }

    #[DataProvider('exhaustedEarlierLeaveCases')]
    public function test_approve_identifies_earlier_leave_to_reject_and_delete(string $end): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '15:30');

        $early = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' '.$end.':00',
        ]);
        $this->patch(route('hr.personnel-requests.approve', $early))->assertSessionHasNoErrors();
        $lateStart = $end;
        if ($end === '08:00') {
            $bridge = $this->makePersonnelRequest([
                'request_type' => PersonnelRequestType::LEAVE_HOURLY,
                'start_date' => $date.' 08:00:00',
                'end_date' => $date.' 09:00:00',
            ]);
            $this->patch(route('hr.personnel-requests.approve', $bridge))->assertSessionHasNoErrors();
            $lateStart = '09:00';
        }

        $log->update(['exit_time' => '16:30']);

        $late = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' '.$lateStart.':00',
            'end_date' => $date.' 10:00:00',
        ]);

        $message = __('Approving this request conflicts with an already approved shift-start hourly leave from :start to :end. Reject and delete the previous leave.', [
            'start' => localizeNumber('07:30'),
            'end' => localizeNumber($end),
        ]);
        $indexUrl = route('hr.personnel-requests.index', ['tab' => 'leaves']);
        $this->assertApprovalControl($late, $message);
        $this->from($indexUrl)->patch(route('hr.personnel-requests.approve', $late))
            ->assertSessionHasErrors(['start_time' => $message]);
        $this->get($indexUrl)->assertOk()->assertSee($message);
        $this->assertSame(PersonnelRequestStatus::APPROVED, $early->fresh()->status);
        $this->assertSame(PersonnelRequestStatus::PENDING, $late->fresh()->status);
        $this->assertSame($end === '08:00' ? 90 : 60, $log->fresh()->paid_leave);

        $this->patch(route('hr.personnel-requests.reject', $early))->assertSessionHasNoErrors();
        $this->delete(route('hr.personnel-requests.destroy', $early))->assertSessionHasNoErrors();
        if ($end === '08:00') {
            $this->patch(route('hr.personnel-requests.approve', $late))->assertSessionHasErrors([
                'start_time' => __('Approving this request conflicts with an already approved shift-start hourly leave from :start to :end. Reject the previous leave and replace it with a leave from :time to :end.', [
                    'start' => localizeNumber('08:00'),
                    'end' => localizeNumber('09:00'),
                    'time' => localizeNumber('08:30'),
                ]),
            ]);
        } else {
            $this->patch(route('hr.personnel-requests.approve', $late))->assertSessionHasNoErrors();
            $this->assertSame(90, $log->fresh()->paid_leave);
        }
    }

    public static function exhaustedEarlierLeaveCases(): array
    {
        return [
            'corrected start equals end' => ['08:30'],
            'corrected start exceeds end' => ['08:00'],
        ];
    }

    public function test_approve_blocks_mission_when_clock_correction_invalidates_earlier_leave(): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '15:30');
        $early = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 09:00:00',
        ]);
        $this->patch(route('hr.personnel-requests.approve', $early))->assertSessionHasNoErrors();
        $log->update(['exit_time' => '16:30']);
        $mission = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::MISSION_HOURLY,
            'start_date' => $date.' 09:00:00',
            'end_date' => $date.' 10:00:00',
        ]);

        $message = __('Approving this request conflicts with an already approved shift-start hourly leave from :start to :end. Reject the previous leave and replace it with a leave from :time to :end.', [
            'start' => localizeNumber('07:30'),
            'end' => localizeNumber('09:00'),
            'time' => localizeNumber('08:30'),
        ]);
        $this->assertApprovalControl($mission, $message, 'missions');
        $this->patch(route('hr.personnel-requests.approve', $mission))->assertSessionHasErrors(['start_time' => $message]);
        $this->assertSame(PersonnelRequestStatus::PENDING, $mission->fresh()->status);
        $this->assertSame(90, $log->fresh()->paid_leave);
        $this->assertSame(0, $log->fresh()->mission);
    }

    #[DataProvider('morningCoverageTypes')]
    public function test_partial_coverage_with_gaps_before_and_after_a_later_request(PersonnelRequestType $laterType): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '15:30');
        $earlier = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 09:00:00',
        ]);
        $this->patch(route('hr.personnel-requests.approve', $earlier))->assertSessionHasNoErrors();
        $log->update(['exit_time' => '16:30']);
        $later = $this->makePersonnelRequest([
            'request_type' => $laterType,
            'start_date' => $date.' 09:15:00',
            'end_date' => $date.' 09:45:00',
        ]);
        $tab = $laterType === PersonnelRequestType::MISSION_HOURLY ? 'missions' : 'leaves';
        $message = __('Approving this request conflicts with an already approved shift-start hourly leave from :start to :end. Reject the previous leave and replace it with a leave from :time to :end.', [
            'start' => localizeNumber('07:30'),
            'end' => localizeNumber('09:00'),
            'time' => localizeNumber('08:30'),
        ]);
        $this->assertApprovalControl($later, $message, $tab);
        $this->patch(route('hr.personnel-requests.approve', $later))->assertSessionHasErrors(['start_time' => $message]);
        $this->assertSame(PersonnelRequestStatus::PENDING, $later->fresh()->status);
        $this->assertSame(90, $log->fresh()->paid_leave);
        $this->assertSame(0, $log->fresh()->auto_overtime);

        $this->patch(route('hr.personnel-requests.reject', $earlier))->assertSessionHasNoErrors();
        $replacement = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 08:30:00',
            'end_date' => $date.' 09:00:00',
        ]);
        $this->patch(route('hr.personnel-requests.approve', $replacement))->assertSessionHasNoErrors();
        $this->assertApprovalControl($later, null, $tab);
        $this->patch(route('hr.personnel-requests.approve', $later))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $later->fresh()->status);
        $log->refresh();
        $this->assertSame(60, $log->paid_leave + $log->unpaid_leave + $log->mission);
        $this->assertSame(30, $log->delay);
        $this->assertSame(0, $log->auto_overtime);
    }

    public static function morningCoverageTypes(): array
    {
        return [
            ...self::hourlyLeaveTypes(),
            'mission' => [PersonnelRequestType::MISSION_HOURLY],
        ];
    }

    public function test_approve_allows_standalone_shift_start_mission_with_clock_data(): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '16:30');
        $mission = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::MISSION_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 10:00:00',
        ]);

        $this->patch(route('hr.personnel-requests.approve', $mission))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $mission->fresh()->status);
        $this->assertSame(150, $log->fresh()->mission);
    }

    #[DataProvider('atOrAfterFloatCutoffCases')]
    public function test_approve_allows_leave_at_or_after_float_cutoff_without_clock_data(
        PersonnelRequestType $type,
        bool $createLog,
        ?string $entryTime,
        ?string $exitTime,
        string $leaveStart,
    ): void {
        $this->configureFlexibleShift();
        $date = '2026-07-20';

        if ($createLog) {
            $this->makeAttendanceLog($date, $entryTime, $exitTime);
        }

        $personnelRequest = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' '.$leaveStart.':00',
            'end_date' => $date.' 10:00:00',
        ]);

        $this->assertApprovalControl($personnelRequest);
        $this->patch(route('hr.personnel-requests.approve', $personnelRequest))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $personnelRequest->fresh()->status);
    }

    public static function atOrAfterFloatCutoffCases(): array
    {
        return [
            'paid at cutoff without log' => [PersonnelRequestType::LEAVE_HOURLY, false, null, null, '08:30'],
            'unpaid at cutoff without exit' => [PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY, true, '10:00', null, '08:30'],
            'paid after cutoff without entry' => [PersonnelRequestType::LEAVE_HOURLY, true, null, '16:30', '08:31'],
            'unpaid after cutoff with empty log' => [PersonnelRequestType::LEAVE_WITHOUT_PAY_HOURLY, true, null, null, '08:31'],
        ];
    }

    public function test_approve_leave_with_thirty_two_minutes_of_float_credits_exact_work_and_leave(): void
    {
        $this->configureFlexibleShift(['max_auto_overtime' => 120]);
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '09:45', '16:02');
        $request = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 08:02:00',
            'end_date' => $date.' 09:45:00',
        ]);

        $this->patch(route('hr.personnel-requests.approve', $request))->assertSessionHasNoErrors();
        $log->refresh();
        $this->assertSame(103, $log->paid_leave);
        $this->assertSame(377, $log->worked);
        $this->assertSame(0, $log->delay);
        $this->assertSame(0, $log->early_leave);
        $this->assertSame(0, $log->auto_overtime);
    }

    public static function editRoutes(): array
    {
        return [
            'accountant' => ['hr.personnel-requests.update'],
            'employee' => ['employee-portal.personnel-requests.update'],
        ];
    }

    #[DataProvider('editRoutes')]
    public function test_stale_edit_cannot_overwrite_approved_leave(string $editRoute): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '16:30');
        $pending = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 08:30:00',
            'end_date' => $date.' 10:00:00',
        ]);

        $this->patch(route('hr.personnel-requests.approve', $pending))->assertSessionHasNoErrors()->assertSessionHas('success');

        if ($editRoute === 'employee-portal.personnel-requests.update') {
            $employeeUser = User::factory()->create();
            $employeeUser->givePermissionTo(Permission::firstOrCreate(['name' => 'employee-portal.dashboard']));
            $this->employee->update(['user_id' => $employeeUser->id]);
            $this->actingAs($employeeUser);
        }

        // Resume an edit whose route binding ran before the approval committed.
        Route::bind('personnel_request', fn () => $pending);
        $this->put(route($editRoute, $pending), $this->validPayload([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'request_date' => convertToJalali($date, true),
            'start_time' => '07:30',
            'end_time' => '10:00',
        ]))->assertSessionHasErrors(['status' => __('Only pending requests can be edited.')]);

        $approved = $pending->fresh();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $approved->status);
        $this->assertSame($this->user->id, $approved->approved_by);
        $this->assertSame($date.' 08:30:00', $approved->start_date->toDateTimeString());
        $this->assertSame($date.' 10:00:00', $approved->end_date->toDateTimeString());
        $this->assertSame(90, $log->fresh()->paid_leave);
    }

    public function test_conflicting_hourly_leave_can_be_edited_and_then_approved(): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '16:30');

        $personnelRequest = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 10:00:00',
            'status' => PersonnelRequestStatus::PENDING,
        ]);

        $this->patch(route('hr.personnel-requests.approve', $personnelRequest))
            ->assertSessionHasErrors('start_time');
        $this->assertSame(PersonnelRequestStatus::PENDING, $personnelRequest->fresh()->status);

        $this->put(route('hr.personnel-requests.update', $personnelRequest), $this->validPayload([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'request_date' => convertToJalali($date, true),
            'start_time' => '08:30',
            'end_time' => '10:00',
        ]))->assertSessionHasNoErrors();

        $this->patch(route('hr.personnel-requests.approve', $personnelRequest->fresh()))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(PersonnelRequestStatus::APPROVED, $personnelRequest->fresh()->status);
        $this->assertSame(90, $log->fresh()->paid_leave);
    }

    #[DataProvider('hourlyLeaveTypes')]
    public function test_rejected_hourly_leave_approval_and_reapproval_follow_float_rules(PersonnelRequestType $type): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $log = $this->makeAttendanceLog($date, '10:00', '16:30');
        $nonEmpty = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 08:29:00',
            'end_date' => $date.' 10:00:00',
            'status' => PersonnelRequestStatus::REJECTED,
        ]);
        $empty = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 08:30:00',
            'status' => PersonnelRequestStatus::REJECTED,
        ]);
        $valid = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 08:30:00',
            'end_date' => $date.' 10:00:00',
            'status' => PersonnelRequestStatus::REJECTED,
        ]);

        $replacement = __('Shift-start hourly leave conflicts with flexible working hours. Please delete this rejected request and register a new leave from :time to :end.', [
            'time' => localizeNumber('08:30'),
            'end' => localizeNumber('10:00'),
        ]);
        $noDuration = __('Shift-start hourly leave conflicts with flexible working hours. No valid leave duration remains. Please delete this request.');
        $this->assertApprovalControl($nonEmpty, $replacement);
        $this->patch(route('hr.personnel-requests.approve', $nonEmpty))->assertSessionHasErrors(['start_time' => $replacement]);
        $this->assertApprovalControl($empty, $noDuration);
        $this->patch(route('hr.personnel-requests.approve', $empty))->assertSessionHasErrors(['start_time' => $noDuration]);
        $this->assertSame(PersonnelRequestStatus::REJECTED, $nonEmpty->fresh()->status);
        $this->assertSame(PersonnelRequestStatus::REJECTED, $empty->fresh()->status);
        $this->assertSame(0, $log->fresh()->paid_leave + $log->fresh()->unpaid_leave);

        $this->assertApprovalControl($valid);
        $this->patch(route('hr.personnel-requests.approve', $valid))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $valid->fresh()->status);
        $this->get(route('hr.personnel-requests.index'))->assertOk()->assertDontSee(route('hr.personnel-requests.approve', $valid), false);
        $this->patch(route('hr.personnel-requests.approve', $valid))->assertSessionHas('info', __('Personnel request is already approved.'));
        $this->assertSame(90, $log->fresh()->paid_leave + $log->fresh()->unpaid_leave);

        $this->patch(route('hr.personnel-requests.reject', $valid))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::REJECTED, $valid->fresh()->status);
        $this->assertSame(0, $log->fresh()->paid_leave + $log->fresh()->unpaid_leave);
        $this->assertApprovalControl($valid);
        $this->patch(route('hr.personnel-requests.approve', $valid))->assertSessionHasNoErrors();
        $this->assertSame(90, $log->fresh()->paid_leave + $log->fresh()->unpaid_leave);
    }

    #[DataProvider('hourlyLeaveTypes')]
    public function test_rejected_requests_with_missing_clock_data(PersonnelRequestType $type): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $early = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 08:29:00',
            'end_date' => $date.' 10:00:00',
            'status' => PersonnelRequestStatus::REJECTED,
        ]);
        $cutoff = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 08:30:00',
            'end_date' => $date.' 10:00:00',
            'status' => PersonnelRequestStatus::REJECTED,
        ]);
        $message = __('Entry and exit times must be recorded before approving shift-start hourly leave.');
        $this->assertApprovalControl($early, $message);
        $this->patch(route('hr.personnel-requests.approve', $early))->assertSessionHasErrors(['status' => $message]);
        $this->assertSame(PersonnelRequestStatus::REJECTED, $early->fresh()->status);
        $this->assertApprovalControl($cutoff);
        $this->patch(route('hr.personnel-requests.approve', $cutoff))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $cutoff->fresh()->status);
    }

    public function test_index_suggests_deleting_pending_leave_with_no_valid_duration(): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';
        $this->makeAttendanceLog($date, '10:00', '16:30');
        $early = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 08:15:00',
        ]);
        $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 08:30:00',
            'end_date' => $date.' 10:00:00',
            'status' => PersonnelRequestStatus::APPROVED,
        ]);

        $message = __('Shift-start hourly leave conflicts with flexible working hours. No valid leave duration remains. Please delete this request.');
        $this->assertApprovalControl($early, $message);
        $this->patch(route('hr.personnel-requests.approve', $early))->assertSessionHasErrors(['start_time' => $message]);
    }

    public function test_approve_skips_float_validation_for_non_applicable_requests(): void
    {
        $this->configureFlexibleShift();
        $date = '2026-07-20';

        $midShiftLeave = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 12:00:00',
            'end_date' => $date.' 14:00:00',
        ]);
        $mission = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::MISSION_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 10:00:00',
        ]);

        $this->assertApprovalControl($midShiftLeave);
        $this->assertApprovalControl($mission, null, 'missions');
        $this->patch(route('hr.personnel-requests.approve', $midShiftLeave))->assertSessionHasNoErrors();
        $this->patch(route('hr.personnel-requests.approve', $mission))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $midShiftLeave->fresh()->status);
        $this->assertSame(PersonnelRequestStatus::APPROVED, $mission->fresh()->status);

        $this->workShift->update(['float' => 0]);
        $noFloatLeave = $this->makePersonnelRequest([
            'request_type' => PersonnelRequestType::LEAVE_HOURLY,
            'start_date' => $date.' 07:30:00',
            'end_date' => $date.' 10:00:00',
        ]);

        $this->patch(route('hr.personnel-requests.approve', $noFloatLeave))->assertSessionHasNoErrors();
        $this->assertSame(PersonnelRequestStatus::APPROVED, $noFloatLeave->fresh()->status);
    }

    #[DataProvider('differentShiftFloatCases')]
    public function test_different_shift_start_and_configured_float(
        PersonnelRequestType $type,
        int $float,
        string $exit,
        string $earlierStart,
        string $validStart,
    ): void {
        $this->configureFlexibleShift([
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'float' => $float,
        ]);
        $date = '2026-07-20';
        $this->makeAttendanceLog($date, '10:00', $exit);
        $conflict = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' '.$earlierStart.':00',
            'end_date' => $date.' 09:45:00',
        ]);
        $valid = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' '.$validStart.':00',
            'end_date' => $date.' 09:45:00',
        ]);
        $message = __('Shift-start hourly leave conflicts with flexible working hours. Please change the leave start time to :time.', ['time' => localizeNumber($validStart)]);
        $this->assertApprovalControl($conflict, $message);
        $this->patch(route('hr.personnel-requests.approve', $conflict))->assertSessionHasErrors(['start_time' => $message]);
        $this->assertApprovalControl($valid);
        $this->patch(route('hr.personnel-requests.approve', $valid))->assertSessionHasNoErrors();
    }

    public static function differentShiftFloatCases(): array
    {
        $cases = [];
        foreach (self::hourlyLeaveTypes() as $label => [$type]) {
            $cases[$label.' 15-minute float'] = [$type, 15, '17:30', '08:14', '08:15'];
            $cases[$label.' 30-minute float'] = [$type, 30, '17:29', '08:28', '08:29'];
            $cases[$label.' 90-minute float'] = [$type, 90, '18:30', '09:29', '09:30'];
        }

        return $cases;
    }

    #[DataProvider('hourlyLeaveTypes')]
    public function test_half_day_thursday_uses_its_own_exit_time_and_float_cutoff(PersonnelRequestType $type): void
    {
        $this->configureFlexibleShift([
            'float' => 45,
            'thursday_status' => ThursdayStatus::HALF_DAY,
            'thursday_exit_time' => '12:30:00',
        ]);
        $date = '2026-07-23';
        $this->makeAttendanceLog($date, '09:45', '13:02');
        $conflict = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 08:01:00',
            'end_date' => $date.' 09:00:00',
        ]);
        $valid = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => $date.' 08:02:00',
            'end_date' => $date.' 09:45:00',
        ]);
        $message = __('Shift-start hourly leave conflicts with flexible working hours. Please change the leave start time to :time.', ['time' => localizeNumber('08:02')]);
        $this->assertApprovalControl($conflict, $message);
        $this->patch(route('hr.personnel-requests.approve', $conflict))->assertSessionHasErrors(['start_time' => $message]);
        $this->assertApprovalControl($valid);
        $this->patch(route('hr.personnel-requests.approve', $valid))->assertSessionHasNoErrors();
    }

    #[DataProvider('hourlyLeaveTypes')]
    public function test_zero_float_or_off_day_does_not_require_clock_data(PersonnelRequestType $type): void
    {
        $this->configureFlexibleShift(['thursday_status' => ThursdayStatus::HOLIDAY]);
        PublicHoliday::create(['fiscal_year_id' => $this->fiscalYearId, 'date' => '2026-07-21', 'name' => 'Test Holiday']);
        foreach (['2026-07-21', '2026-07-23', '2026-07-24'] as $date) {
            $request = $this->makePersonnelRequest([
                'request_type' => $type,
                'start_date' => $date.' 07:30:00',
                'end_date' => $date.' 09:00:00',
            ]);
            $this->assertApprovalControl($request);
            $this->patch(route('hr.personnel-requests.approve', $request))->assertSessionHasNoErrors();
        }
        $this->workShift->update(['float' => 0]);
        $request = $this->makePersonnelRequest([
            'request_type' => $type,
            'start_date' => '2026-07-20 07:30:00',
            'end_date' => '2026-07-20 09:00:00',
        ]);
        $this->assertApprovalControl($request);
        $this->patch(route('hr.personnel-requests.approve', $request))->assertSessionHasNoErrors();
    }

    // ----------------------------------------------------------------
    // company isolation
    // ----------------------------------------------------------------

    public function test_cannot_see_another_companys_requests(): void
    {
        $otherFiscalYear = FiscalYear::factory()->create();
        $otherWorkSite = WorkSite::factory()->create(['fiscal_year_id' => $otherFiscalYear->id]);
        $otherEmployee = Employee::factory()->create([
            'fiscal_year_id' => $otherFiscalYear->id,
            'work_site_id' => $otherWorkSite->id,
        ]);

        PersonnelRequest::factory()->create([
            'fiscal_year_id' => $otherFiscalYear->id,
            'employee_id' => $otherEmployee->id,
            'request_type' => PersonnelRequestType::LEAVE_DAILY,
            'status' => PersonnelRequestStatus::PENDING,
        ]);

        $response = $this->get(route('hr.personnel-requests.index'));

        // The page renders fine but the other company's record is not visible
        $response->assertStatus(200);
        $response->assertDontSee($otherEmployee->first_name.' '.$otherEmployee->last_name);
    }

    // ----------------------------------------------------------------
    // guest access
    // ----------------------------------------------------------------

    public function test_unauthenticated_user_is_redirected_to_login(): void
    {
        auth()->logout();

        $response = $this->get(route('hr.personnel-requests.index'));

        $response->assertRedirect(route('login'));
    }

    // ----------------------------------------------------------------
    // seeder
    // ----------------------------------------------------------------

    public function test_seeder_creates_flexible_shift_approval_examples(): void
    {
        config(['active-fiscal-year-id' => $this->fiscalYearId]);
        $this->travelTo(Carbon::parse('2026-07-20 12:00:00'));
        FiscalYear::findOrFail($this->fiscalYearId)->update(['year' => 1405]);
        PublicHoliday::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'date' => '2026-07-20',
            'name' => 'Test Holiday',
        ]);

        $this->seed(PersonnelRequestSeeder::class);
        $employee = Employee::where('code', 'DEMO-FL-'.$this->fiscalYearId)->firstOrFail();
        $this->assertSame('07:30:00', $employee->workShift->start_time);
        $this->assertSame('15:30:00', $employee->workShift->end_time);
        $this->assertSame(60.0, $employee->workShift->float);
        $this->assertSame($this->workShift->id, $this->employee->fresh()->work_shift_id);
        $this->assertSame(30.0, $this->workShift->fresh()->float);

        $requests = $employee->personnelRequests()->orderByDesc('start_date')->get();
        $this->assertCount(44, $requests);
        $this->assertCount(37, $requests->where('status', PersonnelRequestStatus::PENDING));
        $this->assertCount(3, $requests->where('status', PersonnelRequestStatus::APPROVED));
        $this->assertCount(4, $requests->where('status', PersonnelRequestStatus::REJECTED));
        $this->assertFalse($requests->contains(fn ($request) => $request->start_date->isFriday() || $request->start_date->toDateString() === '2026-07-20'));

        $this->assertSame(24, AttendanceLog::where('employee_id', $employee->id)->count());

        $this->travel(1)->days();
        $this->seed(PersonnelRequestSeeder::class);
        $this->assertSame($requests->modelKeys(), $employee->personnelRequests()->orderByDesc('start_date')->get()->modelKeys());
        $this->assertSame(24, AttendanceLog::where('employee_id', $employee->id)->count());
    }

    public function test_seeder_creates_single_day_daily_requests_matching_shift_length(): void
    {
        config(['active-fiscal-year-id' => $this->fiscalYearId]);

        $this->seed(PersonnelRequestSeeder::class);

        $daily = PersonnelRequest::withoutGlobalScopes()->whereIn('request_type', [
            PersonnelRequestType::LEAVE_DAILY->value,
            PersonnelRequestType::SICK_LEAVE->value,
            PersonnelRequestType::LEAVE_WITHOUT_PAY->value,
            PersonnelRequestType::MISSION_DAILY->value,
        ])->get();

        $this->assertCount(4, $daily);

        $service = app(AttendanceService::class);

        foreach ($daily as $request) {
            $shift = $service->shiftTimesForDate($this->workShift, $request->start_date);

            $this->assertTrue($request->start_date->isSameDay($request->end_date));
            $this->assertSame($shift['start'], $request->start_date->format('H:i'));
            $this->assertSame($shift['end'], $request->end_date->format('H:i'));
            $this->assertGreaterThan(0, $request->durationMinutes());
            $this->assertLessThanOrEqual(24 * 60, $request->durationMinutes());
        }
    }
}
