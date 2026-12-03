<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use Carbon\Carbon;

/**
 * Daily attendance detail (punches, entry, exit, span and schedule) for a date range, grouped by department.
 *
 * Only meaningful days are listed: worked, unscheduled work, incomplete, absent, or any day with punches.
 */
class PunchQueryService
{
    /** Statuses listed only when the day has punches */
    private const QUIET_STATUSES = [
        DayResult::REST,
        DayResult::VACATION,
        DayResult::PERMISSION,
        DayResult::RETIRED,
        DayResult::HOLIDAY,
    ];

    public function __construct(
        private readonly AttendanceCalculator $calculator,
        private readonly EmployeeRoster $roster,
    ) {}

    /**
     * @return array{start: string, end: string, departments: array<int, array>}
     */
    public function range(Carbon $start, Carbon $end, ?int $departmentId = null): array
    {
        $result = [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'departments' => [],
        ];

        $employees = $this->roster->employees($departmentId);
        if ($employees->isEmpty()) {
            return $result;
        }

        $results = $this->calculator->calculateRange($employees->pluck('id')->all(), $start, $end);

        $rowsByDepartment = [];
        foreach ($employees as $employee) {
            $days = $results[$employee->id] ?? [];
            ksort($days);

            $listed = array_filter($days, fn (DayResult $day) => $this->isListed($day));
            if ($listed === []) {
                continue;
            }

            $rowsByDepartment[$employee->grid_department_id][] = $this->row($employee, $listed);
        }

        $result['departments'] = $this->roster->groupByDepartment($rowsByDepartment);

        return $result;
    }

    private function isListed(DayResult $day): bool
    {
        return $day->punches !== [] || ! in_array($day->status, self::QUIET_STATUSES, true);
    }

    /**
     * @param  array<string, DayResult>  $days  Listed days in date order
     */
    private function row(Employee $employee, array $days): array
    {
        return [
            'employee_id' => $employee->id,
            'num_employee' => $employee->num_employee,
            'ci' => $employee->ci,
            'full_name' => $this->roster->fullName($employee),
            'days' => array_values(array_map(fn (DayResult $day) => $this->day($day), $days)),
        ];
    }

    private function day(DayResult $day): array
    {
        return [
            'date' => $day->date,
            'status' => $day->status,
            'shift_code' => $day->plan['code'] ?? null,
            'scheduled_start' => $day->plan['scheduled_start'] ?? null,
            'scheduled_end' => $day->plan['scheduled_end'] ?? null,
            'check_in' => $this->checkIn($day),
            'check_out' => $this->checkOut($day),
            'span_minutes' => $this->spanMinutes($day),
            'worked_minutes' => $day->workedMinutes,
            'punches' => array_map(fn (array $punch) => [
                'punched_at' => $punch['punched_at'],
                'verify_method' => $punch['verify_method'],
                'source' => $punch['source'],
            ], $day->punches),
            'needs_review' => $day->needsReview,
            'classification' => $day->classification,
            'is_holiday' => $day->isHoliday,
            'is_sunday' => $day->isSunday,
        ];
    }

    public function checkIn(DayResult $day): ?string
    {
        if ($day->pairs !== []) {
            return $day->pairs[0][0]['punched_at'];
        }

        return $this->unpairedOfKind($day, 'in');
    }

    public function checkOut(DayResult $day): ?string
    {
        if ($day->pairs !== []) {
            return $day->pairs[array_key_last($day->pairs)][1]['punched_at'];
        }

        return $this->unpairedOfKind($day, 'out');
    }

    private function unpairedOfKind(DayResult $day, string $kind): ?string
    {
        return ($day->unpaired['kind'] ?? null) === $kind ? $day->unpaired['punch']['punched_at'] : null;
    }

    /**
     * Minutes from the first to the last punch of the day (punches are in chronological order).
     */
    private function spanMinutes(DayResult $day): ?int
    {
        if ($day->punches === []) {
            return null;
        }

        $first = Carbon::parse($day->punches[0]['punched_at']);
        $last = Carbon::parse($day->punches[array_key_last($day->punches)]['punched_at']);

        return (int) $first->diffInMinutes($last);
    }
}
