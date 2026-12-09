<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certificados de grado (decidido con el usuario el 03-12-2026): el diploma firmado de una carrera terminada (matrícula
 * graduada). Lo sube escaneado la administración de la sede o el Admin; el estudiante lo descarga desde su panel. Uno
 * por matrícula. (El código de verificación que tenía se quitó con 2026_12_03_000003.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificados', function (Blueprint $t) {
            $t->id();
            $t->foreignId('matricula_id')->unique()->constrained('matriculas')->restrictOnDelete();
            $t->string('numero', 20)->unique();             // CG-AAAA-NNNNN
            $t->string('codigo', 12)->unique();             // para verificar en la página pública
            $t->date('fecha_grado');
            $t->string('archivo_path');
            $t->string('archivo_nombre');
            $t->unsignedInteger('archivo_tamano');
            $t->foreignId('subido_por')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificados');
    }
};
