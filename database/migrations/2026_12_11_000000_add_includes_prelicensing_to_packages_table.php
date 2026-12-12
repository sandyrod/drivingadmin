<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paquetes que incluyen el curso Pre-Licensing (clase de 5 horas).
 *
 * Cada unidad comprada de un paquete marcado da derecho a agendar una clase Pre-Licensing
 * (lessons.type = 'pre_licensing'), que no descuenta clases de manejo.
 * Los paquetes existentes con "Pre-Licensing" en el nombre quedan marcados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('includes_prelicensing')->default(false)->after('lessons');
        });

        DB::table('packages')
            ->where(fn ($q) => $q->where('name', 'like', '%pre-licens%')
                ->orWhere('name', 'like', '%pre licens%')
                ->orWhere('name', 'like', '%prelicens%'))
            ->update(['includes_prelicensing' => true]);
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('includes_prelicensing');
        });
    }
};
