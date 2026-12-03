<?php

namespace App\Services\Attendance;

use App\Models\AttendancePunch;
use App\Models\AttendancePunchAudit;
use App\Models\Employee;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One employee's day for the Modificar screen: the calculated day, the punches behind it
 * (active and voided) and the audit history of those punches.
 */
class EmployeeDayPunchesService
{
    private const USER_COLUMNS = 'id,username';

    public function __construct(
        private readonly AttendanceCalculator $calculator,
        private readonly PunchQueryService $punchQuery,
        private readonly EmployeeRoster $roster,
    ) {}

    public function day(Employee $employee, Carbon $date): array
    {
        $date = $date->copy()->startOfDay();
        $dateString = $date->toDateString();
        $day = $this->calculator->calculateRange([$employee->id], $date, $date)[$employee->id][$dateString] ?? null;

        $punches = $this->punches($employee, $dateString, $day);
        $history = AttendancePunchAudit::query()
            ->with('user:'.self::USER_COLUMNS)
            ->whereIn('attendance_punch_id', $punches->pluck('id'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return [
            'employee' => $this->employee($employee),
            'date' => $dateString,
            'day' => $day ? $this->dayData($day) : null,
            'punches' => $punches->map(fn (AttendancePunch $punch) => $this->punch($punch))->all(),
            'history' => $history->map(fn (AttendancePunchAudit $audit) => [
                'id' => $audit->id,
                'punch_id' => $audit->attendance_punch_id,
                'action' => $audit->action,
                'user_name' => $audit->user?->username,
                'reason' => $audit->reason,
                'before' => $audit->before,
                'after' => $audit->after,
                'created_at' => $this->local($audit->created_at),
            ])->all(),
        ];
    }

    /**
     * Same shape as each item of `punches` in day().
     */
    public function punch(AttendancePunch $punch): array
    {
        $punch->loadMissing(['voidedBy:'.self::USER_COLUMNS, 'createdBy:'.self::USER_COLUMNS]);

        return [
            'id' => $punch->id,
            'punched_at' => $punch->punched_at->toDateTimeString(),
            'source' => $punch->source,
            'verify_method' => $punch->verify_method,
            'voided' => $punch->isVoided(),
            'voided_at' => $this->local($punch->voided_at),
            'void_reason' => $punch->void_reason,
            'voided_by_name' => $punch->voidedBy?->username,
            'replaces_punch_id' => $punch->replaces_punch_id,
            'created_by_name' => $punch->createdBy?->username,
        ];
    }

    /**
     * Active punches the engine assigned to the day, plus the employee's voided punches of that
     * calendar date and the ones replaced (directly or through a chain) by a listed punch.
     *
     * @return Collection<int, AttendancePunch>
     */
    private function punches(Employee $employee, string $date, ?DayResult $day): Collection
    {
        $activeIds = array_column($day?->punches ?? [], 'id');

        $punches = $this->punchesWithUsers()
            ->where('employee_id', $employee->id)
            ->where(fn ($query) => $query
                ->whereIn('id', $activeIds)
                ->orWhere(fn ($voided) => $voided
                    ->whereNotNull('voided_at')
                    ->whereBetween('punched_at', [$date.' 00:00:00', $date.' 23:59:59'])))
            ->get()
            ->keyBy('id');

        // Follow replacement chains back to their voided originals
        $pending = $punches->pluck('replaces_punch_id')->filter()->diff($punches->keys());
        while ($pending->isNotEmpty()) {
            $replaced = $this->punchesWithUsers()->whereIn('id', $pending->all())->get();

            foreach ($replaced as $punch) {
                $punches->put($punch->id, $punch);
            }

            $pending = $replaced->pluck('replaces_punch_id')->filter()->diff($punches->keys());
        }

        return $punches->sortBy([['punched_at', 'asc'], ['id', 'asc']])->values();
    }

    private function punchesWithUsers(): Builder
    {
        return AttendancePunch::query()->with(['voidedBy:'.self::USER_COLUMNS, 'createdBy:'.self::USER_COLUMNS]);
    }

    private function employee(Employee $employee): array
    {
        $employee->loadMissing(['position.department', 'department']);

        return [
            'id' => $employee->id,
            'num_employee' => $employee->num_employee,
            'ci' => $employee->ci,
            'full_name' => $this->roster->fullName($employee),
            // The position's department, like the attendance reports; the employee's own as fallback
            'department_name' => $employee->position?->department?->name ?? $employee->department?->name,
        ];
    }

    private function dayData(DayResult $day): array
    {
        return [
            'status' => $day->status,
            'shift_code' => $day->plan['code'] ?? null,
            'scheduled_start' => $day->plan['scheduled_start'] ?? null,
            'scheduled_end' => $day->plan['scheduled_end'] ?? null,
            'check_in' => $this->punchQuery->checkIn($day),
            'check_out' => $this->punchQuery->checkOut($day),
            'worked_minutes' => $day->workedMinutes,
            'needs_review' => $day->needsReview,
        ];
    }

    // Eloquent timestamps are UTC (app timezone); punches are hotel local time, so show audits the same way
    private function local(?CarbonInterface $moment): ?string
    {
        return $moment?->copy()->setTimezone(config('attendance.timezone'))->toDateTimeString();
    }
}
