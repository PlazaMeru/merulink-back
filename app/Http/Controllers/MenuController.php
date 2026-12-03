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

use App\Helpers\ApiResponseHelper;
use App\Helpers\PermissionHelper;
use App\Services\MenuService;
use Illuminate\Http\Request;

class MenuController extends Controller
{
    /**
     * Menú del usuario autenticado, filtrado por sus permisos.
     *
     * El frontend solo renderiza lo que devuelve este endpoint; no filtra.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Usuario de emergencia recibe permisos FIJOS sobre empleados.
        // Resto de usuarios: permisos del role_snapshot.
        $permissions = $user->username === config('app.emergency_user')
            ? PermissionHelper::emergencyEmployeePermissions()
            : ($user->employee?->roleSnapshot?->permissions ?? []);

        $menu = (new MenuService())->visibleFor($permissions);

        return ApiResponseHelper::createResponse('ok', 'menu_fetched', 'Menú obtenido', $menu);
    }
}
