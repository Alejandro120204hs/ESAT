<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Repetir un módulo perdido (decidido con el usuario el 01-12-2026): quien pierde también la habilitación lo repite en otro
 * grupo de la misma carrera que lo vaya a dictar, sin costo. La administración de la sede lo asigna en Calificaciones; el
 * docente de ese grupo lo ve en sus listas en las clases de ese módulo y le pone una sola nota (sin habilitación). Si la
 * pierde, se le asigna otra: cada fila es un intento y la última es la que cuenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repeticiones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calificacion_id')->constrained('calificaciones')->restrictOnDelete();
            $table->foreignId('curso_id')->constrained('cursos')->restrictOnDelete();
            $table->decimal('nota', 2, 1)->nullable();
            $table->date('fecha_nota')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('asignado_por')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index('curso_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repeticiones');
    }
};
