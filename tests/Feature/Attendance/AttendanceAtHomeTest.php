<?php

namespace Tests\Feature\Attendance;

use App\Models\User;
use App\Models\Vacation;
use App\Services\GoogleCalendarService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "En Casa" snapshot. Reference date: Friday 2026-11-20 (local hotel time).
 */
class AttendanceAtHomeTest extends TestCase
{
    use BuildsAttendanceData;
    use RefreshDatabase;

    private const ENDPOINT = '/api/attendance/at-home';

    protected function setUp(): void
    {
        parent::setUp();

        // No internet access: Google Calendar returns no rotating holidays
        $this->mock(GoogleCalendarService::class, fn ($mock) => $mock->shouldReceive('fetchHolidays')->andReturn([]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
    }

    public function test_department_filter_is_validated(): void
    {
        $this->actingAsUser();

        $this->getJson(self::ENDPOINT.'?department_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_day_shift_with_an_entry_is_inside(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 10:15:30');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-20 07:58:00');

        $response = $this->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'listed_attendance_at_home')
            ->assertJsonPath('data.generated_at', '2026-11-20 10:15:30')
            ->assertJsonPath('data.totals', ['inside' => 1, 'missing' => 0, 'out' => 0]);

        $row = $response->json('data.departments.0.employees.0');
        $this->assertSame($employee->id, $row['employee_id']);
        $this->assertSame($employee->num_employee, $row['num_employee']);
        $this->assertSame($employee->ci, $row['ci']);
        $this->assertSame('Empleado Prueba 1', $row['full_name']);
        $this->assertSame('inside', $row['state']);
        $this->assertSame('2026-11-20', $row['date']);
        $this->assertSame('D1', $row['shift_code']);
        $this->assertSame('2026-11-20 08:00:00', $row['scheduled_start']);
        $this->assertSame('2026-11-20 17:00:00', $row['scheduled_end']);
        $this->assertSame(
            [['punched_at' => '2026-11-20 07:58:00', 'verify_method' => 'face', 'source' => 'biometric']],
            $row['punches']
        );
    }

    public function test_scheduled_past_tolerance_without_punches_is_missing(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 08:15:00');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00');

        $row = $this->getJson(self::ENDPOINT)->assertOk()->json('data.departments.0.employees.0');

        $this->assertSame($employee->id, $row['employee_id']);
        $this->assertSame('missing', $row['state']);
        $this->assertSame([], $row['punches']);
    }

    public function test_scheduled_within_tolerance_without_punches_is_not_listed(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 08:14:59');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00');

