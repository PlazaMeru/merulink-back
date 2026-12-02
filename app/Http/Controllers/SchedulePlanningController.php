<?php

/**
 * ---------------------------------------------------------------------------
 * MeruLink — Sistema de gestión hotelera
 * ---------------------------------------------------------------------------
 * Copyright (c) 2026 Hotel Plaza Meru. Todos los derechos reservados.
 *
 * Este software es propiedad exclusiva de Hotel Plaza Meru. Queda prohibida
 * su reproducción, distribución, comunicación pública, modificación o uso
 * total o parcial sin la autorización previa y por escrito del titular.
 * ---------------------------------------------------------------------------
 */

namespace App\Http\Controllers;

use App\Models\Schedule;
use App\Models\Shift;
use App\Models\Employee;
use App\Models\Vacation;
use App\Models\SchedulePlanning;
use App\Models\Department;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Resources\ShiftResource;
use App\Http\Resources\HistoryResource;
use App\Http\Resources\SchedulePlanningResource;
use App\Http\Resources\EmployeeResource;
use App\Http\Resources\EmployeeFilterScheduleResource;
use App\Http\Requests\SchedulePlanningRequest;
use App\Http\Requests\FortnightParamsRequest;
use App\Http\Requests\ToggleAutofillParamsRequest;
use App\Enums\SystemShift;

use App\Services\ShiftVisualIdentityService;
use App\Services\EventToScheduleService;
use App\Services\GoogleCalendarService;
use App\Services\ScheduleAutofillService;
use App\Services\HolidayService;
use App\Helpers\ApiResponseHelper;

class SchedulePlanningController extends Controller
{
    
    protected ShiftVisualIdentityService $scheduleShiftService;
    protected EventToScheduleService $eventToScheduleService;
    protected GoogleCalendarService $googleCalendarService;
    protected ScheduleAutofillService $autofillService;
    protected HolidayService $holidayService;
    
    public function __construct(
        ShiftVisualIdentityService $scheduleShiftService,
        EventToScheduleService $eventToScheduleService,
        GoogleCalendarService $googleCalendarService,
        ScheduleAutofillService $autofillService,
        HolidayService $holidayService,
    ) {
        $this->scheduleShiftService = $scheduleShiftService;
        $this->eventToScheduleService = $eventToScheduleService;
        $this->googleCalendarService = $googleCalendarService;
        $this->autofillService = $autofillService;
        $this->holidayService = $holidayService;
    }

