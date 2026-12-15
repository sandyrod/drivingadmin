<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - Paquetes que incluyen "Road Test Appointment" y/o "Car for the Road Test": cada unidad comprada
 *   deja un Road Test por agendar. Los existentes se marcan por su nombre.
 * - Descuentos: por línea (student_charges) y sobre el total de la factura (student_invoices),
 *   en porcentaje o monto fijo. El descuento del total se reparte entre las líneas
 *   (invoice_discount_share), así student_charges.amount sigue siendo el neto de cada línea y los
 *   saldos se calculan igual que antes.
 * - Facturas anuladas (voided_at: se ven como ANULADAS, no cuentan en los saldos) y eliminadas
 *   (deleted_at, borrado lógico: no se muestran en ninguna pantalla ni cuentan en los saldos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('includes_road_test_appointment')->default(false)->after('includes_prelicensing');
            $table->boolean('includes_road_test_car')->default(false)->after('includes_road_test_appointment');
        });

        DB::table('packages')->where('name', 'like', '%road test appointment%')->update(['includes_road_test_appointment' => true]);
        DB::table('packages')->where('name', 'like', '%car for%road test%')->update(['includes_road_test_car' => true]);

        Schema::table('student_charges', function (Blueprint $table) {
            $table->string('discount_type', 10)->nullable()->after('unit_price');          // percent | amount
            $table->decimal('discount_value', 8, 2)->nullable()->after('discount_type');
            $table->decimal('discount_amount', 8, 2)->default(0)->after('discount_value');  // line discount
            $table->decimal('invoice_discount_share', 8, 2)->default(0)->after('discount_amount');
        });

        Schema::table('student_invoices', function (Blueprint $table) {
            $table->string('discount_type', 10)->nullable()->after('notes');
            $table->decimal('discount_value', 8, 2)->nullable()->after('discount_type');
            $table->decimal('discount_amount', 8, 2)->default(0)->after('discount_value');
            $table->timestamp('voided_at')->nullable()->after('discount_amount');
            $table->unsignedBigInteger('voided_by')->nullable()->after('voided_at');
            $table->softDeletes();
            $table->unsignedBigInteger('deleted_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_invoices', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn(['discount_type', 'discount_value', 'discount_amount', 'voided_at', 'voided_by', 'deleted_by']);
        });

        Schema::table('student_charges', function (Blueprint $table) {
            $table->dropColumn(['discount_type', 'discount_value', 'discount_amount', 'invoice_discount_share']);
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn(['includes_road_test_appointment', 'includes_road_test_car']);
        });
    }
};
