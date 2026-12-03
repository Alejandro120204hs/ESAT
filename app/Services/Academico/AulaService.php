<?php

namespace App\Services\Academico;

use App\Models\Academico\Actividad;
use App\Models\Academico\Calificacion;
use App\Models\Academico\Curso;
use App\Models\Academico\CursoModuloPeso;
use App\Models\Academico\Entrega;
use App\Models\Academico\Evaluacion;
use App\Models\Academico\EvaluacionIntento;
use App\Models\Academico\Material;
use App\Models\Academico\Opcion;
use App\Models\Academico\Oportunidad;
use App\Models\Academico\Pregunta;
use App\Models\Academico\Repeticion;
use App\Models\Academico\RespuestaEstudiante;
use App\Models\Finanzas\Matricula;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Support\Archivos;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Aula virtual (24-11-2026): el docente crea evaluaciones de selección múltiple y actividades para su grupo, cada una
 * con un módulo de la malla; el estudiante con matrícula activa en el grupo las responde o entrega. Reglas acordadas
 * con el usuario:
 * - Una evaluación se responde una sola vez y hasta su fecha límite; la nota sale al enviar (Evaluacion::nota) y las
 *   respuestas correctas solo se muestran después del cierre. El docente la edita o elimina mientras nadie la responda.
 * - Una actividad recibe un archivo (PDF, Word, JPG o PNG, máx. 10 MB) y se cambia hasta la fecha límite o hasta que
 *   el docente la califique (1,0 a 5,0 con un decimal y un comentario). Se elimina solo sin entregas.
 * - Sus notas son aparte: no calculan la nota del módulo, que el docente sigue poniendo en Notas (allí las ve como
 *   referencia, notasPorModulo).
 * - 27-11-2026: una actividad puede llevar un archivo de apoyo del docente (la guía) y cada grupo tiene material de clase
 *   (un archivo, un enlace o los dos, de un módulo o de todo el grupo). Los descarga quien tiene matrícula en el grupo.
 * - 27-11-2026: una evaluación puede tener tiempo límite (el docente elige los minutos). Las preguntas se ven al
 *   comenzarla (iniciar) y el tiempo cuenta desde ahí, hasta su cierre como máximo; si se acaba, se envía lo marcado y lo
 *   que falte cuenta como malo. Quien la comenzó y no envió a tiempo queda sin responder. Con respuestas se pueden
 *   corregir textos, el cierre y hasta la respuesta correcta (se recalculan las notas), pero no agregar ni quitar
 *   preguntas u opciones.
 * Todo se vuelve a revisar aquí con la fila bloqueada (dos envíos a la vez, M13).
 */
class AulaService
{
    /** Una evaluación comenzada o respondida, o una actividad con entregas, no cambia de módulo: sus notas ya cuentan ahí. */
    public const MODULO_FIJO = 'Ya hay respuestas o entregas: no cambia de módulo. Si la pusiste en el módulo equivocado, crea una nueva.';

