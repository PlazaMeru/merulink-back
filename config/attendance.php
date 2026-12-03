<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Reglas del cálculo de asistencia
    |--------------------------------------------------------------------------
    | Todas las horas se interpretan en hora local del hotel. Las marcaciones
    | (attendance_punches.punched_at) se guardan como hora local sin zona, por
    | lo que nunca deben compararse con now() en UTC.
    */

    // Zona horaria local del hotel (Venezuela), para calcular "ahora" cuando haga falta.
    'timezone' => 'America/Caracas',

    // Franja nocturna (cruza la medianoche).
    // Interpretación actual del art. 173 LOTTT; NO verificada contra el texto oficial.
    'night_band' => [
        'start' => '19:00',
        'end' => '05:00',
    ],

    // Una jornada mixta con MÁS de estos minutos nocturnos se considera nocturna.
    // CONFIRMADO: art. 173 LOTTT (análisis Clyde & Co 2026).
    'mixed_night_threshold_minutes' => 240,

    // Minutos de gracia antes de contar retardo; superada la tolerancia se cuenta el retardo completo.
    // Regla del hotel, pendiente de aprobación de RRHH.
    'late_tolerance_minutes' => 15,

    // Ventana alrededor del turno programado dentro de la cual una marcación pertenece a ese turno.
    // Regla del hotel, pendiente de aprobación de RRHH.
    'shift_window' => [
        'before_minutes' => 180,
        'after_minutes' => 360,
    ],

    // Minutos mínimos trabajados (en pares entrada/salida) para que un día cuente como trabajado.
    // Regla del hotel, pendiente de aprobación de RRHH.
    'min_worked_minutes_for_day' => 1,

    // "En Casa": horas máximas que una entrada sin salida y sin horario se considera vigente
    // (con horario, la entrada vence al cerrar shift_window.after_minutes tras el fin del turno).
    // Evita mostrar dentro a quien olvidó marcar la salida. Regla del hotel, pendiente de aprobación de RRHH.
    'open_entry_max_hours' => 16,

];
