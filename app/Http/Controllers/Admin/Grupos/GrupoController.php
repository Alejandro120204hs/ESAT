<?php

namespace App\Http\Controllers\Admin\Grupos;

use App\Enums\RolUsuario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Grupos\GrupoRequest;
use App\Models\Academico\Curso;
use App\Models\Academico\Escuela;
use App\Models\Academico\Programa;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Academico\CalificacionService;
use App\Services\Academico\HorarioService;
use App\Services\Finanzas\PagoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use App\Support\EstadoEsperado;
use Illuminate\Validation\ValidationException;

class GrupoController extends Controller
{
    private const MESES = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

    public function __construct(private HorarioService $horario)
    {
    }

    public function index(): View
    {
        $sedeId = $this->sedeId();

        $grupos = Curso::deSede($sedeId)
            ->with(['programa.escuela', 'sesiones', 'historialSesiones', 'docentes', 'estudiantesActivos'])
            ->orderBy('codigo')
            ->get();

        // Para el asistente: escuelas con sus programas ofertados en la sede
        $programas = Programa::deSede($sedeId)->with('escuela')->withCount('modulos')->orderBy('nombre')->get();
        $escuelas  = Escuela::orderBy('nombre')->get()->map(fn ($e) => [
            'id'        => $e->id,
            'nombre'    => $e->nombre,
            'programas' => $programas->where('escuela_id', $e->id)->map(fn ($p) => [
                'id'        => $p->id,
                'nombre'    => $p->nombre,
                'estado'    => $p->estado,
                'modalidad' => $p->modalidad,
                'jornadas'  => $p->jornadas ?? [],
                'cupo'      => $p->cupo_grupo,
                'meses'     => $p->duracion_meses,
                'horas'     => $p->horas,
                // Sin malla no se abren grupos (GrupoRequest, auditoría 02-12-2026)
                'malla'     => $p->modulos_count > 0,
                // Lo que tendría un grupo nuevo de este programa (se muestra en el asistente)
                'siguiente_grupo'  => $siguiente = $this->siguienteNombre($p->id),
                'siguiente_codigo' => $this->codigoPara($p, $siguiente),
            ])->values(),
        ])->filter(fn ($e) => $e['programas']->isNotEmpty())->values();

        $docentes = User::where('role', RolUsuario::Docente)->where('sede_id', $sedeId)
            ->whereHas('docentePerfil', fn ($q) => $q->where('estado', 'activo'))
            ->with('docentePerfil.escuela')
            ->orderBy('nombres')->get()
            ->map(fn ($d) => ['id' => $d->id, 'nombre' => $d->name, 'escuela' => $d->docentePerfil->escuela->nombre]);

        return view('admin.cursos.index', [
            'grupos'   => $grupos->map(fn (Curso $c) => $this->paraVista($c))->values(),
            'escuelas' => $escuelas,
            'docentes' => $docentes,
        ]);
    }

    public function store(GrupoRequest $request): JsonResponse
    {
        $programa = Programa::with('escuela')->findOrFail($request->integer('programa_id'));
        [$inicio, $fin] = $request->fechas($programa);

        $curso = DB::transaction(function () use ($request, $programa, $inicio, $fin) {
            // El grupo y el código no se escriben: salen del programa (bloqueado: dos grupos a la vez no sacan la misma letra).
            // Con la carrera bloqueada se revisa otra vez que la sede la siga ofreciendo y que esté activa: dejar de ofrecerla
            // o desactivarla bloquea la misma fila (M13, auditoría general)
            $programa = Programa::whereKey($programa->id)->lockForUpdate()->first();
            if ($programa->estado !== 'activo' || ! $programa->sedes()->where('sedes.id', $this->sedeId())->exists()) {
                throw ValidationException::withMessages(['programa_id' => 'Esa carrera ya no se ofrece en tu sede o ya no está activa. Recarga la página.']);
            }
            $nombre = $this->siguienteNombre($programa->id);
            $curso = Curso::create([
                'programa_id'  => $programa->id,
                'sede_id'      => $this->sedeId(),
                'codigo'       => $this->codigoPara($programa, $nombre),
                'nombre'       => $nombre,
                'jornada'      => $request->input('jornada'),
                'fecha_inicio' => $inicio,
                'fecha_fin'    => $fin,
                'estado'       => $request->input('estado'),
            ]);
            $curso->asignarDocente($request->filled('docente_id') ? $request->integer('docente_id') : null);

            return $curso;
        });

        Auditoria::registrar('crear', $curso, "Creó el {$curso->nombre} ({$curso->codigo}) de {$programa->nombre}.");

        return response()->json(['ok' => true, 'mensaje' => "Se creó el {$curso->nombre} ({$curso->codigo}). Asígnale los días y horas de clase en Horarios."]);
    }

