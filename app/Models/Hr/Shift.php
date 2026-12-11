<?php

namespace App\Models\Hr;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Shift extends Model
{
    use HasFactory;

    protected $table = 'hr_shifts';

    protected $fillable = [
        'name',
        'start_time',
        'end_time',
        'break_start',
        'break_end',
        'grace_minutes',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'start_time' => 'datetime:H:i',
        'end_time' => 'datetime:H:i',
    ];

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * Check if a given time is late based on shift start time and grace period
     */
    public function isLate($checkInTime)
    {
        $shiftStart = \Carbon\Carbon::parse($this->start_time)->format('H:i:s');
        $shiftEnd = \Carbon\Carbon::parse($this->end_time)->format('H:i:s');

        return app(\App\Services\AttendanceCalculationService::class)
            ->calculateLateMinutes($checkInTime, $shiftStart, $this->grace_minutes, $shiftEnd) > 0;
    }

    /**
     * Calculate late minutes
     */
    public function getLateMinutes($checkInTime)
    {
        $shiftStart = \Carbon\Carbon::parse($this->start_time)->format('H:i:s');
        $shiftEnd = \Carbon\Carbon::parse($this->end_time)->format('H:i:s');

        return app(\App\Services\AttendanceCalculationService::class)
            ->calculateLateMinutes($checkInTime, $shiftStart, 0, $shiftEnd);
    }

    /**
     * Check if early leave
     */
    public function isEarlyLeave($checkOutTime)
    {
        $shiftEnd = \Carbon\Carbon::parse($this->end_time)->format('H:i:s');
        $shiftStart = \Carbon\Carbon::parse($this->start_time)->format('H:i:s');

        return app(\App\Services\AttendanceCalculationService::class)
            ->calculateEarlyDepartureMinutes($checkOutTime, $shiftEnd, $shiftStart) > 0;
    }

    /**
     * Get default shift
     */
    public static function getDefault()
    {
        return self::where('is_default', true)->first();
    }
}
