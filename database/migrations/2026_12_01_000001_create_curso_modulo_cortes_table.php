<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hasta dónde llegó cada módulo de un grupo (HALLAZGOS DC1, decidido con el usuario el 01-12-2026). Las fechas de los
 * módulos se calculan repartiendo las clases según las horas; antes de un cambio que mueve las clases (horario, "No hubo
 * clase", asistencia en un festivo, duración de la carrera) se guarda lo ya pasado y solo se reparte lo que falta.
 * - fin: el último día de un módulo que ya terminó (no cambia).
 * - visto_hasta: el módulo que iba en curso no termina antes de este día (sus clases ya dictadas siguen siendo suyas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('curso_modulo_cortes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('curso_id')->constrained('cursos')->cascadeOnDelete();
            $table->foreignId('programa_modulo_id')->constrained('programa_modulos')->cascadeOnDelete();
            $table->date('fin')->nullable();
            $table->date('visto_hasta')->nullable();
            $table->timestamps();
            $table->unique(['curso_id', 'programa_modulo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('curso_modulo_cortes');
    }
};
