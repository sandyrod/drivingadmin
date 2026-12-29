<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Lesson extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_NO_SHOW = 'no_show';

    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_NO_SHOW,
    ];

    public const TYPE_LESSON = 'lesson';
    public const TYPE_ROAD_TEST = 'road_test';
    public const TYPE_PRE_LICENSING = 'pre_licensing';

    public const TYPES = [self::TYPE_LESSON, self::TYPE_ROAD_TEST, self::TYPE_PRE_LICENSING];

    /** Length of the Pre-Licensing course (one 5-hour class). It doesn't use package lessons. */
    public const PRE_LICENSING_MINUTES = 300;

    /** Durations (minutes) for a road test appointment. Road tests don't use package lessons. */
    public const ROAD_TEST_DURATIONS = [30, 45, 60, 90, 120];

    /** Minimum free time (minutes) between a road test and any other lesson, before and after. */
    public const ROAD_TEST_GAP_MINUTES = 60;

    /** Length of one driving lesson ("hora de servicio"), in minutes. */
    public const SLOT_MINUTES = 45;

    /** Durations (minutes) that can be booked: 1 to 4 consecutive lessons. */
    public const DURATIONS = [45, 90, 135, 180];

    protected $fillable = [
        'student_id',
        'instructor_id',
        'vehicle_id',
        'type',
        'location',
        'starts_at',
        'ends_at',
        'duration_minutes',
        'status',
        'notes',
        'cancel_reason',
        'cancelled_by',
        'cancelled_at',
        'calendar_sequence',
        'reminder_sent_at',
        'final_reminder_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'duration_minutes' => 'integer',
            'calendar_sequence' => 'integer',
            'reminder_sent_at' => 'datetime',
            'final_reminder_sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function student()
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function instructor()
    {
        return $this->belongsTo(Instructor::class)->withTrashed();
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    /** Lessons that occupy time and package hours (everything except cancelled). */
    public function scopeActive($query)
    {
        return $query->where('status', '!=', self::STATUS_CANCELLED);
    }

    /** Driving lessons that use the student's package (road tests and cancelled lessons don't). */
    public function scopeUsingPackage($query)
    {
        return $query->active()->where('type', self::TYPE_LESSON);
    }

    /**
     * Cancel the lesson keeping the audit trail: reason, who cancelled it and when (school time).
     * The calendar sequence goes up so the calendar invitations get the cancellation.
     */
    public function cancel(?string $reason, string $by): void
    {
        $this->update([
            'status' => self::STATUS_CANCELLED,
            'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            'cancelled_by' => mb_substr($by, 0, 150),
            'cancelled_at' => now(config('app.school_timezone'))->format('Y-m-d H:i:s'),
            'calendar_sequence' => $this->calendar_sequence + 1,
        ]);
    }

    public function isRoadTest(): bool
    {
        return $this->type === self::TYPE_ROAD_TEST;
    }

    public function isPreLicensing(): bool
    {
        return $this->type === self::TYPE_PRE_LICENSING;
    }

    /** Google Maps link for the road test site. */
    public static function googleMapsUrl(string $address): string
    {
        return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);
    }

    /** Apple Maps (iPhone) link for the road test site. */
    public static function appleMapsUrl(string $address): string
    {
        return 'https://maps.apple.com/?q=' . rawurlencode($address);
    }

    /** Lessons that overlap the [start, end) interval. */
    public function scopeOverlapping($query, string $start, string $end)
    {
        return $query->where('starts_at', '<', $end)->where('ends_at', '>', $start);
    }

    public function toDashboardArray(): array
    {
        $student = $this->student;
        $instructor = $this->instructor;
        $vehicle = $this->vehicle;

        return [
            'id' => 'CLS-' . str_pad($this->id, 4, '0', STR_PAD_LEFT),
            'db_id' => $this->id,
            'student_id' => $this->student_id,
            'student_name' => $student ? trim($student->first_name . ' ' . $student->last_name) : __('Estudiante Eliminado'),
            'instructor_id' => $this->instructor_id,
            'instructor_name' => $instructor ? trim($instructor->first_name . ' ' . $instructor->last_name) : __('Instructor Eliminado'),
            'vehicle' => $vehicle ? ($vehicle->brand . ' [' . $vehicle->plate . ']') : null,
            'date' => $this->starts_at->format('Y-m-d'),
            'time' => $this->starts_at->format('H:i'),
            'end_time' => $this->ends_at->format('H:i'),
            'duration_minutes' => (int) $this->duration_minutes,
            'type' => $this->type ?? self::TYPE_LESSON,
            'location' => $this->location,
            'status' => $this->status,
            'notes' => $this->notes,
            'cancel_reason' => $this->cancel_reason,
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->format('Y-m-d H:i'),
        ];
    }
}
