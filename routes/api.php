<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\LockerController;
use App\Http\Controllers\PadlockPatternController;
use App\Http\Controllers\PadlockController;
use App\Http\Controllers\AssignController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\SubDepartmentController;
use App\Http\Controllers\PositionController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventCategoryController;
use App\Http\Controllers\EventTemplateController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\SchedulePlanningController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\ScraperController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\VacationController;
use App\Http\Controllers\AttendancePunchController;
use App\Http\Controllers\AttendanceSyncController;
use App\Http\Controllers\BiometricHeartbeatController;
use App\Http\Controllers\DecreedHolidayController;
use App\Http\Controllers\AttendanceAtHomeController;
use App\Http\Controllers\AttendanceEmployeeController;
use App\Http\Controllers\AttendancePrepayrollController;
use App\Http\Controllers\AttendancePunchQueryController;
use App\Http\Controllers\AttendancePunchCorrectionController;

    // Ruta solo con fin informativo
    Route::get('/check-time', function () {
        return [
            'time_now' => date('Y-m-d H:i:s'),
            'timezone' => date_default_timezone_get(),
        ];
    });

    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/publico/calendario', [EventController::class, 'publicIndex']);

    // Recepción de marcaciones desde el servicio de sincronización del dispositivo biométrico.
    // No usa Sanctum: el dispositivo se autentica con su propio token (middleware biometric.device).
    // Ruta versionada: el cliente es un servicio instalado en el hotel y su contrato debe mantenerse estable.
    // Contrato documentado en docs/integrations/biometric-punches.md
    Route::post('/integrations/biometric/v1/punches', [AttendancePunchController::class, 'store'])
        ->middleware(['throttle:60,1', 'biometric.device']);
    // Heartbeat of the sync worker: liveness, completed syncs and pickup of on-demand sync requests
    Route::post('/integrations/biometric/v1/heartbeat', [BiometricHeartbeatController::class, 'store'])
        ->middleware(['throttle:60,1', 'biometric.device']);

    // Recepción de marcaciones desde el servicio de sincronización del dispositivo biométrico.
    // No usa Sanctum: el dispositivo se autentica con su propio token (middleware biometric.device).
    // Ruta versionada: el cliente es un servicio instalado en el hotel y su contrato debe mantenerse estable.
    // Contrato documentado en docs/integrations/biometric-punches.md
    Route::post('/integrations/biometric/v1/punches', [AttendancePunchController::class, 'store'])
        ->middleware(['throttle:60,1', 'biometric.device']);
    // Heartbeat of the sync worker: liveness, completed syncs and pickup of on-demand sync requests
    Route::post('/integrations/biometric/v1/heartbeat', [BiometricHeartbeatController::class, 'store'])
        ->middleware(['throttle:60,1', 'biometric.device']);

    // Cambio de contraseña
    Route::middleware(['auth:sanctum', 'abilities:password-change'])->group(function () {
        Route::post('/change-password', [AuthController::class, 'changePassword']);
    });


    // Rutas protegidas
    Route::middleware('auth:sanctum')->group(function () {

        Route::get('/user', function (Request $request) {
            return $request->user();
        })->middleware('auth:sanctum');

        // Menú del usuario filtrado por permisos
        Route::get('/me/menu', [MenuController::class, 'index']);
       
        Route::get('/lockers', [LockerController::class, 'index']);
        Route::post('/lockers', [LockerController::class, 'store']);
        Route::get('/lockers/{locker}', [LockerController::class, 'show'])->whereNumber('locker');
        Route::put('/lockers/{locker}', [LockerController::class, 'update'])->whereNumber('locker');
        Route::delete('/lockers/{locker}', [LockerController::class, 'destroy'])->whereNumber('locker');

        Route::group(['prefix' => 'padlocks'], function () {
            Route::apiResource('patterns', PadlockPatternController::class);
            
            Route::apiResource('/', PadlockController::class)->parameters(['' => 'padlock']);
        });
        
        Route::delete('assigns', [AssignController::class, 'destroyByCategory']);
        Route::apiResource('assigns', AssignController::class)->except([
            'update', 'show'
        ]);


        Route::put('employees/{employee}/resetPass', [EmployeeController::class, 'resetPass']);
        Route::put('employees/{employee}/changeBooleanField', [EmployeeController::class, 'changeBooleanField']);
        Route::put('employees/{employee}/changeStatus', [EmployeeController::class, 'changeStatus']);
        Route::get('employees/by-permission', [EmployeeController::class, 'byPermission']);
        Route::apiResource('employees', EmployeeController::class);

        Route::get('/permissions', [RoleController::class, 'allPermissions'])->middleware('role:admin');
        Route::get('/roles', [RoleController::class, 'index'])->middleware('role:admin');
        Route::post('/roles', [RoleController::class, 'store'])->middleware('role:admin');
        Route::get('/roles/permissions', [RoleController::class, 'getRolesPermissions'])->middleware('role:admin');
        Route::get('/roles/{role}', [RoleController::class, 'show'])->middleware('role:admin');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('role:admin');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('role:admin');

        // Scraper de datos de empleado desde IVSS/SENIAT
        Route::post('/scrape/employee', [ScraperController::class, 'scrapeEmployee']);
        Route::post('/scrape/seniat/captcha', [ScraperController::class, 'getSeniatCaptcha']);

        Route::apiResource('departments', DepartmentController::class);
        Route::apiResource('subdepartments', SubDepartmentController::class);
        Route::apiResource('positions', PositionController::class);
        Route::apiResource('events', EventController::class);
        Route::post('events/batch-banking', [EventController::class, 'batchBanking']);
        Route::apiResource('eventCategories', EventCategoryController::class);
        Route::apiResource('eventTemplates', EventTemplateController::class);
        Route::apiResource('locations', LocationController::class);
        Route::apiResource('shifts', ShiftController::class);

        Route::get('/schedule-plannings/{id}/history', [SchedulePlanningController::class, 'history']);
        Route::get('/schedule-plannings/filter-schedule', [SchedulePlanningController::class, 'filterSchedule']);
        Route::post('/schedule-plannings/autofill', [SchedulePlanningController::class, 'autofill']);
        Route::post('/schedule-plannings/toggle-autofill', [SchedulePlanningController::class, 'toggleAutofill']);
        Route::apiResource('schedule-plannings', SchedulePlanningController::class);
        Route::apiResource('schedules', ScheduleController::class);
        Route::get('/shifts/next-code/{department_id}', [ShiftController::class, 'getNextCodeData']);

        Route::get('vacations', [VacationController::class, 'index']);
        Route::post('vacations', [VacationController::class, 'store']);
        Route::put('vacations/{vacation}', [VacationController::class, 'update']);

        // Días no laborables decretados (carga manual de RRHH)
        Route::group(['prefix' => 'decreed-holidays'], function () {
            Route::get('/', [DecreedHolidayController::class, 'index']);
            Route::post('/', [DecreedHolidayController::class, 'store']);
            Route::delete('/{decreedHoliday}', [DecreedHolidayController::class, 'destroy'])->whereNumber('decreedHoliday');
        });

        // Prenómina semanal (viernes a jueves): resumen descriptivo de asistencia por empleado
        Route::group(['prefix' => 'attendance'], function () {
            Route::get('/prepayroll', [AttendancePrepayrollController::class, 'index']);
            // Consultar: daily punches detail by date range and department
            Route::get('/punches', [AttendancePunchQueryController::class, 'index']);
            // En Casa: snapshot of the staff inside the premises right now
            Route::get('/at-home', [AttendanceAtHomeController::class, 'index']);
            // Modificar: manual punch corrections with audit trail (permissions checked in each Form Request)
            Route::get('/employees', [AttendanceEmployeeController::class, 'index']);
            Route::get('/employees/{employee}/punches', [AttendancePunchCorrectionController::class, 'index'])
                ->whereNumber('employee');
            Route::post('/punches/manual', [AttendancePunchCorrectionController::class, 'store']);
            Route::patch('/punches/{punch}', [AttendancePunchCorrectionController::class, 'update'])
                ->whereNumber('punch');
            Route::post('/punches/{punch}/void', [AttendancePunchCorrectionController::class, 'void'])
                ->whereNumber('punch');
            // Last sync time and "Sincronizar ahora" (any attendance permission, checked in the controller)
            Route::get('/sync-status', [AttendanceSyncController::class, 'status']);
            Route::post('/sync', [AttendanceSyncController::class, 'store']);
        });

    

        Route::post('/logout', [AuthController::class, 'logout']);
        // Por Rol
        Route::middleware('role:admin|supervisor|employee|guest')->group(function () {
            // Route::post('/lockers', [LockerController::class, 'store']);
        });

        // Por permiso
        // Route::middleware('permission:view-locker')->group(function () {
            // Route::get('/lockers', [LockerController::class, 'index']);
            // Route::post('/lockers', [LockerController::class, 'store']);
            // Route::get('/lockers/{locker}', [LockerController::class, 'show'])->whereNumber('locker');
            // Route::put('/lockers/{locker}', [LockerController::class, 'update'])->whereNumber('locker');
        // });

    });