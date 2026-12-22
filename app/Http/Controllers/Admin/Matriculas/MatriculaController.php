<?php

namespace App\Http\Controllers\Admin\Matriculas;

use App\Enums\RolUsuario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Matriculas\CambioGrupoRequest;
use App\Http\Requests\Admin\Matriculas\CambioProgramaRequest;
use App\Http\Requests\Admin\Matriculas\DescartarInscripcionRequest;
use App\Http\Requests\Admin\Matriculas\DescuentoRequest;
use App\Http\Requests\Admin\Matriculas\PlanRequest;
use App\Http\Requests\Admin\Matriculas\EstadoRequest;
use App\Http\Requests\Admin\Matriculas\MatriculaRequest;
use App\Models\Academico\Curso;
use App\Models\Academico\Inscripcion;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Academico\Programa;
use App\Models\Finanzas\Matricula;
use App\Models\Finanzas\Devolucion;
use App\Models\Finanzas\Pago;
use App\Models\Finanzas\Recaudo;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Academico\CalificacionService;
use App\Services\Academico\EstudianteService;
use App\Services\Academico\MatriculaService;
use App\Services\Finanzas\PagoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Panel Admin › Matrículas: matricular a un estudiante en un grupo, cambiarlo de grupo,
 * cambiar el estado de su matrícula y consultar su plan de pagos e historial.
 * Registrar/anular pagos está en PagoController. Los datos de la persona son de Estudiantes.
 */
class MatriculaController extends Controller
{
    private const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __construct(
        private MatriculaService $matriculas,
        private PagoService $pagos,
        private EstudianteService $estudiantes,
        private CalificacionService $calificaciones,
    ) {
    }

    public function index(): View
    {
        $sedeId = $this->sedeId();

        $matriculas = Matricula::where('sede_id', $sedeId)
            ->with([
                'programa.escuela', 'programa.modulos', 'curso', 'calificaciones',
                'pagos' => fn ($q) => $q->orderByRaw('fecha_vencimiento IS NULL')->orderBy('fecha_vencimiento')->orderBy('id'),
                'recaudos' => fn ($q) => $q->with(['registradoPor', 'anuladoPor', 'cobros'])->latest('id'),
                'devoluciones' => fn ($q) => $q->with(['registradoPor', 'cobros'])->latest('id'),
                'certificado',
                'origen', 'siguiente',
                'estudiante' => fn ($q) => $q->with(['contactoEmergencia', 'documentos', 'asistencias', 'cursosComoEstudiante']),
            ])
            ->latest('id')->get();

        $grupos = Curso::deSede($sedeId)->with(['programa.escuela', 'sesiones', 'docentes'])
            ->withCount('estudiantesActivos')->orderBy('codigo')->get();

        // Registrados que no tienen matrícula vigente (nunca matriculados, o retirados/graduados)
        $porMatricular = User::where('role', RolUsuario::Estudiante)->where('sede_id', $sedeId)
            ->whereDoesntHave('matriculas', fn ($q) => $q->whereIn('estado', Matricula::VIGENTES))
            ->with(['contactoEmergencia', 'documentos', 'matriculas' => fn ($q) => $q->where('estado', '!=', 'anulado')->with('programa')])
            ->orderBy('nombres')->get();

        $programas = Programa::deSede($sedeId)->where('estado', 'activo')->with('escuela')->orderBy('nombre')->get();
        // Inscripciones en línea que esperan matrícula (03-12-2026)
        $inscripciones = Inscripcion::where('sede_id', $sedeId)->where('estado', 'pendiente')->with('programa')->get()->keyBy('estudiante_id');

        $vista = $matriculas->map(fn (Matricula $m) => $this->matriculaParaVista($m))->values();
        // Paz y salvo: se mira lo que debe la persona en todas sus matrículas, no solo en una
        $deudas  = $vista->groupBy('estudiante_id')->map(fn ($ms) => $ms->sum('por_pagar'));
        $sinPlan = $vista->filter(fn ($m) => in_array($m['estado'], Matricula::VIGENTES, true) && ! $m['plan_pago'])->pluck('estudiante_id')->flip();
        $vista   = $vista->map(fn ($m) => $m + [
            'deuda_estudiante' => (int) $deudas[$m['estudiante_id']],
            'sin_plan_vigente' => $sinPlan->has($m['estudiante_id']),
        ]);

        return view('admin.matriculas.index', [
            'matriculas'    => $vista,
            'porMatricular' => $porMatricular->map(fn (User $e) => $this->estudianteParaVista($e, $inscripciones->get($e->id)))->values(),
            'grupos'        => $grupos->map(fn (Curso $c) => $this->grupoParaVista($c))->values(),
            'programas'     => $programas->map(fn (Programa $p) => $this->programaParaVista($p))->values(),
            'opciones'      => [
                'estados'         => Matricula::ESTADOS,
                'transiciones'    => Matricula::TRANSICIONES,
                'con_motivo'      => Matricula::CON_MOTIVO,
                'metodos'         => Pago::METODOS,
                'dia_vencimiento' => Pago::DIA_VENCIMIENTO,
                'hoy'             => today()->toDateString(),
                'sede'            => auth()->user()->sedeTrabajo()?->nombre,
            ],
        ]);
    }

