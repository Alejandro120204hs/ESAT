<?php

namespace App\Http\Controllers\Admin\Calificaciones;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Calificaciones\RepeticionRequest;
use App\Models\Academico\Calificacion;
use App\Models\Academico\Repeticion;
use App\Services\Academico\CalificacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

/**
 * Panel Admin › Calificaciones: la nota la pone el docente desde su panel; aquí se ven las notas por grupo y por
 * estudiante, los módulos sin nota y quién está listo para graduar. Lo único que escribe: la repetición de un módulo
 * perdido (en qué otro grupo lo repite; 01-12-2026).
 */
class CalificacionController extends Controller
{
    public function __construct(private CalificacionService $calificaciones) {}

    public function index(): View
    {
        return view('admin.calificaciones.index', $this->calificaciones->resumenSede($this->sedeId()));
    }

    public function asignarRepeticion(RepeticionRequest $request, Calificacion $calificacion): JsonResponse
    {
        $r = $this->calificaciones->asignarRepeticion($request->user(), $calificacion, $request->integer('curso_id'));
        $r->load('curso');

        return response()->json(['ok' => true, 'mensaje' => "Listo: repite {$calificacion->modulo->nombre} en el {$r->curso->nombre} ({$r->curso->codigo})."]);
    }

    public function quitarRepeticion(Repeticion $repeticion): JsonResponse
    {
        abort_unless((int) $repeticion->calificacion->matricula->sede_id === $this->sedeId(), 404);
        $this->calificaciones->quitarRepeticion($repeticion);

        return response()->json(['ok' => true, 'mensaje' => 'Se quitó la repetición.']);
    }

    private function sedeId(): int
    {
        $sedeId = auth()->user()->sedeTrabajoId();
        abort_if(! $sedeId, 403, 'Tu usuario no tiene una sede asignada.');

        return $sedeId;
    }
}
