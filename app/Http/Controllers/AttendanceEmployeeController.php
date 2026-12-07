<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\AttendanceEmployeesRequest;
use App\Services\Attendance\EmployeeRoster;
use Carbon\Carbon;

class AttendanceEmployeeController extends Controller
{
    /**
     * Light employee list for the Modificar screen, retired employees included and flagged.
     * Accepts the optional `department_id` filter and honors the user's allowed departments.
     */
    public function index(AttendanceEmployeesRequest $request, EmployeeRoster $roster)
    {
        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;

        $rows = $roster->flatList(
            $departmentId,
            $roster->allowedDepartmentIds($request->user()),
            Carbon::now(config('attendance.timezone'))->toDateString()
        );

        return ApiResponseHelper::createResponse(
            'ok',
            'listed_attendance_employees',
            'Empleados obtenidos correctamente',
            $rows
        );
    }
}
