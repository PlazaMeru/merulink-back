<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\CorrectPunchRequest;
use App\Http\Requests\EmployeeDayPunchesRequest;
use App\Http\Requests\StoreManualPunchRequest;
use App\Http\Requests\VoidPunchRequest;
use App\Models\AttendancePunch;
use App\Models\Employee;
use App\Services\Attendance\EmployeeDayPunchesService;
use App\Services\Attendance\PunchCorrectionService;
use Carbon\Carbon;

/**
 * Modificar: manual punch corrections with an audit trail.
 */
class AttendancePunchCorrectionController extends Controller
{
    public function __construct(
        private readonly PunchCorrectionService $corrections,
        private readonly EmployeeDayPunchesService $dayPunches,
    ) {}

    /**
     * Calculated day, punches (active and voided) and change history of one employee on `date`.
     */
    public function index(EmployeeDayPunchesRequest $request, Employee $employee)
    {
        return ApiResponseHelper::createResponse(
            'ok',
            'listed_employee_day_punches',
            'Marcajes del día obtenidos correctamente',
            $this->dayPunches->day($employee, Carbon::createFromFormat('Y-m-d', $request->input('date')))
        );
    }

    public function store(StoreManualPunchRequest $request)
    {
        $punch = $this->corrections->createManual(
            Employee::findOrFail($request->integer('employee_id')),
            $this->punchedAt($request->input('punched_at')),
            $request->input('reason'),
            $request->user()
        );

        return ApiResponseHelper::createResponse(
            'ok',
            'created_manual_punch',
            'Marcaje manual registrado correctamente',
            $this->dayPunches->punch($punch),
            201
        );
    }

    /**
     * Voids the punch and returns its manual replacement.
     */
    public function update(CorrectPunchRequest $request, AttendancePunch $punch)
    {
        $replacement = $this->corrections->correct(
            $punch,
            $this->punchedAt($request->input('punched_at')),
            $request->input('reason'),
            $request->user()
        );

        return ApiResponseHelper::createResponse(
            'ok',
            'corrected_punch',
            'Marcaje corregido correctamente',
            $this->dayPunches->punch($replacement)
        );
    }

    public function void(VoidPunchRequest $request, AttendancePunch $punch)
    {
        $voided = $this->corrections->void($punch, $request->input('reason'), $request->user());

        return ApiResponseHelper::createResponse(
            'ok',
            'voided_punch',
            'Marcaje anulado correctamente',
            $this->dayPunches->punch($voided)
        );
    }

    private function punchedAt(string $value): Carbon
    {
        return Carbon::createFromFormat('Y-m-d H:i:s', $value);
    }
}
