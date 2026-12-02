<?php

namespace App\Http\Controllers\Estudiante\Documentos;

use App\Http\Controllers\Controller;
use App\Http\Requests\Estudiante\Documentos\SubirRequest;
use App\Models\Academico\EstudianteDocumento;
use App\Services\Academico\DocumentosService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Panel Estudiante › Mis documentos (02-12-2026, decidido con el usuario): sube escaneados los documentos que pide la
 * matrícula; la administración de su sede los aprueba o los rechaza con motivo. Sin todos aprobados (o recibidos en papel)
 * no se matricula. Funciona también antes de tener matrícula: es justo cuando más se usa.
 */
class DocumentoController extends Controller
{
    public function __construct(private DocumentosService $documentos) {}

    public function index(): View
    {
        $u = auth()->user();

        return view('estudiante.documentos.index', [
            'documentos' => $u->documentos()->orderBy('id')->get()->map->datos()->values(),
        ]);
    }

    public function subir(SubirRequest $request, EstudianteDocumento $documento): JsonResponse
    {
        $this->documentos->subirEstudiante($request->user(), $documento, $request->file('archivo'));

        return response()->json(['ok' => true, 'mensaje' => "Subiste «{$documento->documento}». La administración de tu sede lo va a revisar."]);
    }

    public function archivo(EstudianteDocumento $documento): StreamedResponse
    {
        abort_unless($documento->estudiante_id === auth()->id(), 404);

        return $this->documentos->descargar($documento);
    }
}
