<?php

namespace App\Services\Attendance;

use App\Models\AttendancePunch;
use App\Services\HolidayService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Cruza las marcaciones con el plan diario de cada empleado: asigna marcaciones a turnos,
 * las empareja (entrada/salida), calcula minutos trabajados, retardo y clasificación de la jornada.
 *
 * Todas las fechas son hora local del hotel (punched_at se guarda sin zona horaria).
 */
class AttendanceCalculator
{
    public function __construct(
        private readonly ScheduleResolver $scheduleResolver,
        private readonly HolidayService $holidayService,
    ) {}

    /**
     * @param  array<int>  $employeeIds
     * @return array<int, array<string, DayResult>> [employeeId]['Y-m-d'] => DayResult
     */
    public function calculateRange(array $employeeIds, Carbon $start, Carbon $end): array
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->startOfDay();

        // Se resuelve también el día anterior para que un turno nocturno que empezó antes del rango
        // reclame su salida y no aparezca como trabajo no programado, y el día siguiente para que la
        // ventana del último turno se corte con el turno que le sigue (el resultado no depende del fin del rango)
        $plans = $this->scheduleResolver->resolveRange($employeeIds, $start->copy()->subDay(), $end->copy()->addDay());
        $holidays = $this->holidayService->getHolidaysInRange($start, $end);
        $punches = $this->loadPunches(array_keys($plans), $start, $end);

        $results = [];
        foreach ($plans as $employeeId => $employeePlans) {
            $assigned = $this->assignPunches($employeePlans, $punches->get($employeeId, collect()));

            foreach ($employeePlans as $date => $plan) {
                if ($date < $start->toDateString() || $date > $end->toDateString()) {
                    continue;
                }

                $results[$employeeId][$date] = $this->buildDay($plan, $assigned[$date] ?? [], $holidays[$date] ?? null);
            }
        }

