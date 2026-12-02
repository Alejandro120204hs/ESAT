<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documentos escaneados (decidido con el usuario el 02-12-2026): el estudiante y el docente suben sus documentos desde su
 * panel y la administración (o el Admin) los aprueba o los rechaza con motivo. También se pueden seguir entregando en papel
 * (entregado_en sin archivo). entregado_en sigue siendo "aprobado / recibido" (lo que exige la matrícula).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['estudiante_documentos', 'docente_documentos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $t) use ($tabla) {
                $t->string('archivo_path')->nullable()->after('entregado_en');
                $t->string('archivo_nombre')->nullable()->after('archivo_path');
                $t->unsignedInteger('archivo_tamano')->nullable()->after('archivo_nombre');
                $t->timestamp('subido_en')->nullable()->after('archivo_tamano');
                if ($tabla === 'docente_documentos') {
                    // La fecha que dice el documento subido (los antecedentes vencen al año de esa fecha)
                    $t->date('fecha_documento')->nullable()->after('subido_en');
                }
                $t->timestamp('revisado_en')->nullable();
                $t->foreignId('revisado_por')->nullable()->constrained('users')->restrictOnDelete();
                $t->string('motivo_rechazo', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['estudiante_documentos', 'docente_documentos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $t) use ($tabla) {
                $t->dropConstrainedForeignId('revisado_por');
                $t->dropColumn(array_merge(['archivo_path', 'archivo_nombre', 'archivo_tamano', 'subido_en', 'revisado_en', 'motivo_rechazo'],
                    $tabla === 'docente_documentos' ? ['fecha_documento'] : []));
            });
        }
    }
};
