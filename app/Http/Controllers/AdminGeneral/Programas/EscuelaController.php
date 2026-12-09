<?php

namespace App\Http\Controllers\AdminGeneral\Programas;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Programas\EscuelaRequest;
use App\Models\Academico\DocentePerfil;
use App\Models\Academico\Escuela;
use App\Models\Sistema\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Escuelas del catálogo (Admin). La sigla se genera al crearla y no cambia (los códigos de sus programas la usan).
 * Solo se elimina una escuela sin programas ni docentes.
 */
class EscuelaController extends Controller
{
    public function store(EscuelaRequest $request): JsonResponse
    {
        $nombre = $request->validated('nombre');
        $escuela = Escuela::create(['nombre' => $nombre, 'sigla' => Escuela::siglaLibre($nombre)]);
        Auditoria::registrar('crear', $escuela, "Creó la escuela {$escuela->nombre} ({$escuela->sigla}).");

        return response()->json(['mensaje' => "Se creó la escuela {$escuela->nombre} (sigla {$escuela->sigla})."], 201);
    }

    public function update(EscuelaRequest $request, Escuela $escuela): JsonResponse
    {
        $anterior = $escuela->nombre;
        $escuela->update(['nombre' => $request->validated('nombre')]);
        if ($escuela->wasChanged('nombre')) {
            Auditoria::registrar('editar', $escuela, "Renombró la escuela {$anterior} a {$escuela->nombre}.");
        }

        return response()->json(['mensaje' => "Se guardó la escuela {$escuela->nombre}."]);
    }

    public function destroy(Escuela $escuela): JsonResponse
    {
        $programas = $escuela->programas()->count();
        $docentes = DocentePerfil::where('escuela_id', $escuela->id)->count();
        if ($programas || $docentes) {
            return response()->json(['message' => "No se puede eliminar {$escuela->nombre}: tiene {$programas} carrera(s) y {$docentes} docente(s). Pásalos a otra escuela primero."], 422);
        }
        Auditoria::registrar('eliminar', $escuela, "Eliminó la escuela {$escuela->nombre}.");
        $escuela->delete();

        return response()->json(['mensaje' => "Se eliminó la escuela {$escuela->nombre}."]);
    }
}
