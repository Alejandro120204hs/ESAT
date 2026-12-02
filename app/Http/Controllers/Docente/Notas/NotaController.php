<?php

namespace App\Http\Controllers\Docente\Notas;

use App\Http\Controllers\Controller;
use App\Http\Requests\Docente\Notas\NotasRequest;
use App\Http\Requests\Docente\Notas\PesoAulaRequest;
use App\Models\Academico\ProgramaModulo;
use App\Services\Academico\PanelDocenteService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

/**
 * Panel Docente › Notas: el docente pone y corrige la nota de cada módulo y la habilitación
 * (Admin › Calificaciones solo la consulta).
 */
class NotaController extends Controller
{
    public function __construct(private PanelDocenteService $panel) {}

    public function index(): View
    {
        return view('docente.notas.index', ['datos' => $this->panel->datos(auth()->user())]);
    }

    public function store(NotasRequest $request, string $curso, ProgramaModulo $modulo): JsonResponse
    {
        $mensaje = $this->panel->guardarNotas($request->user(), $request->curso(), $modulo, $request->notas());

        return response()->json(['ok' => true, 'mensaje' => $mensaje, 'notas' => $this->panel->notasDelModulo($request->curso()->fresh(), $modulo->id)]);
    }

    /** Cuánto vale el Aula virtual en la nota del módulo (01-12-2026): recalcula las notas que ya están puestas. */
    public function peso(PesoAulaRequest $request, string $curso, ProgramaModulo $modulo): JsonResponse
    {
        $mensaje = $this->panel->cambiarPeso($request->user(), $request->curso(), $modulo, $request->integer('peso'));

        return response()->json(['ok' => true, 'mensaje' => $mensaje, 'notas' => $this->panel->notasDelModulo($request->curso(), $modulo->id)]);
    }
}