    public function update(GrupoRequest $request, Curso $curso): JsonResponse
    {
        $this->asegurarSede($curso);
        // Se revisa otra vez con el grupo bloqueado (M13): otra persona pudo finalizarlo, matricularle a alguien o cambiarlo
        $curso = $this->bloquear($curso);
        if ($curso->estado === 'finalizado') {
            throw ValidationException::withMessages(['estado' => 'El grupo ya está finalizado: otra persona lo acaba de cambiar. Recarga la página.']);
        }
        if ($request->integer('programa_id') !== $curso->programa_id && $error = $curso->impedimentoParaCambiarCarrera()) {
            throw ValidationException::withMessages(['programa_id' => $error]);
        }
        if ($request->input('estado') === 'finalizado' && $error = $curso->impedimentoParaFinalizar()) {
            throw ValidationException::withMessages(['estado' => $error]);
        }
        $programa = Programa::with('escuela')->findOrFail($request->integer('programa_id'));
        [$inicio, $fin] = $request->fechas($programa);

        // Si cambia de programa, el grupo y el código se vuelven a calcular para el programa nuevo
        $nombre = $curso->nombre;
        $codigo = $curso->codigo;
        if ($programa->id !== $curso->programa_id) {
            $nombre = $this->siguienteNombre($programa->id);
            $codigo = $this->codigoPara($programa, $nombre);
        }

        DB::transaction(function () use ($request, $curso, $programa, $inicio, $fin, $nombre, $codigo) {
            $curso->update([
                'programa_id'  => $programa->id,
                'codigo'       => $codigo,
                'nombre'       => $nombre,
                'jornada'      => $request->input('jornada'),
                'fecha_inicio' => $inicio,
                'fecha_fin'    => $fin,
                'estado'       => $request->input('estado'),
            ]);
            $curso->asignarDocente($request->filled('docente_id') ? $request->integer('docente_id') : null);
            // Si se corrió el inicio, el derecho de matrícula y las cuotas de sus estudiantes vencen según el nuevo día
            if ($curso->wasChanged('fecha_inicio')) {
                app(PagoService::class)->reprogramarDerechosDelGrupo($curso);
            }
            // Otro inicio u otra carrera: los módulos se reparten de nuevo desde el inicio (solo pasa si nada se ha dictado)
            if ($curso->wasChanged(['fecha_inicio', 'programa_id'])) {
                app(CalificacionService::class)->olvidarModulos($curso);
            }
        });

        Auditoria::registrar('editar', $curso, "Editó el {$curso->nombre} ({$curso->codigo}).");

        return response()->json(['ok' => true, 'mensaje' => "Se guardaron los cambios del {$curso->nombre} ({$curso->codigo})."]);
    }

