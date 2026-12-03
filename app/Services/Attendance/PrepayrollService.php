<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use Carbon\Carbon;

/**
 * Resumen descriptivo de prenómina semanal (viernes a jueves) por empleado, agrupado por departamento.
 *
 * Solo describe la asistencia (días, horas y tipos de turno); no calcula montos.
 */
class PrepayrollService
{
    private const WEEK_DAYS = 7;

    /** Nombres cortos de los días indexados por Carbon::dayOfWeek (0 = domingo) */
    private const WEEKDAY_NAMES = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

    private const WORKED_STATUSES = [DayResult::WORKED, DayResult::WORKED_UNSCHEDULED];

    public function __construct(
        private readonly AttendanceCalculator $calculator,
        private readonly EmployeeRoster $roster,
    ) {}

    /**
     * @return array{week_start: string, week_end: string, departments: array<int, array>}
     */
    public function weekly(Carbon $date, ?int $departmentId = null): array
    {
        $start = $date->copy()->startOfDay();
        if (! $start->isFriday()) {
            $start->previous(Carbon::FRIDAY);
        }
        $end = $start->copy()->addDays(self::WEEK_DAYS - 1);

        $summary = [
            'week_start' => $start->toDateString(),
            'week_end' => $end->toDateString(),
            'departments' => [],
        ];

        $employees = $this->roster->employees($departmentId);
        if ($employees->isEmpty()) {
            return $summary;
        }

        $results = $this->calculator->calculateRange($employees->pluck('id')->all(), $start, $end);

        $rowsByDepartment = [];
        foreach ($employees as $employee) {
            $days = $results[$employee->id] ?? [];
            ksort($days);

            if ($this->roster->isRetiredAllRange($days)) {
                continue;
            }

            $rowsByDepartment[$employee->grid_department_id][] = $this->row($employee, $days);
        }

        $summary['departments'] = $this->roster->groupByDepartment($rowsByDepartment);

        return $summary;
    }

    /**
     * @param  array<string, DayResult>  $days  Días de la semana en orden de fecha
     */
    private function row(Employee $employee, array $days): array
    {
        $worked = array_filter($days, fn (DayResult $day) => in_array($day->status, self::WORKED_STATUSES, true));
        $workedMinutes = array_sum(array_map(fn (DayResult $day) => $day->workedMinutes, $days));

        return [
            'employee_id' => $employee->id,
            'num_employee' => $employee->num_employee,
            'ci' => $employee->ci,
            'full_name' => $this->roster->fullName($employee),
            'total_days' => self::WEEK_DAYS,
            'worked_days' => count($worked),
            'worked_minutes' => $workedMinutes,
            'worked_hours' => round($workedMinutes / 60, 2),
            'day_shifts' => $this->countWhere($worked, fn (DayResult $day) => $day->classification === 'diurna'),
            'night_shifts' => $this->countWhere($worked, fn (DayResult $day) => $day->classification === 'nocturna'),
            'mixed_shifts' => $this->countWhere($worked, fn (DayResult $day) => $day->classification === 'mixta'),
            'holidays_worked' => $this->countWhere($worked, fn (DayResult $day) => $day->isHoliday),
            'sundays_worked' => $this->countWhere($worked, fn (DayResult $day) => $day->isSunday),
            'review_days' => $this->countWhere($days, fn (DayResult $day) => $day->needsReview),
            'days' => array_values(array_map(fn (DayResult $day) => $this->day($day), $days)),
        ];
    }

    private function day(DayResult $day): array
    {
        return [
            'date' => $day->date,
            'weekday' => self::WEEKDAY_NAMES[Carbon::parse($day->date)->dayOfWeek],
            'status' => $day->status,
            'shift_code' => $day->plan['code'] ?? null,
            'worked_minutes' => $day->workedMinutes,
            'classification' => $day->classification,
            'is_holiday' => $day->isHoliday,
            'is_sunday' => $day->isSunday,
            'needs_review' => $day->needsReview,
        ];
    }

    /**
     * @param  array<string, DayResult>  $days
     */
    private function countWhere(array $days, callable $predicate): int
    {
        return count(array_filter($days, $predicate));
    }
}
