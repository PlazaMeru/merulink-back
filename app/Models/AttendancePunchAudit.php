<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One manual change on an attendance punch: who made it, when, why, and the values before/after.
 */
class AttendancePunchAudit extends Model
{
    public const CREATED = 'created';

    public const CORRECTED = 'corrected';

    public const VOIDED = 'voided';

    protected $fillable = [
        'attendance_punch_id',
        'action',
        'user_id',
        'reason',
        'before',
        'after',
    ];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
    ];

    public function punch(): BelongsTo
    {
        return $this->belongsTo(AttendancePunch::class, 'attendance_punch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
