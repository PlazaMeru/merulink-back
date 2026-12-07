<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\PrepayrollRequest;
use App\Services\Attendance\PrepayrollService;
use Carbon\Carbon;

class AttendancePrepayrollController extends Controller
{
    /**
     * Resumen semanal de prenómina (viernes a jueves) de la semana que contiene `date`.
     * Acepta el filtro opcional `department_id`.
     */
    public function index(PrepayrollRequest $request, PrepayrollService $service)
    {
        $departmentId = $request->filled('department_id') ? (int) $request->input('department_id') : null;

        $summary = $service->weekly(Carbon::createFromFormat('Y-m-d', $request->input('date')), $departmentId);

        return ApiResponseHelper::createResponse(
            'ok',
            'listed_prepayroll',
            'Prenómina semanal obtenida correctamente',
            $summary
        );
    }
}
