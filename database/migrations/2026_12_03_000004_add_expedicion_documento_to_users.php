<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fecha y lugar de expedición del documento (pedido por el usuario el 03-12-2026): en todos los formularios que registran
 * una persona. Lugar = departamento + municipio de Colombia; con pasaporte, el país (departamento null). Null en las
 * cuentas anteriores: se pide la próxima vez que se editen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->date('fecha_expedicion')->nullable()->after('numero_documento');
            $t->string('departamento_expedicion', 100)->nullable()->after('fecha_expedicion');
            $t->string('lugar_expedicion', 100)->nullable()->after('departamento_expedicion');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['fecha_expedicion', 'departamento_expedicion', 'lugar_expedicion']);
        });
    }
};
