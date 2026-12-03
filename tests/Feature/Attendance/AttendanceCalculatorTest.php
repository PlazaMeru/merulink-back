<?php

namespace Tests\Feature\Attendance;

use App\Models\DecreedHoliday;
use App\Models\Employee;
use App\Models\Vacation;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\DayResult;
use App\Services\GoogleCalendarService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Semana de referencia: lunes 2026-11-16 a domingo 2026-11-22 (sin feriados fijos).
 */
class AttendanceCalculatorTest extends TestCase
{
    use BuildsAttendanceData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Sin acceso a internet: Google Calendar no devuelve feriados rotativos
        $this->mock(GoogleCalendarService::class, fn ($mock) => $mock->shouldReceive('fetchHolidays')->andReturn([]));
    }

    public function test_day_shift_with_entry_and_exit_is_worked_and_diurnal(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 07:55:00');
        $this->createPunch($employee, '2026-11-16 17:02:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame('worked', $day->status);
        $this->assertSame(547, $day->workedMinutes);
        $this->assertSame(0, $day->lateMinutes);
        $this->assertSame(547, $day->dayMinutes);
        $this->assertSame(0, $day->nightMinutes);
        $this->assertSame('diurna', $day->classification);
        $this->assertCount(1, $day->pairs);
        $this->assertNull($day->unpaired);
        $this->assertFalse($day->needsReview);
        $this->assertSame('T1', $day->plan['code']);
        $this->assertSame('2026-11-16 08:00:00', $day->plan['scheduled_start']);
        $this->assertSame('2026-11-16 17:00:00', $day->plan['scheduled_end']);
    }

    public function test_arrival_after_tolerance_counts_full_lateness(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 08:20:00');
        $this->createPunch($employee, '2026-11-16 17:00:00');

        $this->assertSame(20, $this->day($employee, '2026-11-16')->lateMinutes);
    }

    public function test_arrival_within_tolerance_is_not_late(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 08:10:00');
        $this->createPunch($employee, '2026-11-16 17:00:00');

        $this->assertSame(0, $this->day($employee, '2026-11-16')->lateMinutes);
    }

    public function test_night_shift_crossing_midnight_belongs_to_start_day(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '22:00:00', '06:00:00', 'night');
        $this->createPunch($employee, '2026-11-16 21:58:00');
        $this->createPunch($employee, '2026-11-17 06:03:00');

        $days = $this->calculate([$employee], '2026-11-16', '2026-11-17')[$employee->id];

        $start = $days['2026-11-16'];
        $this->assertSame('worked', $start->status);
        $this->assertSame('2026-11-17 06:00:00', $start->plan['scheduled_end']);
        $this->assertCount(2, $start->punches);
        $this->assertSame(485, $start->workedMinutes);
        // Franja nocturna 19:00–05:00: 21:58→05:00 = 422 minutos nocturnos
        $this->assertSame(422, $start->nightMinutes);
        $this->assertSame(63, $start->dayMinutes);
        $this->assertSame('nocturna', $start->classification);

        $next = $days['2026-11-17'];
        $this->assertSame('rest', $next->status);
        $this->assertSame([], $next->punches);
    }

    public function test_shift_with_exactly_240_night_minutes_is_mixed(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '15:00:00', '23:00:00');
        $this->createPunch($employee, '2026-11-16 15:00:00');
        $this->createPunch($employee, '2026-11-16 23:00:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame(240, $day->nightMinutes);
        $this->assertSame(240, $day->dayMinutes);
        $this->assertSame('mixta', $day->classification);
    }

    public function test_shift_with_more_than_240_night_minutes_is_nocturnal(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '14:00:00', '23:30:00');
        $this->createPunch($employee, '2026-11-16 14:00:00');
        $this->createPunch($employee, '2026-11-16 23:30:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame(270, $day->nightMinutes);
        $this->assertSame(300, $day->dayMinutes);
        $this->assertSame('nocturna', $day->classification);
    }

    public function test_single_punch_near_start_is_incomplete_entry(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 08:05:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame('incomplete', $day->status);
        $this->assertTrue($day->needsReview);
        $this->assertSame([], $day->pairs);
        $this->assertSame('in', $day->unpaired['kind']);
        $this->assertSame('2026-11-16 08:05:00', $day->unpaired['punch']['punched_at']);
        $this->assertSame(0, $day->workedMinutes);
        $this->assertNull($day->classification);
    }

    public function test_single_punch_near_end_is_incomplete_exit(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 16:58:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame('incomplete', $day->status);
        $this->assertSame('out', $day->unpaired['kind']);
        $this->assertSame(0, $day->lateMinutes);
    }

    public function test_three_punches_leave_the_last_one_unpaired(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 08:00:00');
        $this->createPunch($employee, '2026-11-16 12:00:00');
        $this->createPunch($employee, '2026-11-16 13:00:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame('incomplete', $day->status);
        $this->assertTrue($day->needsReview);
        $this->assertCount(1, $day->pairs);
        $this->assertSame('2026-11-16 13:00:00', $day->unpaired['punch']['punched_at']);
        $this->assertSame('in', $day->unpaired['kind']);
        $this->assertSame(240, $day->workedMinutes);
    }

    public function test_lunch_break_produces_two_pairs_and_sums_minutes(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 08:00:00');
        $this->createPunch($employee, '2026-11-16 12:00:00');
        $this->createPunch($employee, '2026-11-16 13:00:00');
        $this->createPunch($employee, '2026-11-16 17:00:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame('worked', $day->status);
        $this->assertCount(2, $day->pairs);
        $this->assertSame(480, $day->workedMinutes);
        $this->assertSame('2026-11-16 12:00:00', $day->pairs[0][1]['punched_at']);
        $this->assertSame('2026-11-16 13:00:00', $day->pairs[1][0]['punched_at']);
    }

    public function test_scheduled_shift_without_punches_is_absent(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame('absent', $day->status);
        $this->assertFalse($day->isHoliday);
        $this->assertNull($day->holidayTitle);
    }

    public function test_scheduled_shift_without_punches_on_fixed_holiday_is_holiday(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-04-19', '08:00:00', '17:00:00');

        $day = $this->day($employee, '2026-04-19');

        $this->assertSame('holiday', $day->status);
        $this->assertTrue($day->isHoliday);
        $this->assertSame('Declaración de la Independencia', $day->holidayTitle);
    }

    public function test_worked_decreed_holiday_keeps_worked_status_and_flags_holiday(): void
    {
        DecreedHoliday::create(['date' => '2026-11-18', 'title' => 'Decreto']);
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-18', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-18 08:00:00');
        $this->createPunch($employee, '2026-11-18 17:00:00');

        $day = $this->day($employee, '2026-11-18');

        $this->assertSame('worked', $day->status);
        $this->assertTrue($day->isHoliday);
        $this->assertSame('Decreto', $day->holidayTitle);
    }

    public function test_rest_day_with_punches_is_worked_unscheduled(): void
    {
        $employee = $this->createEmployee();
        $this->createPunch($employee, '2026-11-17 09:00:00');
        $this->createPunch($employee, '2026-11-17 13:30:00');

        $day = $this->day($employee, '2026-11-17');

        $this->assertSame('worked_unscheduled', $day->status);
        $this->assertNull($day->plan);
        $this->assertSame(270, $day->workedMinutes);
        $this->assertTrue($day->needsReview);
    }

    public function test_rest_day_without_punches_is_rest(): void
    {
        $employee = $this->createEmployee();

        $day = $this->day($employee, '2026-11-17');

        $this->assertSame('rest', $day->status);
        $this->assertFalse($day->needsReview);
    }

    public function test_vacation_takes_priority_over_schedule(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        Vacation::create(['employee_id' => $employee->id, 'start' => '2026-11-15', 'end' => '2026-11-20', 'type' => 'vacation']);

        $this->assertSame('vacation', $this->day($employee, '2026-11-16')->status);
    }

    public function test_medical_leave_is_permission_and_takes_priority_over_schedule(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        Vacation::create(['employee_id' => $employee->id, 'start' => '2026-11-16', 'end' => '2026-11-16', 'type' => 'medical_leave']);

        $this->assertSame('permission', $this->day($employee, '2026-11-16')->status);
    }

    public function test_retired_takes_priority_over_vacation_and_schedule(): void
    {
        $employee = $this->createEmployee();
        $this->createEmployeePeriod($employee, '2025-01-01', '2026-11-15');
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00');
        Vacation::create(['employee_id' => $employee->id, 'start' => '2026-11-16', 'end' => '2026-11-16', 'type' => 'vacation']);

        $days = $this->calculate([$employee], '2026-11-15', '2026-11-16')[$employee->id];

        $this->assertSame('rest', $days['2026-11-15']->status);
        $this->assertSame('retired', $days['2026-11-16']->status);
    }

    public function test_shift_starting_on_sunday_is_flagged(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-22', '08:00:00', '17:00:00');
        $this->createSchedule($employee, '2026-11-21', '08:00:00', '17:00:00');

        $days = $this->calculate([$employee], '2026-11-21', '2026-11-22')[$employee->id];

        $this->assertTrue($days['2026-11-22']->isSunday);
        $this->assertFalse($days['2026-11-21']->isSunday);
    }

    public function test_duplicate_schedule_rows_use_the_highest_id(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '08:00:00', '17:00:00', 'day', 'OLD');
        $latest = $this->createSchedule($employee, '2026-11-16', '14:00:00', '22:00:00', 'day', 'NEW');

        $day = $this->day($employee, '2026-11-16');

        $this->assertSame('NEW', $day->plan['code']);
        $this->assertSame($latest->id, $day->plan['schedule_id']);
        $this->assertSame('2026-11-16 14:00:00', $day->plan['scheduled_start']);
    }

    public function test_night_shift_exit_is_not_stolen_by_following_morning_shift(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '22:00:00', '06:00:00', 'night');
        $this->createSchedule($employee, '2026-11-17', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 22:00:00');
        $this->createPunch($employee, '2026-11-17 06:00:00');
        $this->createPunch($employee, '2026-11-17 07:58:00');
        $this->createPunch($employee, '2026-11-17 17:00:00');

        $days = $this->calculate([$employee], '2026-11-16', '2026-11-17')[$employee->id];

        $this->assertSame('worked', $days['2026-11-16']->status);
        $this->assertSame(480, $days['2026-11-16']->workedMinutes);
        $this->assertSame('worked', $days['2026-11-17']->status);
        $this->assertSame('2026-11-17 07:58:00', $days['2026-11-17']->pairs[0][0]['punched_at']);
    }

    public function test_last_night_shift_of_range_does_not_steal_next_morning_entry(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-16', '22:00:00', '06:00:00', 'night');
        $this->createSchedule($employee, '2026-11-17', '08:00:00', '17:00:00');
        $this->createPunch($employee, '2026-11-16 22:00:00');
        $this->createPunch($employee, '2026-11-17 06:00:00');
        $this->createPunch($employee, '2026-11-17 07:58:00');

        // El rango termina en el día del turno nocturno: el resultado debe ser el mismo que con un rango más largo
        $days = $this->calculate([$employee], '2026-11-16', '2026-11-16')[$employee->id];

        $this->assertArrayNotHasKey('2026-11-17', $days);
        $this->assertSame('worked', $days['2026-11-16']->status);
        $this->assertSame(480, $days['2026-11-16']->workedMinutes);
        $this->assertCount(2, $days['2026-11-16']->punches);
    }

    public function test_exit_of_previous_night_shift_outside_range_is_not_unscheduled_work(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-15', '22:00:00', '06:00:00', 'night');
        $this->createPunch($employee, '2026-11-15 22:00:00');
        $this->createPunch($employee, '2026-11-16 06:00:00');

        $days = $this->calculate([$employee], '2026-11-16', '2026-11-16')[$employee->id];

        $this->assertSame(['2026-11-16'], array_keys($days));
        $this->assertSame('rest', $days['2026-11-16']->status);
    }

    public function test_query_count_does_not_grow_with_employees_or_days(): void
    {
        $employees = [];
        foreach (range(1, 3) as $i) {
            $employee = $this->createEmployee();
            $this->createEmployeePeriod($employee, '2025-01-01');
            foreach (['2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20'] as $date) {
                $this->createSchedule($employee, $date, '08:00:00', '17:00:00');
                $this->createPunch($employee, "{$date} 08:00:00");
                $this->createPunch($employee, "{$date} 17:00:00");
            }
            $employees[] = $employee;
        }

        DB::enableQueryLog();
        $results = $this->calculate($employees, '2026-11-16', '2026-11-22');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(3, $results);
        $this->assertCount(7, $results[$employees[0]->id]);
        $this->assertLessThanOrEqual(6, $queries);
    }

    /**
     * @param  Employee[]  $employees
     * @return array<int, array<string, DayResult>>
     */
    private function calculate(array $employees, string $start, string $end): array
    {
        return app(AttendanceCalculator::class)->calculateRange(
            array_map(fn (Employee $employee) => $employee->id, $employees),
            Carbon::parse($start),
            Carbon::parse($end),
        );
    }

    private function day(Employee $employee, string $date): DayResult
    {
        return $this->calculate([$employee], $date, $date)[$employee->id][$date];
    }
}
