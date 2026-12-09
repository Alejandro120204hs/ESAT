<?php

namespace App\Services\Reportes;

use App\Models\Academico\Calificacion;
use App\Models\Academico\Curso;
use App\Models\Academico\CursoModuloPeso;
use App\Models\Academico\CursoSesion;
use App\Models\Finanzas\Matricula;
use App\Models\Finanzas\Pago;
use App\Models\Institucional\Sede;
use App\Models\User;
use App\Services\Academico\AsistenciaService;
use App\Services\Academico\AulaService;
use App\Services\Academico\CalificacionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Panel Admin › Reportes de una sede: los datos con sus fechas para que reportes.js arme cada documento como estaba
 * al cierre de cualquier mes (matrículas y su cambio de estado, grupos con sus clases y las fechas de cada módulo,
 * notas con su fecha, asistencia por clase y cada cobro con los pagos que recibió). No guarda nada.
 * La asistencia va por matrícula (no por estudiante): quien vuelve con una matrícula nueva no mezcla la del grupo viejo.
 */
class ReporteService
{
    private const LETRA = ['presente' => 'P', 'tarde' => 'T', 'ausente' => 'A', 'excusa' => 'E'];

    public function __construct(
        private AsistenciaService $asistencia,
        private CalificacionService $calificaciones,
    ) {}

    public function datosSede(int $sedeId): array
    {
        $sede = Sede::findOrFail($sedeId);
        $cursos = Curso::where('sede_id', $sedeId)->with(['programa.modulos', 'docentes', 'sesiones', 'historialSesiones'])->orderBy('id')->get();
        $matriculas = Matricula::where('sede_id', $sedeId)->where('estado', '!=', 'anulado')
            ->with(['estudiante.contactoEmergencia', 'grupos'])->orderBy('id')->get();
        $porId = $cursos->keyBy('id');

        $grupos = $cursos->map(fn (Curso $c) => $this->grupo($c))->values();

        return [
            'sede'        => ['nombre' => $sede->nombre, 'ciudad' => $sede->ciudad],
            'grupos'      => $grupos,
            'estudiantes' => $matriculas->pluck('estudiante')->unique('id')->map(fn (User $e) => $this->estudiante($e))->values(),
            'matriculas'  => $matriculas->map(fn (Matricula $m) => [
                'id'           => $m->id,
                'estudiante_id' => $m->estudiante_id,
                'programa_id'  => $m->programa_id,
                'grupo_id'     => $m->curso_id,
                'estado'       => $m->estado,
                'fecha'        => $m->fecha_inicio?->toDateString(),
                'estado_fecha' => $m->estado_fecha?->toDateString(),
                'motivo'       => $m->estado_motivo,
                // Sus pasos por grupos (historial): en qué grupo contaba cada día
                'pasos'        => $this->pasos($m, $porId),
            ])->values(),
            'asistencia'  => $this->asistencias($grupos, $matriculas, $porId),
            'notas'       => Calificacion::whereIn('matricula_id', $matriculas->pluck('id'))->with('repeticiones')->orderBy('id')->get()->map(fn (Calificacion $k) => [
                'matricula_id' => $k->matricula_id,
                'modulo_id'    => $k->programa_modulo_id,
                'nota'         => (float) $k->nota,
                'fecha'        => $k->fecha_nota->toDateString(),
                'hab'          => $k->habilitacion !== null ? (float) $k->habilitacion : null,
                'fecha_hab'    => $k->fecha_habilitacion?->toDateString(),
                // Repeticiones del módulo (perdió la habilitación; 01-12-2026): desde cuándo y su nota con fecha
                'reps'         => $k->repeticiones->map(fn ($r) => ['desde' => $r->created_at->toDateString(),
                    'nota' => $r->nota !== null ? (float) $r->nota : null, 'fecha' => $r->fecha_nota?->toDateString()])->values()->all(),
            ])->values(),
            'cobros'      => $this->cobros($matriculas),
            // El Aula virtual de cada grupo, trabajo por trabajo (02-12-2026: el Administrativo y el Admin también la ven)
            'aula'        => (object) app(AulaService::class)->detalleAula($cursos),
            'pesos'       => (object) CursoModuloPeso::whereIn('curso_id', $cursos->pluck('id'))->get()
                ->groupBy('curso_id')->map(fn ($ps) => $ps->pluck('peso_aula', 'programa_modulo_id'))->all(),
        ];
    }

    /** Grupo con sus clases dictadas, su horario y las fechas de cada módulo (las mismas de Calificaciones). */
    private function grupo(Curso $c): array
    {
        $tieneHorario = $c->sesiones->isNotEmpty();
        $modulos = $tieneHorario ? collect($this->calificaciones->fechasModulos($c))->keyBy('id') : collect();
        $docente = $c->docentes->first();

        return [
            'id'          => $c->id,
            'nombre'      => $c->nombre,
            'programa_id' => $c->programa_id,
            'programa'    => str_replace('Técnico Laboral en ', '', $c->programa->nombre),
            'jornada'     => $c->jornada,
            'estado'      => $c->estado,
            'inicio'      => $c->fecha_inicio?->toDateString(),
            'fin'         => $c->fin()->toDateString(),
            'horario'     => $tieneHorario ? $this->horario($c) : '',
            'docente'     => $docente ? trim($docente->nombres.' '.$docente->apellidos) : null,
            'fechas'      => $tieneHorario ? $this->asistencia->fechasDictadas($c) : [],
            'modulos'     => $c->programa->modulos->sortBy('orden')->values()->map(fn ($m) => [
                'id'     => $m->id,
                'nombre' => $m->nombre,
                'horas'  => $m->horas,
                'ini'    => $modulos->get($m->id)['ini'] ?? null,
                'fin'    => $modulos->get($m->id)['fin'] ?? null,
            ])->all(),
        ];
    }