        $this->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonPath('data.departments', [])
            ->assertJsonPath('data.totals', ['inside' => 0, 'missing' => 0, 'out' => 0]);
    }

    public function test_paired_entry_and_exit_during_the_shift_is_out(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 12:30:00');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-20 08:00:00');
        $this->createPunch($employee, '2026-11-20 12:00:00');

        $row = $this->getJson(self::ENDPOINT)->assertOk()->json('data.departments.0.employees.0');

        $this->assertSame('out', $row['state']);
        $this->assertSame(['2026-11-20 08:00:00', '2026-11-20 12:00:00'], array_column($row['punches'], 'punched_at'));
    }

    public function test_lone_punch_classified_as_exit_during_the_shift_is_out(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 15:00:00');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00');
        // Nearer the scheduled end, so the engine reads it as an exit; it must still be visible
        $this->createPunch($employee, '2026-11-20 13:00:00');

        $row = $this->getJson(self::ENDPOINT)->assertOk()->json('data.departments.0.employees.0');

        $this->assertSame('out', $row['state']);
    }

    public function test_forgotten_exit_from_yesterdays_day_shift_is_not_inside_today(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-21 10:00:00');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-20 08:00:00');

        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.departments', []);
    }

    public function test_unscheduled_open_entry_expires_after_the_configured_hours(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-21 08:00:00');
        $employee = $this->createEmployee();
        // Rest day both days, entry 18 hours ago (limit 16)
        $this->createPunch($employee, '2026-11-20 14:00:00');

        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.departments', []);
    }

    public function test_night_shift_started_yesterday_with_an_entry_is_inside(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 02:00:00');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-19', '22:00:00', '06:00:00', 'night', 'N1');
        $this->createPunch($employee, '2026-11-19 21:55:00');

        $row = $this->getJson(self::ENDPOINT)->assertOk()->json('data.departments.0.employees.0');

        $this->assertSame('inside', $row['state']);
        $this->assertSame('2026-11-19', $row['date']);
        $this->assertSame('N1', $row['shift_code']);
        $this->assertSame('2026-11-19 22:00:00', $row['scheduled_start']);
        $this->assertSame('2026-11-20 06:00:00', $row['scheduled_end']);
    }

    public function test_unscheduled_open_entry_is_inside(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 11:00:00');
        $employee = $this->createEmployee();
        $this->createPunch($employee, '2026-11-20 09:00:00');

        $row = $this->getJson(self::ENDPOINT)->assertOk()->json('data.departments.0.employees.0');

        $this->assertSame('inside', $row['state']);
        $this->assertSame('2026-11-20', $row['date']);
        $this->assertNull($row['shift_code']);
        $this->assertNull($row['scheduled_start']);
        $this->assertNull($row['scheduled_end']);
    }

    public function test_off_shift_without_open_entry_is_not_listed(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 18:00:00');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-20 08:00:00');
        $this->createPunch($employee, '2026-11-20 17:00:00');
        // Not scheduled and never punched
        $this->createEmployee();

        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.departments', []);
    }

    public function test_employee_on_vacation_is_not_listed(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 10:00:00');
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00');
        Vacation::create(['employee_id' => $employee->id, 'start' => '2026-11-16', 'end' => '2026-11-27', 'type' => 'vacation']);
        $this->createPunch($employee, '2026-11-20 09:00:00');

        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.departments', []);
    }

    public function test_departments_order_states_order_totals_and_filter(): void
    {
        $this->actingAsUser();
        $this->travelToLocal('2026-11-20 10:00:00');

        $segId = $this->useNewDepartment('SEG', 'Seguridad');
        $segOut = $this->createEmployee();
        $this->createSchedule($segOut, '2026-11-20', '08:00:00', '17:00:00');
        $this->createPunch($segOut, '2026-11-20 08:00:00');
        $this->createPunch($segOut, '2026-11-20 09:30:00');
        $segMissing = $this->createEmployee();
        $this->createSchedule($segMissing, '2026-11-20', '08:00:00', '17:00:00');
        $segInside = $this->createEmployee();
        $this->createSchedule($segInside, '2026-11-20', '08:00:00', '17:00:00');
        $this->createPunch($segInside, '2026-11-20 08:00:00');

        // Department with nobody listed is omitted
        $this->useNewDepartment('3', 'Mantenimiento');
        $this->createEmployee();

        $twoId = $this->useNewDepartment('2', 'Recepción');
        $twoInside = $this->createEmployee();
        $this->createSchedule($twoInside, '2026-11-20', '08:00:00', '17:00:00');
        $this->createPunch($twoInside, '2026-11-20 08:00:00');

        $data = $this->getJson(self::ENDPOINT)->assertOk()->json('data');

        $this->assertSame(['inside' => 2, 'missing' => 1, 'out' => 1], $data['totals']);
        $this->assertSame(['2', 'SEG'], array_column($data['departments'], 'code'));
        $this->assertSame([$twoId, $segId], array_column($data['departments'], 'id'));
        $this->assertSame('Seguridad', $data['departments'][1]['name']);
        $this->assertSame(
            [$segInside->id, $segMissing->id, $segOut->id],
            array_column($data['departments'][1]['employees'], 'employee_id')
        );
        $this->assertSame(['inside', 'missing', 'out'], array_column($data['departments'][1]['employees'], 'state'));

        $filtered = $this->getJson(self::ENDPOINT."?department_id=$twoId")->assertOk()->json('data');

        $this->assertSame(['inside' => 1, 'missing' => 0, 'out' => 0], $filtered['totals']);
        $this->assertSame([$twoId], array_column($filtered['departments'], 'id'));
        $this->assertSame([$twoInside->id], array_column($filtered['departments'][0]['employees'], 'employee_id'));
    }

    private function travelToLocal(string $localDateTime): void
    {
        Carbon::setTestNow(Carbon::parse($localDateTime, config('attendance.timezone')));
    }

    private function actingAsUser(): void
    {
        $user = User::create([
            'username' => 'rrhh',
            'password' => Hash::make('secret-password'),
        ]);

        Sanctum::actingAs($user);
    }
}
