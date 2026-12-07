<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Día no laborable decretado por el gobierno y cargado manualmente por RRHH.
 */
class DecreedHoliday extends Model
{
    protected $fillable = [
        'date',
        'title',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
    ];
}
