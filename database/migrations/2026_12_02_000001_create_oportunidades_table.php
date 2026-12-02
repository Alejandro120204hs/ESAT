<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Otra oportunidad en el Aula virtual para un estudiante en particular (decidido con el usuario el 01-12-2026):
 * - En una evaluación, "Dar otro intento": lo que respondió se guarda aquí (aciertos, nota, cuándo) y puede volver a
 *   responderla hasta `hasta`. Cuenta la mejor nota de sus intentos.
 * - En una actividad ya calificada, "Pedir corrección": la calificación anterior se guarda aquí y puede subir otro
 *   archivo hasta `hasta`; la nueva calificación reemplaza a la anterior.
 * Cada fila es una oportunidad que dio el docente, con su motivo; la última de un estudiante es la que rige.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oportunidades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evaluacion_id')->nullable()->constrained('evaluaciones')->restrictOnDelete();
            $table->foreignId('actividad_id')->nullable()->constrained('actividades')->restrictOnDelete();
            $table->foreignId('estudiante_id')->constrained('users')->restrictOnDelete();
            $table->string('motivo', 200);
            $table->dateTime('hasta');
            // Lo que tenía antes de la nueva oportunidad (null si no respondió o no entregó)
            $table->unsignedSmallInteger('aciertos')->nullable();
            $table->decimal('nota', 2, 1)->nullable();
            $table->dateTime('respondida_en')->nullable();
            $table->string('comentario', 1000)->nullable();
            $table->foreignId('otorgado_por')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['evaluacion_id', 'estudiante_id']);
            $table->index(['actividad_id', 'estudiante_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oportunidades');
    }
};
