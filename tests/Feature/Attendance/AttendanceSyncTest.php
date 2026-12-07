<?php

namespace Tests\Feature\Attendance;

use App\Models\BiometricDevice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * On-demand sync request and last sync status for the web.
 * Reference "now": 2026-11-22 12:00 UTC = 08:00 hotel local time (America/Caracas).
 */
class AttendanceSyncTest extends TestCase
{
    use RefreshDatabase;

    private const STATUS_URL = '/api/attendance/sync-status';

    private const SYNC_URL = '/api/attendance/sync';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-22 12:00:00'));
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::STATUS_URL)->assertUnauthorized();
        $this->postJson(self::SYNC_URL)->assertUnauthorized();
    }

    public function test_it_requires_an_attendance_permission(): void
    {
        $this->createDevice('Entrada personal');
        $this->actingAsUserWith(['view-employees']);

        $this->getJson(self::STATUS_URL)->assertForbidden();
        $this->postJson(self::SYNC_URL)->assertForbidden();

        $this->assertNull(BiometricDevice::first()->sync_requested_at);
    }

    public function test_any_attendance_permission_is_enough(): void
    {
        $this->createDevice('Entrada personal');

        foreach (['view-attendances', 'view-at-home-attendances', 'prepayroll-attendances', 'edit-attendances'] as $i => $permission) {
            $this->actingAsUserWith([$permission], "user{$i}");

            $this->getJson(self::STATUS_URL)->assertOk();
            $this->postJson(self::SYNC_URL)->assertOk();
        }
    }

    public function test_status_lists_active_devices_in_hotel_local_time(): void
    {
        $this->createDevice('Salida', [
            'last_sync_at' => Carbon::parse('2026-11-22 11:30:00'),
            'last_seen_at' => Carbon::parse('2026-11-22 11:59:45'),
            'sync_requested_at' => Carbon::parse('2026-11-22 11:59:00'),
        ]);
        $entrance = $this->createDevice('Entrada');
        $this->createDevice('Desactivado', ['status' => false]);
        $this->actingAsUserWith(['view-attendances']);

        $response = $this->getJson(self::STATUS_URL)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'listed_attendance_sync_status')
            ->assertJsonCount(2, 'data.devices');

        $this->assertSame([
            'id' => $entrance->id,
            'name' => 'Entrada',
            'last_sync_at' => null,
            'last_seen_at' => null,
            'sync_requested' => false,
        ], $response->json('data.devices.0'));

        $this->assertSame('Salida', $response->json('data.devices.1.name'));
        $this->assertSame('2026-11-22 07:30:00', $response->json('data.devices.1.last_sync_at'));
        $this->assertSame('2026-11-22 07:59:45', $response->json('data.devices.1.last_seen_at'));
        $this->assertTrue($response->json('data.devices.1.sync_requested'));
    }

    public function test_sync_requests_a_sync_on_active_devices(): void
    {
        $active = $this->createDevice('Entrada');
        $inactive = $this->createDevice('Desactivado', ['status' => false]);
        $this->actingAsUserWith(['view-at-home-attendances']);

        $response = $this->postJson(self::SYNC_URL)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'requested_attendance_sync')
            ->assertJsonPath('data.requested_at', '2026-11-22 08:00:00')
            ->assertJsonCount(1, 'data.devices')
            ->assertJsonPath('data.devices.0.id', $active->id)
            ->assertJsonPath('data.devices.0.sync_requested', true);

        $this->assertNotNull($response->json('timestamp'));
        $this->assertSame('2026-11-22 12:00:00', $active->fresh()->sync_requested_at->toDateTimeString());
        $this->assertNull($inactive->fresh()->sync_requested_at);
    }

    public function test_sync_without_active_devices_is_rejected(): void
    {
        $this->createDevice('Desactivado', ['status' => false]);
        $this->actingAsUserWith(['edit-attendances']);

        $this->postJson(self::SYNC_URL)
            ->assertUnprocessable()
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', 'No hay equipos biométricos registrados.');
    }

    private function createDevice(string $name, array $attributes = []): BiometricDevice
    {
        return BiometricDevice::create($attributes + [
            'name' => $name,
            'model' => 'FacePass 7 Pro',
            'token_hash' => hash('sha256', 'token-'.$name),
            'status' => true,
        ]);
    }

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
