<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BiometricDevice extends Model
{
    protected $fillable = [
        'name',
        'model',
        'serial_number',
        'location',
        // Hash SHA-256 del token del dispositivo (nunca el token en texto plano)
        'token_hash',
        'status',
        // Last completed full download from the device (reported by the heartbeat)
        'last_sync_at',
        // Pending on-demand sync request from the web, delivered once by the heartbeat
        'sync_requested_at',
        // Last contact from the sync worker (heartbeat or punch batch)
        'last_seen_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'status' => 'boolean',
        'last_sync_at' => 'datetime',
        'sync_requested_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function attendancePunches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class);
    }
}
