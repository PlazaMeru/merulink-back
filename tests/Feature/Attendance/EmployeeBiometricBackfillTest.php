<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendancePunch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeBiometricBackfillTest extends TestCase
{
    use BuildsAttendanceData;
    use RefreshDatabase;

    public function test_setting_biometric_id_links_previously_unlinked_punches(): void
    {
        $this->createOrphanPunch('2002', '2026-11-16 08:00:00');
        $this->createOrphanPunch('2002', '2026-11-16 17:00:00');
        $this->createOrphanPunch('3003', '2026-11-16 08:00:00');
        $employee = $this->createEmployee();

        $employee->update(['biometric_id' => '2002']);

        $this->assertSame(2, AttendancePunch::where('employee_id', $employee->id)->count());
        $this->assertNull(AttendancePunch::where('device_user_id', '3003')->value('employee_id'));
    }

    public function test_creating_employee_with_biometric_id_links_unlinked_punches(): void
    {
        $this->createOrphanPunch('2002', '2026-11-16 08:00:00');

        $employee = $this->createEmployee('2002');

        $this->assertSame($employee->id, AttendancePunch::where('device_user_id', '2002')->value('employee_id'));
    }

    public function test_punches_already_linked_to_another_employee_are_not_reassigned(): void
    {
        $owner = $this->createEmployee();
        $linked = $this->createOrphanPunch('2002', '2026-11-16 08:00:00');
        $linked->update(['employee_id' => $owner->id]);

        $this->createEmployee('2002');

        $this->assertSame($owner->id, $linked->fresh()->employee_id);
    }

    private function createOrphanPunch(string $deviceUserId, string $punchedAt): AttendancePunch
    {
        return AttendancePunch::create([
            'biometric_device_id' => $this->device()->id,
            'device_user_id' => $deviceUserId,
            'employee_id' => null,
            'punched_at' => $punchedAt,
            'source' => 'biometric',
        ]);
    }
}
