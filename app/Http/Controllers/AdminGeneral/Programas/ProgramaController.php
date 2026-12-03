<?php

namespace App\Http\Controllers\AdminGeneral\Programas;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminGeneral\Programas\ProgramaRequest;
use App\Models\Academico\Curso;
use App\Models\Academico\Programa;
use App\Models\Finanzas\Matricula;
use App\Models\Institucional\Sede;
use App\Models\Sistema\Auditoria;
use App\Services\Academico\CalificacionService;
use App\Services\General\EstructuraService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use App\Support\EstadoEsperado;
use Illuminate\Http\Request;

/**
 * Catálogo de ESAT (Admin): crea y edita programas con su malla y su precio (igual en todas las sedes),
 * los activa o desactiva y decide en qué sedes se ofrecen. La secretaría solo elige cuáles ofrece su sede.
 */
class ProgramaController extends Controller
{
    public function index(EstructuraService $estructura): View
    {
        // Estudiantes activos por programa y sede
        $activos = Matricula::where('estado', 'activo')->selectRaw('programa_id, sede_id, count(distinct estudiante_id) as n')
            ->groupBy('programa_id', 'sede_id')->get()->groupBy('programa_id')
            ->map(fn ($filas) => (object) $filas->pluck('n', 'sede_id')->map(fn ($n) => (int) $n)->all());

        // Grupos vigentes (no finalizados): cupo y jornadas no se pueden dejar por debajo de ellos
        $grupos = Curso::where('estado', '!=', 'finalizado')->withCount('estudiantesActivos')->get()
            ->map(fn (Curso $c) => ['id' => $c->id, 'programa_id' => $c->programa_id, 'sede_id' => $c->sede_id, 'nombre' => $c->nombre,
                'jornada' => $c->jornada, 'estado' => $c->estado, 'estudiantes' => $c->estudiantes_activos_count])->all();

        // Con matrículas vigentes la duración no se cambia (ProgramaRequest)
        $vigentes = Matricula::whereIn('estado', Matricula::VIGENTES)->selectRaw('programa_id, count(*) as n')->groupBy('programa_id')->pluck('n', 'programa_id');

        $docentes = DB::table('docente_perfiles')->selectRaw('escuela_id, count(*) as n')->groupBy('escuela_id')->pluck('n', 'escuela_id');

        return view('admin_general.programas.index', ['datos' => [
            'programas'     => collect($estructura->programas())->map(fn ($p) => $p + ['activos' => $activos->get($p['id'], (object) []), 'vigentes' => (int) ($vigentes[$p['id']] ?? 0)])->all(),
            'escuelas'      => collect($estructura->escuelas())->map(fn ($e) => $e + ['docentes' => (int) ($docentes[$e['id']] ?? 0)])->all(),
            'sedes'         => collect($estructura->sedes())->map(fn ($s) => collect($s)->only(['id', 'nombre', 'ciudad', 'programas']))->all(),
            'grupos'        => $grupos,
            'configuracion' => ['cuota_sistema' => (int) round(Programa::cuotaSistemaMensual())],
            'opciones'      => ['niveles' => Programa::NIVELES, 'modalidades' => Programa::MODALIDADES],
        ]]);
    }

    public function store(ProgramaRequest $request): JsonResponse
    {
        $programa = DB::transaction(function () use ($request) {
            $programa = Programa::create($this->datos($request));
            $this->guardarMalla($programa, $request->validated('modulos'));

            return $programa;
        });
        Auditoria::registrar('crear', $programa, "Creó la carrera {$programa->nombre} ({$programa->codigo}) por $ ".$this->plata($programa->precio_total).'.');
        [$agregadas] = $this->ofrecerEn($programa, $request->validated('sedes') ?? []);
        $n = count($agregadas);
        $donde = $n === 0 ? 'Queda en el catálogo: cada administrativo la agrega a su sede cuando la vaya a ofrecer.'
            : ($n === Sede::count() && $n > 1 ? 'Se ofrece en todas las sedes.' : 'Se ofrece en '.collect($agregadas)->pluck('nombre')->join(', ', ' y ').'.');

        return response()->json(['mensaje' => "Se creó la carrera. {$donde}", 'id' => $programa->id], 201);
    }

