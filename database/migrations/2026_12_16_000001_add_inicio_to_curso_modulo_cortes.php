<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fecha de inicio de un módulo fijada por la administración (decidido con el usuario el 16-12-2026). Las fechas de los
 * módulos se sugieren repartiendo las clases del grupo según las horas; si la administración fija el inicio de un módulo
 * que todavía no empieza, ese módulo arranca en la primera clase desde ese día y los siguientes se reacomodan desde ahí
 * (CalificacionService::fechasModulos). Va en la misma fila de corte del módulo (una por grupo y módulo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('curso_modulo_cortes', function (Blueprint $table) {
            $table->date('inicio')->nullable()->after('programa_modulo_id');
        });
    }

    public function down(): void
    {
        Schema::table('curso_modulo_cortes', function (Blueprint $table) {
            $table->dropColumn('inicio');
        });
    }
};