    /** "Lun · Mié · Vie  08:00 – 12:00", igual que en Asistencia. */
    private function horario(Curso $c): string
    {
        $dias = $c->sesiones->map(fn (CursoSesion $s) => Curso::DIA_CORTO[$s->dia])->implode(' · ');
        $horas = $c->sesiones->map(fn (CursoSesion $s) => $s->inicio().' – '.$s->fin())->unique()->implode(' / ');

        return $dias.'  '.$horas;
    }

    private function estudiante(User $e): array
    {
        return [
            'id'         => $e->id,
            'tipo_doc'   => $e->tipo_documento,
            'documento'  => $e->numero_documento,
            'nombres'    => $e->nombres,
            'apellidos'  => $e->apellidos,
            'genero'     => $e->genero,
            'nacimiento' => $e->fecha_nacimiento?->toDateString(),
            'municipio'  => $e->ciudad_residencia,
            'celular'    => $this->digitos($e->telefono),
            'contacto'   => $e->contactoEmergencia?->paraVista(),
        ];
    }

    /**
     * Un código por clase del grupo de cada matrícula (P, T, A, E o - sin registrar), alineado con grupos[].fechas,
     * con el motivo de cada excusa. También de los grupos finalizados.
     */
    /** [{grupo_id, desde, hasta}]: las fechas en que contaba en cada grupo (Matricula::ventanasEn). */
    private function pasos(Matricula $m, Collection $cursos): array
    {
        $out = [];
        foreach ($m->periodos()->pluck('curso_id')->unique() as $id) {
            $c = $cursos->get($id);
            foreach ($c ? $m->ventanasEn($c) : [] as $v) {
                $out[] = ['grupo_id' => $id] + $v;
            }
        }

        return $out;
    }

    private function asistencias(Collection $grupos, Collection $matriculas, Collection $cursos): Collection
    {
        $regs = DB::table('asistencias')->whereIn('curso_id', $grupos->pluck('id'))
            ->get(['curso_id', 'estudiante_id', 'fecha', 'estado', 'motivo'])
            ->groupBy(fn ($r) => $r->curso_id.'-'.$r->estudiante_id);

        $out = collect();
        foreach ($grupos as $g) {
            $idx = array_flip($g['fechas']);
            $curso = $cursos->get($g['id']);
            // Las matrículas que pasaron por el grupo (también las que se cambiaron a otro), solo en sus fechas allí
            foreach ($matriculas as $m) {
                $ventanas = $m->ventanasEn($curso);
                if (! $ventanas) {
                    continue;
                }
                $rs = $regs->get($g['id'].'-'.$m->estudiante_id)?->filter(fn ($r) => Matricula::enVentanas($ventanas, substr((string) $r->fecha, 0, 10)));
                if (! $rs || $rs->isEmpty()) {
                    continue;
                }
                $cod = str_repeat('-', count($g['fechas']));
                $motivos = [];
                foreach ($rs as $r) {
                    $f = substr((string) $r->fecha, 0, 10);
                    if (! isset($idx[$f])) {
                        continue;
                    }
                    $cod[$idx[$f]] = self::LETRA[$r->estado];
                    if ($r->estado === 'excusa' && $r->motivo) {
                        $motivos[$idx[$f]] = $r->motivo;
                    }
                }
                $out->push(['matricula_id' => $m->id, 'estudiante_id' => $m->estudiante_id, 'grupo_id' => $g['id'], 'cod' => $cod, 'motivos' => (object) $motivos]);
            }
        }

        return $out->values();
    }

    /** Cobros vigentes (sin los anulados) con lo pagado y su fecha: recibos sin anular y lo cubierto con saldo a favor (Pago::pagosFechados). */
    private function cobros(Collection $matriculas): Collection
    {
        return Pago::whereIn('matricula_id', $matriculas->pluck('id'))->where('estado', '!=', 'anulado')->whereNotNull('fecha_vencimiento')
            ->with(['recaudos' => fn ($q) => $q->whereNull('anulado_en')])->orderBy('id')->get()
            ->map(fn (Pago $p) => [
                'matricula_id' => $p->matricula_id,
                'concepto'     => $p->tipo === 'matricula' ? 'Derecho de matrícula' : 'Cuota '.$p->numero_cuota,
                'vence'        => $p->fecha_vencimiento->toDateString(),
                'valor'        => (int) round((float) $p->monto_total),
                'pagos'        => array_map(fn ($x) => [$x[0], (int) round($x[1])], $p->pagosFechados()),
            ])->values();
    }

    private function digitos(?string $tel): string
    {
        return preg_replace('/\D/', '', (string) $tel);
    }
}