    public function historial(Matricula $matricula): JsonResponse
    {
        abort_unless($matricula->sede_id === $this->sedeId(), 404);
        $filas = Auditoria::with('usuario')->where('entidad_tipo', 'Matricula')
            ->where('entidad_id', $matricula->id)
            ->when(request()->integer('antes'), fn ($q, $id) => $q->where('id', '<', $id))
            ->latest('id')->limit(26)->get();

        return response()->json([
            'antes' => $filas->count() > 25 ? $filas[24]->id : null,
            'historial' => $filas->take(25)->map(fn (Auditoria $a) => [
                'fecha' => $a->created_at->format('Y-m-d H:i'),
                'accion' => $a->accion,
                'texto' => $a->descripcion,
                'quien' => $a->usuario?->name ?? 'Sistema',
            ])->values(),
        ]);
    }

    public function destinos(Matricula $matricula): JsonResponse
    {
        abort_unless($matricula->sede_id === $this->sedeId(), 404);
        $grupos = Curso::deSede($this->sedeId())->where('programa_id', $matricula->programa_id)
            ->with(['programa.modulos', 'historialSesiones', 'cortesModulos'])->get();
        $bloqueados = $grupos->reject(fn (Curso $c) => $c->cerrado())
            ->mapWithKeys(fn (Curso $c) => [$c->id => $this->matriculas->noAlcanza($c, $matricula, $matricula->estado === 'activo')])
            ->filter();

        return response()->json(['no_alcanza' => (object) $bloqueados->all(), 'grupo_id' => $matricula->curso_id, 'estado' => $matricula->estado]);
    }

    public function store(MatriculaRequest $request): JsonResponse
    {
        $estudiante = $request->estudiante();
        $grupo      = $request->grupo();
        if (($request->filled('programa_id') && $request->integer('programa_id') !== $grupo->programa_id)
            || ($request->filled('jornada_grupo') && $request->input('jornada_grupo') !== $grupo->jornada)) {
            abort(409, 'El grupo cambió de carrera o jornada. Recarga la página antes de matricular.');
        }
        $m = $this->matriculas->matricular($estudiante, $grupo, $request->pagoMatricula(),
            $request->input('jornada_confirmada'), $request->integer('carrera_confirmada'));

        $pagada = $request->pagoMatricula() ? ' y pagó el derecho de matrícula' : '';
        Auditoria::registrar('crear', $m, "Matriculó a {$estudiante->name} en {$grupo->programa->nombre}, {$grupo->nombre} ({$grupo->codigo}), jornada {$grupo->jornada}{$pagada}.");

        return response()->json([
            'ok'      => true,
            'id'      => $m->id,
            'mensaje' => "{$estudiante->name} quedó ".($estudiante->genero === 'femenino' ? 'matriculada' : 'matriculado')." en {$grupo->nombre} ({$grupo->codigo}) con el código {$m->codigo}.",
        ]);
    }

