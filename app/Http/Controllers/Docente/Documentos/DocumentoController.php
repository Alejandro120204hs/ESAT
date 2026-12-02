<?php

namespace App\Http\Controllers\Docente\Documentos;

use App\Http\Controllers\Controller;
use App\Http\Requests\Docente\Documentos\SubirRequest;
use App\Models\Academico\DocenteDocumento;
use App\Services\Academico\DocumentosService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Panel Docente › Mis documentos (02-12-2026, decidido con el usuario): los documentos de su contratación
 * (DocenteDocumento::LISTA). Los sube escaneados y la administración de su sede los aprueba o los rechaza con motivo.
 */
class DocumentoController extends Controller
{
    public function __construct(private DocumentosService $documentos) {}

    public function index(): View
    {
        return view('docente.documentos.index', ['documentos' => DocenteDocumento::de(auth()->user()->documentosDocente()->get(), today())]);
    }

    public function subir(SubirRequest $request): JsonResponse
    {
        $nombre = $request->input('documento');
        $this->documentos->subirDocente($request->user(), $nombre, $request->input('fecha'), $request->file('archivo'));

        return response()->json(['ok' => true, 'mensaje' => "Subiste «{$nombre}». La administración de tu sede lo va a revisar."]);
    }

    public function archivo(DocenteDocumento $documento): StreamedResponse
    {
        abort_unless($documento->docente_id === auth()->id(), 404);

        return $this->documentos->descargar($documento);
    }
}
