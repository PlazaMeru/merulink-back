<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use Carbon\Carbon;

/**
 * "En Casa": snapshot of who is inside the premises at a given moment, grouped by department.
 *
 * Each employee is evaluated on its relevant day (yesterday or today, to cover night shifts):
 * - inside: the day has an open entry (unpaired entry punch), with or without a schedule.
 * - missing: the shift is in progress, the late tolerance passed and there are no punches.
 * - out: the shift is in progress, there are punches but no open entry (went out during the shift).
 */
class AtHomeService
{
    public const INSIDE = 'inside';

    public const MISSING = 'missing';

    public const OUT = 'out';

    /** Listing order of the states inside a department */
    private const STATE_ORDER = [self::INSIDE, self::MISSING, self::OUT];

    /** Days with these statuses never take part in the snapshot */
    private const SKIPPED_STATUSES = [
        DayResult::VACATION,
        DayResult::PERMISSION,
        DayResult::RETIRED,
    ];

    public function __construct(
        private readonly AttendanceCalculator $calculator,
        private readonly EmployeeRoster $roster,
    ) {}

    /**
     * @return array{generated_at: string, totals: array<string, int>, departments: array<int, array>}
     */
    public function snapshot(Carbon $now, ?int $departmentId = null): array
    {
        $nowString = $now->format('Y-m-d H:i:s');
        $result = [
            'generated_at' => $nowString,
            'totals' => array_fill_keys(self::STATE_ORDER, 0),
            'departments' => [],
        ];

        $employees = $this->roster->employees($departmentId);
        if ($employees->isEmpty()) {
            return $result;
        }

        $today = $now->copy()->startOfDay();
        $yesterday = $today->copy()->subDay();
        $results = $this->calculator->calculateRange($employees->pluck('id')->all(), $yesterday, $today);
        $dates = [$today->toDateString(), $yesterday->toDateString()];

        $rowsByDepartment = [];
        foreach ($employees as $employee) {
            $days = array_filter(
                array_map(fn (string $date) => $results[$employee->id][$date] ?? null, $dates),
                fn (?DayResult $day) => $day !== null && ! in_array($day->status, self::SKIPPED_STATUSES, true)
            );

            $day = $this->relevantDay($days, $nowString);
            $state = $day ? $this->state($day, $nowString) : null;
            if ($state === null) {
                continue;
            }

            $result['totals'][$state]++;
            $rowsByDepartment[$employee->grid_department_id][] = $this->row($employee, $day, $state);
        }

        // Stable sort keeps the roster order within the same state
        foreach ($rowsByDepartment as &$rows) {
            usort($rows, fn (array $a, array $b) => array_search($a['state'], self::STATE_ORDER, true)
                <=> array_search($b['state'], self::STATE_ORDER, true));
        }
        unset($rows);

        $result['departments'] = $this->roster->groupByDepartment($rowsByDepartment);

        return $result;
    }

    /**
     * The day whose shift contains now; otherwise the most recent day with an open entry.
     *
     * @param  array<int, DayResult>  $days  Most recent first
     */
    private function relevantDay(array $days, string $now): ?DayResult
    {
        foreach ($days as $day) {
            if ($this->shiftInProgress($day, $now)) {
                return $day;
            }
        }

        foreach ($days as $day) {
            if ($this->hasOpenEntry($day, $now)) {
                return $day;
            }
        }

        return null;
    }

    private function state(DayResult $day, string $now): ?string
    {
        if ($this->hasOpenEntry($day, $now)) {
            return self::INSIDE;
        }

        if (! $this->shiftInProgress($day, $now)) {
            return null;
        }

        if ($day->punches === []) {
            $lateFrom = Carbon::parse($day->plan['scheduled_start'])
                ->addMinutes((int) config('attendance.late_tolerance_minutes'))
                ->format('Y-m-d H:i:s');

            return $now >= $lateFrom ? self::MISSING : null;
        }

        // No open entry but punches exist (closed pairs or a lone punch read as an exit): went out during the shift
        return self::OUT;
    }

    /**
     * Local date-times share the Y-m-d H:i:s format, so string comparison is chronological.
     */
    private function shiftInProgress(DayResult $day, string $now): bool
    {
        return $day->plan !== null
            && $day->plan['scheduled_start'] <= $now
            && $now < $day->plan['scheduled_end'];
    }

    // An open entry expires so that a forgotten exit does not keep someone "inside" indefinitely
    private function hasOpenEntry(DayResult $day, string $now): bool
    {
        if (($day->unpaired['kind'] ?? null) !== 'in') {
            return false;
        }

        $expiresAt = $day->plan !== null
            ? Carbon::parse($day->plan['scheduled_end'])->addMinutes((int) config('attendance.shift_window.after_minutes'))
            : Carbon::parse($day->unpaired['punch']['punched_at'])->addHours((int) config('attendance.open_entry_max_hours'));

        return $now < $expiresAt->format('Y-m-d H:i:s');
    }

    private function row(Employee $employee, DayResult $day, string $state): array
    {
        return [
            'employee_id' => $employee->id,
            'num_employee' => $employee->num_employee,
            'ci' => $employee->ci,
            'full_name' => $this->roster->fullName($employee),
            'state' => $state,
            'date' => $day->date,
            'shift_code' => $day->plan['code'] ?? null,
            'scheduled_start' => $day->plan['scheduled_start'] ?? null,
            'scheduled_end' => $day->plan['scheduled_end'] ?? null,
            'punches' => array_map(fn (array $punch) => [
                'punched_at' => $punch['punched_at'],
                'verify_method' => $punch['verify_method'],
                'source' => $punch['source'],
            ], $day->punches),
        ];
    }
}
