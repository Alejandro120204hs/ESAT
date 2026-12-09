<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Se quita la verificación pública de diplomas (lo pidió el usuario el 03-12-2026): el código ya no se usa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificados', function (Blueprint $t) {
            $t->dropUnique(['codigo']);
            $t->dropColumn('codigo');
        });
    }

    public function down(): void
    {
        Schema::table('certificados', function (Blueprint $t) {
            $t->string('codigo', 12)->nullable()->unique()->after('numero');
        });
    }
};