    public const DISCO = 'local';
    public const MAX_ARCHIVO_KB = 10240;
    public const EXTENSIONES = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];
    /** Lo que sube el docente (guía de una actividad o material de clase): también presentaciones y hojas de cálculo. */
    public const EXTENSIONES_DOCENTE = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png'];

    public function __construct(private CalificacionService $calificaciones) {}

    /* ── Estudiante ──────────────────────────────────────────────────────── */

    /**
     * La matrícula activa del estudiante en ese grupo (solo con ella responde o entrega). Al escribir se bloquea ($bloquear):
     * así dos envíos suyos a la vez se atienden en orden sin bloquear la evaluación o la actividad, que comparte con todo el
     * grupo (M13, auditoría ES16).
     */
    public function matriculaActivaEn(User $estudiante, Curso $curso, bool $bloquear = false, ?int $moduloId = null): ?Matricula
    {
        $q = Matricula::where('estudiante_id', $estudiante->id)->where('estado', 'activo')
            ->where(fn ($w) => $w->where('curso_id', $curso->id)
                // Repite aquí ese módulo (02-12-2026): participa en el Aula de ese módulo en este grupo
                ->orWhere(fn ($r) => $moduloId ? $r->whereHas('calificaciones', fn ($c) => $c->where('programa_modulo_id', $moduloId)
                    ->whereHas('repeticion', fn ($x) => $x->where('curso_id', $curso->id))) : $r->whereRaw('1 = 0')));

        return ($bloquear ? $q->lockForUpdate() : $q)->first();
    }

    /**
     * Dónde repite módulos una matrícula (02-12-2026): [{curso, moduloId, ini, fin, vigente}] por cada repetición (también las
     * que ya pasaron), con las fechas del módulo en ese grupo. vigente = la repetición que cuenta y la matrícula sigue activa.
     */
    public function repeticionesDe(Matricula $m, ?CarbonInterface $ahora = null): array
    {
        $out = [];
        $m->loadMissing('calificaciones.repeticiones.curso');
        foreach ($m->calificaciones as $c) {
            foreach ($c->repeticiones as $r) {
                if (! $r->curso) {
                    continue;
                }
                $r->curso->loadMissing(['programa.modulos', 'historialSesiones', 'sesiones']);
                $mod = collect($this->calificaciones->fechasModulos($r->curso, $ahora))->firstWhere('id', $c->programa_modulo_id);
                $out[] = ['curso' => $r->curso, 'moduloId' => $c->programa_modulo_id, 'modulo' => $mod['nombre'] ?? '', 'ini' => $mod['ini'] ?? null,
                    'fin' => $mod['fin'] ?? null, 'vigente' => $m->estado === 'activo' && $c->repeticion?->id === $r->id];
            }
        }

        return $out;
    }

    /**
     * El Aula de una matrícula: la de su grupo actual y la de los grupos por los que pasó (historial de grupos), para que
     * un cambio de grupo no le borre sus resultados ni el material (ES12). Solo responde o entrega en su grupo actual y con
     * la matrícula activa (`participa`); lo demás es de consulta (ES9).
     */
    public function paraMatricula(User $estudiante, Matricula $m, CarbonInterface $ahora): array
    {
        $ids = $m->grupos->sortBy('desde')->pluck('curso_id')->push($m->curso_id)->filter()->unique()->values();
        $cursos = Curso::whereIn('id', $ids)->get()->keyBy('id');
        $todo = ['evaluaciones' => [], 'actividades' => [], 'materiales' => []];
        foreach ($ids as $id) {
            if (! $c = $cursos->get($id)) {
                continue;
            }
            $actual = (int) $id === (int) $m->curso_id;
            $parte = $this->paraEstudiante($estudiante, $c, $ahora, $actual && $m->estado === 'activo', $actual ? null : $c->nombre, $m->ventanasEn($c));
            foreach ($todo as $k => $v) {
                $todo[$k] = array_merge($v, $parte[$k]);
            }
        }
        // El módulo que repite en otro grupo (02-12-2026): solo lo de ese módulo, en las fechas del módulo allá
        foreach ($this->repeticionesDe($m, $ahora) as $r) {
            if (! $r['ini']) {
                continue;
            }
            $ventana = [['desde' => $r['ini'], 'hasta' => Carbon::parse($r['fin'])->addDay()->toDateString()]];
            $parte = $this->paraEstudiante($estudiante, $r['curso'], $ahora, $r['vigente'], $r['curso']->nombre.' (repetición)', $ventana, $r['moduloId']);
            foreach ($todo as $k => $v) {
                $todo[$k] = array_merge($v, $parte[$k]);
            }
        }

        return $todo;
    }

    /**
     * Evaluaciones y actividades del grupo con lo que respondió o entregó el estudiante (forma de EST_DATOS).
     * $participa = puede comenzar, responder y entregar aquí; $grupo = nombre del grupo si no es el actual; $ventanas =
     * cuándo estuvo en el grupo (Matricula::ventanasEn): `leToco` es false si estuvo abierta solo cuando no estaba (antes
     * de llegar o mientras estaba aplazado), y entonces no cuenta como pendiente ni como "no respondida".
     */
    public function paraEstudiante(User $estudiante, Curso $curso, CarbonInterface $ahora, bool $participa = true, ?string $grupo = null, ?array $ventanas = null, ?int $soloModulo = null): array
    {
        $leToco = fn ($abre, $cierra) => $ventanas === null || Matricula::cruzaVentanas($ventanas, $abre->toDateString(), $cierra->toDateString());
        $evaluaciones = Evaluacion::where('curso_id', $curso->id)->when($soloModulo, fn ($q) => $q->where('programa_modulo_id', $soloModulo))
            ->withMax('oportunidades', 'hasta')   // el último otro intento de cualquiera (Evaluacion::correctasVisibles, AG13)
            ->with(['preguntas.opciones', 'respuestasEstudiante' => fn ($q) => $q->where('estudiante_id', $estudiante->id),
                    'intentos' => fn ($q) => $q->where('estudiante_id', $estudiante->id),
                    'oportunidades' => fn ($q) => $q->where('estudiante_id', $estudiante->id)])
            ->orderBy('fecha_limite')->get()
            ->map(function (Evaluacion $ev) use ($ahora, $participa, $grupo, $leToco) {
                // Con otro intento (01-12-2026) su cierre es el que le dio el docente
                $cierre = $this->cierreDe($ev, $ev->oportunidades->last());
                $cerrada = $cierre->lte($ahora);
                // Las correctas no salen mientras alguien todavía pueda enviar (la gracia después del cierre, ES1); a quien
                // tiene otro intento, tampoco antes de su propio cierre
                $verCorrectas = $ev->correctasVisibles($ahora) && $ahora->gt($cierre->copy()->addSeconds(Evaluacion::GRACIA_SEGUNDOS));
                $resp = $ev->respuestasEstudiante;
                $total = $ev->preguntas->count();
                $aciertos = $resp->where('es_correcta', true)->count();
                $intento = $ev->intentos->first();
                $termina = $intento && $ev->duracion_minutos ? $ev->terminaPara($intento->iniciada_en, $cierre) : null;
                $anteriores = $ev->oportunidades->map->datos()->values()->all();
                $notas = collect($anteriores)->pluck('nota')->push($resp->isEmpty() ? null : Evaluacion::nota($aciertos, $total))->filter(fn ($n) => $n !== null);
                $op = $ev->oportunidades->last();
                $expirada = $termina && $resp->isEmpty() && $ahora->gt($termina->copy()->addSeconds(Evaluacion::GRACIA_SEGUNDOS));
                // Con tiempo límite las preguntas se ven al comenzarla (o ya respondida, o después del cierre)
                $verPreguntas = ! $ev->duracion_minutos || $resp->isNotEmpty() || $cerrada || ($intento && ! $expirada);

                return [
                    'id'          => $ev->id,
                    'tipo'        => 'evaluacion',
                    'titulo'      => $ev->titulo,
                    'descripcion' => (string) $ev->descripcion,
                    'moduloId'    => $ev->programa_modulo_id,
                    'abre'        => $ev->created_at->toDateString(),
                    'cierra'      => $cierre->format('Y-m-d H:i'),
                    'cerrada'     => $cerrada,
                    'verCorrectas' => $verCorrectas,
                    // Otro intento abierto (todavía no lo responde) y lo que tuvo en los anteriores; cuenta la mejor nota
                    'otroIntento' => $op && $resp->isEmpty() && ! $cerrada ? ['motivo' => $op->motivo, 'hasta' => $op->hasta->format('Y-m-d H:i')] : null,
                    'anteriores'  => $anteriores,
                    'notaCuenta'  => $notas->isEmpty() ? null : $notas->max(),
                    'participa'   => $participa,
                    'leToco'      => $leToco($ev->created_at, $ev->fecha_limite),
                    'grupo'       => $grupo,
                    'duracion'    => $ev->duracion_minutos,
                    'numPreguntas' => $total,
                    'intento'     => $intento && $resp->isEmpty() ? [
                        'inicio'   => $intento->iniciada_en->format('Y-m-d H:i:s'),
                        'termina'  => $termina?->format('Y-m-d H:i:s'),
                        'restante' => $termina ? max(0, $ahora->diffInSeconds($termina, false)) : null,
                        'expirada' => $expirada,
                    ] : null,
                    'preguntas'   => ! $verPreguntas ? [] : $ev->preguntas->map(fn (Pregunta $p) => [
                        'id'        => $p->id,
                        'enunciado' => $p->enunciado,
                        'opciones'  => $p->opciones->sortBy('id')->map(fn (Opcion $o) => ['id' => $o->id, 'texto' => $o->texto])->values()->all(),
                        // Las correctas solo salen cuando ya nadie puede enviar (así no se pasan las respuestas)
                        'correcta'  => $verCorrectas ? $p->opciones->firstWhere('es_correcta', true)?->id : null,
                    ])->values()->all(),
                    'respuesta'   => $resp->isEmpty() ? null : [
                        'fecha'    => $resp->min('created_at')->format('Y-m-d H:i'),
                        'marcadas' => $resp->mapWithKeys(fn (RespuestaEstudiante $r) => [$r->pregunta_id => $r->opcion_id])->all(),
                        'aciertos' => $aciertos,
                        'nota'     => Evaluacion::nota($aciertos, $total),
                    ],
                ];
            })->values()->all();

        $actividades = Actividad::where('curso_id', $curso->id)->when($soloModulo, fn ($q) => $q->where('programa_modulo_id', $soloModulo))
            ->with(['entregas' => fn ($q) => $q->where('estudiante_id', $estudiante->id),
                    'oportunidades' => fn ($q) => $q->where('estudiante_id', $estudiante->id)])
            ->orderBy('fecha_limite')->get()
            ->map(function (Actividad $a) use ($ahora, $participa, $grupo, $leToco) {
                $e = $a->entregas->first();
                // Con una corrección pedida (01-12-2026) recibe otro archivo hasta la fecha que le dio el docente
                $op = $a->oportunidades->last();
                $cierre = $this->cierreDe($a, $op);

                return [
                    'id'            => $a->id,
                    'tipo'          => 'actividad',
                    'titulo'        => $a->titulo,
                    'instrucciones' => (string) $a->instrucciones,
                    'moduloId'      => $a->programa_modulo_id,
                    'abre'          => $a->created_at->toDateString(),
                    'cierra'        => $cierre->format('Y-m-d H:i'),
                    'cerrada'       => $cierre->lte($ahora),
                    'correccion'    => $op && $e && $e->calificacion === null && $cierre->gt($ahora) ? ['motivo' => $op->motivo, 'hasta' => $op->hasta->format('Y-m-d H:i')] : null,
                    'anteriores'    => $a->oportunidades->map->datos()->values()->all(),
                    'participa'     => $participa,
                    'leToco'        => $leToco($a->created_at, $a->fecha_limite),
                    'grupo'         => $grupo,
                    'adjunto'       => $this->adjuntoDatos($a, route('estudiante.aula.guia', $a)),
                    'entrega'       => $e ? $this->entregaDatos($e, route('estudiante.aula.archivo', $e)) : null,
                ];
            })->values()->all();

        $materiales = Material::where('curso_id', $curso->id)->when($soloModulo, fn ($q) => $q->where('programa_modulo_id', $soloModulo))->latest()->get()
            ->map(fn (Material $m) => $this->materialDatos($m, route('estudiante.aula.material', $m)) + ['grupo' => $grupo])->values()->all();

        return ['evaluaciones' => $evaluaciones, 'actividades' => $actividades, 'materiales' => $materiales];
    }

    /**
     * El estudiante tuvo (o tiene) matrícula en el grupo: puede descargar su guía y su material. Cuenta también el grupo
     * del que se cambió (historial de grupos de la matrícula, ES12).
     */
    public function estudioEn(User $estudiante, int $cursoId): bool
    {
        return Matricula::where('estudiante_id', $estudiante->id)->where('estado', '!=', 'anulado')
            ->where(fn ($q) => $q->where('curso_id', $cursoId)->orWhereHas('grupos', fn ($g) => $g->where('curso_id', $cursoId))
                // También el grupo donde repite (o repitió) un módulo (02-12-2026)
                ->orWhereHas('calificaciones.repeticiones', fn ($r) => $r->where('curso_id', $cursoId)))
            ->exists();
    }

    /**
     * Comienza una evaluación con tiempo límite: desde ahora corre su tiempo (hasta el cierre como máximo). Si ya la había
     * comenzado devuelve el mismo intento (abrirla otra vez no reinicia el reloj).
     */
    public function iniciar(User $estudiante, Evaluacion $evaluacion): EvaluacionIntento
    {
        // La hora en que llegó: esperar el turno de otro envío no la corre (ES16)
        $ahora = now();

        return DB::transaction(function () use ($estudiante, $evaluacion, $ahora) {
            $ev = $this->evaluacionParaResponder($estudiante, $evaluacion, ['curso.programa']);
            $this->puedeResponder($estudiante, $ev, $ahora);
            if (! $ev->duracion_minutos) {
                throw ValidationException::withMessages(['evaluacion' => 'Esta evaluación no tiene tiempo límite: respóndela cuando quieras.']);
            }
            $intento = EvaluacionIntento::where('evaluacion_id', $ev->id)->where('estudiante_id', $estudiante->id)->first();
            if ($intento) {
                return $intento;
            }
            $intento = EvaluacionIntento::create(['evaluacion_id' => $ev->id, 'estudiante_id' => $estudiante->id, 'iniciada_en' => $ahora]);
            Auditoria::registrar('crear', $ev, sprintf('Comenzó la evaluación «%s» de %s · %s (%d minutos).',
                $ev->titulo, $ev->curso->programa->nombre, $ev->curso->nombre, $ev->duracion_minutos), $ev->curso->sede_id);

            return $intento;
        });
    }

    /**
     * Guarda las respuestas y devuelve [aciertos, preguntas, nota]. Sin tiempo límite van todas; con tiempo límite debe
     * haberla comenzado y estar dentro de su tiempo (más la gracia del envío automático), y lo que no respondió cuenta
     * como malo. Se rechaza si ya la respondió, si cerró o si ya no tiene matrícula activa en el grupo.
     */
    public function responder(User $estudiante, Evaluacion $evaluacion, array $marcadas): array
    {
        // La hora en que llegó: esperar el turno de otro envío no la corre (ES16)
        $ahora = now();

        return DB::transaction(function () use ($estudiante, $evaluacion, $marcadas, $ahora) {
            $ev = $this->evaluacionParaResponder($estudiante, $evaluacion, ['preguntas.opciones', 'curso.programa']);
            $conTiempo = (bool) $ev->duracion_minutos;
            if ($conTiempo) {
                $intento = EvaluacionIntento::where('evaluacion_id', $ev->id)->where('estudiante_id', $estudiante->id)->first();
                if (! $intento) {
                    throw ValidationException::withMessages(['respuestas' => 'Primero comienza la evaluación: tiene tiempo límite.']);
                }
                if ($ahora->gt($ev->terminaPara($intento->iniciada_en, $this->cierrePara($ev, $estudiante->id))->addSeconds(Evaluacion::GRACIA_SEGUNDOS))) {
                    throw ValidationException::withMessages(['respuestas' => 'Se acabó tu tiempo para esta evaluación: ya no recibe respuestas.']);
                }
                // Dentro de su tiempo el cierre no lo corta (su tiempo ya termina en el cierre como máximo)
                $this->puedeResponder($estudiante, $ev, $ahora, false);
            } else {
                $this->puedeResponder($estudiante, $ev, $ahora);
            }

            $aciertos = 0;
            foreach ($ev->preguntas as $i => $p) {
                $opcion = $p->opciones->firstWhere('id', (int) ($marcadas[$p->id] ?? 0));
                if (! $opcion && ! $conTiempo) {
                    throw ValidationException::withMessages(['respuestas' => 'Te falta responder la pregunta '.($i + 1).'.']);
                }
                RespuestaEstudiante::create([
                    'evaluacion_id' => $ev->id, 'estudiante_id' => $estudiante->id, 'pregunta_id' => $p->id,
                    'opcion_id' => $opcion?->id, 'es_correcta' => (bool) $opcion?->es_correcta,
                ]);
                $aciertos += $opcion?->es_correcta ? 1 : 0;
            }
            $total = $ev->preguntas->count();
            $nota = Evaluacion::nota($aciertos, $total);
            Auditoria::registrar('crear', $ev, sprintf('Respondió la evaluación «%s» de %s · %s: %d de %d (nota %s).',
                $ev->titulo, $ev->curso->programa->nombre, $ev->curso->nombre, $aciertos, $total, number_format($nota, 1, ',', '')), $ev->curso->sede_id);
            $this->recalcularModulo($ev->curso_id, $estudiante->id, $ev->programa_modulo_id);

            return [$aciertos, $total, $nota];
        });
    }

    /**
     * La evaluación para comenzarla o responderla: primero se bloquea la matrícula del estudiante (orden de M13) y después
     * se lee la evaluación con un bloqueo compartido, que deja responder a todo el grupo a la vez y solo espera si el
     * docente la está editando (ES16).
     */
    private function evaluacionParaResponder(User $estudiante, Evaluacion $evaluacion, array $con): Evaluacion
    {
        $curso = Curso::findOrFail($evaluacion->curso_id);
        $this->bloquearEstudiante($estudiante);
        if (! $this->matriculaActivaEn($estudiante, $curso, bloquear: true, moduloId: $evaluacion->programa_modulo_id)) {
            throw ValidationException::withMessages(['respuestas' => 'Solo responde quien tiene la matrícula activa en el grupo.']);
        }

        return Evaluacion::whereKey($evaluacion->id)->sharedLock()->with($con)->firstOrFail();
    }

    /** Lo que se exige para comenzar o responder: sin cerrar (si $cierre) y sin responder (la matrícula ya se revisó). */
    private function puedeResponder(User $estudiante, Evaluacion $ev, CarbonInterface $ahora, bool $cierre = true): void
    {
        $fin = $this->cierrePara($ev, $estudiante->id);
        if ($cierre && $fin->lte($ahora)) {
            throw ValidationException::withMessages(['respuestas' => 'La evaluación cerró el '.$fin->format('d/m/Y \a \l\a\s H:i').': ya no recibe respuestas.']);
        }
        if (RespuestaEstudiante::where('evaluacion_id', $ev->id)->where('estudiante_id', $estudiante->id)->exists()) {
            throw ValidationException::withMessages(['respuestas' => 'Ya respondiste esta evaluación. Solo se responde una vez.']);
        }
    }

    /** Su cierre: el de la evaluación o la actividad, o el de la otra oportunidad que le dio el docente si es después. */
    public function cierreDe(Evaluacion|Actividad $x, ?Oportunidad $op): Carbon
    {
        return $op && $op->hasta->gt($x->fecha_limite) ? $op->hasta->copy() : $x->fecha_limite->copy();
    }

    private function cierrePara(Evaluacion|Actividad $x, int $estudianteId): Carbon
    {
        return $this->cierreDe($x, $x->oportunidades()->where('estudiante_id', $estudianteId)->get()->last());
    }

    /**
     * "Dar otro intento" (01-12-2026): a un estudiante con la matrícula activa que ya la respondió, se le acabó el tiempo o
     * no la respondió antes del cierre. Lo que tenía se guarda en la oportunidad (aciertos y nota: cuenta la mejor de sus
     * intentos), se borran sus respuestas y su comienzo, y puede responderla otra vez hasta $hasta.
     */
    public function darOtroIntento(User $docente, Evaluacion $evaluacion, int $estudianteId, string $motivo, string $hasta): Oportunidad
    {
        $ahora = now();

        return DB::transaction(function () use ($docente, $evaluacion, $estudianteId, $motivo, $hasta, $ahora) {
            $estudiante = User::findOrFail($estudianteId);
            $this->bloquearEstudiante($estudiante);
            $ev = Evaluacion::whereKey($evaluacion->id)->lockForUpdate()->with(['preguntas', 'curso.programa'])->firstOrFail();
            if (! $this->matriculaActivaEn($estudiante, $ev->curso, bloquear: true, moduloId: $ev->programa_modulo_id)) {
                throw ValidationException::withMessages(['estudiante_id' => 'Solo se da otro intento a quien tiene la matrícula activa en el grupo.']);
            }
            $resp = RespuestaEstudiante::where('evaluacion_id', $ev->id)->where('estudiante_id', $estudianteId)->get();
            $intento = EvaluacionIntento::where('evaluacion_id', $ev->id)->where('estudiante_id', $estudianteId)->first();
            $cierre = $this->cierrePara($ev, $estudianteId);
            $vencido = $intento && $ev->duracion_minutos && $ahora->gt($ev->terminaPara($intento->iniciada_en, $cierre)->addSeconds(Evaluacion::GRACIA_SEGUNDOS));
            if ($resp->isEmpty() && ! $vencido && $cierre->gt($ahora)) {
                throw ValidationException::withMessages(['estudiante_id' => 'Todavía puede responderla: el otro intento es para quien ya la respondió o ya no alcanza.']);
            }
            $aciertos = $resp->where('es_correcta', true)->count();
            $op = Oportunidad::create([
                'evaluacion_id' => $ev->id, 'estudiante_id' => $estudianteId, 'motivo' => $motivo, 'hasta' => $hasta, 'otorgado_por' => $docente->id,
                'aciertos' => $resp->isEmpty() ? null : $aciertos,
                'nota' => $resp->isEmpty() ? null : Evaluacion::nota($aciertos, $ev->preguntas->count()),
                'respondida_en' => $resp->min('created_at'),
            ]);
            RespuestaEstudiante::where('evaluacion_id', $ev->id)->where('estudiante_id', $estudianteId)->delete();
            $intento?->delete();
            $this->recalcularModulo($ev->curso_id, $estudianteId, $ev->programa_modulo_id);
            Auditoria::registrar('editar', $ev->curso, sprintf('Dio otro intento a %s en la evaluación «%s» (%s · %s) hasta el %s: %s.',
                trim($estudiante->nombres.' '.$estudiante->apellidos), $ev->titulo, $ev->curso->programa->nombre, $ev->curso->nombre,
                $op->hasta->format('d/m/Y H:i'), $motivo));

            return $op;
        });
    }

    /**
     * "Pedir corrección" (01-12-2026): a una entrega ya calificada. La calificación y el comentario se guardan en la
     * oportunidad, la entrega queda sin calificar y el estudiante puede subir otro archivo hasta $hasta.
     */
    public function pedirCorreccion(User $docente, Entrega $entrega, string $motivo, string $hasta): Oportunidad
    {
        return DB::transaction(function () use ($docente, $entrega, $motivo, $hasta) {
            $estudiante = User::findOrFail($entrega->estudiante_id);
            $this->bloquearEstudiante($estudiante);
            $e = Entrega::whereKey($entrega->id)->lockForUpdate()->with('actividad.curso.programa')->firstOrFail();
            if (! $this->matriculaActivaEn($estudiante, $e->actividad->curso, bloquear: true, moduloId: $e->actividad->programa_modulo_id)) {
                throw ValidationException::withMessages(['estudiante_id' => 'Solo se pide corrección a quien tiene la matrícula activa en el grupo.']);
            }
            if ($e->calificacion === null) {
                throw ValidationException::withMessages(['estudiante_id' => 'Esa entrega todavía no tiene nota: puede cambiar su archivo sin pedirle corrección.']);
            }
            $op = Oportunidad::create([
                'actividad_id' => $e->actividad_id, 'estudiante_id' => $e->estudiante_id, 'motivo' => $motivo, 'hasta' => $hasta,
                'otorgado_por' => $docente->id, 'nota' => round((float) $e->calificacion, 1), 'comentario' => $e->comentario_docente,
                'respondida_en' => $e->fecha_entrega,
            ]);
            $e->update(['calificacion' => null, 'comentario_docente' => null, 'calificado_en' => null, 'calificado_por' => null]);
            $this->recalcularModulo($e->actividad->curso_id, $e->estudiante_id, $e->actividad->programa_modulo_id);
            $c = $e->actividad->curso;
            Auditoria::registrar('editar', $c, sprintf('Pidió corregir la entrega de %s en «%s» (%s · %s) hasta el %s: %s.',
                trim($estudiante->nombres.' '.$estudiante->apellidos), $e->actividad->titulo, $c->programa->nombre, $c->nombre,
                $op->hasta->format('d/m/Y H:i'), $motivo));

            return $op;
        });
    }

    /**
     * Entrega o cambia el archivo de una actividad. Devuelve true si cambió uno que ya había entregado. La fecha límite se
     * compara con la hora en que llegó la entrega, el archivo se guarda antes de bloquear nada y se bloquea la matrícula
     * del estudiante, no la actividad que comparte con el grupo (ES16). El archivo anterior se borra solo cuando la
     * petición confirma (ES13).
     */
    public function entregar(User $estudiante, Actividad $actividad, UploadedFile $archivo): bool
    {
        $ahora = now();
        $curso = Curso::findOrFail($actividad->curso_id);
        $ruta = $archivo->store("aula/{$curso->sede_id}/actividad-{$actividad->id}", self::DISCO);
        $viejo = null;
        try {
            $cambio = DB::transaction(function () use ($estudiante, $actividad, $archivo, $curso, $ruta, $ahora, &$viejo) {
                $this->bloquearEstudiante($estudiante);
                if (! $this->matriculaActivaEn($estudiante, $curso, bloquear: true, moduloId: $actividad->programa_modulo_id)) {
                    throw ValidationException::withMessages(['archivo' => 'Solo entrega quien tiene la matrícula activa en el grupo.']);
                }
                $a = Actividad::whereKey($actividad->id)->sharedLock()->with('curso.programa')->firstOrFail();
                if ($this->cierrePara($a, $estudiante->id)->lte($ahora)) {
                    throw ValidationException::withMessages(['archivo' => 'La fecha límite ya pasó: esta actividad no recibe más entregas.']);
                }
                $e = Entrega::where('actividad_id', $a->id)->where('estudiante_id', $estudiante->id)->lockForUpdate()->first();
                if ($e && $e->calificacion !== null) {
                    throw ValidationException::withMessages(['archivo' => 'Tu docente ya calificó esta entrega: no se puede cambiar.']);
                }
                $viejo = $e?->archivo_path;
                $datos = [
                    'archivo_path'   => $ruta,
                    'archivo_nombre' => Archivos::nombre($archivo),
                    'archivo_tamano' => $archivo->getSize(),
                    'fecha_entrega'  => $ahora,
                ];
                $e ? $e->update($datos) : Entrega::create($datos + ['actividad_id' => $a->id, 'estudiante_id' => $estudiante->id]);
                Auditoria::registrar($e ? 'editar' : 'crear', $a, sprintf('%s la actividad «%s» de %s · %s.',
                    $e ? 'Cambió el archivo de' : 'Entregó', $a->titulo, $a->curso->programa->nombre, $a->curso->nombre), $a->curso->sede_id);

                return (bool) $e;
            });
        } catch (\Throwable $error) {
            // No se guardó: el archivo nuevo no queda huérfano
            Storage::disk(self::DISCO)->delete($ruta);
            throw $error;
        }
        // Si la petición se deshace después (por ejemplo, falla al armar la respuesta), tampoco
        DB::afterRollBack(fn () => Storage::disk(self::DISCO)->delete($ruta));
        $this->borrarAlConfirmar($viejo);

        return $cambio;
    }

    /**
     * Bloquea la fila del estudiante antes que su matrícula: el orden de M13 (estudiante → matrícula → grupo). Al revés,
     * una escritura del Aula y un cambio de carrera de la secretaría podían bloquearse entre sí (reauditoría, N2).
     */
    private function bloquearEstudiante(User $estudiante): void
    {
        User::whereKey($estudiante->id)->lockForUpdate()->first();
    }

    /**
     * Borra un archivo cuando la petición confirma (TransaccionEscritura): si algo falla después y se deshace, la fila
     * sigue apuntando a un archivo que existe (auditoría, ES13). Sin transacción abierta se borra en el acto.
     */
    private function borrarAlConfirmar(?string $ruta): void
    {
        if ($ruta) {
            DB::afterCommit(fn () => Storage::disk(self::DISCO)->delete($ruta));
        }
    }

    /* ── Docente ─────────────────────────────────────────────────────────── */

    /**
     * Grupos del docente con su malla, sus estudiantes activos y lo que tiene en el Aula (forma de docente/aula.js).
     * $aCargo = [curso_id => {desde, hasta}] de los grupos que ya no tiene: solo consulta y solo lo publicado en esas fechas.
     */
    public function paraDocente(User $docente, Collection $cursos, CarbonInterface $ahora, array $aCargo = []): array
    {
        $ids = $cursos->pluck('id');
        $suyo = fn ($x) => ! isset($aCargo[$x->curso_id]) || PanelDocenteService::enPeriodo($aCargo[$x->curso_id], $x->created_at->toDateString());
        $evaluaciones = Evaluacion::whereIn('curso_id', $ids)->with(['preguntas.opciones', 'respuestasEstudiante', 'intentos', 'oportunidades'])->orderBy('fecha_limite')->get()->groupBy('curso_id');
        $actividades = Actividad::whereIn('curso_id', $ids)->with(['entregas', 'oportunidades'])->orderBy('fecha_limite')->get()->groupBy('curso_id');
        $materiales = Material::whereIn('curso_id', $ids)->latest()->get()->groupBy('curso_id');

        $evaluaciones = $evaluaciones->map(fn (Collection $xs) => $xs->filter($suyo));
        $actividades = $actividades->map(fn (Collection $xs) => $xs->filter($suyo));
        $materiales = $materiales->map(fn (Collection $xs) => $xs->filter($suyo));

        return $cursos->map(function (Curso $c) use ($evaluaciones, $actividades, $materiales, $ahora, $aCargo) {
            $periodo = $aCargo[$c->id] ?? null;
            // Un grupo que ya no tiene: quienes estuvieron en él en sus fechas, no los de hoy (auditoría general)
            $matriculas = $periodo
                ? $c->matriculas->concat($c->matriculasDelHistorial ?? collect())->unique('id')
                    ->filter(fn (Matricula $m) => collect($m->ventanasEn($c))->contains(fn ($v) => PanelDocenteService::cruzaPeriodo($periodo, $v['desde'], $v['hasta'] ?: null)))
                : $c->matriculas->where('estado', 'activo');
            $estudiantes = $matriculas->unique('estudiante_id')->sortBy(fn (Matricula $m) => $m->estudiante->apellidos.' '.$m->estudiante->nombres)
                ->map(fn (Matricula $m) => ['id' => $m->estudiante_id, 'nombre' => trim($m->estudiante->nombres.' '.$m->estudiante->apellidos), 'modulos' => null])->values();
            $enSusFechas = fn ($fecha) => ! $periodo || PanelDocenteService::enPeriodo($periodo, Carbon::parse($fecha)->toDateString());
            // Quien repite aquí un módulo (02-12-2026): está en el Aula de ese módulo (modulos = los que repite)
            $repiten = Repeticion::where('curso_id', $c->id)->with('calificacion.matricula.estudiante')->get()
                ->filter(fn (Repeticion $r) => $r->calificacion->matricula->estado === 'activo' && $r->calificacion->repeticion?->id === $r->id)
                ->groupBy(fn (Repeticion $r) => $r->calificacion->matricula->estudiante_id)
                ->reject(fn ($rs, $estId) => $estudiantes->contains('id', $estId))
                ->map(fn ($rs) => ['id' => $rs->first()->calificacion->matricula->estudiante_id,
                    'nombre' => trim($rs->first()->calificacion->matricula->estudiante->nombres.' '.$rs->first()->calificacion->matricula->estudiante->apellidos),
                    'modulos' => $rs->map(fn ($r) => $r->calificacion->programa_modulo_id)->values()->all()]);
            $estudiantes = $estudiantes->concat($repiten->values());

            return [
                'id'          => $c->id,
                'codigo'      => $c->codigo,
                'nombre'      => $c->nombre,
                'programa'    => $c->programa->nombre,
                'jornada'     => $c->jornada,
                'estado'      => $c->estado,
                'soloConsulta' => $c->estado === 'finalizado' || isset($aCargo[$c->id]),
                'aCargo'      => $aCargo[$c->id] ?? null,
                'modulos'     => collect($this->calificaciones->fechasModulos($c, $ahora))
                    ->map(fn (array $m) => array_intersect_key($m, array_flip(['id', 'nombre', 'ini', 'fin', 'estado'])))->values()->all(),
                'estudiantes' => $estudiantes->all(),
                'evaluaciones' => ($evaluaciones->get($c->id) ?? collect())->map(fn (Evaluacion $ev) => [
                    'id'          => $ev->id,
                    'moduloId'    => $ev->programa_modulo_id,
                    'titulo'      => $ev->titulo,
                    'descripcion' => (string) $ev->descripcion,
                    'cierra'      => $ev->fecha_limite->format('Y-m-d H:i'),
                    'cerrada'     => $ev->fecha_limite->lte($ahora),
                    'creada'      => $ev->created_at->format('Y-m-d H:i'),
                    'duracion'    => $ev->duracion_minutos,
                    // Quién la comenzó y no ha enviado (con tiempo límite): {estudianteId: {inicio, vencido}}
                    'comenzadas'  => (object) $ev->intentos->whereNotIn('estudiante_id', $ev->respuestasEstudiante->pluck('estudiante_id')->unique()->all())
                        ->mapWithKeys(fn (EvaluacionIntento $i) => [$i->estudiante_id => [
                            'inicio'  => $i->iniciada_en->format('Y-m-d H:i'),
                            'vencido' => $ahora->gt($ev->terminaPara($i->iniciada_en, $this->cierreDe($ev, $ev->oportunidades->where('estudiante_id', $i->estudiante_id)->last()))->addSeconds(Evaluacion::GRACIA_SEGUNDOS)),
                        ]])->all(),
                    'conIntentos' => $ev->intentos->isNotEmpty() || $ev->respuestasEstudiante->isNotEmpty() || $ev->oportunidades->isNotEmpty(),
                    // Otros intentos que dio (01-12-2026): {estudianteId: [{motivo, hasta, nota, aciertos, fecha}]}, el último rige
                    'oportunidades' => (object) $ev->oportunidades->groupBy('estudiante_id')->map(fn (Collection $os) => $os->map->datos()->values())->all(),
                    'preguntas'   => $ev->preguntas->map(fn (Pregunta $p) => [
                        'id'        => $p->id,
                        'enunciado' => $p->enunciado,
                        'opciones'  => $p->opciones->sortBy('id')->map(fn (Opcion $o) => ['id' => $o->id, 'texto' => $o->texto, 'correcta' => $o->es_correcta])->values()->all(),
                    ])->values()->all(),
                    'respuestas'  => (object) $ev->respuestasEstudiante->filter(fn ($r) => $enSusFechas($r->created_at))->groupBy('estudiante_id')->map(fn (Collection $rs) => [
                        'fecha'    => $rs->min('created_at')->format('Y-m-d H:i'),
                        'aciertos' => $rs->where('es_correcta', true)->count(),
                        'nota'     => Evaluacion::nota($rs->where('es_correcta', true)->count(), $ev->preguntas->count()),
                    ])->all(),
                ])->values()->all(),
                'actividades' => ($actividades->get($c->id) ?? collect())->map(fn (Actividad $a) => [
                    'id'            => $a->id,
                    'moduloId'      => $a->programa_modulo_id,
                    'titulo'        => $a->titulo,
                    'instrucciones' => (string) $a->instrucciones,
                    'cierra'        => $a->fecha_limite->format('Y-m-d H:i'),
                    'cerrada'       => $a->fecha_limite->lte($ahora),
                    'creada'        => $a->created_at->format('Y-m-d H:i'),
                    'adjunto'       => $this->adjuntoDatos($a, route('docente.aula.guia', $a)),
                    'entregas'      => (object) $a->entregas->filter(fn (Entrega $e) => $enSusFechas($e->fecha_entrega ?? $e->created_at))->keyBy('estudiante_id')
                        ->map(fn (Entrega $e) => $this->entregaDatos($e, route('docente.aula.archivo', $e)) + ['id' => $e->id])->all(),
                    // Correcciones que pidió (01-12-2026): {estudianteId: [{motivo, hasta, nota, comentario}]}
                    'oportunidades' => (object) $a->oportunidades->groupBy('estudiante_id')->map(fn (Collection $os) => $os->map->datos()->values())->all(),
                ])->values()->all(),
                'materiales'  => ($materiales->get($c->id) ?? collect())
                    ->map(fn (Material $m) => $this->materialDatos($m, route('docente.aula.material', $m)))->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Crea o edita una evaluación: título, descripción, módulo, fecha límite, tiempo límite y preguntas [{enunciado,
     * opciones[{texto, correcta}]}] ya validadas (EvaluacionRequest). Mientras nadie la comience ni la responda, las
     * preguntas se reemplazan enteras. Después (decidido con el usuario el 27-11-2026) se corrigen en su lugar: textos,
     * cierre y respuesta correcta (y se recalcula el acierto de quienes ya respondieron), pero sin agregar ni quitar
     * preguntas u opciones ni cambiar el tiempo límite.
     */
    public function guardarEvaluacion(User $docente, Curso $curso, ?Evaluacion $evaluacion, array $datos): Evaluacion
    {
        return DB::transaction(function () use ($docente, $curso, $evaluacion, $datos) {
            $usada = false;
            if ($evaluacion) {
                $evaluacion = Evaluacion::whereKey($evaluacion->id)->lockForUpdate()->with('preguntas.opciones')->firstOrFail();
                if ($evaluacion->cerrada() && $evaluacion->fecha_limite->format('Y-m-d H:i') !== Carbon::parse($datos['cierra'])->format('Y-m-d H:i')) {
                    throw ValidationException::withMessages(['cierra' => Evaluacion::NO_REABRIR]);
                }
                $usada = RespuestaEstudiante::where('evaluacion_id', $evaluacion->id)->exists() || EvaluacionIntento::where('evaluacion_id', $evaluacion->id)->exists()
                    || Oportunidad::where('evaluacion_id', $evaluacion->id)->exists();
            }
            $duracion = $datos['duracion'] ?? null;
            if ($usada) {
                $this->mismaEstructura($evaluacion, $datos['preguntas']);
                if ((int) $evaluacion->duracion_minutos !== (int) $duracion) {
                    throw ValidationException::withMessages(['duracion' => 'Alguien ya la comenzó o la respondió: el tiempo límite no se cambia.']);
                }
                // Sus notas ya cuentan en "En el Aula" de su módulo (decidido con el usuario el 01-12-2026)
                if ((int) $evaluacion->programa_modulo_id !== (int) $datos['modulo_id']) {
                    throw ValidationException::withMessages(['modulo_id' => self::MODULO_FIJO]);
                }
            }
            $ev = $evaluacion ?? new Evaluacion(['curso_id' => $curso->id]);
            $ev->fill([
                'titulo' => $datos['titulo'], 'descripcion' => $datos['descripcion'] ?? null,
                'programa_modulo_id' => $datos['modulo_id'], 'fecha_limite' => $datos['cierra'], 'duracion_minutos' => $duracion,
            ]);
            $ev->docente_id = $docente->id;
            $ev->save();

            $recalculadas = 0;
            if ($usada) {
                // Se corrige en su lugar: las respuestas siguen apuntando a las mismas preguntas y opciones
                foreach ($evaluacion->preguntas->values() as $i => $pregunta) {
                    $nueva = array_values($datos['preguntas'])[$i];
                    $pregunta->update(['enunciado' => $nueva['enunciado']]);
                    $antes = $pregunta->opciones->firstWhere('es_correcta', true)?->id;
                    foreach ($pregunta->opciones->sortBy('id')->values() as $k => $opcion) {
                        $o = array_values($nueva['opciones'])[$k];
                        $opcion->update(['texto' => $o['texto'], 'es_correcta' => (bool) $o['correcta']]);
                    }
                    $ahora = $pregunta->opciones()->where('es_correcta', true)->value('id');
                    if ($antes !== $ahora) {
                        // Cambió la correcta: se vuelve a calificar a quienes ya respondieron esta pregunta
                        $recalculadas += RespuestaEstudiante::where('pregunta_id', $pregunta->id)->count();
                        RespuestaEstudiante::where('pregunta_id', $pregunta->id)->update(['es_correcta' => false]);
                        RespuestaEstudiante::where('pregunta_id', $pregunta->id)->where('opcion_id', $ahora)->update(['es_correcta' => true]);
                    }
                }
            } else {
                // Nadie la ha comenzado: las preguntas se reemplazan enteras
                $ev->preguntas()->each(fn (Pregunta $p) => $p->delete());
                foreach (array_values($datos['preguntas']) as $i => $p) {
                    $pregunta = Pregunta::create(['evaluacion_id' => $ev->id, 'enunciado' => $p['enunciado'], 'orden' => $i + 1]);
                    foreach (array_values($p['opciones']) as $o) {
                        Opcion::create(['pregunta_id' => $pregunta->id, 'texto' => $o['texto'], 'es_correcta' => (bool) $o['correcta']]);
                    }
                }
            }
            Auditoria::registrar($evaluacion ? 'editar' : 'crear', $curso, sprintf('%s la evaluación «%s» (%d preguntas%s) en %s · %s%s.',
                $evaluacion ? 'Editó' : 'Publicó', $ev->titulo, count($datos['preguntas']), $duracion ? ", {$duracion} minutos" : '',
                $curso->programa->nombre, $curso->nombre, $recalculadas ? " y cambió una respuesta correcta: se recalcularon {$recalculadas} respuestas" : ''));
            $ev->recalculadas = $recalculadas;
            if ($recalculadas) {
                // Cambiaron notas del Aula: la del módulo, si el Aula pesa, se vuelve a calcular para todo el grupo
                $this->recalcularModulo($ev->curso_id, null, $ev->programa_modulo_id);
            }

            return $ev;
        });
    }

    /** Con respuestas o intentos: las mismas preguntas, con las mismas opciones (solo cambian textos y la correcta). */
    private function mismaEstructura(Evaluacion $ev, array $preguntas): void
    {
        $preguntas = array_values($preguntas);
        $igual = count($preguntas) === $ev->preguntas->count()
            && $ev->preguntas->values()->every(fn (Pregunta $p, int $i) => count($preguntas[$i]['opciones'] ?? []) === $p->opciones->count());
        if (! $igual) {
            throw ValidationException::withMessages(['preguntas' => 'Alguien ya la comenzó o la respondió: puedes corregir los textos, el cierre y la respuesta correcta, pero no agregar ni quitar preguntas u opciones.']);
        }
    }

    public function eliminarEvaluacion(Evaluacion $evaluacion): void
    {
        DB::transaction(function () use ($evaluacion) {
            $ev = Evaluacion::whereKey($evaluacion->id)->lockForUpdate()->with('curso.programa')->firstOrFail();
            if (RespuestaEstudiante::where('evaluacion_id', $ev->id)->exists() || EvaluacionIntento::where('evaluacion_id', $ev->id)->exists()
                || Oportunidad::where('evaluacion_id', $ev->id)->exists()) {
                throw ValidationException::withMessages(['evaluacion' => 'Alguien ya comenzó o respondió esta evaluación: no se puede eliminar.']);
            }
            Auditoria::registrar('eliminar', $ev->curso, sprintf('Eliminó la evaluación «%s» de %s · %s.', $ev->titulo, $ev->curso->programa->nombre, $ev->curso->nombre));
            $ev->delete();
        });
    }

    /**
     * Crea o edita una actividad (título, instrucciones, módulo y fecha límite ya validados por ActividadRequest) con su
     * archivo de apoyo opcional: uno nuevo reemplaza al anterior y $quitarAdjunto lo quita. El archivo viejo se borra
     * solo cuando lo nuevo ya quedó guardado.
     */
    public function guardarActividad(User $docente, Curso $curso, ?Actividad $actividad, array $datos, ?UploadedFile $adjunto = null, bool $quitarAdjunto = false): Actividad
    {
        $viejo = null;
        $a = DB::transaction(function () use ($docente, $curso, $actividad, $datos, $adjunto, $quitarAdjunto, &$viejo) {
            $a = $actividad ? Actividad::whereKey($actividad->id)->lockForUpdate()->firstOrFail() : new Actividad(['curso_id' => $curso->id]);
            // Con entregas, sus notas ya cuentan en "En el Aula" de su módulo: no cambia de módulo (01-12-2026)
            if ($actividad && (int) $a->programa_modulo_id !== (int) $datos['modulo_id'] && Entrega::where('actividad_id', $a->id)->exists()) {
                throw ValidationException::withMessages(['modulo_id' => self::MODULO_FIJO]);
            }
            $a->fill(['titulo' => $datos['titulo'], 'instrucciones' => $datos['instrucciones'], 'programa_modulo_id' => $datos['modulo_id'], 'fecha_limite' => $datos['cierra']]);
            $a->docente_id = $docente->id;
            $a->save();
            if ($adjunto || $quitarAdjunto) {
                $viejo = $a->adjunto_path;
                $a->update($adjunto ? $this->guardarArchivo($adjunto, "aula/{$curso->sede_id}/actividad-{$a->id}/guia", 'adjunto') : ['adjunto_path' => null, 'adjunto_nombre' => null, 'adjunto_tamano' => null]);
            }
            Auditoria::registrar($actividad ? 'editar' : 'crear', $curso, sprintf('%s la actividad «%s» en %s · %s (se entrega hasta el %s)%s.',
                $actividad ? 'Editó' : 'Publicó', $a->titulo, $curso->programa->nombre, $curso->nombre, $a->fecha_limite->format('d/m/Y H:i'),
                $a->adjunto_nombre ? ' con el archivo «'.$a->adjunto_nombre.'»' : ''));

            return $a;
        });
        if ($viejo !== $a->adjunto_path) {
            $this->borrarAlConfirmar($viejo);
        }

        return $a;
    }

    public function eliminarActividad(Actividad $actividad): void
    {
        $archivo = DB::transaction(function () use ($actividad) {
            $a = Actividad::whereKey($actividad->id)->lockForUpdate()->with('curso.programa')->firstOrFail();
            if (Entrega::where('actividad_id', $a->id)->exists()) {
                throw ValidationException::withMessages(['actividad' => 'Alguien ya entregó esta actividad: no se puede eliminar.']);
            }
            Auditoria::registrar('eliminar', $a->curso, sprintf('Eliminó la actividad «%s» de %s · %s.', $a->titulo, $a->curso->programa->nombre, $a->curso->nombre));
            $a->delete();

            return $a->adjunto_path;
        });
        $this->borrarAlConfirmar($archivo);
    }

    /**
     * Publica o edita material de clase: título, descripción y módulo opcionales, y un archivo, un enlace o los dos
     * (MaterialRequest exige al menos uno). Un archivo nuevo reemplaza al anterior; $quitarArchivo lo quita.
     */
    public function guardarMaterial(User $docente, Curso $curso, ?Material $material, array $datos, ?UploadedFile $archivo = null, bool $quitarArchivo = false): Material
    {
        $viejo = null;
        $m = DB::transaction(function () use ($docente, $curso, $material, $datos, $archivo, $quitarArchivo, &$viejo) {
            $m = $material ? Material::whereKey($material->id)->lockForUpdate()->firstOrFail() : new Material(['curso_id' => $curso->id]);
            $m->fill([
                'titulo' => $datos['titulo'], 'descripcion' => $datos['descripcion'] ?? null,
                'programa_modulo_id' => $datos['modulo_id'] ?? null, 'enlace' => $datos['enlace'] ?? null,
            ]);
            // Al menos un archivo o un enlace (se revisa antes de guardar el archivo para no dejarlo huérfano)
            if (! $archivo && ($quitarArchivo || ! $m->archivo_path) && ! $m->enlace) {
                throw ValidationException::withMessages(['archivo' => 'Sube un archivo o escribe un enlace: el material necesita al menos uno.']);
            }
            $m->docente_id = $docente->id;
            $m->save();
            if ($archivo || $quitarArchivo) {
                $viejo = $m->archivo_path;
                $m->update($archivo ? $this->guardarArchivo($archivo, "aula/{$curso->sede_id}/material-{$m->id}", 'archivo') : ['archivo_path' => null, 'archivo_nombre' => null, 'archivo_tamano' => null]);
            }
            Auditoria::registrar($material ? 'editar' : 'crear', $curso, sprintf('%s el material «%s» en %s · %s.',
                $material ? 'Editó' : 'Publicó', $m->titulo, $curso->programa->nombre, $curso->nombre));

            return $m;
        });
        if ($viejo !== $m->archivo_path) {
            $this->borrarAlConfirmar($viejo);
        }

        return $m;
    }

    public function eliminarMaterial(Material $material): void
    {
        $archivo = DB::transaction(function () use ($material) {
            $m = Material::whereKey($material->id)->lockForUpdate()->with('curso.programa')->firstOrFail();
            Auditoria::registrar('eliminar', $m->curso, sprintf('Eliminó el material «%s» de %s · %s.', $m->titulo, $m->curso->programa->nombre, $m->curso->nombre));
            $m->delete();

            return $m->archivo_path;
        });
        $this->borrarAlConfirmar($archivo);
    }

    /**
     * Lo calificado en el Aula virtual por grupo, estudiante y módulo: [curso][estudiante][módulo] = [{tipo, titulo, nota,
     * sinHacer}]. Sale de detalleAula (las mismas reglas).
     */
    public function notasPorModulo(Collection $cursos, ?CarbonInterface $ahora = null): array
    {
        $out = [];
        foreach ($this->detalleAula($cursos, $ahora) as $cursoId => $d) {
            foreach ($d['notas'] as $estId => $porTrabajo) {
                foreach ($d['trabajos'] as $clave => $t) {
                    if (isset($porTrabajo[$clave])) {
                        $out[$cursoId][$estId][$t['moduloId']][] = ['tipo' => $t['tipo'], 'titulo' => $t['titulo'], 'abre' => $t['abre']] + $porTrabajo[$clave];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * El Aula virtual de cada grupo trabajo por trabajo (decidido con el usuario el 01-12-2026; también lo ven el estudiante y
     * Reportes, 02-12-2026): [curso] = {trabajos: {clave: {clave, tipo, titulo, moduloId, abre, cierra}}, notas: {estudiante: {clave:
     * {nota, sinHacer}}}}. Evaluación: la mejor nota de sus intentos. Actividad: su calificación (mientras corrige, la
     * anterior); una entregada sin calificar todavía no cuenta. Lo que no respondió o no entregó, ya cerrado (su propio cierre)
     * y abierto mientras estaba en el grupo, cuenta 1,0 (sinHacer). Solo los trabajos de un módulo.
     */
    public function detalleAula(Collection $cursos, ?CarbonInterface $ahora = null): array
    {
        $ahora ??= now();
        $ids = $cursos->pluck('id');
        $out = [];
        // Quiénes estuvieron en cada grupo y cuándo (Matricula::ventanasEn)
        $ventanas = [];
        $soloModulos = [];
        foreach ($cursos as $c) {
            $out[$c->id] = ['trabajos' => [], 'notas' => []];
            $c->loadMissing(['matriculas.grupos', 'matriculasDelHistorial.grupos']);
            foreach ($c->matriculasEnGrupo()->where('estado', '!=', 'anulado') as $m) {
                $v = $m->ventanasEn($c);
                if ($v) {
                    $ventanas[$c->id][$m->estudiante_id] = array_merge($ventanas[$c->id][$m->estudiante_id] ?? [], $v);
                }
            }
            // Quien repite aquí un módulo (02-12-2026): solo en ese módulo y en sus fechas
            foreach (Repeticion::where('curso_id', $c->id)->with('calificacion.matricula')->get() as $r) {
                $estId = $r->calificacion->matricula->estudiante_id;
                if (isset($ventanas[$c->id][$estId]) && ! isset($soloModulos[$c->id][$estId])) {
                    continue;
                }
                $mod = collect($this->calificaciones->fechasModulos($c, $ahora))->firstWhere('id', $r->calificacion->programa_modulo_id);
                if ($mod) {
                    $ventanas[$c->id][$estId][] = ['desde' => $mod['ini'], 'hasta' => Carbon::parse($mod['fin'])->addDay()->toDateString()];
                    $soloModulos[$c->id][$estId][] = $mod['id'];
                }
            }
        }
        $deSuModulo = fn ($cursoId, $estId, $moduloId) => ! isset($soloModulos[$cursoId][$estId]) || in_array($moduloId, $soloModulos[$cursoId][$estId], true);
        $leToco = fn ($x, $v) => Matricula::cruzaVentanas($v, $x->created_at->toDateString(), $x->fecha_limite->toDateString());
        $trabajo = fn ($x, string $tipo) => ['clave' => ($tipo === 'evaluacion' ? 'e' : 'a').$x->id, 'tipo' => $tipo, 'titulo' => $x->titulo,
            'moduloId' => $x->programa_modulo_id, 'abre' => $x->created_at->toDateString(), 'cierra' => $x->fecha_limite->format('Y-m-d H:i')];

        Evaluacion::whereIn('curso_id', $ids)->whereNotNull('programa_modulo_id')->with(['preguntas:id,evaluacion_id', 'respuestasEstudiante', 'oportunidades'])->orderBy('fecha_limite')->get()
            ->each(function (Evaluacion $ev) use (&$out, $ventanas, $leToco, $ahora, $trabajo, $deSuModulo) {
                $t = $trabajo($ev, 'evaluacion');
                $out[$ev->curso_id]['trabajos'][$t['clave']] = $t;
                $total = $ev->preguntas->count();
                // Cuenta la mejor nota de sus intentos (otro intento, 01-12-2026)
                $notas = [];
                foreach ($ev->respuestasEstudiante->groupBy('estudiante_id') as $estId => $rs) {
                    $notas[$estId][] = Evaluacion::nota($rs->where('es_correcta', true)->count(), $total);
                }
                foreach ($ev->oportunidades->whereNotNull('nota') as $o) {
                    $notas[$o->estudiante_id][] = (float) $o->nota;
                }
                foreach ($ventanas[$ev->curso_id] ?? [] as $estId => $v) {
                    if (! $deSuModulo($ev->curso_id, $estId, $ev->programa_modulo_id)) {
                        continue;
                    }
                    if (isset($notas[$estId])) {
                        $out[$ev->curso_id]['notas'][$estId][$t['clave']] = ['nota' => max($notas[$estId]), 'sinHacer' => false];
                    } elseif ($leToco($ev, $v) && $this->cierreDe($ev, $ev->oportunidades->where('estudiante_id', $estId)->last())->lte($ahora)) {
                        $out[$ev->curso_id]['notas'][$estId][$t['clave']] = ['nota' => 1.0, 'sinHacer' => true];
                    }
                }
            });
        Actividad::whereIn('curso_id', $ids)->whereNotNull('programa_modulo_id')->with(['entregas', 'oportunidades'])->orderBy('fecha_limite')->get()
            ->each(function (Actividad $a) use (&$out, $ventanas, $leToco, $ahora, $trabajo, $deSuModulo) {
                $t = $trabajo($a, 'actividad');
                $out[$a->curso_id]['trabajos'][$t['clave']] = $t;
                $entregas = $a->entregas->keyBy('estudiante_id');
                foreach ($ventanas[$a->curso_id] ?? [] as $estId => $v) {
                    if (! $deSuModulo($a->curso_id, $estId, $a->programa_modulo_id)) {
                        continue;
                    }
                    $e = $entregas->get($estId);
                    if ($e) {
                        // Mientras corrige, cuenta la calificación anterior; la nueva la reemplaza
                        $nota = $e->calificacion !== null ? round((float) $e->calificacion, 1) : $a->oportunidades->where('estudiante_id', $estId)->last()?->nota;
                        if ($nota !== null) {
                            $out[$a->curso_id]['notas'][$estId][$t['clave']] = ['nota' => $nota, 'sinHacer' => false];
                        }
                    } elseif ($leToco($a, $v) && $this->cierreDe($a, $a->oportunidades->where('estudiante_id', $estId)->last())->lte($ahora)) {
                        $out[$a->curso_id]['notas'][$estId][$t['clave']] = ['nota' => 1.0, 'sinHacer' => true];
                    }
                }
            });

        return $out;
    }

    /** Promedio del Aula de un estudiante en un módulo de un grupo (un decimal), o null si no tiene nada que cuente. */
    public function promedioAula(Curso $curso, int $estudianteId, int $moduloId, ?CarbonInterface $ahora = null): ?float
    {
        return $this->promediosAula($curso, $moduloId, $ahora)[$estudianteId] ?? null;
    }

    /**
     * El promedio del Aula de cada estudiante en un módulo del grupo, leyendo el Aula una sola vez: [estudiante_id => promedio].
     * Recalcular, validar y guardar las notas de todo un grupo antes leían el Aula completa una vez por estudiante (auditoría
     * general).
     */
    public function promediosAula(Curso $curso, int $moduloId, ?CarbonInterface $ahora = null): array
    {
        $out = [];
        foreach ($this->notasPorModulo(collect([$curso]), $ahora)[$curso->id] ?? [] as $estId => $mods) {
            if ($lista = $mods[$moduloId] ?? []) {
                $out[$estId] = CursoModuloPeso::promedio(array_column($lista, 'nota'));
            }
        }

        return $out;
    }

    /**
     * Vuelve a calcular la nota del módulo de un estudiante en el grupo con el peso del Aula (01-12-2026): la nota del
     * docente se conserva (nota_docente) y la del módulo = Aula × peso + docente × el resto. Se llama cuando cambia algo
     * del Aula (responder, calificar, otro intento, corrección) y cuando el docente cambia el peso. Sin nota, no hace nada.
     */
    public function recalcularModulo(int $cursoId, ?int $estudianteId, ?int $moduloId): void
    {
        if (! $moduloId) {
            return;
        }
        $curso = Curso::find($cursoId);
        // Un grupo finalizado es historia: sus notas ya no cambian (auditoría general, AG4)
        if (! $curso || $curso->estado === 'finalizado') {
            return;
        }
        $peso = CursoModuloPeso::de($cursoId, $moduloId);
        $notas = Calificacion::where('curso_id', $cursoId)->where('programa_modulo_id', $moduloId)
            ->when($estudianteId, fn ($q) => $q->whereHas('matricula', fn ($m) => $m->where('estudiante_id', $estudianteId)))
            ->with('matricula')->lockForUpdate()->get();
        $promedios = $peso ? $this->promediosAula($curso, $moduloId) : [];
        foreach ($notas as $c) {
            // Solo la nota viva: matrícula activa, sin habilitación (la reemplaza sin mezclarse) y sin repetición asignada
            // (perdió también la habilitación). Antes, subir el peso del Aula aprobaba a quien ya repite, y cambiaba la nota
            // de retirados y graduados (AG4)
            if ($c->matricula->estado !== 'activo' || $c->habilitacion !== null || $c->repeticion) {
                continue;
            }
            $docente = $c->nota_docente ?? $c->nota;
            $aula = $peso ? ($promedios[$c->matricula->estudiante_id] ?? null) : null;
            $c->fill(['nota' => CursoModuloPeso::nota($docente, $aula, $peso), 'nota_docente' => $peso ? $docente : null,
                'nota_aula' => $peso ? $aula : null, 'peso_aula' => $peso ?: null]);
            if ($c->isDirty()) {
                $c->save();
            }
        }
    }

    /** Califica (o corrige la calificación de) una entrega: nota 1,0 a 5,0 con un decimal y un comentario opcional. */
    public function calificar(User $docente, Entrega $entrega, float $nota, ?string $comentario): Entrega
    {
        return DB::transaction(function () use ($docente, $entrega, $nota, $comentario) {
            $e = Entrega::whereKey($entrega->id)->lockForUpdate()->with(['actividad.curso.programa', 'estudiante'])->firstOrFail();
            $corrige = $e->calificacion !== null;
            $e->update(['calificacion' => $nota, 'comentario_docente' => $comentario, 'calificado_en' => now(), 'calificado_por' => $docente->id]);
            $this->recalcularModulo($e->actividad->curso_id, $e->estudiante_id, $e->actividad->programa_modulo_id);
            $c = $e->actividad->curso;
            Auditoria::registrar('editar', $c, sprintf('%s la entrega de %s en «%s» (%s · %s): %s.',
                $corrige ? 'Corrigió la nota de' : 'Calificó', trim($e->estudiante->nombres.' '.$e->estudiante->apellidos), $e->actividad->titulo,
                $c->programa->nombre, $c->nombre, number_format($nota, 1, ',', '')));

            return $e;
        });
    }

    /** Guarda un archivo subido en el disco privado y devuelve sus columnas ({prefijo}_path, _nombre, _tamano). */
    private function guardarArchivo(UploadedFile $archivo, string $carpeta, string $prefijo): array
    {
        return [
            $prefijo.'_path'   => $archivo->store($carpeta, self::DISCO),
            $prefijo.'_nombre' => Archivos::nombre($archivo),
            $prefijo.'_tamano' => $archivo->getSize(),
        ];
    }

    /** El archivo de apoyo de una actividad (null si no tiene). */
    private function adjuntoDatos(Actividad $a, string $url): ?array
    {
        return $a->adjunto_path ? $this->archivoDatos($a->adjunto_nombre ?: basename($a->adjunto_path), (int) $a->adjunto_tamano, $url) : null;
    }

    /** Lo que ven el docente y el estudiante de un material de clase. */
    private function materialDatos(Material $m, string $url): array
    {
        return [
            'id'          => $m->id,
            'titulo'      => $m->titulo,
            'descripcion' => (string) $m->descripcion,
            'moduloId'    => $m->programa_modulo_id,
            'enlace'      => $m->enlace,
            'archivo'     => $m->archivo_path ? $this->archivoDatos($m->archivo_nombre ?: basename($m->archivo_path), (int) $m->archivo_tamano, $url) : null,
            'fecha'       => $m->created_at->format('Y-m-d H:i'),
        ];
    }

    private function archivoDatos(string $nombre, int $tamano, string $url): array
    {
        return ['nombre' => $nombre, 'tamano' => $tamano, 'tipo' => strtolower(pathinfo($nombre, PATHINFO_EXTENSION)), 'url' => $url];
    }

    /** Los datos de una entrega que ven el estudiante y el docente. */
    private function entregaDatos(Entrega $e, string $url): array
    {
        $nombre = $e->archivo_nombre ?: basename((string) $e->archivo_path);

        return [
            'archivo'    => [
                'nombre' => $nombre,
                'tamano' => (int) $e->archivo_tamano,
                'tipo'   => strtolower(pathinfo($nombre, PATHINFO_EXTENSION)),
                'url'    => $url,
            ],
            'fecha'      => $e->fecha_entrega?->format('Y-m-d H:i'),
            'nota'       => $e->calificacion !== null ? round((float) $e->calificacion, 1) : null,
            'fechaNota'  => $e->calificado_en?->toDateString(),
            'comentario' => $e->comentario_docente,
        ];
    }
}
