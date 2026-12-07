<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\AttendancePunchQueryRequest;
use App\Services\Attendance\PunchQueryService;
use Carbon\Carbon;

class AttendancePunchQueryController extends Controller
{
    /**
     * Daily punches detail between `start` and `end` (inclusive), grouped by department.
     * Accepts the optional `department_id` filter.
     */
    public function index(AttendancePunchQueryRequest $request, PunchQueryService $service)
    {
        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;

        $data = $service->range(
            Carbon::createFromFormat('Y-m-d', $request->input('start'))->startOfDay(),
            Carbon::createFromFormat('Y-m-d', $request->input('end'))->startOfDay(),
            $departmentId
        );

        return ApiResponseHelper::createResponse(
            'ok',
            'listed_attendance_punches',
            'Marcajes obtenidos correctamente',
            $data
        );
    }
}
