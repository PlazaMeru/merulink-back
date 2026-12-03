<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendancePunch extends Model
{
    public const SOURCE_BIOMETRIC = 'biometric';

    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        // Null for manual punches
        'biometric_device_id',
        'device_user_id',
        'employee_id',
        // Hora local del dispositivo, sin conversión de zona horaria
        'punched_at',
        'verify_method',
        'record_type',
        // 'biometric' (dispositivo) o 'manual'
        'source',
        'voided_at',
        'voided_by',
        'void_reason',
        'replaces_punch_id',
        'created_by',
    ];

    protected $casts = [
        'punched_at' => 'datetime',
        'record_type' => 'integer',
        'voided_at' => 'datetime',
    ];

    /**
     * Punches the attendance engine takes into account (not voided).
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function biometricDevice(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function replacesPunch(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_punch_id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(AttendancePunchAudit::class);
    }
}
