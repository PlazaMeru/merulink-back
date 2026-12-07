<?php

namespace App\Services\Attendance;

use App\Models\AttendancePunch;
use App\Models\AttendancePunchAudit;
use App\Models\Employee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual punch changes (Modificar). Punches are never deleted or updated in place:
 * a correction voids the original and creates a manual replacement, and every change
 * leaves an audit record with who made it, when and why.
 */
class PunchCorrectionService
{
    public function createManual(Employee $employee, Carbon $punchedAt, string $reason, User $user): AttendancePunch
    {
        return DB::transaction(function () use ($employee, $punchedAt, $reason, $user) {
            $punch = $this->newManualPunch($employee, $punchedAt, $user);

            $this->audit($punch, AttendancePunchAudit::CREATED, $user, $reason, null, $this->snapshot($punch));

            return $punch;
        });
    }

    /**
     * Voids the original punch and returns its manual replacement.
     */
    public function correct(AttendancePunch $punch, Carbon $newPunchedAt, string $reason, User $user): AttendancePunch
    {
        return DB::transaction(function () use ($punch, $newPunchedAt, $reason, $user) {
            $original = $this->lockActive($punch);

            if ($original->employee === null) {
                throw ValidationException::withMessages([
                    'punch' => 'El marcaje no está vinculado a un empleado y no se puede corregir.',
                ]);
            }

            $this->markVoided($original, $reason, $user);

            $replacement = $this->newManualPunch($original->employee, $newPunchedAt, $user, $original->id);

            $this->audit(
                $original,
                AttendancePunchAudit::CORRECTED,
                $user,
                $reason,
                $this->snapshot($original),
                $this->snapshot($replacement) + ['punch_id' => $replacement->id],
            );

            return $replacement;
        });
    }

    public function void(AttendancePunch $punch, string $reason, User $user): AttendancePunch
    {
        return DB::transaction(function () use ($punch, $reason, $user) {
            $voided = $this->lockActive($punch);

            $this->markVoided($voided, $reason, $user);
            $this->audit($voided, AttendancePunchAudit::VOIDED, $user, $reason, $this->snapshot($voided), null);

            return $voided;
        });
    }

    /**
     * Reloads the punch under a row lock so two concurrent changes cannot both void it.
     */
    private function lockActive(AttendancePunch $punch): AttendancePunch
    {
        $locked = AttendancePunch::query()->lockForUpdate()->findOrFail($punch->id);

        if ($locked->isVoided()) {
            throw ValidationException::withMessages([
                'punch' => 'El marcaje ya fue anulado y no se puede modificar.',
            ]);
        }

        return $locked;
    }

    private function newManualPunch(Employee $employee, Carbon $punchedAt, User $user, ?int $replacesPunchId = null): AttendancePunch
    {
        return AttendancePunch::create([
            'biometric_device_id' => null,
            'device_user_id' => blank($employee->biometric_id) ? null : (string) $employee->biometric_id,
            'employee_id' => $employee->id,
            'punched_at' => $punchedAt->toDateTimeString(),
            'verify_method' => null,
            'source' => AttendancePunch::SOURCE_MANUAL,
            'replaces_punch_id' => $replacesPunchId,
            'created_by' => $user->id,
        ]);
    }

    private function markVoided(AttendancePunch $punch, string $reason, User $user): void
    {
        $punch->update([
            'voided_at' => now(),
            'voided_by' => $user->id,
            'void_reason' => $reason,
        ]);
    }

    private function audit(AttendancePunch $punch, string $action, User $user, string $reason, ?array $before, ?array $after): void
    {
        AttendancePunchAudit::create([
            'attendance_punch_id' => $punch->id,
            'action' => $action,
            'user_id' => $user->id,
            'reason' => $reason,
            'before' => $before,
            'after' => $after,
        ]);
    }

    /**
     * @return array{punched_at: string}
     */
    private function snapshot(AttendancePunch $punch): array
    {
        return ['punched_at' => $punch->punched_at->toDateTimeString()];
    }
}