        return $results;
    }

    /**
     * Una sola consulta: desde el día anterior al rango hasta dos días después (turnos que cruzan la medianoche).
     * Voided punches (manually corrected or discarded) are ignored.
     */
    private function loadPunches(array $employeeIds, Carbon $start, Carbon $end): Collection
    {
        return AttendancePunch::query()
            ->active()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('punched_at', [
                $start->copy()->subDay()->toDateTimeString(),
                $end->copy()->addDays(2)->endOfDay()->toDateTimeString(),
            ])
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');
    }

    /**
     * Primero cada turno (en orden cronológico) reclama las marcaciones dentro de su ventana; una marcación
     * reclamada no se reutiliza. Las restantes quedan en el día calendario en que ocurrieron.
     *
     * @param  array<string, DayPlan>  $plans
     * @return array<string, array<int, AttendancePunch>>
     */
    private function assignPunches(array $plans, Collection $punches): array
    {
        $before = (int) config('attendance.shift_window.before_minutes');
        $after = (int) config('attendance.shift_window.after_minutes');
        $shifts = array_values(array_filter($plans, fn (DayPlan $plan) => $plan->isShift()));
        $claimed = [];
        $assigned = [];

        foreach ($shifts as $index => $shift) {
            $windowStart = $shift->scheduledStart->copy()->subMinutes($before);
            $windowEnd = $shift->scheduledEnd->copy()->addMinutes($after);

            // Entre turnos consecutivos la ventana se corta en el punto medio, para que la salida de un turno
            // nocturno no se confunda con la entrada del turno siguiente
            $previous = $shifts[$index - 1] ?? null;
            if ($previous) {
                $windowStart = $windowStart->max($this->midpoint($previous->scheduledEnd, $shift->scheduledStart));
            }
            $next = $shifts[$index + 1] ?? null;
            if ($next) {
                $windowEnd = $windowEnd->min($this->midpoint($shift->scheduledEnd, $next->scheduledStart));
            }

            foreach ($punches as $punch) {
                if (! isset($claimed[$punch->id]) && $punch->punched_at->between($windowStart, $windowEnd)) {
                    $claimed[$punch->id] = true;
                    $assigned[$shift->date][] = $punch;
                }
            }
        }

        foreach ($punches as $punch) {
            if (! isset($claimed[$punch->id])) {
                $assigned[$punch->punched_at->toDateString()][] = $punch;
            }
        }

        return $assigned;
    }

    /**
     * @param  array<int, AttendancePunch>  $punches
     * @param  array{title: string}|null  $holiday
     */
    private function buildDay(DayPlan $plan, array $punches, ?array $holiday): DayResult
    {
        $isAbsence = ! $plan->isShift() && $plan->status !== DayPlan::REST;

        // En vacaciones, permiso o retiro el estado lo decide el plan; las marcaciones solo se muestran para revisión
        [$pairs, $unpaired] = $isAbsence ? [[], null] : $this->pair($plan, $punches);
        [$workedSeconds, $nightSeconds] = $this->workedAndNightSeconds($pairs);
        $workedMinutes = intdiv($workedSeconds, 60);
        $nightMinutes = intdiv($nightSeconds, 60);
        $dayMinutes = $workedMinutes - $nightMinutes;

        [$status, $needsReview] = $this->status($plan, $punches, $unpaired, $workedMinutes, $holiday !== null);

        return new DayResult(
            date: $plan->date,
            status: $status,
            plan: $plan->isShift() ? [
                'scheduled_start' => $plan->scheduledStart->toDateTimeString(),
                'scheduled_end' => $plan->scheduledEnd->toDateTimeString(),
                'code' => $plan->code,
                'schedule_id' => $plan->scheduleId,
            ] : null,
            punches: array_map(fn (AttendancePunch $punch) => $this->punchData($punch), $punches),
            pairs: array_map(fn (array $pair) => array_map(fn ($punch) => $this->punchData($punch), $pair), $pairs),
            unpaired: $unpaired ? ['punch' => $this->punchData($unpaired['punch']), 'kind' => $unpaired['kind']] : null,
            needsReview: $needsReview,
            workedMinutes: $workedMinutes,
            lateMinutes: $this->lateMinutes($plan, $pairs, $unpaired),
            dayMinutes: $dayMinutes,
            nightMinutes: $nightMinutes,
            classification: $pairs === [] ? null : $this->classify($dayMinutes, $nightMinutes),
            isHoliday: $holiday !== null,
            holidayTitle: $holiday['title'] ?? null,
            isSunday: Carbon::parse($plan->date)->isSunday(),
        );
    }

    /**
     * Empareja en orden: 1ª entrada, 2ª salida, 3ª entrada... Con cantidad impar la última queda sin pareja.
     * Una única marcación en un turno se clasifica como entrada o salida según el límite programado más cercano.
     *
     * @return array{0: array<int, array{0: AttendancePunch, 1: AttendancePunch}>, 1: array{punch: AttendancePunch, kind: string}|null}
     */
    private function pair(DayPlan $plan, array $punches): array
    {
        if (count($punches) === 1 && $plan->isShift()) {
            $punch = $punches[0];
            $toStart = abs($punch->punched_at->getTimestamp() - $plan->scheduledStart->getTimestamp());
            $toEnd = abs($punch->punched_at->getTimestamp() - $plan->scheduledEnd->getTimestamp());

            return [[], ['punch' => $punch, 'kind' => $toStart <= $toEnd ? 'in' : 'out']];
        }

        $pairs = [];
        $unpaired = null;
        foreach (array_chunk($punches, 2) as $chunk) {
            if (count($chunk) === 2) {
                $pairs[] = $chunk;
            } else {
                $unpaired = ['punch' => $chunk[0], 'kind' => 'in'];
            }
        }

        return [$pairs, $unpaired];
    }

    /**
     * @return array{0: string, 1: bool} [estado, requiere revisión]
     */
    private function status(DayPlan $plan, array $punches, ?array $unpaired, int $workedMinutes, bool $isHoliday): array
    {
        if ($plan->status === DayPlan::REST) {
            return $punches === [] ? [DayResult::REST, false] : [DayResult::WORKED_UNSCHEDULED, true];
        }

        if (! $plan->isShift()) {
            return [$plan->status, $punches !== []];
        }

        if ($punches === []) {
            return [$isHoliday ? DayResult::HOLIDAY : DayResult::ABSENT, false];
        }

        if ($unpaired !== null || $workedMinutes < (int) config('attendance.min_worked_minutes_for_day')) {
            return [DayResult::INCOMPLETE, true];
        }

        return [DayResult::WORKED, false];
    }

    /**
     * Retardo de la primera entrada respecto al inicio programado; dentro de la tolerancia es 0,
     * fuera de ella se cuenta completo.
     */
    private function lateMinutes(DayPlan $plan, array $pairs, ?array $unpaired): int
    {
        if (! $plan->isShift()) {
            return 0;
        }

        $firstIn = $pairs[0][0] ?? ($unpaired && $unpaired['kind'] === 'in' ? $unpaired['punch'] : null);
        if ($firstIn === null) {
            return 0;
        }

        $late = intdiv($firstIn->punched_at->getTimestamp() - $plan->scheduledStart->getTimestamp(), 60);

        return $late > (int) config('attendance.late_tolerance_minutes') ? $late : 0;
    }

    /**
     * @return array{0: int, 1: int} [segundos trabajados, segundos dentro de la franja nocturna]
     */
    private function workedAndNightSeconds(array $pairs): array
    {
        $worked = 0;
        $night = 0;
        foreach ($pairs as [$in, $out]) {
            $from = $in->punched_at->getTimestamp();
            $to = $out->punched_at->getTimestamp();
            $worked += max(0, $to - $from);
            $night += $this->nightOverlapSeconds($in->punched_at, $to);
        }

        return [$worked, $night];
    }

    /**
     * Segundos del intervalo que caen en la franja nocturna, revisando cada franja diaria que pueda tocarlo
     * (la franja puede cruzar la medianoche y el intervalo también).
     */
    private function nightOverlapSeconds(Carbon $from, int $to): int
    {
        [$bandStartHour, $bandStartMinute] = array_map('intval', explode(':', config('attendance.night_band.start')));
        [$bandEndHour, $bandEndMinute] = array_map('intval', explode(':', config('attendance.night_band.end')));
        $wrapsMidnight = $bandEndHour * 60 + $bandEndMinute <= $bandStartHour * 60 + $bandStartMinute;

        $overlap = 0;
        $fromTimestamp = $from->getTimestamp();
        for ($day = $from->copy()->startOfDay()->subDay(); $day->getTimestamp() < $to; $day->addDay()) {
            $bandStart = $day->copy()->setTime($bandStartHour, $bandStartMinute);
            $bandEnd = $day->copy()->setTime($bandEndHour, $bandEndMinute);
            if ($wrapsMidnight) {
                $bandEnd->addDay();
            }

            $overlap += max(0, min($to, $bandEnd->getTimestamp()) - max($fromTimestamp, $bandStart->getTimestamp()));
        }

        return $overlap;
    }

    /**
     * Diurna sin minutos nocturnos, nocturna sin minutos diurnos; si es mixta pasa a nocturna
     * cuando los minutos nocturnos superan el umbral (art. 173 LOTTT).
     */
    private function classify(int $dayMinutes, int $nightMinutes): string
    {
        if ($nightMinutes === 0) {
            return 'diurna';
        }

        if ($dayMinutes === 0 || $nightMinutes > (int) config('attendance.mixed_night_threshold_minutes')) {
            return 'nocturna';
        }

        return 'mixta';
    }

    private function midpoint(Carbon $from, Carbon $to): Carbon
    {
        return $from->copy()->addSeconds(intdiv($to->getTimestamp() - $from->getTimestamp(), 2));
    }

    private function punchData(AttendancePunch $punch): array
    {
        return [
            'id' => $punch->id,
            'punched_at' => $punch->punched_at->toDateTimeString(),
            'verify_method' => $punch->verify_method,
            'source' => $punch->source,
        ];
    }
}
