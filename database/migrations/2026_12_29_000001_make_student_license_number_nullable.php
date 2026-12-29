<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las fotos del permiso se pueden subir antes de conocer el número del permiso,
 * así que el registro del permiso puede existir sin número ni clase.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('student_licenses', function (Blueprint $table) {
            $table->string('license_number', 50)->nullable()->change();
            $table->string('license_class', 10)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Permisos sin número no se pueden conservar con la columna obligatoria
        DB::table('student_licenses')->whereNull('license_number')->delete();
        DB::table('student_licenses')->whereNull('license_class')->update(['license_class' => '']);

        Schema::table('student_licenses', function (Blueprint $table) {
            $table->string('license_number', 50)->nullable(false)->change();
            $table->string('license_class', 10)->nullable(false)->change();
        });
    }
};
