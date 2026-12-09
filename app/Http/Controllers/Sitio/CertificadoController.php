<?php

namespace App\Http\Controllers\Sitio;

use App\Enums\RolUsuario;
use App\Http\Controllers\Controller;
use App\Models\Academico\Certificado;
use App\Models\User;
use App\Services\Academico\CertificadoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Consulta pública de certificados (decidido con el usuario el 09-12-2026): en el sitio, "Mi certificado" pide el número de
 * documento y muestra las carreras que esa persona terminó en ESAT con su diploma para descargar, sin iniciar sesión. El
 * usuario eligió mostrar todo con solo el documento (se le advirtió que cualquiera con la cédula de otro puede verlo).
 * Funciona aunque la cuenta del egresado esté desactivada. Protecciones: límite de consultas por minuto (rutas) y la
 * descarga solo por un enlace firmado que vence (no se puede pedir un diploma cambiando el número en la dirección).
 */
class CertificadoController extends Controller
{
    /** Minutos que sirve el enlace de descarga que da la consulta. */
    public const MINUTOS_ENLACE = 30;

    public function __construct(private CertificadoService $certificados) {}

    public function index(): View
    {
        return view('certificados.index', ['consulta' => null]);
    }

    public function consultar(Request $request): View
    {
        $datos = $request->validate(
            ['documento' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9.\s-]+$/']],
            ['documento.required' => 'Escribe tu número de documento.', 'documento.regex' => 'Escribe solo el número, sin otros signos.',
             'documento.max' => 'Ese número es demasiado largo.'],
        );
        $documento = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $datos['documento']));

        $estudiante = $documento === '' ? null : User::where('role', RolUsuario::Estudiante)->where('numero_documento', $documento)->first();
        $terminadas = $estudiante
            ? $estudiante->matriculas()->where('estado', 'graduado')->with(['programa', 'certificado'])->orderByDesc('estado_fecha')->get()
            : collect();

        return view('certificados.index', ['consulta' => [
            'documento'  => $documento,
            // Sin carreras terminadas se responde igual exista o no la persona: la consulta no dice quién estudia en ESAT
            'nombre'     => $terminadas->isNotEmpty() ? trim($estudiante->nombres.' '.$estudiante->apellidos) : null,
            'terminadas' => $terminadas->map(fn ($m) => [
                'programa' => $m->programa->nombre,
                'grado'    => ($m->certificado?->fecha_grado ?? $m->estado_fecha)?->toDateString(),
                'numero'   => $m->certificado?->numero,
                'archivo'  => $m->certificado?->archivo_nombre,
                'url'      => $m->certificado
                    ? URL::temporarySignedRoute('certificados.descargar', now()->addMinutes(self::MINUTOS_ENLACE), $m->certificado)
                    : null,
            ])->values()->all(),
        ]]);
    }

    public function descargar(Certificado $certificado): StreamedResponse
    {
        return $this->certificados->descargar($certificado);
    }
}
