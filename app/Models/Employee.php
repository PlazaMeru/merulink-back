<?php

namespace App\Models;

use App\Models\Department;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    protected $fillable = [
        'ci',
        'num_employee',
        // ID del empleado en el dispositivo biométrico
        'biometric_id',
        'first_name',
        'second_name',
        'last_name',
        'second_last_name',
        'birthdate',
        'place_of_birth',
        'nationality',
        'sex',
        'marital_status',
        'blood_type',
        'email',
        'mobile_phone',
        'home_phone',
        'address',
        'city_address',
        'department_id',
        'position_id',
        'status',
        'use_meru_link',
        'use_hid_card',
        'use_locker',
        'use_transport',
        'retire_date',
    ];

    protected static function booted(): void
    {
        // Al asignar o cambiar el ID biométrico, vincula las marcaciones que llegaron antes sin empleado
        static::saved(function (Employee $employee) {
            if (blank($employee->biometric_id)) {
                return;
            }

            if ($employee->wasRecentlyCreated || $employee->wasChanged('biometric_id')) {
                AttendancePunch::query()
                    ->whereNull('employee_id')
                    ->where('device_user_id', $employee->biometric_id)
                    ->update(['employee_id' => $employee->id]);
            }
        });
    }

    public function assignment(): HasOne
    {
        return $this->hasOne(Assign::class);
    }

    public function department() : BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function position() {
        return $this->belongsTo(Position::class);
    }

    public function emergencyContacts() : hasMany
    {
        return $this->hasMany(EmergencyContact::class);
    }

    public function bankInformation() : HasMany
    {
        return $this->hasMany(BankInformation::class);
    }

    public function vacations() : HasMany 
    {
        return $this->hasMany(Vacation::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(Schedule::class);
    }

    public function attendancePunches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class);
    }

    public function employeePeriods()
    {
        return $this->hasMany(EmployeePeriod::class);
    }

    /**
     * Último periodo laboral del empleado (el más reciente por id).
     */
    public function latestEmployeePeriod(): HasOne
    {
        return $this->hasOne(EmployeePeriod::class)->latestOfMany();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function roleSnapshot(): HasOne
    {
        return $this->hasOne(RoleSnapshot::class);
    }
}
