<?php

namespace App\Services\Attendance;

use App\Models\EmployeePeriod;
use App\Models\Schedule;
use App\Models\Vacation;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * Resuelve el plan diario de cada empleado con la misma prioridad que la vista de horarios
 * (EmployeeFilterScheduleResource): RETIRO → AUSENCIA (PER/VAC) → TURNO → LIBRE.
 */
class ScheduleResolver
{
    /**
     * @return array<int, array<string, DayPlan>> [employeeId]['Y-m-d'] => DayPlan
     */
    public function resolveRange(Collection|array $employeeIds, Carbon $start, Carbon $end): array
    {
        $employeeIds = collect($employeeIds)->map(fn ($id) => (int) $id)->unique()->values();
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        if ($employeeIds->isEmpty()) {
            return [];
        }

        // Sin restricción única (employee_id, date): ante filas repetidas gana la de mayor id
        $schedules = Schedule::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (Schedule $row) => $this->dateKey($row->date)));

        $absences = Vacation::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('start', '<=', $endDate)
            ->where('end', '>=', $startDate)
            ->get()
            ->groupBy('employee_id');

        // Todos los periodos: si el empleado no tiene ninguno no se considera retirado (igual que la vista de horarios)
        $periods = EmployeePeriod::query()
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->groupBy('employee_id');

        $plans = [];
        foreach ($employeeIds as $employeeId) {
            foreach (CarbonPeriod::create($startDate, $endDate) as $date) {
                $dateKey = $date->toDateString();
                $plans[$employeeId][$dateKey] = $this->planForDay(
                    $dateKey,
                    $periods->get($employeeId, collect()),
                    $absences->get($employeeId, collect()),
                    $schedules->get($employeeId, collect())->get($dateKey),
                );
            }
        }

        return $plans;
    }

    private function planForDay(string $date, Collection $periods, Collection $absences, ?Schedule $schedule): DayPlan
    {
        if ($periods->isNotEmpty() && ! $this->hasActiveContract($periods, $date)) {
            return new DayPlan($date, DayPlan::RETIRED);
        }

        $absence = $absences->first(
            fn (Vacation $absence) => $this->dateKey($absence->start) <= $date && $this->dateKey($absence->end) >= $date
        );
        if ($absence) {
            return new DayPlan($date, $absence->type === 'medical_leave' ? DayPlan::PERMISSION : DayPlan::VACATION);
        }

        if ($schedule && $schedule->check_in_time && $schedule->check_out_time) {
            return $this->shiftPlan($date, $schedule);
        }

        return new DayPlan($date, DayPlan::REST);
    }

    private function hasActiveContract(Collection $periods, string $date): bool
    {
        return $periods->contains(function (EmployeePeriod $period) use ($date) {
            // Fecha efectiva de baja: retire_date o scheduled_deactivate_date
            $deactivation = $period->retire_date ?? $period->scheduled_deactivate_date;

            return $this->dateKey($period->hire_date) <= $date
                && ($deactivation === null || $date <= $this->dateKey($deactivation));
        });
    }

    /**
     * Usa los datos copiados en schedules (no shifts). Si la salida no es posterior a la entrada,
     * el turno termina al día siguiente.
     */
    private function shiftPlan(string $date, Schedule $schedule): DayPlan
    {
        $scheduledStart = Carbon::parse("{$date} {$schedule->check_in_time}");
        $scheduledEnd = Carbon::parse("{$date} {$schedule->check_out_time}");

        if ($scheduledEnd->lessThanOrEqualTo($scheduledStart)) {
            $scheduledEnd->addDay();
        }

        return new DayPlan($date, DayPlan::SHIFT, $scheduledStart, $scheduledEnd, $schedule->id, $schedule->code);
    }

    private function dateKey(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }
}
