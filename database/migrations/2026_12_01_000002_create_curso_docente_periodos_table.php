<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quién dictó cada grupo y cuándo (decidido con el usuario el 01-12-2026). curso_docente sigue siendo el docente de hoy
 * (uno por grupo); aquí queda cada paso con desde (incluido) y hasta (sin incluir; null = sigue a cargo). Quien ya no
 * tiene el grupo lo sigue viendo en su panel como solo consulta, con lo de esas fechas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('curso_docente_periodos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('curso_id')->constrained('cursos')->cascadeOnDelete();
            $table->foreignId('docente_id')->constrained('users')->restrictOnDelete();
            $table->date('desde');
            $table->date('hasta')->nullable();
            $table->timestamps();
            $table->index(['docente_id', 'hasta']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('curso_docente_periodos');
    }
};
