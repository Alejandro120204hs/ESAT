<?php

namespace App\Http\Controllers\Admin\Matriculas;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Matriculas\CertificadoRequest;
use App\Models\Finanzas\Matricula;
use App\Services\Academico\CertificadoService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Matrículas › diploma de grado (03-12-2026, decidido con el usuario): la administración de la sede (o el Admin al entrar a la
 * sede) sube el diploma firmado de una carrera terminada y lo descarga. Solo matrículas de su sede.
 */
class CertificadoController extends Controller
{
    public function __construct(private CertificadoService $certificados) {}

    public function subir(CertificadoRequest $request, Matricula $matricula): JsonResponse
    {
        $this->asegurarSede($matricula);
        $nuevo = ! $matricula->certificado()->exists();
        $c = $this->certificados->subir($matricula, $request->file('archivo'), $request->user());

        return response()->json(['ok' => true, 'certificado' => $c->datos(route('admin.matriculas.certificado.archivo', $matricula)),
            'mensaje' => $nuevo ? "Se subió el diploma {$c->numero}. El estudiante ya lo ve en su panel." : "Se reemplazó el archivo del diploma {$c->numero}."]);
    }

    public function archivo(Matricula $matricula): StreamedResponse
    {
        $this->asegurarSede($matricula);
        abort_unless($c = $matricula->certificado, 404);

        return $this->certificados->descargar($c);
    }

    private function asegurarSede(Matricula $matricula): void
    {
        abort_unless($matricula->sede_id === (int) auth()->user()->sedeTrabajoId(), 404);
    }
}
