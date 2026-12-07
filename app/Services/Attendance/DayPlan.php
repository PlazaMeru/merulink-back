<?php

namespace App\Services\Attendance;

use Carbon\Carbon;

/**
 * Lo que estaba previsto para un empleado en una fecha (turno, descanso, ausencia o retiro).
 */
final class DayPlan
{
    public const SHIFT = 'shift';

    public const REST = 'rest';

    public const VACATION = 'vacation';

    public const PERMISSION = 'permission';

    public const RETIRED = 'retired';

    public function __construct(
        public readonly string $date,
        public readonly string $status,
        public readonly ?Carbon $scheduledStart = null,
        public readonly ?Carbon $scheduledEnd = null,
        public readonly ?int $scheduleId = null,
        public readonly ?string $code = null,
    ) {}

    public function isShift(): bool
    {
        return $this->status === self::SHIFT;
    }
}
