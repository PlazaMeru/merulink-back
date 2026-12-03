<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\StoreAttendancePunchesRequest;
use App\Models\BiometricDevice;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;

class AttendancePunchController extends Controller
{
    /**
     * Recibe un lote de marcaciones desde el servicio de sincronización del dispositivo.
     *
     * Es idempotente: reenviar el mismo lote no crea duplicados (índice único
     * dispositivo + usuario del dispositivo + fecha/hora). Las marcaciones de IDs
     * no vinculados a ningún empleado se guardan con employee_id nulo.
     */
    public function store(StoreAttendancePunchesRequest $request)
    {
        /** @var BiometricDevice $device */
        $device = $request->attributes->get('biometric_device');
        $punches = $request->validated()['punches'];

        // Resolver todos los empleados del lote en una sola consulta
        $employeeIds = Employee::whereIn('biometric_id', array_unique(array_column($punches, 'device_user_id')))
            ->pluck('id', 'biometric_id');

        $now = now();
        $rows = [];

        foreach ($punches as $punch) {
            // Clave de deduplicación dentro del lote (misma regla que el índice único)
            // Normaliza ISO 8601 ('T') al formato de base de datos para que ambos formatos se dedupliquen igual
            $punchedAt = str_replace('T', ' ', $punch['punched_at']);
            $key = $punch['device_user_id'].'|'.$punchedAt;

            $rows[$key] = [
                'biometric_device_id' => $device->id,
                'device_user_id' => $punch['device_user_id'],
                'employee_id' => $employeeIds[$punch['device_user_id']] ?? null,
                'punched_at' => $punchedAt,
                'verify_method' => $punch['verify_method'] ?? null,
                'record_type' => $punch['record_type'] ?? null,
                'source' => 'biometric',
                // insertOrIgnore no pasa por Eloquent: los timestamps se asignan manualmente
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $inserted = DB::table('attendance_punches')->insertOrIgnore(array_values($rows));

        // last_sync_at is reported by the heartbeat once a full download finishes
        $device->update(['last_seen_at' => $now]);

        return ApiResponseHelper::createResponse(
            'ok',
            'stored_attendance_punches',
            'Marcaciones recibidas correctamente',
            [
                'received' => count($punches),
                'inserted' => $inserted,
                'duplicates' => count($punches) - $inserted,
            ]
        );
    }
}
