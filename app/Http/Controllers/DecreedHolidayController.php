<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponseHelper;
use App\Http\Requests\StoreDecreedHolidayRequest;
use App\Models\DecreedHoliday;
use Illuminate\Http\Request;

class DecreedHolidayController extends Controller
{
    /**
     * Lista los días no laborables decretados ordenados por fecha.
     * Acepta el filtro opcional `year`.
     */
    public function index(Request $request)
    {
        $request->validate(
            ['year' => ['nullable', 'integer', 'min:1900', 'max:2999']],
            ['year.integer' => 'El año no es válido.', 'year.min' => 'El año no es válido.', 'year.max' => 'El año no es válido.']
        );

        $holidays = DecreedHoliday::query()
            ->when($request->filled('year'), fn ($query) => $query->whereYear('date', (int) $request->input('year')))
            ->orderBy('date')
            ->get();

        return ApiResponseHelper::createResponse(
            'ok',
            'listed_decreed_holidays',
            'Días decretados obtenidos correctamente',
            $holidays
        );
    }

    /**
     * Registra un nuevo día no laborable decretado.
     */
    public function store(StoreDecreedHolidayRequest $request)
    {
        $holiday = DecreedHoliday::create($request->validated());

        return ApiResponseHelper::createResponse(
            'ok',
            'created_decreed_holiday',
            'Día decretado registrado correctamente',
            $holiday,
            201
        );
    }

    /**
     * Elimina un día no laborable decretado.
     */
    public function destroy(Request $request, DecreedHoliday $decreedHoliday)
    {
        abort_unless($request->user()->can('edit-attendances'), 403);

        $decreedHoliday->delete();

        return ApiResponseHelper::createResponse(
            'ok',
            'deleted_decreed_holiday',
            'Día decretado eliminado correctamente'
        );
    }
}