    public function cambiarGrupo(CambioGrupoRequest $request, Matricula $matricula): JsonResponse
    {
        if ($request->filled('origen_id') && $request->integer('origen_id') !== $matricula->curso_id) {
            abort(409, 'El estudiante cambió de grupo. Recarga la ficha antes de continuar.');
        }
        $anterior = $matricula->curso;
        $nuevo    = $request->grupo();
        if ($anterior->jornada !== $nuevo->jornada && $request->input('jornada_confirmada') !== $nuevo->jornada) {
            throw \Illuminate\Validation\ValidationException::withMessages(['curso_id' => 'Confirma el cambio de jornada antes de trasladar al estudiante.']);
        }
        $this->matriculas->cambiarGrupo($matricula, $nuevo);

        $nombre = $matricula->estudiante->name;
        Auditoria::registrar('editar', $matricula, "Pasó a {$nombre} del {$anterior->nombre} ({$anterior->codigo}, {$anterior->jornada}) al {$nuevo->nombre} ({$nuevo->codigo}, {$nuevo->jornada}).");

        return response()->json(['ok' => true, 'mensaje' => "{$nombre} quedó en el {$nuevo->nombre} ({$nuevo->codigo})."]);
    }

    public function cambiarEstado(EstadoRequest $request, Matricula $matricula): JsonResponse
    {
        $estado = $request->input('estado');
        $fecha  = Carbon::parse($request->input('fecha'));
        $grupo  = $request->grupo();
        if ($estado === 'activo' && $grupo && $matricula->curso?->jornada !== $grupo->jornada
            && $request->input('jornada_confirmada') !== $grupo->jornada) {
            throw \Illuminate\Validation\ValidationException::withMessages(['curso_id' => 'Confirma la nueva jornada antes de reintegrar al estudiante.']);
        }
        $this->matriculas->cambiarEstado($matricula, $estado, $fecha, $request->input('motivo'), $grupo);

        $nombre = $matricula->estudiante->name;
        $texto  = match ($estado) {
            'aplazado' => "Aplazó la matrícula de {$nombre}",
            'retirado' => "Retiró a {$nombre} de la carrera",
            'graduado' => "Graduó a {$nombre}",
            'activo'   => "Reintegró a {$nombre} en el {$matricula->fresh()->curso->nombre}",
            'anulado'  => "Anuló la matrícula {$matricula->codigo} de {$nombre} (hecha por error)",
        };
        $motivo = $request->input('motivo') ? ': '.$request->input('motivo') : '';
        $accion = match ($estado) {
            'activo'   => 'activar',
            'graduado' => 'editar',
            'anulado'  => 'eliminar',
            default    => 'desactivar',
        };
        Auditoria::registrar($accion, $matricula, "{$texto} el {$fecha->format('d/m/Y')}{$motivo}.");

        return response()->json(['ok' => true, 'mensaje' => "{$texto}."]);
    }

    /** Retira la matrícula vigente y crea otra en un grupo de otro programa (lo adelantado pasa como abono). */
    public function cambiarPrograma(CambioProgramaRequest $request, Matricula $matricula): JsonResponse
    {
        $grupo = $request->grupo();
        $nueva = $this->matriculas->cambiarPrograma($matricula, $grupo, $request->input('motivo'));
        $nombre = $matricula->estudiante->name;
        $trasladado = (int) round($nueva->pagos()->sum('abonado') + (float) $nueva->saldo_favor);
        $abono = $trasladado > 0 ? ' Se trasladaron $ '.number_format($trasladado, 0, ',', '.').' pagados por adelantado.' : '';

        Auditoria::registrar('desactivar', $matricula,
            "Cambió de carrera a {$nombre}: retiró {$matricula->codigo} ({$matricula->programa->nombre}) y lo matriculó en {$grupo->programa->nombre} con {$nueva->codigo}: ".rtrim($request->input('motivo'), '.').".{$abono}");
        Auditoria::registrar('crear', $nueva,
            "Matriculó a {$nombre} en {$grupo->programa->nombre}, {$grupo->nombre} ({$grupo->codigo}) por cambio de carrera desde {$matricula->codigo}.{$abono}");

        return response()->json([
            'ok'      => true,
            'id'      => $nueva->id,
            'mensaje' => "{$nombre} quedó en {$grupo->programa->nombre}, {$grupo->nombre} ({$grupo->codigo}), con el código {$nueva->codigo}.{$abono}",
        ]);
    }

