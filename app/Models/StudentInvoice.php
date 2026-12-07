<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Invoice of additional charges: one or more lines (packages or services with their quantity).
 * Each line is a StudentCharge; its amount and lessons already include the quantity.
 */
class StudentInvoice extends Model
{
    protected $fillable = [
        'student_id',
        'invoice_date',
        'notes',
    ];

    protected $casts = [
        'invoice_date' => 'date',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function charges()
    {
        return $this->hasMany(StudentCharge::class)->orderBy('id');
    }

    /** Invoice number: the student's invoice number plus the invoice id. */
    public function getNumberAttribute(): string
    {
        return 'INV-' . str_pad($this->student_id, 4, '0', STR_PAD_LEFT) . '-' . str_pad($this->id, 3, '0', STR_PAD_LEFT);
    }

    public function toDashboardArray(): array
    {
        return [
            'db_id' => $this->id,
            'number' => $this->number,
            'date' => $this->invoice_date?->format('Y-m-d'),
            'notes' => $this->notes,
            'amount' => round((float) $this->charges->sum('amount'), 2),
            'lessons' => (int) $this->charges->sum('lessons'),
        ];
    }
}
