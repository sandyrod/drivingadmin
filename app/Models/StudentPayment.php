<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Payment (abono). It may be applied to an additional invoice (student_invoice_id); deleting that
 * invoice deletes its payments too (soft delete: they are no longer shown nor counted).
 */
class StudentPayment extends Model
{
    use HasFactory, SoftDeletes;

    /** Payment methods as shown on invoices and receipts. */
    public const METHOD_LABELS = [
        'Cash' => 'Efectivo',
        'Credit Card' => 'Tarjeta de Crédito',
        'Zelle' => 'Zelle',
        'Venmo' => 'Venmo',
        'Check' => 'Cheque',
    ];

    protected $fillable = [
        'student_id',
        'student_invoice_id',
        'amount',
        'payment_method',
        'payment_date',
        'remaining_debt',
        'notes',
    ];

    /**
     * Get the student that owns the payment.
     */
    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function invoice()
    {
        return $this->belongsTo(StudentInvoice::class, 'student_invoice_id')->withTrashed();
    }

    /** Shape used by the admin dashboard JS. */
    public function toDashboardArray(): array
    {
        $student = $this->student;

        return [
            'id' => 'ABO-' . str_pad($this->id, 4, '0', STR_PAD_LEFT),
            'db_id' => $this->id,
            'student_id' => $this->student_id,
            'student_name' => $student ? ($student->first_name . ' ' . $student->last_name) : __('Estudiante Eliminado'),
            'invoice_id' => $this->student_invoice_id,
            'invoice_number' => $this->invoice?->number,
            'amount' => (float) $this->amount,
            'payment_method' => $this->payment_method,
            'payment_date' => date('Y-m-d', strtotime($this->payment_date)),
            'remaining_debt' => (float) $this->remaining_debt,
            'notes' => $this->notes,
        ];
    }
}
