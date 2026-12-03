<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\BiometricHeartbeatRequest;
use App\Models\BiometricDevice;
use App\Services\Attendance\DeviceSyncService;

/**
 * Periodic heartbeat of the sync worker installed next to the biometric device.
 */
class BiometricHeartbeatController extends Controller
{
    public function __construct(private readonly DeviceSyncService $sync) {}

    public function store(BiometricHeartbeatRequest $request)
    {
        /** @var BiometricDevice $device */
        $device = $request->attributes->get('biometric_device');

        $syncRequested = $this->sync->heartbeat($device, $request->boolean('sync_completed'));

        return ApiResponseHelper::createResponse(
            'ok',
            'received_biometric_heartbeat',
            'Latido recibido correctamente',
            ['sync_requested' => $syncRequested]
        );
    }
}
