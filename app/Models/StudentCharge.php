<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of an additional invoice (StudentInvoice): a package or service bought after enrollment.
 * amount and lessons are the line totals (unit price / package lessons × quantity).
 */
class StudentCharge extends Model
{
    protected $fillable = [
        'student_id',
        'student_invoice_id',
        'package_id',
        'description',
        'quantity',
        'unit_price',
        'discount_type',
        'discount_value',
        'discount_amount',
        'invoice_discount_share',
        'lessons',
        'amount',
        'charge_date',
        'notes',
    ];

    protected $casts = [
        'charge_date' => 'date',
        'quantity' => 'integer',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    public function invoice()
    {
        return $this->belongsTo(StudentInvoice::class, 'student_invoice_id');
    }

    /** Number of the invoice the line belongs to. */
    public function getNumberAttribute(): string
    {
        return 'INV-' . str_pad($this->student_id, 4, '0', STR_PAD_LEFT) . '-'
            . str_pad($this->student_invoice_id ?? $this->id, 3, '0', STR_PAD_LEFT);
    }

    public function toDashboardArray(): array
    {
        return [
            'db_id' => $this->id,
            'invoice_id' => $this->student_invoice_id ?? $this->id,
            'number' => $this->number,
            'date' => $this->charge_date?->format('Y-m-d'),
            'description' => $this->description,
            'quantity' => (int) ($this->quantity ?: 1),
            'lessons' => (int) $this->lessons,
            'amount' => (float) $this->amount,
            'notes' => $this->invoice?->notes ?? $this->notes,
        ];
    }
}
