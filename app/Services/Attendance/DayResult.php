<?php

namespace App\Services\Attendance;

/**
 * Resultado del cálculo de asistencia de un empleado en una fecha (fecha de inicio del turno).
 *
 * Las marcaciones se exponen como arrays ['id', 'punched_at' (Y-m-d H:i:s, hora local), 'verify_method', 'source'].
 */
final class DayResult
{
    public const WORKED = 'worked';

    public const ABSENT = 'absent';

    public const INCOMPLETE = 'incomplete';

    public const REST = 'rest';

    public const VACATION = 'vacation';

    public const PERMISSION = 'permission';

    public const RETIRED = 'retired';

    public const WORKED_UNSCHEDULED = 'worked_unscheduled';

    public const HOLIDAY = 'holiday';

    /**
     * @param  array{scheduled_start: string, scheduled_end: string, code: ?string, schedule_id: ?int}|null  $plan
     * @param  array<int, array>  $punches  Marcaciones asignadas, en orden cronológico
     * @param  array<int, array{0: array, 1: array}>  $pairs  Pares [entrada, salida]
     * @param  array{punch: array, kind: 'in'|'out'}|null  $unpaired  Marcación sin pareja
     */
    public function __construct(
        public readonly string $date,
        public readonly string $status,
        public readonly ?array $plan,
        public readonly array $punches,
        public readonly array $pairs,
        public readonly ?array $unpaired,
        public readonly bool $needsReview,
        public readonly int $workedMinutes,
        public readonly int $lateMinutes,
        public readonly int $dayMinutes,
        public readonly int $nightMinutes,
        public readonly ?string $classification,
        public readonly bool $isHoliday,
        public readonly ?string $holidayTitle,
        public readonly bool $isSunday,
    ) {}

    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'status' => $this->status,
            'plan' => $this->plan,
            'punches' => $this->punches,
            'pairs' => $this->pairs,
            'unpaired' => $this->unpaired,
            'needs_review' => $this->needsReview,
            'worked_minutes' => $this->workedMinutes,
            'late_minutes' => $this->lateMinutes,
            'day_minutes' => $this->dayMinutes,
            'night_minutes' => $this->nightMinutes,
            'classification' => $this->classification,
            'is_holiday' => $this->isHoliday,
            'holiday_title' => $this->holidayTitle,
            'is_sunday' => $this->isSunday,
        ];
    }
}
