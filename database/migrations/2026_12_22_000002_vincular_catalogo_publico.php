<?php

use App\Support\CatalogoAfiche;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['escuelas', 'programas'] as $tabla) {
            Schema::table($tabla, fn (Blueprint $table) => $table->string('slug_publico', 160)->nullable()->unique());
        }
        // Asociar una sola vez, sin volver a inferir el contenido al cambiar nombres en el panel.
        $escuelas = DB::table('escuelas')->pluck('id', 'nombre');
        $programas = DB::table('programas')->get(['id', 'nombre'])->groupBy(fn ($p) => CatalogoAfiche::clave($p->nombre));
        foreach (config('sitio.escuelas') as $escuela) {
            if ($id = $escuelas->get($escuela['corto'])) {
                DB::table('escuelas')->where('id', $id)->update(['slug_publico' => $escuela['slug']]);
            }
            foreach ($escuela['programas'] as [$nombre, $slug]) {
                $coinciden = $programas->get(CatalogoAfiche::clave($nombre));
                if ($coinciden?->count() === 1) {
                    DB::table('programas')->where('id', $coinciden->first()->id)->update(['slug_publico' => $slug]);
                }
            }
        }
    }
};
