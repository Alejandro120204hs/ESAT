<?php

namespace App\Services\Academico;

use App\Models\Academico\Curso;
use App\Models\Finanzas\Matricula;
use App\Models\Sistema\Auditoria;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * El estado del grupo sigue sus fechas (decidido con el usuario el 16-12-2026; antes lo cambiaba la administración a mano y
 * quedaban grupos "activos" que ya habían terminado). Lo aplica cada día la tarea grupos:estados:
 * - En planificación → Activo el día que empieza, si ya se puede activar (docente activo, jornada que la carrera ofrece y un
 *   horario válido). Si no, sigue en planificación y el Inicio de la administración lo avisa con el motivo.
 * - Activo → Finalizado cuando terminaron sus clases y no le quedan estudiantes con matrícula vigente (activa o aplazada).
 *   Con estudiantes vigentes no se cierra: el Inicio avisa que falta graduarlos o retirarlos.
 * La administración sigue pudiendo activar, finalizar, cerrar sin abrir y reabrir desde la ficha del grupo.
 */
class EstadoGruposService
{
    public function __construct(private HorarioService $horario)
    {
    }

    /** Cambia el estado de los grupos que ya llegaron a su fecha. Devuelve [activados, finalizados] (textos). */
    public function actualizar(?CarbonInterface $ahora = null): array
    {
        $hoy = ($ahora ?? now())->copy()->startOfDay();
        $activados = $finalizados = [];

        $porEmpezar = Curso::where('estado', 'planificacion')->whereDate('fecha_inicio', '<=', $hoy->toDateString())->pluck('id');
        foreach ($porEmpezar as $id) {
            DB::transaction(function () use ($id, $hoy, &$activados) {
                $c = Curso::whereKey($id)->lockForUpdate()->with(['programa', 'sesiones', 'docentes.docentePerfil'])->first();
                if (! $c || $c->estado !== 'planificacion' || $c->fecha_inicio->gt($hoy) || $this->motivoSinActivar($c)) {
                    return;
                }
                $c->update(['estado' => 'activo']);
                Auditoria::registrar('activar', $c, "El {$c->nombre} ({$c->codigo}) quedó activo: empezó el {$c->fecha_inicio->format('d/m/Y')} (tarea automática).", $c->sede_id);
                $activados[] = "{$c->codigo} (sede {$c->sede_id})";
            });
        }

        foreach (Curso::where('estado', 'activo')->pluck('id') as $id) {
            DB::transaction(function () use ($id, $hoy, &$finalizados) {
                $c = Curso::whereKey($id)->lockForUpdate()->with('programa')->first();
                if (! $c || $c->estado !== 'activo' || $c->fin()->gt($hoy) || $this->vigentes($c)) {
                    return;
                }
                $c->update(['estado' => 'finalizado']);
                Auditoria::registrar('desactivar', $c, "El {$c->nombre} ({$c->codigo}) quedó finalizado: terminó sus clases el {$c->fin()->format('d/m/Y')} y no le quedan estudiantes vigentes (tarea automática).", $c->sede_id);
                $finalizados[] = "{$c->codigo} (sede {$c->sede_id})";
            });
        }

        return [$activados, $finalizados];
    }

    /** Por qué un grupo en planificación no se activa solo (null si se puede): le falta horario o lo de impedimentoParaActivar. */
    public function motivoSinActivar(Curso $curso): ?string
    {
        if ($curso->sesiones->isEmpty()) {
            return 'Asígnale los días y las horas de clase en Horarios.';
        }

        return $this->impedimentoParaActivar($curso);
    }

    /**
     * Al activar (o reabrir un finalizado) lo ya definido debe seguir valiendo: mientras estuvo cerrado pudieron cambiar el
     * docente, las jornadas de la carrera u otros horarios. La usan la ficha del grupo y la tarea automática.
     */
    public function impedimentoParaActivar(Curso $curso): ?string
    {
        $docente = $curso->docente();
        if (! $docente) {
            return 'Asigna un docente antes de activar el grupo.';
        }
        if ($docente->docentePerfil?->estado !== 'activo') {
            return "{$docente->name} ya no está activo como docente: asígnale otro docente al grupo antes de activarlo.";
        }

        $programa = $curso->programa;
        if (! in_array($curso->jornada, $programa->jornadas ?? [], true)) {
            return 'La carrera ya no se ofrece en jornada '.mb_strtolower($curso->jornada).': cambia la jornada del grupo antes de activarlo.';
        }

        $sesiones = $curso->sesiones->map(fn ($s) => ['dia' => $s->dia, 'hora_inicio' => $s->inicio(), 'hora_fin' => $s->fin()])->all();
        if ($sesiones) {
            $error = $this->horario->fueraDeJornada($curso->jornada, $sesiones)
                ?? $this->horario->excedeTope($programa, $sesiones, $curso->fecha_inicio, $curso->fecha_fin)
                ?? $this->horario->cruceDocente($docente->id, $sesiones, $curso->fecha_inicio, $curso->fecha_fin, $curso->id);
            if ($error) {
                return "No se puede activar: {$error} Ajusta el horario en Horarios.";
            }
        }

        return null;
    }

    /** Estudiantes con matrícula vigente (activa o aplazada) en el grupo. */
    public function vigentes(Curso $curso): int
    {
        return $curso->matriculas()->whereIn('estado', Matricula::VIGENTES)->count();
    }
}
