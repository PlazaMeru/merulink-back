<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendancePunch;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * Helpers para construir empleados, turnos y marcaciones en las pruebas de asistencia.
 */
trait BuildsAttendanceData
{
    private int $employeeSequence = 0;

    private ?int $departmentId = null;

    private ?int $positionId = null;

    private ?int $planningId = null;

    private ?BiometricDevice $device = null;

    protected function createEmployee(?string $biometricId = null): Employee
    {
        $this->employeeSequence++;
        $this->ensureOrganization();

        return Employee::create([
            'ci' => 'V-'.(10000000 + $this->employeeSequence),
            'num_employee' => 'E-'.str_pad((string) $this->employeeSequence, 4, '0', STR_PAD_LEFT),
            'biometric_id' => $biometricId,
            'first_name' => 'Empleado',
            'last_name' => 'Prueba '.$this->employeeSequence,
            'nationality' => 'V',
            'sex' => 'F',
            'mobile_phone' => '04140000000',
            'department_id' => $this->departmentId,
            'position_id' => $this->positionId,
        ]);
    }

    protected function createSchedule(Employee $employee, string $date, string $checkIn, string $checkOut, string $nightShift = 'day', string $code = 'T1'): Schedule
    {
        $this->ensureOrganization();

        return Schedule::create([
            'date' => $date,
            'employee_id' => $employee->id,
            'letter_shift' => 'A',
            'color' => '#000000',
            'code' => $code,
            'night_shift' => $nightShift,
            'check_in_time' => $checkIn,
            'check_out_time' => $checkOut,
            'schedule_planning_id' => $this->planningId,
        ]);
    }

    protected function createPunch(Employee $employee, string $punchedAt, string $verifyMethod = 'face'): AttendancePunch
    {
        return AttendancePunch::create([
            'biometric_device_id' => $this->device()->id,
            'device_user_id' => (string) ($employee->biometric_id ?? $employee->id),
            'employee_id' => $employee->id,
            'punched_at' => $punchedAt,
            'verify_method' => $verifyMethod,
            'source' => 'biometric',
        ]);
    }

    protected function createEmployeePeriod(Employee $employee, string $hireDate, ?string $retireDate = null): void
    {
        $employee->employeePeriods()->create([
            'hire_date' => $hireDate,
            'retire_date' => $retireDate,
        ]);
    }

    /**
     * Crea un departamento con su cargo; los empleados creados a partir de aquí pertenecen a él.
     */
    protected function useNewDepartment(string $code, string $name): int
    {
        $this->ensureOrganization();

        $this->departmentId = DB::table('departments')->insertGetId([
            'code' => $code,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->positionId = DB::table('positions')->insertGetId([
            'code' => 'POS-'.$code,
            'name' => 'Cargo '.$name,
            'department_id' => $this->departmentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->departmentId;
    }

    protected function device(): BiometricDevice
    {
        return $this->device ??= BiometricDevice::create([
            'name' => 'Entrada personal',
            'model' => 'FacePass 7 Pro',
            'token_hash' => hash('sha256', 'attendance-test-token'),
            'status' => true,
        ]);
    }

    private function ensureOrganization(): void
    {
        if ($this->departmentId !== null) {
            return;
        }

        $this->departmentId = DB::table('departments')->insertGetId([
            'code' => '1',
            'name' => 'Recursos Humanos',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->positionId = DB::table('positions')->insertGetId([
            'code' => 'POS-01',
            'name' => 'Analista',
            'department_id' => $this->departmentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->planningId = DB::table('schedule_plannings')->insertGetId([
            'start' => '2026-01-01',
            'end' => '2026-12-31',
            'month_number' => 1,
            'department_id' => $this->departmentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