    /**
     * En planificación → activo → finalizado; un grupo finalizado se puede reabrir. Un grupo en planificación que no se va a
     * abrir se cierra sin abrir (?cerrar=1): queda finalizado si no tiene estudiantes vigentes (auditoría 02-12-2026; antes se
     * quedaba para siempre en planificación y el Inicio avisaba todos los días que ya debía empezar).
     */
    public function cambiarEstado(Request $request, Curso $curso): JsonResponse
    {
        $this->asegurarSede($curso);
        $curso = $this->bloquear($curso);   // M13: matricular bloquea el mismo grupo
        EstadoEsperado::revisar($request, $curso->estado);   // la página vieja no reabre un grupo (AG11)

        $cerrarSinAbrir = $curso->estado === 'planificacion' && $request->boolean('cerrar');
        $nuevo = $curso->estado === 'activo' || $cerrarSinAbrir ? 'finalizado' : 'activo';
        if ($nuevo === 'activo' && $error = $this->impedimentoParaActivar($curso)) {
            return response()->json(['ok' => false, 'message' => $error], 422);
        }
        // No antes de su fin con estudiantes vigentes (HALLAZGOS A8)
        if ($nuevo === 'finalizado' && $error = $curso->impedimentoParaFinalizar()) {
            return response()->json(['ok' => false, 'message' => $error], 422);
        }
        $curso->update(['estado' => $nuevo]);

        $accion = $nuevo === 'activo' ? 'activar' : 'desactivar';
        $texto  = $nuevo === 'activo' ? 'Activó' : ($cerrarSinAbrir ? 'Cerró sin abrir' : 'Finalizó');
        Auditoria::registrar($accion, $curso, "{$texto} el {$curso->nombre} ({$curso->codigo}).");

        return response()->json([
            'ok'      => true,
            'estado'  => $nuevo,
            'mensaje' => $nuevo === 'activo' ? "El {$curso->nombre} ({$curso->codigo}) quedó activo."
                : ($cerrarSinAbrir ? "El {$curso->nombre} ({$curso->codigo}) se cerró sin abrir." : "El {$curso->nombre} ({$curso->codigo}) quedó finalizado."),
        ]);
    }

    /* ── Auxiliares ── */

    private function sedeId(): int
    {
        $sedeId = auth()->user()->sedeTrabajoId();
        abort_if(! $sedeId, 403, 'Tu usuario no tiene una sede asignada.');

        return $sedeId;
    }

    /** El grupo leído otra vez y bloqueado hasta el final de la petición (la transacción es de TransaccionEscritura). */
    private function bloquear(Curso $curso): Curso
    {
        return Curso::whereKey($curso->id)->lockForUpdate()->firstOrFail();
    }

    private function asegurarSede(Curso $curso): void
    {
        abort_unless($curso->sede_id === $this->sedeId(), 404);
    }

    /**
     * Al activar (o reabrir un finalizado) lo ya definido debe seguir valiendo: mientras
     * estuvo cerrado pudieron cambiar el docente, las jornadas del programa u otros horarios.
     */
    private function impedimentoParaActivar(Curso $curso): ?string
    {
        $docente = $curso->docente();
        if (! $docente) {
            return 'Asigna un docente antes de activar el grupo.';
        }
        if ($docente->docentePerfil?->estado !== 'activo') {
            return "{$docente->name} ya no está activo como docente: asígnale otro docente al grupo antes de activarlo.";
        }

        $programa = $curso->programa;
        // Lo que se pide al abrir un grupo vale también al reabrirlo (auditoría general): la sede la sigue ofreciendo, está
        // activa en el catálogo y tiene malla
        if ($programa->estado !== 'activo') {
            return 'La carrera ya no está activa en el catálogo: el grupo no se puede activar.';
        }
        if (! $programa->sedes()->where('sedes.id', $curso->sede_id)->exists()) {
            return 'La sede ya no ofrece esta carrera: agrégala del catálogo en Escuelas y carreras antes de activar el grupo.';
        }
        if (! $programa->modulos()->exists()) {
            return 'La carrera no tiene malla: el Admin debe agregarle sus módulos antes de activar el grupo.';
        }
        if (! in_array($curso->jornada, $programa->jornadas ?? [], true)) {
            return 'La carrera ya no se ofrece en jornada '.mb_strtolower($curso->jornada).': cambia la jornada del grupo antes de activarlo.';
        }

        $sesiones = $curso->sesiones->map(fn ($s) => ['dia' => $s->dia, 'hora_inicio' => $s->inicio(), 'hora_fin' => $s->fin()])->all();
        if ($sesiones) {
            $error = $this->horario->fueraDeJornada($curso->jornada, $sesiones)
                ?? $this->horario->excedeTopeDelGrupo($curso, $programa, $sesiones, $curso->fecha_inicio, $curso->fecha_fin)
                ?? $this->horario->cruceDocente($docente->id, $sesiones, $curso->fecha_inicio, $curso->fecha_fin, $curso->id);
            if ($error) {
                return "No se puede activar: {$error} Ajusta el horario en Horarios.";
            }
        }

        return null;
    }

