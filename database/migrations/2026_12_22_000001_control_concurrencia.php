<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recaudos', function (Blueprint $table) {
            $table->uuid('operacion')->nullable()->unique();
            $table->index(['metodo_pago', 'referencia', 'anulado_en']);
        });
        Schema::table('cursos', function (Blueprint $table) {
            $table->unsignedBigInteger('version_asistencia')->default(0);
            $table->unsignedBigInteger('version_notas')->default(0);
        });
    }
};
