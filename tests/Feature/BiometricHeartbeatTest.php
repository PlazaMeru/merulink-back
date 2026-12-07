<?php

namespace Tests\Feature;

use App\Models\BiometricDevice;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Heartbeat of the sync worker: liveness, completed syncs and delivery of on-demand sync requests.
 */
class BiometricHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/integrations/biometric/v1/heartbeat';

    private const TOKEN = 'test-device-token-0123456789-abcdefghijklmnopqrstuv';

    private BiometricDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-22 12:00:00'));

        $this->device = BiometricDevice::create([
            'name' => 'Entrada personal',
            'model' => 'FacePass 7 Pro',
            'token_hash' => hash('sha256', self::TOKEN),
            'status' => true,
        ]);
    }

    public function test_invalid_token_is_rejected(): void
    {
        $this->heartbeat(['device_connected' => true, 'sync_completed' => false], 'not-a-valid-token')
            ->assertUnauthorized()
            ->assertJsonPath('status', 'fail');

        $this->assertNull($this->device->fresh()->last_seen_at);
    }

    public function test_missing_fields_are_rejected(): void
    {
        $this->heartbeat([])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['device_connected', 'sync_completed']);
    }

    public function test_non_boolean_fields_are_rejected(): void
    {
        $this->heartbeat(['device_connected' => 'yes', 'sync_completed' => 'maybe'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['device_connected', 'sync_completed']);
    }

    public function test_heartbeat_updates_last_seen_at_but_not_last_sync_at(): void
    {
        $this->heartbeat(['device_connected' => false, 'sync_completed' => false])
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'received_biometric_heartbeat')
            ->assertJsonPath('data.sync_requested', false);

        $device = $this->device->fresh();
        $this->assertSame('2026-11-22 12:00:00', $device->last_seen_at->toDateTimeString());
        $this->assertNull($device->last_sync_at);
    }

    public function test_completed_sync_updates_last_sync_at(): void
    {
        $this->heartbeat(['device_connected' => true, 'sync_completed' => true])->assertOk();

        $device = $this->device->fresh();
        $this->assertSame('2026-11-22 12:00:00', $device->last_sync_at->toDateTimeString());
        $this->assertSame('2026-11-22 12:00:00', $device->last_seen_at->toDateTimeString());
    }

    public function test_pending_sync_request_is_delivered_once(): void
    {
        $this->device->update(['sync_requested_at' => now()->subMinute()]);

        $this->heartbeat(['device_connected' => true, 'sync_completed' => false])
            ->assertOk()
            ->assertJsonPath('data.sync_requested', true);

        $this->assertNull($this->device->fresh()->sync_requested_at);

        $this->heartbeat(['device_connected' => true, 'sync_completed' => false])
            ->assertOk()
            ->assertJsonPath('data.sync_requested', false);
    }

    private function heartbeat(array $body, string $token = self::TOKEN)
    {
        return $this->withToken($token)->postJson(self::ENDPOINT, $body);
    }
}
