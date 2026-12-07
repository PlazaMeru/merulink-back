<?php

namespace Tests\Feature;

use App\Models\BiometricDevice;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendancePunchIngestTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/integrations/biometric/v1/punches';

    private const TOKEN = 'test-device-token-0123456789-abcdefghijklmnopqrstuv';

    private BiometricDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = $this->createDevice(self::TOKEN);
    }

    public function test_valid_token_stores_punches_and_links_employee_by_biometric_id(): void
    {
        $employee = $this->createEmployee('1001');

        $response = $this->postPunches([
            ['device_user_id' => '1001', 'punched_at' => '2026-11-20 07:58:12', 'verify_method' => 'face', 'record_type' => 0],
            ['device_user_id' => '1001', 'punched_at' => '2026-11-20 17:02:40', 'verify_method' => 'face', 'record_type' => 1],
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.received', 2)
            ->assertJsonPath('data.inserted', 2)
            ->assertJsonPath('data.duplicates', 0);

        $this->assertDatabaseCount('attendance_punches', 2);
        $this->assertDatabaseHas('attendance_punches', [
            'biometric_device_id' => $this->device->id,
            'device_user_id' => '1001',
            'employee_id' => $employee->id,
            'punched_at' => '2026-11-20 07:58:12',
            'verify_method' => 'face',
            'record_type' => 0,
            'source' => 'biometric',
        ]);
    }

    public function test_resending_the_same_batch_does_not_create_duplicates(): void
    {
        $this->createEmployee('1001');
        $punches = [
            ['device_user_id' => '1001', 'punched_at' => '2026-11-20 07:58:12'],
            ['device_user_id' => '1001', 'punched_at' => '2026-11-20 17:02:40'],
        ];

        $this->postPunches($punches)->assertOk();

        $this->postPunches($punches)
            ->assertOk()
            ->assertJsonPath('data.received', 2)
            ->assertJsonPath('data.inserted', 0)
            ->assertJsonPath('data.duplicates', 2);

        $this->assertDatabaseCount('attendance_punches', 2);
    }

    public function test_duplicate_punches_inside_one_batch_are_stored_once(): void
    {
        $punch = ['device_user_id' => '1001', 'punched_at' => '2026-11-20 07:58:12'];

        $this->postPunches([$punch, $punch])
            ->assertOk()
            ->assertJsonPath('data.received', 2)
            ->assertJsonPath('data.inserted', 1)
            ->assertJsonPath('data.duplicates', 1);

        $this->assertDatabaseCount('attendance_punches', 1);
    }

    public function test_iso_8601_punched_at_is_accepted_and_normalized(): void
    {
        $this->postPunches([
            ['device_user_id' => '1001', 'punched_at' => '2026-11-20T07:58:12'],
            ['device_user_id' => '1001', 'punched_at' => '2026-11-20 07:58:12'],
        ])
            ->assertOk()
            ->assertJsonPath('data.inserted', 1)
            ->assertJsonPath('data.duplicates', 1);

        $this->assertDatabaseHas('attendance_punches', [
            'device_user_id' => '1001',
            'punched_at' => '2026-11-20 07:58:12',
        ]);
    }

    public function test_unknown_device_user_id_is_stored_without_employee(): void
    {
        $this->postPunches([
            ['device_user_id' => '9999', 'punched_at' => '2026-11-20 08:00:00'],
        ])->assertOk()->assertJsonPath('data.inserted', 1);

        $this->assertDatabaseHas('attendance_punches', [
            'device_user_id' => '9999',
            'employee_id' => null,
        ]);
    }

    public function test_numeric_device_user_id_is_accepted_and_linked(): void
    {
        $employee = $this->createEmployee('1001');

        $this->postPunches([['device_user_id' => 1001, 'punched_at' => '2026-11-20 08:00:00']])
            ->assertOk()
            ->assertJsonPath('data.inserted', 1);

        $this->assertDatabaseHas('attendance_punches', [
            'device_user_id' => '1001',
            'employee_id' => $employee->id,
        ]);
    }

    public function test_same_punch_from_two_devices_is_stored_per_device(): void
    {
        $this->createDevice('second-device-token');

        $this->postPunches([$this->samplePunch()])->assertOk();
        $this->postPunches([$this->samplePunch()], 'second-device-token')
            ->assertOk()
            ->assertJsonPath('data.inserted', 1);

        $this->assertDatabaseCount('attendance_punches', 2);
    }

    public function test_batch_over_the_limit_is_rejected(): void
    {
        $this->postPunches(array_fill(0, 1001, $this->samplePunch()))
            ->assertUnprocessable();

        $this->assertDatabaseCount('attendance_punches', 0);
    }

    public function test_missing_token_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, ['punches' => [$this->samplePunch()]])
            ->assertUnauthorized()
            ->assertJsonPath('status', 'fail');

        $this->assertDatabaseCount('attendance_punches', 0);
    }

    public function test_wrong_token_is_rejected(): void
    {
        $this->postPunches([$this->samplePunch()], 'not-a-valid-token')
            ->assertUnauthorized()
            ->assertJsonPath('status', 'fail');

        $this->assertDatabaseCount('attendance_punches', 0);
    }

    public function test_inactive_device_is_rejected(): void
    {
        $this->device->update(['status' => false]);

        $this->postPunches([$this->samplePunch()])
            ->assertUnauthorized()
            ->assertJsonPath('status', 'fail');

        $this->assertDatabaseCount('attendance_punches', 0);
    }

    public function test_malformed_date_is_rejected(): void
    {
        $this->postPunches([
            ['device_user_id' => '1001', 'punched_at' => '20/11/2026 08:00'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['punches.0.punched_at']);

        $this->assertDatabaseCount('attendance_punches', 0);
    }

    public function test_empty_batch_is_rejected(): void
    {
        $this->postPunches([])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['punches']);
    }

    public function test_successful_ingest_updates_device_last_seen_at_only(): void
    {
        $this->assertNull($this->device->last_seen_at);

        $this->postPunches([$this->samplePunch()])->assertOk();

        // last_sync_at means "a full download finished" and is reported by the heartbeat
        $device = $this->device->fresh();
        $this->assertNotNull($device->last_seen_at);
        $this->assertNull($device->last_sync_at);
    }

    public function test_device_create_command_stores_only_the_token_hash(): void
    {
        $this->artisan('attendance:device-create', ['name' => 'Recepción', '--serial' => 'SN-001'])
            ->expectsOutputToContain('Token: ')
            ->assertSuccessful();

        $device = BiometricDevice::where('serial_number', 'SN-001')->firstOrFail();

        $this->assertSame(64, strlen($device->token_hash));
        $this->assertArrayNotHasKey('token_hash', $device->toArray());
    }

    private function postPunches(array $punches, string $token = self::TOKEN)
    {
        return $this->withToken($token)->postJson(self::ENDPOINT, ['punches' => $punches]);
    }

    private function samplePunch(): array
    {
        return ['device_user_id' => '1001', 'punched_at' => '2026-11-20 08:00:00'];
    }

    private function createDevice(string $plainToken): BiometricDevice
    {
        return BiometricDevice::create([
            'name' => 'Entrada personal',
            'model' => 'FacePass 7 Pro',
            'token_hash' => hash('sha256', $plainToken),
            'status' => true,
        ]);
    }

    private function createEmployee(string $biometricId): Employee
    {
        $departmentId = DB::table('departments')->insertGetId([
            'code' => 'DEP-01',
            'name' => 'Recursos Humanos',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $positionId = DB::table('positions')->insertGetId([
            'code' => 'POS-01',
            'name' => 'Analista',
            'department_id' => $departmentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Employee::create([
            'ci' => 'V-12345678',
            'num_employee' => 'E-0001',
            'biometric_id' => $biometricId,
            'first_name' => 'Ana',
            'last_name' => 'Pérez',
            'nationality' => 'V',
            'sex' => 'F',
            'mobile_phone' => '04140000000',
            'department_id' => $departmentId,
            'position_id' => $positionId,
        ]);
    }
}
