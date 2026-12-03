<?php

namespace App\Http\Controllers\Admin\Horarios;

use App\Enums\RolUsuario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Horarios\HorarioRequest;
use App\Models\Academico\Curso;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Academico\CalificacionService;
use App\Services\Academico\HorarioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Illuminate\Validation\ValidationException;

/**
 * Panel Admin › Horarios: días y horas de clase de cada grupo (curso_sesiones)
 * y su docente. Las reglas (tope de horas, cruces) viven en HorarioService.
 */
class HorarioController extends Controller
{
    public function __construct(private HorarioService $horario)
    {
    }

    public function index(): View
    {
        $sedeId = $this->sedeId();

        // Los grupos finalizados ya no tienen clases: no se muestran
        $grupos = Curso::deSede($sedeId)
            ->where('estado', '!=', 'finalizado')
            ->with(['programa.escuela', 'sesiones', 'historialSesiones', 'docentes'])
            ->orderBy('codigo')
            ->get();

        $docentes = User::where('role', RolUsuario::Docente)->where('sede_id', $sedeId)
            ->whereHas('docentePerfil', fn ($q) => $q->where('estado', 'activo'))
            ->with('docentePerfil.escuela')
            ->orderBy('nombres')->orderBy('apellidos')->get()
            ->map(fn ($d) => ['id' => $d->id, 'nombre' => $d->name, 'escuela' => $d->docentePerfil->escuela->nombre]);

        return view('admin.horarios.index', [
            'grupos'   => $grupos->map(fn (Curso $c) => $this->paraVista($c))->values(),
            'docentes' => $docentes,
            'horaMin'  => HorarioRequest::HORA_MIN,
            'horaMax'  => HorarioRequest::HORA_MAX,
            'rangosJornada' => Curso::RANGOS_JORNADA,
        ]);
    }

    /** Asigna o reemplaza el horario semanal del grupo y su docente. */
    public function update(HorarioRequest $request, Curso $curso): JsonResponse
    {
        $nuevo = ! $curso->sesiones()->exists();

        DB::transaction(function () use ($request, $curso) {
            // Con el grupo y el docente bloqueados (M13): dos horarios a la vez no le dan al mismo docente dos clases a la misma
            // hora, y un grupo que otra persona finalizó no cambia (auditoría general)
            $curso = Curso::whereKey($curso->id)->lockForUpdate()->firstOrFail();
            if ($curso->estado === 'finalizado') {
                throw ValidationException::withMessages(['sesiones' => 'El grupo ya está finalizado: otra persona lo acaba de cambiar. Recarga la página.']);
            }
            $docenteId = $request->integer('docente_id');
            User::whereKey($docenteId)->lockForUpdate()->first();
            $desde = $curso->conservaHorarioAnterior() ? today()->addDay() : $curso->fecha_inicio;
            if ($error = app(HorarioService::class)->cruceDocente($docenteId, $request->sesiones(), $desde, $curso->fecha_fin, $curso->id)) {
                throw ValidationException::withMessages(['docente_id' => $error]);
            }
            $nuevas = $request->sesiones();
            $iguales = fn () => $curso->sesiones->map(fn ($s) => [$s->dia, $s->inicio(), $s->fin()])->sort()->values()->all()
                === collect($nuevas)->map(fn ($s) => [$s['dia'], substr($s['hora_inicio'], 0, 5), substr($s['hora_fin'], 0, 5)])->sort()->values()->all();
            $calificaciones = app(CalificacionService::class);
            if (! $curso->conservaHorarioAnterior()) {
                // Nada registrado: cambiarlo es corregirlo, se reemplaza completo (y los módulos se reparten desde el inicio)
                $curso->historialSesiones()->delete();
                $curso->sesiones()->createMany($nuevas);
                $calificaciones->olvidarModulos($curso);
            } elseif (! $iguales()) {
                // Lo ya dictado no cambia (HALLAZGOS A7): el de antes rige hasta hoy y el nuevo desde mañana; los módulos
                // ya pasados conservan sus fechas y solo se reparte lo que falta (DC1)
                $calificaciones->congelarModulos($curso);
                $manana = today()->addDay();
                $curso->historialSesiones()->whereDate('desde', '>=', $manana->toDateString())->delete();   // un cambio de hoy que no alcanzó a regir
                $curso->sesiones()->update(['hasta' => today()->toDateString()]);
                $curso->sesiones()->createMany(array_map(fn ($s) => $s + ['desde' => $manana->toDateString()], $nuevas));
            }
            $curso->asignarDocente($request->integer('docente_id'));
        });

        $texto = $nuevo ? 'Asignó el horario' : 'Editó el horario';
        Auditoria::registrar($nuevo ? 'crear' : 'editar', $curso, "{$texto} del {$curso->nombre} ({$curso->codigo}).");

        return response()->json(['ok' => true, 'mensaje' => "Se guardó el horario del {$curso->nombre} ({$curso->codigo})."]);
    }

    /* ── Auxiliares ── */

    private function sedeId(): int
    {
        $sedeId = auth()->user()->sedeTrabajoId();
        abort_if(! $sedeId, 403, 'Tu usuario no tiene una sede asignada.');

        return $sedeId;
    }

    /** Forma que espera horarios.js. */
    private function paraVista(Curso $c): array
    {
        $docente  = $c->docente();
        $rige     = $c->sesiones->isNotEmpty() && $c->conservaHorarioAnterior() ? today()->addDay() : $c->fecha_inicio;
        $sesiones = $c->sesiones->map(fn ($s) => ['dia' => $s->dia, 'hora_inicio' => $s->inicio(), 'hora_fin' => $s->fin()])->values();

        return [
            'id'               => $c->id,
            'codigo'           => $c->codigo,
            'grupo'            => $c->nombre,
            'programa'         => $c->programa->nombre,
            'escuela'          => $c->programa->escuela->nombre,
            'sigla'            => mb_strtolower($c->programa->escuela->sigla),
            'docente_id'       => $docente?->id,
            'docente'          => $docente?->name ?? 'Sin asignar',
            'jornada'          => $c->jornada,
            'estado'           => $c->estado,
            'sesiones'         => $sesiones,
            // Para el tope: el horario no puede sumar más horas que las del programa
            'horas_programa'   => $c->programa->horas,
            'horas_programadas'=> round($this->horario->horasDelGrupo($c)),
            'fecha_inicio_iso' => $c->fecha_inicio->format('Y-m-d'),
            'fecha_fin_iso'    => $c->fecha_fin->format('Y-m-d'),
            // Si ya tiene clases registradas, un cambio rige desde mañana y lo ya dictado suma con el horario de antes (A7)
            'rige_desde_iso'   => $rige->format('Y-m-d'),
            'horas_previas'    => $rige->gt($c->fecha_inicio) ? round($this->horario->horasDelGrupo($c, $rige), 1) : 0,
        ];
    }
}
