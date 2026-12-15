<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abonos aplicados a una factura adicional (student_invoice_id, opcional) y borrado lógico de abonos.
 * Al eliminar una factura se eliminan (lógicamente) sus abonos y el saldo del estudiante se ajusta.
 * Los abonos sin factura son abonos al saldo general, como hasta ahora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_payments', function (Blueprint $table) {
            $table->foreignId('student_invoice_id')->nullable()->after('student_id')
                ->constrained('student_invoices')->nullOnDelete();
            $table->softDeletes();
            $table->unsignedBigInteger('deleted_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('student_invoice_id');
            $table->dropSoftDeletes();
            $table->dropColumn('deleted_by');
        });
    }
};
