<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendancePunch;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reference dates: Friday 2026-11-20 to Thursday 2026-11-26.
 */
class AttendancePunchQueryTest extends TestCase
{
    use BuildsAttendanceData;
    use RefreshDatabase;

    private const ENDPOINT = '/api/attendance/punches';

    protected function setUp(): void
    {
        parent::setUp();

        // No internet access: Google Calendar returns no rotating holidays
        $this->mock(GoogleCalendarService::class, fn ($mock) => $mock->shouldReceive('fetchHolidays')->andReturn([]));
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-20')->assertUnauthorized();
    }

    public function test_dates_are_required_and_validated(): void
    {
        $this->actingAsUser();

        $this->getJson(self::ENDPOINT)->assertUnprocessable()->assertJsonValidationErrors(['start', 'end']);
        $this->getJson(self::ENDPOINT.'?start=20/11/2026&end=2026-11-20')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start');
        $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-19')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end');
        $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-20&department_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_range_is_limited_to_31_days(): void
    {
        $this->actingAsUser();
        $this->createEmployee();

        // 2026-11-01 to 2026-12-01 is 31 days inclusive
        $this->getJson(self::ENDPOINT.'?start=2026-11-01&end=2026-12-01')->assertOk();

        $this->getJson(self::ENDPOINT.'?start=2026-11-01&end=2026-12-02')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end');
    }

    public function test_split_shift_day_reports_first_and_last_punch_and_span_vs_worked(): void
    {
        $this->actingAsUser();
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-20 08:00:00');
        $this->createPunch($employee, '2026-11-20 12:00:00');
        $this->createPunch($employee, '2026-11-20 13:00:00');
        $this->createPunch($employee, '2026-11-20 17:00:00');

        $response = $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-20')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'listed_attendance_punches')
            ->assertJsonPath('data.start', '2026-11-20')
            ->assertJsonPath('data.end', '2026-11-20');

        $row = $response->json('data.departments.0.employees.0');
        $this->assertSame($employee->id, $row['employee_id']);
        $this->assertSame($employee->num_employee, $row['num_employee']);
        $this->assertSame($employee->ci, $row['ci']);
        $this->assertSame('Empleado Prueba 1', $row['full_name']);
        $this->assertCount(1, $row['days']);

        $day = $row['days'][0];
        $this->assertSame('2026-11-20', $day['date']);
        $this->assertSame('worked', $day['status']);
        $this->assertSame('D1', $day['shift_code']);
        $this->assertSame('2026-11-20 08:00:00', $day['scheduled_start']);
        $this->assertSame('2026-11-20 17:00:00', $day['scheduled_end']);
        $this->assertSame('2026-11-20 08:00:00', $day['check_in']);
        $this->assertSame('2026-11-20 17:00:00', $day['check_out']);
        $this->assertSame(540, $day['span_minutes']);
        $this->assertSame(480, $day['worked_minutes']);
        $this->assertSame(
            ['2026-11-20 08:00:00', '2026-11-20 12:00:00', '2026-11-20 13:00:00', '2026-11-20 17:00:00'],
            array_column($day['punches'], 'punched_at')
        );
        $this->assertFalse($day['needs_review']);
        $this->assertSame('diurna', $day['classification']);
        $this->assertFalse($day['is_holiday']);
        $this->assertFalse($day['is_sunday']);
    }

