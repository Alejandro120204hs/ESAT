<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El Aula virtual cuenta en la nota del módulo (decidido con el usuario el 01-12-2026): en cada módulo de su grupo el
 * docente elige cuánto pesa el Aula (0, 10, 20, 30, 40 o 50 %; sin fila = 0 %, como antes). La nota del módulo
 * (calificaciones.nota) = promedio del Aula × peso + nota del docente × el resto. Se guardan las partes para mostrarlas y
 * recalcular: nota_docente (lo que escribió), nota_aula (el promedio con el que se calculó) y peso_aula.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('curso_modulo_pesos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('curso_id')->constrained('cursos')->cascadeOnDelete();
            $table->foreignId('programa_modulo_id')->constrained('programa_modulos')->cascadeOnDelete();
            $table->unsignedTinyInteger('peso_aula');
            $table->timestamps();
            $table->unique(['curso_id', 'programa_modulo_id']);
        });
        Schema::table('calificaciones', function (Blueprint $table) {
            $table->decimal('nota_docente', 2, 1)->nullable()->after('nota');
            $table->decimal('nota_aula', 2, 1)->nullable()->after('nota_docente');
            $table->unsignedTinyInteger('peso_aula')->nullable()->after('nota_aula');
        });
    }

    public function down(): void
    {
        Schema::table('calificaciones', function (Blueprint $table) {
            $table->dropColumn(['nota_docente', 'nota_aula', 'peso_aula']);
        });
        Schema::dropIfExists('curso_modulo_pesos');
    }
};
