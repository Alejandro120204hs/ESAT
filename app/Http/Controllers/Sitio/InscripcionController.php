<?php

namespace App\Http\Controllers\Sitio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Estudiantes\EstudianteRequest;
use App\Http\Requests\Sitio\InscripcionRequest;
use App\Models\Academico\ContactoEmergencia;
use App\Models\Academico\Curso;
use App\Models\Academico\Inscripcion;
use App\Models\Academico\Programa;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Academico\EstudianteService;
use App\Support\CatalogoAfiche;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Inscripción en línea (decidido con el usuario el 03-12-2026): el aspirante elige carrera, sede y jornada (la administración
 * le asigna el grupo al matricularlo), llena sus datos y su contacto de emergencia, y queda con su cuenta de estudiante
 * (usuario = correo, clave = documento) y la sesión iniciada para subir sus documentos. Es gratis. La oferta es la real:
 * carreras activas con malla, en las sedes que las ofrecen y con sus jornadas.
 */
class InscripcionController extends Controller
{
    public function __construct(private EstudianteService $estudiantes) {}

    public function index(Request $request): View
    {
        $oferta = self::oferta();
        // Desde la página de una carrera del sitio llega ?carrera=slug: se elige la de la plataforma con el mismo nombre
        $nombreSitio = collect(config('sitio.escuelas'))->flatMap(fn ($e) => $e['programas'])->first(fn ($p) => $p[1] === $request->query('carrera'))[0] ?? null;
        $elegida = $nombreSitio ? collect($oferta)->firstWhere('slug', CatalogoAfiche::clave($nombreSitio)) : null;

        return view('inscripcion.index', [
            'datos' => [
                'carreras'    => $oferta,
                'carrera'     => $elegida['id'] ?? null,
                'parentescos' => ContactoEmergencia::PARENTESCOS,
                'extranjero'  => EstudianteRequest::DOCUMENTOS_EXTRANJERO,
                'deptos'     => asset('assets/data/co-departamentos-ciudades.json'),
                'paises'      => asset('assets/data/paises.json'),
                'revisar'     => route('inscripcion.revisar'),
                'guardar'     => route('inscripcion.store'),
                'csrf'        => csrf_token(),
            ],
            'tipos'   => EstudianteRequest::TIPOS_DOCUMENTO,
            'generos' => EstudianteRequest::GENEROS,
        ]);
    }

    /**
     * Carreras con inscripción abierta: activas, con malla y ofrecidas en alguna sede; en cada sede sus jornadas, con la fecha
     * del próximo grupo de esa jornada que todavía no empieza (null = la sede la confirma).
     */
    public static function oferta(): array
    {
        return once(function () {
            $programas = Programa::where('estado', 'activo')->whereHas('modulos')
                ->with(['escuela', 'sedes' => fn ($q) => $q->orderBy('nombre')])->orderBy('nombre')->get();
            $grupos = Curso::whereIn('programa_id', $programas->pluck('id'))->whereIn('estado', ['planificacion', 'activo'])
                ->whereDate('fecha_inicio', '>=', today())->orderBy('fecha_inicio')->get();

            return $programas->filter(fn (Programa $p) => $p->sedes->isNotEmpty())->map(fn (Programa $p) => [
                'id'      => $p->id,
                'nombre'  => $p->nombre,
                'corto'   => Str::after($p->nombre, 'Técnico Laboral en '),
                'slug'    => CatalogoAfiche::clave($p->nombre),
                'escuela' => $p->escuela?->nombre,
                'sedes'   => $p->sedes->map(fn ($s) => [
                    'id'        => $s->id,
                    'nombre'    => $s->nombre,
                    'direccion' => trim($s->direccion.', '.$s->ciudad, ', '),
                    'jornadas'  => collect($p->jornadas ?? [])->map(fn ($j) => [
                        'jornada' => $j,
                        'inicio'  => $grupos->first(fn (Curso $c) => $c->programa_id === $p->id && $c->sede_id === $s->id && $c->jornada === $j)
                            ?->fecha_inicio?->toDateString(),
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all();
        });
    }

    /** Revisa, al pasar del paso "Tus datos", que el documento y el correo no tengan ya una cuenta (de cualquier rol). */
    public function revisar(Request $request): JsonResponse
    {
        $doc = preg_replace('/[^A-Za-z0-9]/', '', (string) $request->input('numero_documento'));
        $correo = mb_strtolower(trim((string) $request->input('email')));
        $errores = [];

        if ($doc !== '' && User::where('numero_documento', $doc)->exists()) {
            $errores['numero_documento'] = ['Ya hay una cuenta en ESAT con ese número de documento. Si es tuya, entra con «Iniciar sesión»; si no recuerdas la clave, usa «¿Olvidaste tu contraseña?» o pregunta en tu sede.'];
        }
        if ($correo !== '' && User::whereRaw('LOWER(email) = ?', [$correo])->exists()) {
            $errores['email'] = ['Ese correo ya es el usuario de otra cuenta en ESAT. Usa otro correo o, si es tuyo, entra con «Iniciar sesión».'];
        }

        return $errores
            ? response()->json(['message' => reset($errores)[0], 'errors' => $errores], 422)
            : response()->json(['ok' => true]);
    }

    /** Crea la cuenta del estudiante y su inscripción, e inicia su sesión. */
    public function store(InscripcionRequest $request): JsonResponse
    {
        $sedeId = (int) $request->input('sede_id');
        $programa = Programa::findOrFail((int) $request->input('programa_id'));

        $estudiante = DB::transaction(function () use ($request, $sedeId, $programa) {
            $e = $this->estudiantes->registrar($request->datosEstudiante(), $request->datosContacto(), $sedeId);
            Inscripcion::create([
                'estudiante_id' => $e->id, 'programa_id' => $programa->id, 'sede_id' => $sedeId, 'jornada' => $request->input('jornada'),
            ]);

            return $e;
        });

        Auth::login($estudiante);
        $request->session()->regenerate();
        Auditoria::registrar('crear', $estudiante,
            "{$estudiante->name} se inscribió en línea en {$programa->nombre}, jornada ".mb_strtolower($request->input('jornada')).'.', $sedeId);

        return response()->json([
            'ok'      => true,
            'nombre'  => $estudiante->nombres,
            'usuario' => $estudiante->email,
            'panel'   => route('estudiante.documentos'),
        ]);
    }
}
