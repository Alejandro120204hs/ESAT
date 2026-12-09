<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inscripción en línea (03-12-2026): el aspirante se inscribe desde el sitio público en una carrera, una sede y una jornada;
 * queda con su cuenta de estudiante y la administración de esa sede lo matricula en un grupo (o descarta la inscripción con
 * motivo). Una inscripción pendiente por estudiante.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inscripciones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('estudiante_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('programa_id')->constrained('programas')->restrictOnDelete();
            $t->foreignId('sede_id')->constrained('sedes')->restrictOnDelete();
            $t->string('jornada', 30);
            $t->enum('estado', ['pendiente', 'matriculada', 'descartada'])->default('pendiente');
            $t->string('motivo', 255)->nullable();                 // por qué se descartó
            $t->foreignId('atendido_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('atendido_en')->nullable();
            $t->timestamps();
            $t->index(['sede_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inscripciones');
    }
};
