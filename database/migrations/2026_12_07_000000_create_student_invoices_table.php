<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facturas de cargos adicionales con varias líneas.
 *
 * Antes cada cargo (student_charges) era una factura con un solo paquete. Ahora una factura
 * (student_invoices) agrupa una o varias líneas: cada línea es un paquete o servicio del catálogo
 * con su cantidad. student_charges sigue guardando el monto y las clases de cada línea (ya
 * multiplicados por la cantidad), así la deuda y las clases disponibles se calculan igual.
 *
 * Cada cargo existente pasa a ser su propia factura con el MISMO id, para que los números de
 * factura ya emitidos (INV-0001-005) no cambien.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->date('invoice_date');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('student_charges', function (Blueprint $table) {
            $table->foreignId('student_invoice_id')->nullable()->after('student_id')
                ->constrained('student_invoices')->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1)->after('description');
            $table->decimal('unit_price', 8, 2)->nullable()->after('quantity');
        });

        foreach (DB::table('student_charges')->orderBy('id')->get() as $c) {
            DB::table('student_invoices')->insert([
                'id' => $c->id,
                'student_id' => $c->student_id,
                'invoice_date' => $c->charge_date,
                'notes' => $c->notes,
                'created_at' => $c->created_at,
                'updated_at' => $c->updated_at,
            ]);
            DB::table('student_charges')->where('id', $c->id)->update([
                'student_invoice_id' => $c->id,
                'unit_price' => $c->amount,
            ]);
        }

        // MySQL keeps the auto increment after explicit ids; make sure new invoices start after them
        $max = (int) DB::table('student_invoices')->max('id');
        if ($max > 0 && DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE student_invoices AUTO_INCREMENT = ' . ($max + 1));
        }
    }

    public function down(): void
    {
        Schema::table('student_charges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('student_invoice_id');
            $table->dropColumn(['quantity', 'unit_price']);
        });

        Schema::dropIfExists('student_invoices');
    }
};