    /**
     * Display a listing of the resource.
    */
    public function index(Request $request)
    {
        $query = SchedulePlanning::with(['department', 'schedules', 'schedules.employee']); 
        
        if ($request->filled('start') && $request->filled('end')) {
            $query->where('start', $request->start)
                  ->where('end', $request->end);
        }

        if ($request->filled('departmentId')) {
            $query->where('department_id', $request->departmentId);
        }

        // FILTRADO DE TIEMPO
        if ($request->filled('monthId')) {

            $currentYear = $request->filled('year') ? $request->input('year') : Carbon::now()->year;            
            $query->where('month_number', $request->input('monthId'))
                  ->whereYear('start', $currentYear);
        } else {

            // Rango: mes actual + mes próximo
            $dateStart = Carbon::now()->startOfMonth()->format('Y-m-d');
            $dateEnd = Carbon::now()->addMonth()->endOfMonth()->format('Y-m-d');

            // Filtro por el rango de fechas calculado
            $query->whereBetween('start', [$dateStart, $dateEnd]);
        }
        
        $schedules = $query->orderBy('start', 'asc')->get();

        return SchedulePlanningResource::collection($schedules);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SchedulePlanningRequest $request)
    {
        $data = $request->validated();

        try {
            DB::beginTransaction();
            
            // Crear la cabecera
            $planning = SchedulePlanning::create([
                'start' => $data['start'],
                'end' => $data['end'],
                'month_number' => $data['month_number'],
                'status' => $data['status'],
                'department_id' => $data['department_id'],
                'observations' => $data['observations'],
            ]);

            // Recorrer los empleados y sus fechas asignadas para registrar
            $this->saveSchedulesBatch($data['schedules'], $planning);

            $planning->recordHistory('created', 'Horario creado');

            DB::commit();

            return response()->json(
                $this->buildSchedulePayload($data['start'], $data['end'], $data['department_id'])
            );

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Error al guardar la planificación: ' . $e->getMessage()
            ], 500);
        }

    }

    /**
     * Display the specified resource.
     */
    public function show(SchedulePlanning $schedulePlanning, Request $request, ShiftVisualIdentityService $scheduleShiftService)
    {
        // $start = $schedulePlanning->start;
        // $end = $schedulePlanning->end;
        // $departmentId = $schedulePlanning->department_id;

        // // Forzar los parámetros en el Request en tiempo de ejecución.
        // // Esto hace que el Resource lea 'start' y 'end' sin modificarle una sola línea de código.
        // $request->merge([
        //     'start' => $start,
        //     'end'   => $end
        // ]);

        // // Evaluar el estado reactivo de cierre
        // $today = Carbon::now()->startOfDay();
        // $periodEnd = Carbon::parse($end)->startOfDay();
        
        // $isClosedInDB = $schedulePlanning->status === 'closed';
        // $isExpiredByDate = $today->greaterThan($periodEnd);

        // // El periodo se trata como cerrado si se cumple cualquiera de las dos
        // $isClosed = $isClosedInDB || $isExpiredByDate;
        // $query = Employee::query();

        // // Filtro por departamento a través de la posición
        // $query->whereHas('position', function ($q) use ($departmentId) {
        //     $q->where('department_id', $departmentId);
        // });

        // // Misma estrategia de empleados históricos vs activos o retiros
        // $query->where(function ($mainGroup) use ($isClosed, $start, $end) {
        //     if ($isClosed) {
        //         $mainGroup->whereHas('schedules', function ($q) use ($start, $end) {
        //             $q->whereBetween('date', [$start, $end]);
        //         });
        //     } else {
        //         $mainGroup->whereHas('employeePeriods', fn($q) => $q->activeInPeriod($start, $end));
        //     }

        //     $mainGroup->orWhereHas('vacations', fn($v) => $v->overlapPeriod($start, $end));

        // });

        // // Eager Loading con el contexto quincenal de la planificación
        // $employees = $query->with([
        //     'position.department', 
        //     'position.subDepartment',
        //     'employeePeriods' => fn($q) => $q->activeInPeriod($start, $end),
        //     'schedules' => function ($q) use ($start, $end) {
        //         $q->whereBetween('date', [$start, $end]);
        //     },
        //     'vacations'       => fn($q) => $q->overlapPeriod($start, $end),
        // ])
        //     ->orderBy('first_name')
        //     ->orderBy('last_name')
        //     ->get();

        // // Mapeo de la barra lateral de Turnos (Shifts) según estado
        // if ($isClosed) {
        //     $shifts = Schedule::query()
        //         ->where('schedule_planning_id', $schedulePlanning->id)
        //         ->select([
        //             'shift_id as id',
        //             'code',
        //             'letter_shift as letterShift',
        //             'color',
        //             'night_shift as nightShift',
        //             'type_shift as typeShift',
        //             'check_in_time as checkInTime',
        //             'check_out_time as checkOutTime',
        //             'active_period_time as activePeriodTime',
        //             'active_period_unit_time as activePeriodUnitTime',
        //             'rest_period_time as restPeriodTime',
        //             'rest_period_unit_time as restPeriodUnitTime',
        //             'total_period_time as totalPeriodTime',
        //             'total_period_unit_time as totalPeriodUnitTime',
        //             'allow_exit as allowExit',
        //             'allow_re_scanned as allowReScanned',
        //         ])
        //         ->distinct()
        //         ->get()
        //         ->unique('shift_id')
        //         ->values();
        // } else {
        //     $departmentShifts = Shift::where('department_id', $departmentId)
        //         ->where('available', 'yes')
        //         ->orderBy('check_in_time')
        //         ->with('department')
        //         ->get();

        //     $shiftsCollection = ShiftResource::collection(
        //         $this->scheduleShiftService->apply($departmentShifts)
        //     );

        //     // Inyectamos los turnos del sistema convirtiéndolos a objetos limpios
        //     $shifts = collect($shiftsCollection)
        //         ->prepend((object) SystemShift::FREE->getData())
        //         ->prepend((object) SystemShift::RETIREMENT->getData())
        //         ->prepend((object) SystemShift::VACATIONS->getData())
        //         ->prepend((object) SystemShift::PERMISSION->getData());
        // }

        // // Agrupar por Subdepartamento para AG Grid
        // $groupedEmployees = $employees->groupBy(function ($employee) {
        //     return $employee->position->subDepartment->name ?? '';
        // });

        // $schedulePlanning->recordHistoryOnce('viewed', 'Horario visualizadooo');

        // return response()->json([
        //     'id'           => $schedulePlanning->id,
        //     'status'       => $schedulePlanning->status,
        //     'observations' => $schedulePlanning->observations,
        //     'isClosed'     => $isClosed,
        //     'departmentId' => $departmentId,
        //     'start'        => $start,
        //     'end'          => $end,
        //     'monthNumber'  => $schedulePlanning->month_number,
        //     'shifts'       => $shifts,
        //     'reviewedBy'   => $this->getWorkflowUser($schedulePlanning, 'reviewed'),
        //     'approvedBy'   => $this->getWorkflowUser($schedulePlanning, 'approved'),
        //     'employees'    => $groupedEmployees->map(function ($group) {
        //         return EmployeeFilterScheduleResource::collection($group);
        //     }),
        // ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SchedulePlanningRequest $request, SchedulePlanning $schedulePlanning)
    {
        $data = $request->validated();
        try {
            DB::beginTransaction();
            
            // Estatus previo, para distinguir un cambio real de estatus de una edición.
            $previousStatus = $schedulePlanning->status;

            // Actualizar cabecera
            $schedulePlanning->update([
                'start' => $data['start'],
                'end' => $data['end'],
                'month_number' => $data['month_number'],
                'status' => $data['status'],
                'department_id' => $data['department_id'],
                'observations' => $data['observations'],
            ]);

            $schedulePlanning->schedules()->delete();

            // Recorrer los empleados y sus fechas asignadas para registrar
            $this->saveSchedulesBatch($data['schedules'], $schedulePlanning);

            // Validar el status y registrar el historial
            $this->recordStatusHistory($schedulePlanning, $data['status'], $previousStatus);

            DB::commit();

            return response()->json(
                $this->buildSchedulePayload($data['start'], $data['end'], $data['department_id'])
            );

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Error al guardar la planificación: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(SchedulePlanning $schedulePlanning)
    {
        if ($schedulePlanning->status === 'closed') {
            return response()->json([
                'message' => 'No se puede eliminar: este horario tiene estado cerrado.'
            ], 422);
        }

        try {
            DB::transaction(function () use ($schedulePlanning) {            
                $schedulePlanning->schedules()->delete();
                $schedulePlanning->delete();
                // $schedulePlanning->recordHistory('deleted', 'Horario eliminado');       
            });

            return response()->json([
                'message' => "El horario ha sido eliminado correctamente."
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Ocurrió un error al intentar eliminar el horario.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function toggleAutofill(ToggleAutofillParamsRequest $request)
    {
        $data = $request->validated();
        try {
            
            Department::where('id', $data['departmentId'])->update(['autofill_fortnight_always' => $data['autofillFortnight']]);
            
            return response()->json([
                'status'            => 'success',
                'message'           => 'Configuración de automatización actualizada correctamente.',
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Error al cambiar indicador de automatización: ' . $e->getMessage()
            ], 500);
        }
        
    }

    public function autofill(FortnightParamsRequest $request)
    {
        $data = $request->validated();

        try {
            // Guardar la regla de configuración del departamento
            Department::where('id', $data['departmentId'])
                ->update(['autofill_fortnight_always' => $data['autofillFortnight']]);

            // Ejecutar el núcleo aislado del servicio
            $this->autofillService->execute(
                (int) $data['departmentId'],
                Carbon::parse($data['start']),
                Carbon::parse($data['end']),
                $data['shift'],
                $data['id'] ?? null
            );

            // Retornar la respuesta original de refresco visual para el Front
            return response()->json(
                $this->buildSchedulePayload($data['start'], $data['end'], $data['departmentId'])
            );

        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Error al guardar la quincena: ' . $e->getMessage()
            ], 500);
        }
    }

    public function history($id)
    {
        $planning = SchedulePlanning::findOrFail($id);
        $history = $planning->histories()->with('user.employee:id,user_id,first_name,last_name')->reorder('id', 'desc')->get();
        
        return ApiResponseHelper::createResponse(
            'ok', 
            'history_found', 
            'Historial obtenido', 
            HistoryResource::collection($history)
        );
    }

    /**
     * Trae los empleados para schedule
     */
    public function filterSchedule(Request $request)
    {
        if (!$request->filled(['departmentId', 'start', 'end'])) {
            return response()->json([
                'message' => 'Los parámetros departmentId, start y end son obligatorios.'
            ], 400);
        }

        return response()->json($this->buildSchedulePayload(
            $request->input('start'),
            $request->input('end'),
            $request->input('departmentId')
        ));
    }

    /**
     * Construye el payload completo del horario (empleados, turnos, eventos y feriados).
     */
    private function buildSchedulePayload(string $start, string $end, int|string $departmentId): array
    {
        $planning = SchedulePlanning::query()
            ->where('department_id', $departmentId)
            ->whereDate('start', $start)
            ->whereDate('end', $end)
            ->first();

        $today = Carbon::now()->startOfDay();
        $periodEnd = Carbon::parse($end)->startOfDay();
        $isClosedInDB = $planning && $planning->status === 'closed';

        // Valida si fecha actual es mayor que el fin de quincena
        $isExpiredByDate = $today->greaterThan($periodEnd);

        // Se trata como cerrado si se cumple cualquiera de las dos
        $isClosed = $isClosedInDB || $isExpiredByDate;

        $query = Employee::query();

        // Filtro por departamento a través de la posición
        $query->whereHas('position', function ($q) use ($departmentId) {
            $q->where('department_id', $departmentId);
        });

        // EMPLEADOS HISTÓRICOS, ACTIVOS o RETIROS A MITAD DE QUINCENA
        $query->where(function ($mainGroup) use ($isClosed, $start, $end) {

            if ($isClosed) {
                // Se listan los empleados que tengan turnos en la quincena
                $mainGroup->whereHas('schedules', function ($q) use ($start, $end) {
                    $q->whereBetween('date', [$start, $end]);
                });
            } else {
                // Empleado califica sino tiene fecha de retiro o si su fecha de retiro ocurrió durante la quincena
                $mainGroup->whereHas('employeePeriods', fn($q) => $q->activeInPeriod($start, $end));
            }

            $mainGroup->orWhereHas('vacations', fn($v) => $v->overlapPeriod($start, $end));

        });

        // Eager Loading seguro
        $employees = $query->with([
            'position.department', 
            'position.subDepartment',
            'employeePeriods' => fn($q) => $q->activeInPeriod($start, $end),
            'schedules' => function ($q) use ($start, $end) {
                $q->whereBetween('date', [$start, $end]);
            },
            'vacations'       => fn($q) => $q->overlapPeriod($start, $end),
        ])
            ->orderBy('num_employee')
            ->get();

        if ($isClosed) {
            $shifts = Schedule::query()
                ->where('schedule_planning_id', $planning?->id)
                ->select([
                    'shift_id as id',
                    'code',
                    'letter_shift as letterShift',
                    'color',
                    'night_shift as nightShift',
                    'type_shift as typeShift',
                    'check_in_time as checkInTime',
                    'check_out_time as checkOutTime',
                    'active_period_time as activePeriodTime',
                    'active_period_unit_time as activePeriodUnitTime',
                    'rest_period_time as restPeriodTime',
                    'rest_period_unit_time as restPeriodUnitTime',
                    'total_period_time as totalPeriodTime',
                    'total_period_unit_time as totalPeriodUnitTime',
                    'allow_exit as allowExit',
                    'allow_re_scanned as allowReScanned',
                ])
                ->distinct()
                ->get()
                ->unique('shift_id')
                ->values();
        } else {
            // Obtener los turnos maestros que cumplen el available_from
            $departmentShifts = Shift::where('department_id', $departmentId)
                ->where('available', 'yes')
                ->where('available_from', '<=', $end)
                ->orderBy('check_in_time')
                ->with('department')
                ->get();

            $liveShiftIds = $departmentShifts->pluck('id')->toArray();

            // Busca en Schedules turnos asignados que NO estén en la lista live (perdidos por el available_from)
            $historicalSchedules = Schedule::query()
                ->where('schedule_planning_id', $planning?->id)
                ->whereNotIn('shift_id', $liveShiftIds)
                ->distinct()
                ->get()
                ->unique('shift_id');

            // Transformar los registros de Schedule en instancias de Shift
            $historicalShifts = $historicalSchedules->map(function ($schedule) use ($departmentId) {
                $mockShift = new Shift();
                
                // Asignar manualmente los atributos usando snake_case
                $mockShift->forceFill([
                    'id' => $schedule->shift_id,
                    'code' => $schedule->code,
                    'letter_shift' => $schedule->letter_shift,
                    'color' => $schedule->color,
                    'night_shift' => $schedule->night_shift,
                    'type_shift' => $schedule->type_shift,
                    'check_in_time' => $schedule->check_in_time,
                    'check_out_time' => $schedule->check_out_time,
                    'active_period_time' => $schedule->active_period_time,
                    'active_period_unit_time' => $schedule->active_period_unit_time,
                    'rest_period_time' => $schedule->rest_period_time,
                    'rest_period_unit_time' => $schedule->rest_period_unit_time,
                    'total_period_time' => $schedule->total_period_time,
                    'total_period_unit_time' => $schedule->total_period_unit_time,
                    'allow_exit' => $schedule->allow_exit,
                    'allow_re_scanned' => $schedule->allow_re_scanned,
                    'department_id' => $departmentId,
                    'available' => 'yes',
                    'available_from' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Forzar que la relación 'schedules' devuelva true sin ir a la BD
                $mockShift->setRelation('schedules', collect([$schedule])); 

                return $mockShift;
            });

            // Unificar ambos mundos en una sola colección Eloquent
            $mergedShifts = $departmentShifts->concat($historicalShifts);

            $shiftsCollection = ShiftResource::collection(
                $this->scheduleShiftService->apply($mergedShifts)
            );

            $shifts = $shiftsCollection;

        }

        // Agrupación por Subdepartamento
        $groupedEmployees = $employees->groupBy(function ($employee) {
            return $employee->position->subDepartment->name ?? '';
        });

        // Buscar eventos que crucen con la quincena y tengan coloring_day
        $events = $this->eventToScheduleService->getHighlightedEventsForPeriod($start, $end);
        $carbonStart = Carbon::parse($start);
        $carbonEnd = Carbon::parse($end);

        // OBTENER FERIADOS (Fijos + Google Calendar unificados)
        $holidaysMap = $this->holidayService->getHolidaysInRange($carbonStart, $carbonEnd);

        // Eventos destacados = eventos internos con coloring_day (BD) + feriados
        // fijos/Google de la quincena (ambas fuentes ya vienen acotadas al rango).
        $holidayEvents = collect($holidaysMap)
            ->map(function ($holiday, $date) {
                return [
                    'id'           => 'holiday-' . $date,
                    'title'        => $holiday['title'] ?? 'Feriado',
                    'start'        => $date . ' 00:00:00',
                    'end'          => $date . ' 00:00:00',
                    'all_day'      => true,
                    'coloring_day' => true,
                    'non_working'  => true,
                    'category'     => null,
                    'location'     => null,
                    'status'       => null,
                    'event_type'   => null,
                    'description'  => null,
                    'comments'     => null,
                ];
            })
            ->values();

        $highlightedEvents = collect($events)
            ->concat($holidayEvents)
            ->sortBy('start')
            ->values();

        if ($planning?->id) {
            $planning->recordHistoryOnce('viewed', 'Horario visualizado');
        }
        
        return [
            'id'           => $planning?->id,
            'status'       => $planning?->status,
            'observations' => $planning?->observations,
            'isClosed'     => $isClosed,
            'departmentId' => $planning?->department_id ?? $departmentId,
            'autofillAlways' => $planning?->department?->autofill_fortnight_always,
            'start'        => $planning?->start ?? $start,
            'end'          => $planning?->end ?? $end,
            'monthNumber'  => $planning?->month_number,
            'shifts'       => collect($shifts)->prepend(SystemShift::FREE->getData()), // Inyectar shift del sistema
            'reviewedBy'   => $this->getWorkflowUser($planning, 'reviewed'),
            'approvedBy'   => $this->getWorkflowUser($planning, 'approved'),
            // Eventos destacados / feriados de la quincena (para el panel de detalle)
            'highlightedEvents' => $highlightedEvents,
            'lastModification' => Carbon::parse($planning?->updated_at)->format('d/m/Y'),
            'employees'    => $groupedEmployees->map(function ($group) use ($events, $shifts, $isClosed, $holidaysMap, $planning) {
                return $group->map(function ($employee) use ($events, $shifts, $isClosed, $holidaysMap, $planning) {
                    return new EmployeeFilterScheduleResource($employee, $events, $isClosed, $shifts, $holidaysMap, $planning?->id);
                });
            }),
        ];
    }

    private function saveSchedulesBatch(array $schedulesData, SchedulePlanning $planning)
    {
        foreach ($schedulesData as $employeeSchedule) {
            $employeeId = $employeeSchedule['employeeId'];

            foreach ($employeeSchedule['dates'] as $date => $dateData) {
                $shift = $dateData['shift'] ?? null;

                if (!$shift) {
                    continue;
                }

                $shiftId = (int) $shift['id'];

                // Ignorar System Shifts
                if (isset($shift['isSystemShift']) && $shift['isSystemShift'] === true) {
                    continue;
                }

                Schedule::create([
                    'date'                    => $date,
                    'employee_id'             => $employeeId,
                    'schedule_planning_id'    => $planning->id,
                    'code'                    => $shift['code'],
                    'shift_id'                => $shiftId,
                    'letter_shift'            => $shift['letterShift'],
                    'color'                   => $shift['color'],
                    'night_shift'             => $shift['nightShift'],
                    'type_shift'              => $shift['typeShift'],
                    'check_in_time'           => $shift['checkInTime'],
                    'check_out_time'          => $shift['checkOutTime'],
                    'rest_period_time'        => $shift['restPeriodTime'] ?? null,
                    'rest_period_unit_time'   => $shift['restPeriodUnitTime'] ?? null,
                    'active_period_time'      => $shift['activePeriodTime'] ?? null,
                    'active_period_unit_time' => $shift['activePeriodUnitTime'] ?? null,
                    'total_period_time'       => $shift['totalPeriodTime'] ?? null,
                    'total_period_unit_time'  => $shift['totalPeriodUnitTime'] ?? null,
                    'allow_exit'              => $shift['allowExit'] ?? null,
                    'allow_re_scanned'        => $shift['allowReScanned'] ?? null,
                ]);
            }
        }
    }

    /**
     * Obtiene el usuario que (reviewed/approved).
     * Si la acción más reciente es 'unapproved', devuelve null
     */
    private function getWorkflowUser(?SchedulePlanning $planning, string $action): ?array
    {
        if (!$planning?->id) {
            return null;
        }

        $history = $planning->histories()
            ->whereIn('action', [$action, 'unapproved'])
            ->with('user.employee:id,user_id,first_name,last_name')
            ->reorder('id', 'desc')
            ->first();

        // Si no hay historial, o la última acción fue canceladora → no enviar datos
        if (!$history || in_array($history->action, ['unapproved']) || !$history->user) {
            return null;
        }

        return [
            'userName'  => $history->user->username,
            'firstName' => $history->user->employee->first_name ?? null,
            'lastName'  => $history->user->employee->last_name ?? null,
            'date'      => $history->created_at,
        ];
    }

    /**
     * Valida el status del horario y registra el historial correspondiente.
     *
     * Reglas (idempotentes: no repiten la misma acción consecutiva):
     *  - Sin cambio real de estatus  → 'edited'
     *  - 'created'                   → 'edited'
     *  - 'approved'                  → asegura un 'reviewed' previo (si falta lo registra) y luego 'approved'
     *  - 'reviewed' desde 'approved' → 'unapproved'
     *  - 'reviewed' ya revisado      → 'edited'
     *  - 'reviewed' primera vez      → 'reviewed'
     *
     * @param  string|null  $previousStatus  Estatus antes de la operación (para detectar cambio real)
     */
    private function recordStatusHistory(SchedulePlanning $planning, string $newStatus, ?string $previousStatus = null): void
    {
        // Sin cambio real de estatus → solo edición
        if ($previousStatus !== null && $newStatus === $previousStatus) {
            $planning->recordHistoryOnce('edited', 'Horario editado');
            return;
        }

        // Editado sin flujo propio
        if ($newStatus === 'created') {
            $planning->recordHistoryOnce('edited', 'Horario editado');
            return;
        }

        // Aprobado: si nunca se revisó, se registra 'reviewed' antes de aprobar.
        if ($newStatus === 'approved') {
            $alreadyReviewed = $planning->histories()
                ->where('action', 'reviewed')
                ->exists();

            if (!$alreadyReviewed) {
                $planning->recordHistoryOnce('reviewed', 'Horario revisado');
            }

            $planning->recordHistoryOnce('approved', 'Horario aprobado');
            return;
        }

        // Revisado
        if ($newStatus === 'reviewed') {
            
            $lastWorkflowAction = $planning->histories()
                ->reorder('id', 'desc')
                ->whereIn('action', ['approved', 'reviewed', 'unapproved'])
                ->first();

            if ($lastWorkflowAction) {
                if ( $lastWorkflowAction->action === 'approved' ) {
                    // Venía de aprobado → desaprobar
                    $planning->recordHistoryOnce('unapproved', 'Cambió el estatus y quedó como revisado');
                } elseif ( $lastWorkflowAction->action === 'reviewed' || $lastWorkflowAction->action === 'unapproved' ) {
                    // Ya estaba revisado → solo edición
                    $planning->recordHistoryOnce('edited', 'Horario editado');
                } 
                return;
            }            
            
            // Primera vez que se revisa
            $planning->recordHistoryOnce('reviewed', 'Horario revisado');
        }      
    }
}
