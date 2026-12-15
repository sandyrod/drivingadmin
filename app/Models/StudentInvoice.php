<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Invoice of additional charges: one or more lines (packages or services with their quantity).
 * Each line is a StudentCharge; its amount is the net line total (quantity, line discount and its
 * share of the invoice discount included).
 *
 * Voided (voided_at): still shown, marked VOID, and left out of the balances.
 * Deleted (soft delete): not shown anywhere and left out of the balances.
 */
class StudentInvoice extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'student_id',
        'invoice_date',
        'notes',
        'discount_type',
        'discount_value',
        'discount_amount',
        'voided_at',
        'voided_by',
        'deleted_by',
    ];

    protected $casts = [
        'invoice_date' => 'date',
        'voided_at' => 'datetime',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function charges()
    {
        return $this->hasMany(StudentCharge::class)->orderBy('id');
    }

    /** Payments applied to this invoice. */
    public function payments()
    {
        return $this->hasMany(StudentPayment::class);
    }

    public function voidedBy()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /** Net total of the invoice (what it adds to the student's debt). */
    public function total(): float
    {
        return round((float) $this->charges->sum('amount'), 2);
    }

    /** Sum of the line totals before the invoice discount. */
    public function subtotal(): float
    {
        return round($this->total() + (float) $this->discount_amount, 2);
    }

    public function lessonsTotal(): int
    {
        return (int) $this->charges->sum('lessons');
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
            'amount' => $this->total(),
            'discount_amount' => (float) $this->discount_amount,
            'lessons' => $this->lessonsTotal(),
            'voided' => $this->isVoided(),
            'voided_at' => $this->voided_at?->format('Y-m-d'),
            'lines' => $this->charges->map(fn ($c) => [
                'description' => $c->description,
                'quantity' => (int) ($c->quantity ?: 1),
            ])->values()->all(),
        ];
    }
}
