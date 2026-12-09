<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documentos que el docente le entrega a ESAT al contratarlo (decidido con el usuario el 01-12-2026; la lista está en
 * DocenteDocumento::LISTA). Una fila por documento que la administración de la sede ya marcó: recibido (con su fecha) o "no
 * aplica"; sin fila = pendiente. Los antecedentes vencen al año de su fecha. Faltar uno solo avisa: no bloquea nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('docente_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('docente_id')->constrained('users')->cascadeOnDelete();
            $table->string('documento', 120);
            $table->date('entregado_en')->nullable();
            $table->boolean('no_aplica')->default(false);
            $table->timestamps();
            $table->unique(['docente_id', 'documento']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('docente_documentos');
    }
};