    /** Beca o convenio: porcentaje sobre el valor del programa (0 lo quita). */
    /**
     * Elige el plan de pago por el estudiante que todavía no lo eligió desde su panel (una sola vez; las cuotas cuentan
     * desde el inicio de clases del grupo). PagoService::elegirPlan lo revisa con la matrícula bloqueada y deja la
     * auditoría.
     */
    public function plan(PlanRequest $request, Matricula $matricula): JsonResponse
    {
        $n = $this->pagos->elegirPlan($matricula, $request->input('plan'), true);
        $nombre = $request->input('plan') === 'mensual' ? 'mensual' : ($matricula->programa->tipo_periodo === 'semestre' ? 'semestral' : 'trimestral');

        return response()->json(['ok' => true, 'mensaje' => 'Elegiste el plan '.$nombre.' de '.$matricula->estudiante->name.': se generaron '.$n.' '.($n === 1 ? 'cuota' : 'cuotas').'.']);
    }

    /**
     * Descarta una inscripción en línea con motivo (09-12-2026): sale de "por atender" y el estudiante ve el motivo en su
     * Inicio. La cuenta y sus documentos se conservan: la sede todavía puede matricularlo.
     */
    public function descartarInscripcion(DescartarInscripcionRequest $request, Inscripcion $inscripcion): JsonResponse
    {
        // Con la fila bloqueada: si otra persona la matriculó o la descartó a la vez, no se pisa
        $inscripcion = Inscripcion::whereKey($inscripcion->id)->lockForUpdate()->first();
        if ($inscripcion->estado !== 'pendiente') {
            throw ValidationException::withMessages(['motivo' => 'Esta inscripción ya se atendió: no está pendiente.']);
        }
        $inscripcion->update([
            'estado'       => 'descartada',
            'motivo'       => $request->input('motivo'),
            'atendido_por' => auth()->id(),
            'atendido_en'  => now(),
        ]);
        $estudiante = $inscripcion->estudiante;
        $carrera = Str::after($inscripcion->programa->nombre, 'Técnico Laboral en ');
        Auditoria::registrar('editar', $estudiante,
            "Descartó la inscripción en línea de {$estudiante->name} a {$carrera} ({$inscripcion->jornada}): {$request->input('motivo')}.");

        return response()->json(['ok' => true, 'mensaje' => "Se descartó la inscripción de {$estudiante->name}. Sigue en Por matricular por si vuelve."]);
    }

    public function descuento(DescuentoRequest $request, Matricula $matricula): JsonResponse
    {
        $pct    = round((float) $request->input('porcentaje'), 2);
        $antes  = (float) $matricula->descuento_pct;
        $cuotas = $this->pagos->aplicarDescuento($matricula, $pct, $request->input('motivo'));

        $nombre = $matricula->estudiante->name;
        $texto  = $pct > 0
            ? "Aplicó un descuento del {$this->porcentaje($pct)} a {$nombre}".($antes > 0 ? " (antes {$this->porcentaje($antes)})" : '').": {$request->input('motivo')}"
            : "Quitó el descuento del {$this->porcentaje($antes)} a {$nombre}";
        Auditoria::registrar('editar', $matricula, "{$texto}.");

        $detalle = $matricula->plan_pago
            ? ($cuotas === 1 ? ' Se recalculó 1 cuota.' : " Se recalcularon {$cuotas} cuotas.")
            : ' Se aplicará a sus cuotas cuando elija el plan de pago.';

        return response()->json(['ok' => true, 'mensaje' => ($pct > 0 ? "Descuento del {$this->porcentaje($pct)} guardado." : 'Se quitó el descuento.').$detalle]);
    }

    /* ── Auxiliares ── */