    /** Siguiente letra libre del programa en la sede: Grupo A, Grupo B... */
    private function siguienteNombre(int $programaId): string
    {
        $usados = Curso::where('programa_id', $programaId)->where('sede_id', $this->sedeId())->pluck('nombre')->all();
        foreach (range('A', 'Z') as $letra) {
            if (! in_array("Grupo {$letra}", $usados, true)) {
                return "Grupo {$letra}";
            }
        }

        return 'Grupo '.(count($usados) + 1);
    }

    /** CUR-{SIGLA}-{consecutivo del programa}-{letra}, p. ej. CUR-SAL-001-A. */
    private function codigoPara(Programa $programa, string $nombre): string
    {
        $num = preg_match('/-(\d{3})$/', $programa->codigo, $m) ? $m[1] : str_pad((string) $programa->id, 3, '0', STR_PAD_LEFT);
        $letra = mb_strtoupper(trim(str_replace('Grupo', '', $nombre))) ?: 'A';
        $base = "CUR-{$programa->escuela->sigla}-{$num}-{$letra}";

        $codigo = $base;
        for ($n = 2; Curso::where('codigo', $codigo)->exists(); $n++) {
            $codigo = "{$base}{$n}";
        }

        return $codigo;
    }

    private function fecha($f): string
    {
        return $f ? $f->format('d').' '.self::MESES[$f->month - 1].' '.$f->format('Y') : '—';
    }

    /** Forma que espera cursos.js. */
    private function paraVista(Curso $c): array
    {
        $docente  = $c->docente();
        $sesiones = $c->sesiones->map(fn ($s) => ['dia' => $s->dia, 'hora_inicio' => $s->inicio(), 'hora_fin' => $s->fin()])->values();
        $minSemana = $this->horario->minutosSemanales($sesiones);

        return [
            'id'               => $c->id,
            'codigo'           => $c->codigo,
            'grupo'            => $c->nombre,
            'programa_id'      => $c->programa_id,
            'programa'         => $c->programa->nombre,
            'escuela_id'       => $c->programa->escuela_id,
            'escuela'          => $c->programa->escuela->nombre,
            'sigla'            => mb_strtolower($c->programa->escuela->sigla),
            'docente_id'       => $docente?->id,
            'docente'          => $docente?->name ?? 'Sin asignar',
            // Modalidad y cupo vienen del programa (se editan en Programas)
            'modalidad'        => $c->programa->modalidad,
            'jornada'          => $c->jornada,
            'sesiones'         => $sesiones,
            'horas_semana'     => round($minSemana / 60, 1),
            'horas_programa'   => $c->programa->horas,
            'horas_programadas'=> round($this->horario->horasDelGrupo($c)),   // con todos los horarios que ha tenido
            'fecha_inicio_iso' => $c->fecha_inicio->format('Y-m-d'),
            'fecha_fin_iso'    => $c->fecha_fin->format('Y-m-d'),
            'fecha_inicio'     => $this->fecha($c->fecha_inicio),
            'fecha_fin'        => $this->fecha($c->fecha_fin),
            'cupo_max'         => $c->programa->cupo_grupo,
            // Solo los activos ocupan cupo (aplazados, retirados y graduados lo liberan)
            'inscritos'        => $c->estudiantesActivos->count(),
            'estado'           => $c->estado,
            'estudiantes'      => $c->estudiantesActivos->map(fn ($e) => [
                'nombre' => $e->name,
                'cedula' => ctype_digit((string) $e->numero_documento) ? number_format((int) $e->numero_documento, 0, ',', '.') : $e->numero_documento,
            ])->values(),
        ];
    }
}
