<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Services\Attendance\DeviceSyncService;
use Illuminate\Http\Request;

/**
 * "Sincronizar ahora" and last sync time for the attendance screens.
 */
class AttendanceSyncController extends Controller
{
    /**
     * Every attendance screen shows the sync status, so any attendance permission is enough.
     */
    private const PERMISSIONS = [
        'view-attendances',
        'view-at-home-attendances',
        'prepayroll-attendances',
        'edit-attendances',
    ];

    public function __construct(private readonly DeviceSyncService $sync) {}

    public function status(Request $request)
    {
        $this->authorizeAttendanceUser($request);

        return ApiResponseHelper::createResponse(
            'ok',
            'listed_attendance_sync_status',
            'Estado de sincronización obtenido correctamente',
            ['devices' => $this->sync->devices()]
        );
    }

    public function store(Request $request)
    {
        $this->authorizeAttendanceUser($request);

        $requestedAt = $this->sync->request();

        if ($requestedAt === null) {
            return ApiResponseHelper::createResponse(
                'fail',
                'no_biometric_devices',
                'No hay equipos biométricos registrados.',
                null,
                422
            );
        }

        return ApiResponseHelper::createResponse(
            'ok',
            'requested_attendance_sync',
            'Sincronización solicitada correctamente',
            [
                'requested_at' => $this->sync->local($requestedAt),
                'devices' => $this->sync->devices(),
            ]
        );
    }

    private function authorizeAttendanceUser(Request $request): void
    {
        abort_unless($request->user()->canAny(self::PERMISSIONS), 403);
    }
}