    public function update(ProgramaRequest $request, Programa $programa): JsonResponse
    {
        $datos = $this->datos($request);
        $cambios = [];
        if ((int) $programa->precio_total !== (int) $datos['precio_total']) {
            $cambios[] = 'precio de $ '.$this->plata($programa->precio_total).' a $ '.$this->plata($datos['precio_total']);
        }
        if ((int) $programa->matricula !== (int) $datos['matricula']) {
            $cambios[] = 'matrícula de $ '.$this->plata($programa->matricula).' a $ '.$this->plata($datos['matricula']);
        }
        if ($programa->duracion_meses !== (int) $datos['duracion_meses']) {
            $cambios[] = "duración de {$programa->duracion_meses} a {$datos['duracion_meses']} meses (se recalculó el fin de sus grupos)";
        }

        DB::transaction(function () use ($programa, $datos, $request) {
            // Otra duración, u otra malla, cambia el reparto de los módulos: lo ya pasado se guarda antes (DC1, AG18)
            $mallaAntes = $programa->modulos()->get()->map(fn ($m) => [$m->nombre, (int) $m->horas])->all();
            $mallaAhora = collect($request->validated('modulos'))->map(fn ($m) => [$m['nombre'], (int) $m['horas']])->all();
            if ($programa->duracion_meses !== (int) $datos['duracion_meses'] || $mallaAntes !== $mallaAhora) {
                $programa->cursos()->where('estado', '!=', 'finalizado')->get()
                    ->each(fn (Curso $c) => app(CalificacionService::class)->congelarModulos($c));
            }
            $programa->update($datos);
            $this->guardarMalla($programa, $request->validated('modulos'));
            // La fecha de fin de cada grupo es su inicio + la duración del programa; los finalizados conservan la suya
            if ($programa->wasChanged('duracion_meses')) {
                $programa->cursos()->where('estado', '!=', 'finalizado')->get()
                    ->each(fn (Curso $c) => $c->update(['fecha_fin' => Curso::finPara($c->fecha_inicio, $programa)]));
            }
        });
        $detalle = $cambios ? ': '.implode('; ', $cambios) : '';
        Auditoria::registrar('editar', $programa, "Editó la carrera {$programa->nombre} ({$programa->codigo}){$detalle}.");
        $sedes = '';
        if ($request->has('sedes')) {
            [$agregadas, $quitadas] = $this->ofrecerEn($programa, $request->validated('sedes'));
            $partes = array_filter([
                $agregadas ? 'ahora se ofrece en '.collect($agregadas)->pluck('nombre')->join(', ', ' y ') : null,
                $quitadas ? 'ya no se ofrece en '.collect($quitadas)->pluck('nombre')->join(', ', ' y ') : null,
            ]);
            $sedes = $partes ? ' '.ucfirst(implode('; ', $partes)).'.' : '';
        }

        return response()->json(['mensaje' => "Se guardaron los cambios de la carrera{$detalle}.{$sedes}"]);
    }

    /** Activo ⇄ inactivo. No se desactiva con grupos vigentes en alguna sede. */
    public function estado(Request $request, Programa $programa): JsonResponse
    {
        $programa = Programa::whereKey($programa->id)->lockForUpdate()->firstOrFail();   // M13, como oferta()
        EstadoEsperado::revisar($request, (string) $programa->estado);   // AG11
        $activar = $programa->estado === 'inactivo';
        if (! $activar && $error = $programa->impedimentoParaRetirar()) {
            return $this->error("No se puede desactivar: en las sedes {$error}");
        }
        $programa->update(['estado' => $activar ? 'activo' : 'inactivo']);
        Auditoria::registrar($activar ? 'activar' : 'desactivar', $programa, ($activar ? 'Activó' : 'Desactivó')." la carrera {$programa->nombre} ({$programa->codigo}).");

        return response()->json(['mensaje' => $activar ? 'Se activó la carrera.' : 'Se desactivó la carrera.']);
    }

