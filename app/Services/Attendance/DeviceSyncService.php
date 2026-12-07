<?php

namespace App\Services\Attendance;

use App\Models\BiometricDevice;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * On-demand sync requests and sync status of the biometric devices.
 *
 * Pull-based: the server never connects to the sync worker. The web leaves a pending
 * request (sync_requested_at) and the worker takes it on its next heartbeat.
 */
class DeviceSyncService
{
    /**
     * Records a heartbeat and returns whether a pending sync request was delivered.
     */
    public function heartbeat(BiometricDevice $device, bool $syncCompleted): bool
    {
        $now = now();

        $device->update(array_filter([
            'last_seen_at' => $now,
            'last_sync_at' => $syncCompleted ? $now : null,
        ]));

        // Conditional clear: only one of two concurrent heartbeats can take the same request
        return BiometricDevice::whereKey($device->id)
            ->whereNotNull('sync_requested_at')
            ->update(['sync_requested_at' => null]) > 0;
    }

    /**
     * Leaves a pending sync request on every active device.
     *
     * @return CarbonInterface|null The request time, or null when there are no active devices
     */
    public function request(): ?CarbonInterface
    {
        $now = now();

        $updated = BiometricDevice::where('status', true)->update(['sync_requested_at' => $now]);

        return $updated > 0 ? $now : null;
    }

    /**
     * Active devices with their sync timestamps in hotel local time.
     *
     * @return Collection<int, array{id: int, name: string, last_sync_at: ?string, last_seen_at: ?string, sync_requested: bool}>
     */
    public function devices(): Collection
    {
        return BiometricDevice::where('status', true)
            ->orderBy('name')
            ->get()
            ->map(fn (BiometricDevice $device) => [
                'id' => $device->id,
                'name' => $device->name,
                'last_sync_at' => $this->local($device->last_sync_at),
                'last_seen_at' => $this->local($device->last_seen_at),
                'sync_requested' => $device->sync_requested_at !== null,
            ]);
    }

    /**
     * The app runs in UTC; the web shows hotel local time.
     */
    public function local(?CarbonInterface $moment): ?string
    {
        return $moment?->copy()->setTimezone(config('attendance.timezone'))->toDateTimeString();
    }
}
