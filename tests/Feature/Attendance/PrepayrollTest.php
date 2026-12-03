<?php

namespace Tests\Feature\Attendance;

use App\Models\DecreedHoliday;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Semana de referencia: viernes 2026-11-20 a jueves 2026-11-26 (domingo 22, feriado decretado el martes 24).
 */
class PrepayrollTest extends TestCase
{
    use BuildsAttendanceData;
    use RefreshDatabase;

    private const ENDPOINT = '/api/attendance/prepayroll';

    protected function setUp(): void
    {
        parent::setUp();

        // Sin acceso a internet: Google Calendar no devuelve feriados rotativos
        $this->mock(GoogleCalendarService::class, fn ($mock) => $mock->shouldReceive('fetchHolidays')->andReturn([]));
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::ENDPOINT.'?date=2026-11-23')->assertUnauthorized();
    }

    public function test_date_is_required_and_must_be_valid(): void
    {
        $this->actingAsUser();

        $this->getJson(self::ENDPOINT)->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->getJson(self::ENDPOINT.'?date=23/11/2026')->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->getJson(self::ENDPOINT.'?date=2026-11-23&department_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_mid_week_date_resolves_to_friday_through_thursday(): void
    {
        $this->actingAsUser();
        $this->createEmployee();

        $this->getJson(self::ENDPOINT.'?date=2026-11-23')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'listed_prepayroll')
            ->assertJsonPath('data.week_start', '2026-11-20')
            ->assertJsonPath('data.week_end', '2026-11-26');

        // Un viernes es el inicio de su propia semana
        $this->getJson(self::ENDPOINT.'?date=2026-11-27')
            ->assertOk()
            ->assertJsonPath('data.week_start', '2026-11-27')
            ->assertJsonPath('data.week_end', '2026-12-03');
    }

    public function test_weekly_summary_counts_days_hours_and_shift_types(): void
    {
        $this->actingAsUser();
        DecreedHoliday::create(['date' => '2026-11-24', 'title' => 'Día no laborable por decreto']);
        $employee = $this->createEmployee();

        // Viernes, sábado, domingo y martes (feriado): turno diurno completo de 9 h
        foreach (['2026-11-20', '2026-11-21', '2026-11-22', '2026-11-24'] as $date) {
            $this->createSchedule($employee, $date, '08:00:00', '17:00:00', 'day', 'D1');
            $this->createPunch($employee, "$date 08:00:00");
            $this->createPunch($employee, "$date 17:00:00");
        }

        // Lunes: turno mixto 14:00-22:00 (3 h dentro de la franja nocturna)
        $this->createSchedule($employee, '2026-11-23', '14:00:00', '22:00:00', 'day', 'M1');
        $this->createPunch($employee, '2026-11-23 14:00:00');
        $this->createPunch($employee, '2026-11-23 22:00:00');

        // Miércoles: solo marcó la entrada
        $this->createSchedule($employee, '2026-11-25', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-25 08:00:00');

        // Jueves: turno nocturno que cruza la medianoche
        $this->createSchedule($employee, '2026-11-26', '22:00:00', '06:00:00', 'night', 'N1');
        $this->createPunch($employee, '2026-11-26 22:00:00');
        $this->createPunch($employee, '2026-11-27 06:00:00');

        $response = $this->getJson(self::ENDPOINT.'?date=2026-11-23')->assertOk();

        $row = $response->json('data.departments.0.employees.0');
        $this->assertSame($employee->id, $row['employee_id']);
        $this->assertSame($employee->ci, $row['ci']);
        $this->assertSame($employee->num_employee, $row['num_employee']);
        $this->assertSame('Empleado Prueba 1', $row['full_name']);
        $this->assertSame(7, $row['total_days']);
        $this->assertSame(6, $row['worked_days']);
        $this->assertSame(3120, $row['worked_minutes']);
        $this->assertEquals(52, $row['worked_hours']);
        $this->assertSame(4, $row['day_shifts']);
        $this->assertSame(1, $row['mixed_shifts']);
        $this->assertSame(1, $row['night_shifts']);
        $this->assertSame(1, $row['holidays_worked']);
        $this->assertSame(1, $row['sundays_worked']);
        $this->assertSame(1, $row['review_days']);

        $this->assertCount(7, $row['days']);
        $this->assertSame(
            ['vie', 'sáb', 'dom', 'lun', 'mar', 'mié', 'jue'],
            array_column($row['days'], 'weekday')
        );
        $this->assertSame(
            ['D1', 'D1', 'D1', 'M1', 'D1', 'D1', 'N1'],
            array_column($row['days'], 'shift_code')
        );
        $this->assertSame(
            ['worked', 'worked', 'worked', 'worked', 'worked', 'incomplete', 'worked'],
            array_column($row['days'], 'status')
        );
        $this->assertSame('2026-11-20', $row['days'][0]['date']);
        $this->assertSame(540, $row['days'][0]['worked_minutes']);
        $this->assertSame('diurna', $row['days'][0]['classification']);
        $this->assertTrue($row['days'][2]['is_sunday']);
        $this->assertTrue($row['days'][4]['is_holiday']);
        $this->assertTrue($row['days'][5]['needs_review']);
        $this->assertSame('nocturna', $row['days'][6]['classification']);
    }

    public function test_employee_without_shifts_has_rest_days_and_zero_totals(): void
    {
        $this->actingAsUser();
        $this->createEmployee();

        $row = $this->getJson(self::ENDPOINT.'?date=2026-11-20')->assertOk()->json('data.departments.0.employees.0');

        $this->assertSame(0, $row['worked_days']);
        $this->assertSame(0, $row['worked_minutes']);
        $this->assertEquals(0, $row['worked_hours']);
        $this->assertSame(array_fill(0, 7, 'rest'), array_column($row['days'], 'status'));
        $this->assertSame(array_fill(0, 7, null), array_column($row['days'], 'shift_code'));
    }

    public function test_departments_are_ordered_by_numeric_code_and_can_be_filtered(): void
    {
        $this->actingAsUser();
        $tenId = $this->useNewDepartment('10', 'Cocina');
        $inTen = $this->createEmployee();
        $twoId = $this->useNewDepartment('2', 'Recepción');
        $inTwo = $this->createEmployee();

        $departments = $this->getJson(self::ENDPOINT.'?date=2026-11-20')->assertOk()->json('data.departments');

        // El departamento por defecto (código 1) no tiene empleados y se omite
        $this->assertSame(['2', '10'], array_column($departments, 'code'));
        $this->assertSame([$twoId, $tenId], array_column($departments, 'id'));
        $this->assertSame('Recepción', $departments[0]['name']);
        $this->assertSame([$inTwo->id], array_column($departments[0]['employees'], 'employee_id'));

        $filtered = $this->getJson(self::ENDPOINT."?date=2026-11-20&department_id=$tenId")->assertOk()->json('data.departments');

        $this->assertCount(1, $filtered);
        $this->assertSame($tenId, $filtered[0]['id']);
        $this->assertSame([$inTen->id], array_column($filtered[0]['employees'], 'employee_id'));
    }

    public function test_non_numeric_department_codes_do_not_break_the_ordering(): void
    {
        $this->actingAsUser();
        $this->useNewDepartment('SEG', 'Seguridad');
        $this->createEmployee();
        $this->useNewDepartment('10', 'Cocina');
        $this->createEmployee();
        $this->useNewDepartment('2', 'Recepción');
        $this->createEmployee();

        $departments = $this->getJson(self::ENDPOINT.'?date=2026-11-20')->assertOk()->json('data.departments');

        $this->assertSame(['2', '10', 'SEG'], array_column($departments, 'code'));
    }

    public function test_employees_are_sorted_by_num_employee_and_retired_ones_are_excluded(): void
    {
        $this->actingAsUser();
        $first = $this->createEmployee();
        $retired = $this->createEmployee();
        $this->createEmployeePeriod($retired, '2020-01-01', '2026-11-01');
        $partial = $this->createEmployee();
        // Retirado a mitad de semana: sigue apareciendo
        $this->createEmployeePeriod($partial, '2020-01-01', '2026-11-22');

        $employees = $this->getJson(self::ENDPOINT.'?date=2026-11-20')->assertOk()->json('data.departments.0.employees');

        $this->assertSame([$first->id, $partial->id], array_column($employees, 'employee_id'));
        $this->assertSame('retired', $employees[1]['days'][3]['status']);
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