    /** 20 → "20 %", 12.5 → "12,5 %". */
    private function porcentaje(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',').' %';
    }

    private function concepto(Pago $p, ?int $total): string
    {
        return $p->tipo === 'matricula' ? 'Derecho de matrícula' : "Cuota {$p->numero_cuota} de {$total}";
    }

    private function sedeId(): int
    {
        $sedeId = auth()->user()->sedeTrabajoId();
        abort_if(! $sedeId, 403, 'Tu usuario no tiene una sede asignada.');

        return $sedeId;
    }

    /** Forma que espera matriculas.js. */
    private function matriculaParaVista(Matricula $m): array
    {
        $e     = $m->estudiante;
        $total = $m->totalCuotas($m->pagos);

        return array_merge([
            'id'            => $m->id,
            'codigo'        => $m->codigo,
            'estudiante_id' => $e->id,
            'nombres'       => $e->nombres,
            'apellidos'     => $e->apellidos,
            'tipo_doc'      => $e->tipo_documento,
            'documento'     => $e->numero_documento,
            'fecha_nac'     => $e->fecha_nacimiento?->format('Y-m-d'),
            'telefono'      => $e->telefono,
            'email'         => $e->email,
            'contacto'      => $e->contactoEmergencia?->paraVista(),
            'programa_id'   => $m->programa_id,
            'tipo_periodo'  => $m->programa->tipo_periodo,
            'grupo_id'      => $m->curso_id,
            'estado'        => $m->estado,
            'estado_fecha'  => $m->estado_fecha?->format('Y-m-d'),
            'estado_motivo' => $m->estado_motivo,
            'fecha'         => $m->fecha_inicio->format('Y-m-d'),
            'asistencia'    => $this->estudiantes->porcentajeAsistencia($e, $m->curso, $m),
            'documentos_pendientes' => EstudianteDocumento::pendientesDe($e),
            // Módulos de la malla sin aprobar (graduar exige que no quede ninguno)
            'modulos_pendientes'    => $m->estado === 'activo' ? $this->calificaciones->pendientesParaGraduar($m) : [],
            'sin_malla'             => $m->programa->modulos->isEmpty(),
            'descuento_pct'    => (float) $m->descuento_pct,
            'descuento_motivo' => $m->descuento_motivo,
            'cobros'        => $m->pagos->map(fn (Pago $p) => [
                'id'          => $p->id,
                'tipo'        => $p->tipo,
                'concepto'    => $this->concepto($p, $total),
                'periodo'     => $p->tipo === 'matricula' ? 'Pago único' : self::MESES[$p->fecha_vencimiento->month - 1].' '.$p->fecha_vencimiento->year,
                'vence'       => $p->fecha_vencimiento?->format('Y-m-d'),
                'valor'       => (int) round($p->monto_total),
                'valor_programa' => (int) round($p->monto_programa),
                'descuento'   => (int) round($p->descuento),
                'valor_sistema'  => (int) round($p->monto_sistema),
                'abonado'     => (int) round($p->disponible()),
                'reembolsado' => (int) round($p->reembolsado),
                'retenido'    => (int) round($p->retenido),
                'restante'    => (int) round($p->restante()),
                'estado'      => $p->estadoActual(),
                'fecha_pago'  => $p->fecha_pago?->format('Y-m-d'),
            ])->values(),
            // Pagos recibidos (cada uno con su recibo), del más reciente al más viejo
            'recaudos'      => $m->recaudos->map(fn (Recaudo $r) => [
                'id'          => $r->id,
                'recibo'      => $r->recibo,
                'fecha'       => $r->fecha_pago->format('Y-m-d'),
                'valor'       => (int) round($r->valor),
                'metodo'      => $r->metodo_pago,
                'referencia'  => $r->referencia,
                'observacion' => $r->observacion,
                'registro'    => $r->registradoPor?->name,
                'cubre'       => $r->cobros->map(fn (Pago $p) => [
                    'concepto' => $this->concepto($p, $total),
                    'monto'    => (int) round($p->pivot->monto),
                ])->values(),
                'anulado'     => $r->anulado(),
                'anulado_en'  => $r->anulado_en?->format('Y-m-d'),
                'anulado_por' => $r->anuladoPor?->name,
                'motivo_anulacion' => $r->motivo_anulacion,
                'url'         => route('admin.matriculas.recibo', $r),
            ])->values(),
            // Dinero adelantado de una matrícula retirada o aplazada: cuánto cubre deuda y cuánto se devolvería
            'adelantado'    => in_array($m->estado, ['retirado', 'aplazado'], true)
                ? $this->pagos->repartoAdelantado($m)
                : ['total' => 0, 'cubre' => 0, 'resto' => 0],
            'saldo_favor'   => (int) round($m->saldo_favor),
            'devoluciones'  => $m->devoluciones->map(fn (Devolucion $d) => [
                'id'          => $d->id,
                'comprobante' => $d->comprobante,
                'fecha'       => $d->fecha->format('Y-m-d'),
                'valor'       => (int) round($d->valor),
                'metodo'      => $d->metodo_pago,
                'referencia'  => $d->referencia,
                'motivo'      => $d->motivo,
                'registro'    => $d->registradoPor?->name,
                'url'         => route('admin.matriculas.devolucion', $d),
            ])->values(),
            // Cambio de programa: de cuál viene y cuál la reemplazó
            'origen'        => $m->origen ? ['id' => $m->origen->id, 'codigo' => $m->origen->codigo] : null,
            'siguiente'     => $m->siguiente ? ['id' => $m->siguiente->id, 'codigo' => $m->siguiente->codigo] : null,
            'documentos_url' => [
                'constancia'  => route('admin.matriculas.constancia', $m),
                'paz_y_salvo' => route('admin.matriculas.paz-y-salvo', $m),
            ],
            // Diploma de grado de una carrera terminada (03-12-2026)
            'certificado'   => $m->certificado?->datos(route('admin.matriculas.certificado.archivo', $m)),
            'certificado_subir' => route('admin.matriculas.certificado.subir', $m),
        ], $this->pagos->resumen($m));
    }

    private function estudianteParaVista(User $e, ?Inscripcion $inscripcion = null): array
    {
        $ultima = $e->matriculas->sortByDesc('id')->first();

        return [
            'id'          => $e->id,
            'nombres'     => $e->nombres,
            'apellidos'   => $e->apellidos,
            'tipo_doc'    => $e->tipo_documento,
            'documento'   => $e->numero_documento,
            'fecha_nac'   => $e->fecha_nacimiento?->format('Y-m-d'),
            'contacto'    => $e->contactoEmergencia?->paraVista(),
            'documentos_pendientes' => EstudianteDocumento::pendientesDe($e),
            'anterior'    => $ultima ? ['codigo' => $ultima->codigo, 'estado' => $ultima->estado, 'programa' => $ultima->programa->nombre] : null,
            'registrado'  => $e->created_at->format('Y-m-d'),
            'inscripcion' => $inscripcion?->datos(),
        ];
    }

    private function grupoParaVista(Curso $c): array
    {
        return [
            'id'          => $c->id,
            'codigo'      => $c->codigo,
            'grupo'       => $c->nombre,
            'programa_id' => $c->programa_id,
            'programa'    => $c->programa->nombre,
            'escuela'     => $c->programa->escuela->nombre,
            'jornada'     => $c->jornada,
            'horario'     => $c->sesiones->isEmpty() ? ['Sin horario asignado'] : $c->horarioTexto(),
            'docente'     => $c->docente()?->name ?? 'Sin docente asignado',
            'inicio'      => $c->fecha_inicio->format('Y-m-d'),
            'fin'         => $c->fin()->format('Y-m-d'),
            'estado'      => $c->estado,
            'cupo'        => $c->programa->cupo_grupo,
            'inscritos'   => $c->estudiantes_activos_count,
        ];
    }

    private function programaParaVista(Programa $p): array
    {
        return [
            'id'          => $p->id,
            'nombre'      => $p->nombre,
            'escuela'     => $p->escuela->nombre,
            // Sin malla no se matricula (MatriculaRequest, auditoría 02-12-2026)
            'malla'       => $p->modulos()->exists(),
            'matricula'   => (int) round($p->matricula),
            'precio'      => (int) round($p->precio_total),
            'meses'       => $p->duracion_meses,
            'periodos'    => $p->duracion_periodos,
            'tipo_periodo'=> $p->tipo_periodo,
            'cuota_mensual' => (int) round($p->cuotaMensual()),
            'cuota_periodo' => (int) round($p->cuotaPorPeriodo()),
            // El último periodo puede ser más corto (10 meses por trimestre: 3 + 3 + 3 + 1)
            'meses_ultimo'  => $p->mesesDelPeriodo(max(0, $p->duracion_periodos - 1)),
            'meses_periodo' => $p->mesesDelPeriodo(0),
        ];
    }
}
