<?php

namespace App\Http\Controllers\Admin\Grupos;

use App\Enums\RolUsuario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Grupos\GrupoRequest;
use App\Http\Requests\Admin\Grupos\InicioModuloRequest;
use App\Models\Academico\Curso;
use App\Models\Academico\Escuela;
use App\Models\Academico\Programa;
use App\Models\Academico\ProgramaModulo;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Academico\CalificacionService;
use App\Services\Academico\EstadoGruposService;
use App\Services\Academico\HorarioService;
use App\Services\Finanzas\PagoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class GrupoController extends Controller
{
    private const MESES = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

    public function __construct(
        private HorarioService $horario,
        private CalificacionService $calificaciones,
        private EstadoGruposService $estados,
    ) {
    }

    public function index(): View
    {
        $sedeId = $this->sedeId();

        $grupos = Curso::deSede($sedeId)
            ->withCount(['matriculas as vigentes_count' => fn ($q) => $q->whereIn('estado', \App\Models\Finanzas\Matricula::VIGENTES)])
            ->with(['programa.escuela', 'programa.modulos', 'sesiones', 'historialSesiones', 'cortesModulos', 'docentes', 'estudiantesActivos'])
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
            // El grupo y el código no se escriben: salen del programa (bloqueado: dos grupos a la vez no sacan la misma letra)
            Programa::whereKey($programa->id)->lockForUpdate()->first();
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
        $anterior = $curso->jornada;
        $cambio = $anterior !== $request->input('jornada');
        $afectados = $cambio ? $this->estados->vigentes($curso) : 0;
        if ($afectados && ($request->input('jornada_anterior') !== $anterior
            || $request->integer('confirmar_inscritos') !== $afectados)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['jornada' =>
                "Hay {$afectados} matrículas vigentes. Recarga el grupo y confirma el cambio de jornada.",
            ]);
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
            // Otro inicio u otra carrera: los módulos se reparten de nuevo desde el inicio (solo pasa si nada se ha dictado);
            // los inicios de módulo que fijó la administración se conservan, salvo con otra carrera (sus módulos son otros)
            if ($curso->wasChanged(['fecha_inicio', 'programa_id'])) {
                $this->calificaciones->olvidarModulos($curso, inicios: $curso->wasChanged('programa_id'));
            }
        });

        $detalle = $cambio ? " Jornada de {$anterior} a {$curso->jornada}. Matrículas vigentes: {$afectados}." : '';
        Auditoria::registrar('editar', $curso, "Editó el {$curso->nombre} ({$curso->codigo}).".$detalle);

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

        $cerrarSinAbrir = $curso->estado === 'planificacion' && $request->boolean('cerrar');
        $nuevo = $curso->estado === 'activo' || $cerrarSinAbrir ? 'finalizado' : 'activo';
        if ($nuevo === 'activo' && $error = $this->estados->impedimentoParaActivar($curso)) {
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

    /**
     * Fija el día en que empieza un módulo del grupo, o lo quita (inicio vacío: vuelve a la fecha sugerida por las horas).
     * Decidido con el usuario el 16-12-2026; las reglas están en CalificacionService::fijarInicioModulo.
     */
    public function inicioModulo(InicioModuloRequest $request, Curso $curso, ProgramaModulo $modulo): JsonResponse
    {
        $this->asegurarSede($curso);
        $mensaje = $this->calificaciones->fijarInicioModulo($curso, $modulo, $request->input('inicio') ?: null);

        return response()->json(['ok' => true, 'mensaje' => $mensaje]);
    }

    /* ── Auxiliares ── */

    private function sedeId(): int
    {
        $sedeId = auth()->user()->sedeTrabajoId();
        abort_if(! $sedeId, 403, 'Tu usuario no tiene una sede asignada.');

        return $sedeId;
    }

    private function asegurarSede(Curso $curso): void
    {
        abort_unless($curso->sede_id === $this->sedeId(), 404);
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
            // Aviso si el horario no alcanza las horas de la carrera (null si alcanza o no tiene horario)
            'horario_corto'    => $c->estado === 'finalizado' ? null : $this->horario->horarioCorto($c),
            'fecha_inicio_iso' => $c->fecha_inicio->format('Y-m-d'),
            'fecha_fin_iso'    => $c->fecha_fin->format('Y-m-d'),
            'fecha_inicio'     => $this->fecha($c->fecha_inicio),
            'fecha_fin'        => $this->fecha($c->fecha_fin),
            'cupo_max'         => $c->programa->cupo_grupo,
            // Solo los activos ocupan cupo (aplazados, retirados y graduados lo liberan)
            'inscritos'        => $c->estudiantesActivos->count(),
            'vigentes'         => $c->vigentes_count,
            'estado'           => $c->estado,
            // Fechas de cada módulo: sugeridas por las horas o fijadas por la administración (vacío sin horario)
            'modulos'          => collect($this->calificaciones->fechasModulos($c))->map(fn ($m, $i) => [
                'id' => $m['id'], 'nombre' => $m['nombre'], 'horas' => $m['horas'], 'ini' => $m['ini'], 'fin' => $m['fin'],
                'estado' => $m['estado'], 'fijado' => $m['fijado'] !== null && $m['fijado'] === $m['ini'],
                // Solo se mueve un módulo que no ha empezado, nunca el primero, y no en un grupo finalizado
                'editable' => $i > 0 && $m['estado'] === 'por_iniciar' && $c->estado !== 'finalizado',
            ])->values(),
            'dias_clase'       => $sesiones->pluck('dia')->unique()->values(),
            'estudiantes'      => $c->estudiantesActivos->map(fn ($e) => [
                'nombre' => $e->name,
                'cedula' => ctype_digit((string) $e->numero_documento) ? number_format((int) $e->numero_documento, 0, ',', '.') : $e->numero_documento,
            ])->values(),
        ];
    }
}