    /** Ofrece o deja de ofrecer el programa en una sede (no se quita con grupos vigentes allí). */
    public function oferta(Request $request, Programa $programa, Sede $sede): JsonResponse
    {
        // Con la carrera bloqueada (abrir un grupo bloquea la misma fila): sus grupos se cuentan con lo que hay ahora (M13)
        $programa = Programa::whereKey($programa->id)->lockForUpdate()->firstOrFail();
        $ofrece = $programa->sedes()->where('sedes.id', $sede->id)->exists();
        EstadoEsperado::revisar($request, $ofrece ? 'ofrecida' : 'no_ofrecida');   // AG11
        $corto = str_replace('Técnico Laboral en ', '', $programa->nombre);
        if ($ofrece) {
            if ($error = $programa->impedimentoParaRetirar($sede->id)) {
                return $this->error("No se puede quitar de {$sede->nombre}: {$error}");
            }
            $programa->sedes()->detach($sede->id);
            Auditoria::registrar('editar', $programa, "Quitó la carrera {$programa->nombre} de la sede {$sede->nombre}.", $sede->id);

            return response()->json(['mensaje' => "La sede {$sede->nombre} ya no ofrece {$corto}."]);
        }
        if ($programa->estado === 'inactivo') {
            return $this->error('La carrera está inactiva: actívala antes de ofrecerla en una sede.');
        }
        $programa->sedes()->attach($sede->id);
        Auditoria::registrar('editar', $programa, "Asignó la carrera {$programa->nombre} a la sede {$sede->nombre}.", $sede->id);

        return response()->json(['mensaje' => "La sede {$sede->nombre} ya puede abrir grupos de {$corto}."]);
    }

    /* ── Auxiliares ── */

    /**
     * Deja el programa ofrecido justo en esas sedes (paso 4 del formulario; las reglas las revisa ProgramaRequest). Cada
     * sede que entra o sale queda en la auditoría de esa sede, como con el interruptor de la ficha.
     *
     * @param  int[]  $sedes
     * @return array{0: Sede[], 1: Sede[]} [agregadas, quitadas]
     */
    private function ofrecerEn(Programa $programa, array $sedes): array
    {
        $actuales = $programa->sedes()->pluck('sedes.id')->all();
        $agregadas = Sede::whereIn('id', array_diff($sedes, $actuales))->orderBy('nombre')->get()->all();
        $quitadas = Sede::whereIn('id', array_diff($actuales, $sedes))->orderBy('nombre')->get()->all();
        DB::transaction(fn () => $programa->sedes()->sync($sedes));
        foreach ($agregadas as $s) {
            Auditoria::registrar('editar', $programa, "Asignó la carrera {$programa->nombre} a la sede {$s->nombre}.", $s->id);
        }
        foreach ($quitadas as $s) {
            Auditoria::registrar('editar', $programa, "Quitó la carrera {$programa->nombre} de la sede {$s->nombre}.", $s->id);
        }

        return [$agregadas, $quitadas];
    }

    private function datos(ProgramaRequest $request): array
    {
        $datos = collect($request->validated())->except('modulos')->all();
        $datos['duracion_periodos'] = Programa::calcularPeriodos($datos['duracion_meses'], $datos['tipo_periodo']);
        $datos['jornadas'] = array_values(array_intersect(Programa::JORNADAS, $datos['jornadas']));

        return $datos;
    }

    /** Deja la malla como llegó, en orden: actualiza los módulos que ya existen (conservan su id), crea o borra el resto. */
    private function guardarMalla(Programa $programa, array $modulos): void
    {
        $actuales = $programa->modulos()->get()->values();
        foreach (array_values($modulos) as $i => $m) {
            $datos = ['nombre' => $m['nombre'], 'horas' => $m['horas'], 'orden' => $i + 1];
            isset($actuales[$i]) ? $actuales[$i]->update($datos) : $programa->modulos()->create($datos);
        }
        $actuales->slice(count($modulos))->each->delete();
        $programa->unsetRelation('modulos');
    }

    private function plata(mixed $n): string
    {
        return number_format((float) $n, 0, ',', '.');
    }

    private function error(string $mensaje): JsonResponse
    {
        return response()->json(['message' => $mensaje], 422);
    }
}
