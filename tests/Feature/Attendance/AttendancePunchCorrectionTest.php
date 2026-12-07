<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendancePunch;
use App\Models\AttendancePunchAudit;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\GoogleCalendarService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Manual punch corrections (Modificar). Reference "now": 2026-11-21 12:00.
 */
class AttendancePunchCorrectionTest extends TestCase
{
    use BuildsAttendanceData;
    use RefreshDatabase;

    private const MANUAL = '/api/attendance/punches/manual';

    private const QUERY = '/api/attendance/punches';

    private const DEVICE_TOKEN = 'attendance-test-token';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-21 12:00:00'));

        // No internet access: Google Calendar returns no rotating holidays
        $this->mock(GoogleCalendarService::class, fn ($mock) => $mock->shouldReceive('fetchHolidays')->andReturn([]));
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $employee = $this->createEmployee();
        $punch = $this->createPunch($employee, '2026-11-20 08:00:00');

        $this->getJson($this->dayUrl($employee, '2026-11-20'))->assertUnauthorized();
        $this->postJson(self::MANUAL, [])->assertUnauthorized();
        $this->patchJson("/api/attendance/punches/{$punch->id}", [])->assertUnauthorized();
        $this->postJson("/api/attendance/punches/{$punch->id}/void", [])->assertUnauthorized();
    }

    public function test_each_endpoint_requires_its_permission(): void
    {
        $employee = $this->createEmployee();
        $punch = $this->createPunch($employee, '2026-11-20 08:00:00');

        // view-attendances alone is not enough for any of them
        $this->actingAsUserWith(['view-attendances']);

        $this->getJson($this->dayUrl($employee, '2026-11-20'))->assertForbidden();
        $this->postJson(self::MANUAL, [
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 17:00:00',
            'reason' => 'Olvidó marcar la salida',
        ])->assertForbidden();
        $this->patchJson("/api/attendance/punches/{$punch->id}", [
            'punched_at' => '2026-11-20 08:05:00',
            'reason' => 'Hora corregida',
        ])->assertForbidden();
        $this->postJson("/api/attendance/punches/{$punch->id}/void", ['reason' => 'Marcaje duplicado'])->assertForbidden();

        $this->assertDatabaseCount('attendance_punches', 1);
        $this->assertDatabaseCount('attendance_punch_audits', 0);
    }

    public function test_create_permission_does_not_allow_edit_and_vice_versa(): void
    {
        $employee = $this->createEmployee();
        $punch = $this->createPunch($employee, '2026-11-20 08:00:00');

        $this->actingAsUserWith(['edit-attendances']);
        $this->postJson(self::MANUAL, [
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 17:00:00',
            'reason' => 'Olvidó marcar la salida',
        ])->assertForbidden();

        $this->actingAsUserWith(['create-attendances'], 'otro');
        $this->postJson("/api/attendance/punches/{$punch->id}/void", ['reason' => 'Marcaje duplicado'])->assertForbidden();
    }

    public function test_manual_punch_is_validated(): void
    {
        $employee = $this->createEmployee();
        $this->actingAsUserWith(['create-attendances']);

        $this->postJson(self::MANUAL, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['employee_id', 'punched_at', 'reason']);

        $this->postJson(self::MANUAL, [
            'employee_id' => 9999,
            'punched_at' => '20/11/2026 17:00',
            'reason' => 'abc',
        ])->assertUnprocessable()->assertJsonValidationErrors(['employee_id', 'punched_at', 'reason']);

        $this->postJson(self::MANUAL, [
            'employee_id' => $employee->id,
            // Now is 12:00 UTC = 08:00 in Caracas; punches are local time, so 10:00 is still in the future
            'punched_at' => '2026-11-21 10:00:00',
            'reason' => 'Marcaje en el futuro',
        ])->assertUnprocessable()->assertJsonValidationErrors('punched_at');

        $this->postJson(self::MANUAL, [
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 17:00:00',
            'reason' => str_repeat('a', 256),
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->assertDatabaseCount('attendance_punches', 0);
    }

    public function test_correction_and_void_are_validated(): void
    {
        $employee = $this->createEmployee();
        $punch = $this->createPunch($employee, '2026-11-20 08:00:00');
        $this->actingAsUserWith(['edit-attendances']);

        $this->patchJson("/api/attendance/punches/{$punch->id}", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['punched_at', 'reason']);
        $this->patchJson("/api/attendance/punches/{$punch->id}", [
            'punched_at' => '2026-11-22 08:00:00',
            'reason' => 'Hora corregida',
        ])->assertUnprocessable()->assertJsonValidationErrors('punched_at');
        $this->postJson("/api/attendance/punches/{$punch->id}/void", ['reason' => 'no'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertNull($punch->fresh()->voided_at);
    }

    public function test_correction_rejects_a_future_time_in_hotel_local_time(): void
    {
        $employee = $this->createEmployee();
        $punch = $this->createPunch($employee, '2026-11-21 06:00:00');
        $this->actingAsUserWith(['edit-attendances']);

        // Now is 12:00 UTC = 08:00 in Caracas; punches are local time, so 10:00 is still in the future
        $this->patchJson("/api/attendance/punches/{$punch->id}", [
            'punched_at' => '2026-11-21 10:00:00',
            'reason' => 'Hora corregida',
        ])->assertUnprocessable()->assertJsonValidationErrors('punched_at');

        $this->assertNull($punch->fresh()->voided_at);

        $this->patchJson("/api/attendance/punches/{$punch->id}", [
            'punched_at' => '2026-11-21 07:30:00',
            'reason' => 'Hora corregida',
        ])->assertOk()->assertJsonPath('data.punched_at', '2026-11-21 07:30:00');
    }

    public function test_manual_punch_completes_an_incomplete_day(): void
    {
        $employee = $this->createEmployee('1001');
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-20 08:00:00');
        $user = $this->actingAsUserWith(['create-attendances', 'edit-attendances']);

        $this->assertSame('incomplete', $this->engineDay($employee, '2026-11-20')['status']);

        $response = $this->postJson(self::MANUAL, [
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 17:00:00',
            'reason' => 'Olvidó marcar la salida',
        ])->assertCreated()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'created_manual_punch')
            ->assertJsonPath('data.punched_at', '2026-11-20 17:00:00')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.verify_method', null)
            ->assertJsonPath('data.voided', false)
            ->assertJsonPath('data.created_by_name', 'rrhh');

        $punch = AttendancePunch::findOrFail($response->json('data.id'));
        $this->assertNull($punch->biometric_device_id);
        $this->assertSame('1001', $punch->device_user_id);
        $this->assertSame($employee->id, $punch->employee_id);
        $this->assertSame($user->id, $punch->created_by);
        $this->assertDatabaseHas('attendance_punch_audits', [
            'attendance_punch_id' => $punch->id,
            'action' => 'created',
            'user_id' => $user->id,
            'reason' => 'Olvidó marcar la salida',
        ]);

        $this->getJson($this->dayUrl($employee, '2026-11-20'))
            ->assertOk()
            ->assertJsonPath('code', 'listed_employee_day_punches')
            ->assertJsonPath('data.employee.id', $employee->id)
            ->assertJsonPath('data.employee.department_name', 'Recursos Humanos')
            ->assertJsonPath('data.date', '2026-11-20')
            ->assertJsonPath('data.day.status', 'worked')
            ->assertJsonPath('data.day.shift_code', 'D1')
            ->assertJsonPath('data.day.check_in', '2026-11-20 08:00:00')
            ->assertJsonPath('data.day.check_out', '2026-11-20 17:00:00')
            ->assertJsonPath('data.day.needs_review', false)
            ->assertJsonCount(2, 'data.punches')
            ->assertJsonPath('data.punches.0.source', 'biometric')
            ->assertJsonPath('data.punches.1.id', $punch->id)
            ->assertJsonPath('data.punches.1.source', 'manual')
            ->assertJsonPath('data.history.0.action', 'created')
            ->assertJsonPath('data.history.0.user_name', 'rrhh');
    }

    public function test_manual_punch_for_employee_without_biometric_id_has_no_device_user(): void
    {
        $employee = $this->createEmployee();
        $this->actingAsUserWith(['create-attendances']);

        $id = $this->postJson(self::MANUAL, [
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 08:00:00',
            'reason' => 'Equipo fuera de servicio',
        ])->assertCreated()->json('data.id');

        $this->assertNull(AttendancePunch::findOrFail($id)->device_user_id);
    }

    public function test_correction_keeps_the_original_and_the_engine_uses_only_the_replacement(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-20 08:00:00');
        // Wrong exit: 15:00 instead of 17:00
        $original = $this->createPunch($employee, '2026-11-20 15:00:00');
        $user = $this->actingAsUserWith(['edit-attendances']);

        $response = $this->patchJson("/api/attendance/punches/{$original->id}", [
            'punched_at' => '2026-11-20 17:00:00',
            'reason' => 'Salida registrada con la hora errada',
        ])->assertOk()
            ->assertJsonPath('code', 'corrected_punch')
            ->assertJsonPath('data.punched_at', '2026-11-20 17:00:00')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.replaces_punch_id', $original->id)
            ->assertJsonPath('data.voided', false);

        $replacementId = $response->json('data.id');
        $this->assertNotSame($original->id, $replacementId);

        // The original is still stored, untouched except for the void mark
        $original->refresh();
        $this->assertSame('2026-11-20 15:00:00', $original->punched_at->toDateTimeString());
        $this->assertSame('biometric', $original->source);
        $this->assertNotNull($original->voided_at);
        $this->assertSame($user->id, $original->voided_by);
        $this->assertSame('Salida registrada con la hora errada', $original->void_reason);

        $this->assertDatabaseHas('attendance_punch_audits', [
            'attendance_punch_id' => $original->id,
            'action' => 'corrected',
            'user_id' => $user->id,
        ]);
        $audit = AttendancePunchAudit::where('action', 'corrected')->firstOrFail();
        $this->assertSame('2026-11-20 15:00:00', $audit->before['punched_at']);
        $this->assertSame('2026-11-20 17:00:00', $audit->after['punched_at']);
        $this->assertSame($replacementId, $audit->after['punch_id']);

        $day = $this->engineDay($employee, '2026-11-20');
        $this->assertSame(['2026-11-20 08:00:00', '2026-11-20 17:00:00'], array_column($day['punches'], 'punched_at'));
        $this->assertSame(540, $day['worked_minutes']);

        $this->getJson($this->dayUrl($employee, '2026-11-20'))
            ->assertOk()
            ->assertJsonCount(3, 'data.punches')
            ->assertJsonPath('data.punches.1.id', $original->id)
            ->assertJsonPath('data.punches.1.voided', true)
            ->assertJsonPath('data.punches.1.void_reason', 'Salida registrada con la hora errada')
            ->assertJsonPath('data.punches.1.voided_by_name', 'rrhh')
            ->assertJsonPath('data.punches.2.id', $replacementId)
            ->assertJsonPath('data.punches.2.replaces_punch_id', $original->id)
            ->assertJsonPath('data.history.0.action', 'corrected')
            ->assertJsonPath('data.history.0.punch_id', $original->id)
            ->assertJsonPath('data.history.0.before.punched_at', '2026-11-20 15:00:00')
            ->assertJsonPath('data.history.0.after.punched_at', '2026-11-20 17:00:00');
    }

    public function test_replaced_punch_from_another_date_is_listed_with_its_replacement(): void
    {
        $employee = $this->createEmployee();
        // Punch logged with the wrong date
        $original = $this->createPunch($employee, '2026-11-19 17:00:00');
        $this->actingAsUserWith(['edit-attendances']);

        $replacementId = $this->patchJson("/api/attendance/punches/{$original->id}", [
            'punched_at' => '2026-11-20 17:00:00',
            'reason' => 'Fecha del equipo errada',
        ])->assertOk()->json('data.id');

        $this->getJson($this->dayUrl($employee, '2026-11-20'))
            ->assertOk()
            ->assertJsonCount(2, 'data.punches')
            ->assertJsonPath('data.punches.0.id', $original->id)
            ->assertJsonPath('data.punches.1.id', $replacementId);
    }

    public function test_void_excludes_the_punch_from_engine_and_query(): void
    {
        $employee = $this->createEmployee();
        $this->createSchedule($employee, '2026-11-20', '08:00:00', '17:00:00', 'day', 'D1');
        $this->createPunch($employee, '2026-11-20 08:00:00');
        $duplicate = $this->createPunch($employee, '2026-11-20 08:01:00');
        $this->createPunch($employee, '2026-11-20 17:00:00');
        $user = $this->actingAsUserWith(['edit-attendances', 'view-attendances']);

        $this->assertSame('incomplete', $this->engineDay($employee, '2026-11-20')['status']);

        $this->postJson("/api/attendance/punches/{$duplicate->id}/void", ['reason' => 'Marcaje duplicado'])
            ->assertOk()
            ->assertJsonPath('code', 'voided_punch')
            ->assertJsonPath('data.id', $duplicate->id)
            ->assertJsonPath('data.voided', true)
            ->assertJsonPath('data.void_reason', 'Marcaje duplicado')
            ->assertJsonPath('data.voided_by_name', 'rrhh');

        $this->assertDatabaseHas('attendance_punches', ['id' => $duplicate->id, 'voided_by' => $user->id]);
        $audit = AttendancePunchAudit::where('action', 'voided')->firstOrFail();
        $this->assertSame('2026-11-20 08:01:00', $audit->before['punched_at']);
        $this->assertNull($audit->after);

        $this->assertSame('worked', $this->engineDay($employee, '2026-11-20')['status']);

        $this->getJson(self::QUERY.'?start=2026-11-20&end=2026-11-20')
            ->assertOk()
            ->assertJsonCount(2, 'data.departments.0.employees.0.days.0.punches')
            ->assertJsonPath('data.departments.0.employees.0.days.0.status', 'worked');

        // Still listed in Modificar, marked as voided
        $this->getJson($this->dayUrl($employee, '2026-11-20'))
            ->assertOk()
            ->assertJsonCount(3, 'data.punches')
            ->assertJsonPath('data.punches.1.voided', true)
            ->assertJsonPath('data.day.status', 'worked');
    }

    public function test_correcting_or_voiding_a_voided_punch_is_rejected(): void
    {
        $employee = $this->createEmployee();
        $punch = $this->createPunch($employee, '2026-11-20 08:00:00');
        $this->actingAsUserWith(['edit-attendances']);

        $this->postJson("/api/attendance/punches/{$punch->id}/void", ['reason' => 'Marcaje duplicado'])->assertOk();

        $this->postJson("/api/attendance/punches/{$punch->id}/void", ['reason' => 'Marcaje duplicado'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('punch');
        $this->patchJson("/api/attendance/punches/{$punch->id}", [
            'punched_at' => '2026-11-20 08:05:00',
            'reason' => 'Hora corregida',
        ])->assertUnprocessable()->assertJsonValidationErrors('punch');

        $this->assertDatabaseCount('attendance_punches', 1);
        $this->assertDatabaseCount('attendance_punch_audits', 1);
    }

    public function test_unlinked_punch_cannot_be_corrected(): void
    {
        $punch = AttendancePunch::create([
            'biometric_device_id' => $this->device()->id,
            'device_user_id' => '777',
            'punched_at' => '2026-11-20 08:00:00',
            'source' => 'biometric',
        ]);
        $this->actingAsUserWith(['edit-attendances']);

        $this->patchJson("/api/attendance/punches/{$punch->id}", [
            'punched_at' => '2026-11-20 08:05:00',
            'reason' => 'Hora corregida',
        ])->assertUnprocessable()->assertJsonValidationErrors('punch');

        $this->assertNull($punch->fresh()->voided_at);
    }

    public function test_history_is_newest_first_with_user_names(): void
    {
        $employee = $this->createEmployee();
        $this->actingAsUserWith(['create-attendances', 'edit-attendances'], 'ana');

        $first = $this->postJson(self::MANUAL, [
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 08:00:00',
            'reason' => 'Equipo fuera de servicio',
        ])->assertCreated()->json('data.id');

        $this->travel(5)->minutes();
        $this->actingAsUserWith(['edit-attendances'], 'luis');
        $this->patchJson("/api/attendance/punches/{$first}", [
            'punched_at' => '2026-11-20 08:10:00',
            'reason' => 'Hora indicada por el supervisor',
        ])->assertOk();

        $this->getJson($this->dayUrl($employee, '2026-11-20'))
            ->assertOk()
            ->assertJsonCount(2, 'data.history')
            ->assertJsonPath('data.history.0.action', 'corrected')
            ->assertJsonPath('data.history.0.user_name', 'luis')
            ->assertJsonPath('data.history.0.reason', 'Hora indicada por el supervisor')
            ->assertJsonPath('data.history.1.action', 'created')
            ->assertJsonPath('data.history.1.user_name', 'ana')
            ->assertJsonPath('data.history.1.punch_id', $first)
            ->assertJsonPath('data.history.1.before', null)
            ->assertJsonPath('data.history.1.after.punched_at', '2026-11-20 08:00:00')
            // Audit timestamps are stored in UTC (app timezone) but shown in hotel local time
            ->assertJsonPath('data.history.0.created_at', '2026-11-21 08:05:00')
            ->assertJsonPath('data.history.1.created_at', '2026-11-21 08:00:00')
            ->assertJsonPath('data.punches.0.voided_at', '2026-11-21 08:05:00');
    }

    public function test_day_endpoint_validates_date_and_employee(): void
    {
        $employee = $this->createEmployee();
        $this->actingAsUserWith(['edit-attendances']);

        $this->getJson("/api/attendance/employees/{$employee->id}/punches")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
        $this->getJson("/api/attendance/employees/{$employee->id}/punches?date=20/11/2026")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
        $this->getJson('/api/attendance/employees/9999/punches?date=2026-11-20')->assertNotFound();
    }

    public function test_reingesting_a_voided_biometric_punch_does_not_revive_it(): void
    {
        $employee = $this->createEmployee('1001');
        $punch = $this->createPunch($employee, '2026-11-20 08:01:00');
        $this->actingAsUserWith(['edit-attendances']);
        $this->postJson("/api/attendance/punches/{$punch->id}/void", ['reason' => 'Marcaje duplicado'])->assertOk();

        $this->postJson('/api/integrations/biometric/v1/punches', [
            'punches' => [['device_user_id' => '1001', 'punched_at' => '2026-11-20 08:01:00', 'verify_method' => 'face']],
        ], ['Authorization' => 'Bearer '.self::DEVICE_TOKEN])
            ->assertOk()
            ->assertJsonPath('data.inserted', 0)
            ->assertJsonPath('data.duplicates', 1);

        $this->assertDatabaseCount('attendance_punches', 1);
        $this->assertNotNull($punch->fresh()->voided_at);
        $this->assertSame([], $this->engineDay($employee, '2026-11-20')['punches']);
    }

    private function dayUrl(Employee $employee, string $date): string
    {
        return "/api/attendance/employees/{$employee->id}/punches?date={$date}";
    }

    /**
     * @return array{status: string, punches: array, worked_minutes: int}
     */
    private function engineDay(Employee $employee, string $date): array
    {
        $day = app(AttendanceCalculator::class)
            ->calculateRange([$employee->id], Carbon::parse($date), Carbon::parse($date))[$employee->id][$date];

        return ['status' => $day->status, 'punches' => $day->punches, 'worked_minutes' => $day->workedMinutes];
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function actingAsUserWith(array $permissions, string $username = 'rrhh'): User
    {
        $user = User::create([
            'username' => $username,
            'password' => Hash::make('secret-password'),
        ]);

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        $user->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Sanctum::actingAs($user);

        return $user;
    }
}
