<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\AttendanceAtHomeRequest;
use App\Services\Attendance\AtHomeService;
use Carbon\Carbon;

class AttendanceAtHomeController extends Controller
{
    /**
     * Snapshot of the staff inside the premises at the moment of the request, grouped by department.
     * Accepts the optional `department_id` filter.
     */
    public function index(AttendanceAtHomeRequest $request, AtHomeService $service)
    {
        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;

        $data = $service->snapshot(Carbon::now(config('attendance.timezone')), $departmentId);

        return ApiResponseHelper::createResponse(
            'ok',
            'listed_attendance_at_home',
            'Personal en instalaciones obtenido correctamente',
            $data
        );
    }
}
