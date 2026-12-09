<?php

namespace App\Http\Controllers\Estudiante\Certificados;

use App\Http\Controllers\Controller;
use App\Models\Academico\Certificado;
use App\Services\Academico\CertificadoService;
use App\Services\Finanzas\PagoService;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Panel Estudiante › Mis certificados (03-12-2026, decidido con el usuario): las carreras que terminó en ESAT, cada una con su
 * diploma de grado (lo sube la administración) para descargar, con su número. Funciona aunque no
 * tenga matrícula vigente (alguien que ya se graduó de todo).
 */
class CertificadoController extends Controller
{
    public function __construct(private CertificadoService $certificados) {}

    public function index(): View
    {
        $u = auth()->user();
        $matriculas = $u->matriculas()->where('estado', '!=', 'anulado')->with(['programa', 'curso', 'certificado'])->orderByDesc('fecha_inicio')->get();
        $pagos = app(PagoService::class);

        return view('estudiante.certificados.index', [
            'terminadas' => $matriculas->where('estado', 'graduado')->map(fn ($m) => [
                'programa'    => $m->programa->nombre,
                'horas'       => (int) $m->programa->horas,
                'grupo'       => $m->curso ? $m->curso->nombre.' · '.$m->curso->codigo : null,
                'inicio'      => $m->fecha_inicio->toDateString(),
                'grado'       => $m->estado_fecha?->toDateString(),
                'certificado' => $m->certificado?->datos(route('estudiante.certificados.archivo', $m->certificado)),
            ])->values(),
            'enCurso' => $matriculas->whereIn('estado', ['activo', 'aplazado'])->map(fn ($m) => [
                'programa' => $m->programa->nombre, 'estado' => $m->estado, 'inicio' => $m->fecha_inicio->toDateString(),
                'fin' => $m->curso?->fin()->toDateString(),
            ])->values(),
        ]);
    }

    public function archivo(Certificado $certificado): StreamedResponse
    {
        abort_unless($certificado->matricula?->estudiante_id === auth()->id(), 404);

        return $this->certificados->descargar($certificado);
    }
}