    public function test_single_punch_is_classified_by_the_schedule(): void
    {
        $this->actingAsUser();
        $employee = $this->createEmployee();
        // Near the start: entry only
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-20 08:05:00');
        // Near the end: exit only
        $this->createSchedule($employee, '2026-11-21', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-21 16:58:00');

        $days = $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-21')
            ->assertOk()
            ->json('data.departments.0.employees.0.days');

        $this->assertSame(['incomplete', 'incomplete'], array_column($days, 'status'));
        $this->assertSame('2026-11-20 08:05:00', $days[0]['check_in']);
        $this->assertNull($days[0]['check_out']);
        $this->assertSame(0, $days[0]['span_minutes']);
        $this->assertNull($days[1]['check_in']);
        $this->assertSame('2026-11-21 16:58:00', $days[1]['check_out']);
        $this->assertSame(0, $days[1]['span_minutes']);
        $this->assertTrue($days[1]['needs_review']);
    }

    public function test_absent_days_are_listed_and_rest_days_without_punches_are_omitted(): void
    {
        $this->actingAsUser();
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        // 2026-11-21 and 2026-11-22: rest days without punches

        $days = $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-22')
            ->assertOk()
            ->json('data.departments.0.employees.0.days');

        $this->assertCount(1, $days);
        $this->assertSame('2026-11-20', $days[0]['date']);
        $this->assertSame('absent', $days[0]['status']);
        $this->assertNull($days[0]['check_in']);
        $this->assertNull($days[0]['check_out']);
        $this->assertNull($days[0]['span_minutes']);
        $this->assertSame([], $days[0]['punches']);
    }

    public function test_employees_without_meaningful_days_and_empty_departments_are_omitted(): void
    {
        $this->actingAsUser();
        $resting = $this->createEmployee();
        $this->useNewDepartment('2', 'Recepción');
        $working = $this->createEmployee();
        $this->createSchedule($working, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($working, '2026-11-20 08:00:00');
        $this->createPunch($working, '2026-11-20 17:00:00');

        $departments = $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-20')
            ->assertOk()
            ->json('data.departments');

        $this->assertSame(['2'], array_column($departments, 'code'));
        $this->assertSame([$working->id], array_column($departments[0]['employees'], 'employee_id'));
        $this->assertNotContains($resting->id, array_column($departments[0]['employees'], 'employee_id'));
    }

    public function test_unscheduled_punches_on_a_rest_day_are_listed(): void
    {
        $this->actingAsUser();
        $employee = $this->createEmployee();
        $this->createPunch($employee, '2026-11-22 09:00:00');
        $this->createPunch($employee, '2026-11-22 13:30:00');

        $days = $this->getJson(self::ENDPOINT.'?start=2026-11-22&end=2026-11-22')
            ->assertOk()
            ->json('data.departments.0.employees.0.days');

        $this->assertCount(1, $days);
        $this->assertSame('worked_unscheduled', $days[0]['status']);
        $this->assertNull($days[0]['shift_code']);
        $this->assertNull($days[0]['scheduled_start']);
        $this->assertNull($days[0]['scheduled_end']);
        $this->assertSame(270, $days[0]['span_minutes']);
        $this->assertTrue($days[0]['is_sunday']);
    }

    public function test_departments_are_ordered_naturally_and_can_be_filtered(): void
    {
        $this->actingAsUser();
        $segId = $this->useNewDepartment('SEG', 'Seguridad');
        $inSeg = $this->createEmployee();
        $tenId = $this->useNewDepartment('10', 'Cocina');
        $inTen = $this->createEmployee();
        $twoId = $this->useNewDepartment('2', 'Recepción');
        $inTwo = $this->createEmployee();
        foreach ([$inSeg, $inTen, $inTwo] as $employee) {
            $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        }

        $departments = $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-20')
            ->assertOk()
            ->json('data.departments');

        $this->assertSame(['2', '10', 'SEG'], array_column($departments, 'code'));
        $this->assertSame([$twoId, $tenId, $segId], array_column($departments, 'id'));
        $this->assertSame('Recepción', $departments[0]['name']);

        $filtered = $this->getJson(self::ENDPOINT."?start=2026-11-20&end=2026-11-20&department_id=$tenId")
            ->assertOk()
            ->json('data.departments');

        $this->assertCount(1, $filtered);
        $this->assertSame($tenId, $filtered[0]['id']);
        $this->assertSame([$inTen->id], array_column($filtered[0]['employees'], 'employee_id'));
    }

    public function test_night_shift_crossing_midnight_belongs_to_its_start_day(): void
    {
        $this->actingAsUser();
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-26', '22:00:00', '06:00:00', 'night', 'N1');
        $this->createPunch($employee, '2026-11-26 22:00:00');
        $this->createPunch($employee, '2026-11-27 06:00:00');

        $days = $this->getJson(self::ENDPOINT.'?start=2026-11-26&end=2026-11-27')
            ->assertOk()
            ->json('data.departments.0.employees.0.days');

        $this->assertCount(1, $days);
        $this->assertSame('2026-11-26', $days[0]['date']);
        $this->assertSame('worked', $days[0]['status']);
        $this->assertSame('2026-11-26 22:00:00', $days[0]['scheduled_start']);
        $this->assertSame('2026-11-27 06:00:00', $days[0]['scheduled_end']);
        $this->assertSame('2026-11-26 22:00:00', $days[0]['check_in']);
        $this->assertSame('2026-11-27 06:00:00', $days[0]['check_out']);
        $this->assertSame(480, $days[0]['span_minutes']);
        $this->assertSame('nocturna', $days[0]['classification']);
    }

    public function test_punch_source_and_verify_method_are_passed_through(): void
    {
        $this->actingAsUser();
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-20 08:00:00', 'fingerprint');
        AttendancePunch::create([
            'biometric_device_id' => $this->device()->id,
            'device_user_id' => (string) $employee->id,
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 17:00:00',
            'verify_method' => null,
            'source' => 'manual',
        ]);

        $punches = $this->getJson(self::ENDPOINT.'?start=2026-11-20&end=2026-11-20')
            ->assertOk()
            ->json('data.departments.0.employees.0.days.0.punches');

        $this->assertSame([
            ['punched_at' => '2026-11-20 08:00:00', 'verify_method' => 'fingerprint', 'source' => 'biometric'],
            ['punched_at' => '2026-11-20 17:00:00', 'verify_method' => null, 'source' => 'manual'],
        ], $punches);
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
