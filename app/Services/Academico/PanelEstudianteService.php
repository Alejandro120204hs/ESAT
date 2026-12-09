<?php

namespace App\Services\Academico;

use App\Models\Academico\Asistencia;
use App\Models\Academico\Calificacion;
use App\Models\Academico\Curso;
use App\Models\Academico\CursoModuloPeso;
use App\Models\Academico\CursoSesion;
use App\Models\Academico\Programa;
use App\Models\Comunicacion\Comunicado;
use App\Models\Finanzas\Matricula;
use App\Models\Finanzas\Pago;
use App\Models\Finanzas\Recaudo;
use App\Models\User;
use App\Services\Comunicacion\ComunicadoService;
use App\Services\Comunicacion\ForoService;
use App\Services\Finanzas\PagoService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Panel Estudiante: todo lo que leen sus pantallas, en la forma que documenta public/assets/js/estudiante/datos.js
 * (window.EST_SERVIDOR.datos → EST_DATOS). Usa las reglas de siempre, así lo que ve el estudiante cuadra con lo que ven
 * la Secretaría y el Docente: módulos con CalificacionService::fechasModulos, asistencia con las reglas de
 * AsistenciaService, cobros con PagoService::resumen, comunicados con los destinatarios de ComunicadoService y el foro
 * de su sede sin lo oculto. La matrícula que se muestra es la de EstudianteService::matriculaVigente (la activa o la
 * más reciente). Sin matrícula, las partes académicas y de pagos van vacías.
 */
class PanelEstudianteService
{
    private const ESTADO_ASISTENCIA = ['presente' => 'P', 'tarde' => 'T', 'ausente' => 'A', 'excusa' => 'E'];

    private const DIA_ISO = ['Lunes' => 1, 'Martes' => 2, 'Miércoles' => 3, 'Jueves' => 4, 'Viernes' => 5, 'Sábado' => 6];

    /** Por qué no responde ni entrega en el Aula (solo con la matrícula activa, AulaService::matriculaActivaEn). */
    private const AULA_SIN_MATRICULA_ACTIVA = [
        'aplazado' => 'Tu matrícula está aplazada: puedes consultar tu Aula, pero no responder ni entregar hasta que te reintegres.',
        'retirado' => 'Te retiraste de la carrera: puedes consultar tu Aula, pero ya no responder ni entregar.',
        'graduado' => 'Ya te graduaste: tu Aula queda para consulta.',
    ];

    private const ROL = ['admin' => 'Administrativo', 'admin_general' => 'Admin', 'docente' => 'Docente', 'superadmin' => 'Administrativo'];

    public function __construct(
        private CalificacionService $calificaciones,
        private EstudianteService $estudiantes,
        private PagoService $pagos,
        private AulaService $aula,
        private ForoService $foro,
        private ComunicadoService $comunicados,
    ) {}

    /**
     * La matrícula que se muestra del estudiante, cargada con lo que necesita el panel. Siempre se vuelve a leer: después
     * de elegir el plan, responder o entregar, la misma petición necesita lo recién guardado.
     */
    public function matricula(User $estudiante): ?Matricula
    {
        $estudiante->load([
            'matriculas.programa.escuela', 'matriculas.programa.modulos', 'matriculas.curso.programa.modulos',
            'matriculas.curso.sesiones', 'matriculas.curso.historialSesiones', 'matriculas.curso.docentes',
            'matriculas.pagos', 'matriculas.recaudos.cobros', 'matriculas.calificaciones.repeticiones', 'matriculas.grupos',
        ]);

        return $this->estudiantes->matriculaVigente($estudiante);
    }

    /**
     * Todo lo que leen las pantallas del panel. El foro de la sede (lo más pesado y crece sin límite) solo se arma para la
     * pantalla del foro y sus escrituras ($conForo); las demás no lo usan (auditoría, ES15).
     */
    public function datos(User $estudiante, ?CarbonInterface $ahora = null, bool $conForo = false): array
    {
        $ahora ??= now();
        $estudiante->loadMissing('sede');
        $m = $this->matricula($estudiante);
        $curso = $m?->curso;

        $modulos = $m ? $this->modulos($m, $curso, $ahora) : [];
        $clases = $m && $curso ? $this->clases($estudiante, $m, $curso, $modulos, $ahora) : [];
        $a = ['P' => 0, 'T' => 0, 'A' => 0, 'E' => 0, 'sinRegistrar' => 0];
        foreach ($clases as $c) {
            if (isset($a[$c['estado']])) {
                $a[$c['estado']]++;
            } elseif ($c['estado'] === 'sin_registrar') {
                $a['sinRegistrar']++;
            }
        }
        $a['pct'] = AsistenciaService::porcentaje($a['P'] + $a['T'], $a['A']);
        $a['situacion'] = AsistenciaService::situacion($a['pct']);

        $conNota = collect($modulos)->whereNotNull('nota');
        // El Aula de su grupo y la de los grupos por los que pasó; solo con la matrícula activa responde y entrega (ES9, ES12)
        $aula = $m ? $this->aula->paraMatricula($estudiante, $m, $ahora) : ['evaluaciones' => [], 'actividades' => [], 'materiales' => []];

        return [
            'hoy'          => $ahora->toDateString(),
            // El reloj del servidor y su zona (Colombia): "En curso" y el cambio de día no dependen del reloj del equipo (ES26)
            'reloj'        => $ahora->getTimestampMs(),
            'zona'         => $ahora->utcOffset(),
            'estudiante'   => [
                'id'        => $estudiante->id,
                'nombres'   => $estudiante->nombres,
                'apellidos' => $estudiante->apellidos,
                'sede'      => $estudiante->sede?->nombre,
                'documento' => trim(($estudiante->tipo_documento ?? '').' '.($estudiante->numero_documento ?? '')),
            ],
            'matricula'    => $m ? $this->datosMatricula($m, $curso) : null,
            'modulos'      => $modulos,
            'moduloActual' => collect($modulos)->firstWhere('estado', 'en_curso'),
            'avance'       => $m && $curso ? $this->avance($m, $curso, $ahora) : 0,
            'promedio'     => $conNota->isNotEmpty() ? round($conNota->avg('nota'), 1) : null,
            'aprobados'    => collect($modulos)->whereIn('estadoNota', ['aprobado', 'habilito', 'repitio'])->count(),
            'clases'       => $clases,
            'asistencia'   => $a,
            'evaluaciones' => $aula['evaluaciones'],
            'actividades'  => $aula['actividades'],
            'materiales'   => $aula['materiales'],
            'aulaMotivo'   => $m && $m->estado !== 'activo' ? (self::AULA_SIN_MATRICULA_ACTIVA[$m->estado] ?? null) : null,
            'pagos'        => $m ? $this->pagosDe($m, $curso, $estudiante, $ahora) : null,
            'comunicados'  => $this->comunicados($estudiante, $m, $ahora),
            // Sus documentos (Mis documentos, 02-12-2026): el Inicio avisa los que faltan o le rechazaron
            'documentos'   => $estudiante->documentos()->orderBy('id')->get()->map->datos()->values()->all(),
            // Su inscripción en línea: la que espera matrícula (03-12-2026) o la que la sede descartó, con su motivo (09-12-2026)
            'inscripcion'  => $this->inscripcion($estudiante),
            'foro'         => $conForo ? $this->foro->panel($estudiante, 'estudiante.foro.adjunto') : null,
            // Abrir temas, responder y reportar: solo con matrícula vigente (los Form Requests del foro lo exigen)
            'participaForo' => ForoService::participa($estudiante),
        ];
    }

    /* ── Matrícula, módulos y clases ───────────────────────────────────── */

    private function datosMatricula(Matricula $m, ?Curso $curso): array
    {
        $p = $m->programa;

        return [
            'id'            => $m->id,
            'codigo'        => $m->codigo,
            'fecha'         => $m->fecha_inicio->toDateString(),
            'estado'        => $m->estado,
            'estadoFecha'   => $m->estado_fecha?->toDateString(),
            'programa'      => $p->nombre,
            'escuela'       => $p->escuela?->nombre,
            'nivel'         => $p->nivel,
            'modalidad'     => $p->modalidad,
            'duracionMeses' => (int) $p->duracion_meses,
            'tipoPeriodo'   => $p->tipo_periodo,
            'grupo'         => $curso ? [
                'nombre'  => $curso->nombre,
                'codigo'  => $curso->codigo,
                'jornada' => $curso->jornada,
                'estado'  => $curso->estado,
                'inicio'  => $curso->fecha_inicio->toDateString(),
                'fin'     => $curso->fin()->toDateString(),
                'docente' => ($d = $curso->docentes->first()) ? trim($d->nombres.' '.$d->apellidos) : null,
            ] : null,
            'horario'       => $curso ? $curso->sesiones->map(fn (CursoSesion $s) => [
                'dia' => $s->dia, 'diaIso' => self::DIA_ISO[$s->dia] ?? 0, 'ini' => $s->inicio(), 'fin' => $s->fin(),
            ])->sortBy('diaIso')->values()->all() : [],
            // Dónde repite un módulo (02-12-2026): el horario de ese grupo mientras dura el módulo allá
            'repite'        => collect($this->aula->repeticionesDe($m))->where('vigente', true)->filter(fn ($r) => $r['ini'])
                ->map(fn ($r) => ['grupo' => $r['curso']->nombre, 'codigo' => $r['curso']->codigo, 'modulo' => $r['modulo'], 'ini' => $r['ini'], 'fin' => $r['fin'],
                    'horario' => $r['curso']->sesiones->map(fn (CursoSesion $s) => ['dia' => $s->dia, 'diaIso' => self::DIA_ISO[$s->dia] ?? 0, 'ini' => $s->inicio(), 'fin' => $s->fin()])->values()->all()])
                ->values()->all(),
        ];
    }

    /**
     * Cuánto lleva de la carrera: las clases de su grupo ya dictadas ÷ todas las del grupo, de su inicio a su fin (Curso::
     * claseEn: festivos y "No hubo clase" no cuentan). Si se aplazó, retiró o graduó, se queda en ese día. Antes eran las
     * clases de la propia ventana: un aplazado salía en 100 % y un cambio de grupo mezclaba los dos (auditoría, ES22).
     */
    private function avance(Matricula $m, Curso $curso, CarbonInterface $ahora): int
    {
        $hoy = $ahora->copy()->startOfDay();
        $corte = $m->estado !== 'activo' && $m->estado_fecha && $m->estado_fecha->lt($hoy) ? $m->estado_fecha->copy()->startOfDay() : $hoy;
        $total = 0;
        $dictadas = 0;
        for ($d = $curso->fecha_inicio->copy()->startOfDay(); $d->lt($curso->fin()); $d->addDay()) {
            if (! $s = $curso->claseEn($d)) {
                continue;
            }
            $total++;
            // La de hoy cuenta cuando termina (como en la asistencia)
            if ($d->lt($corte) || ($d->equalTo($hoy) && $corte->equalTo($hoy) && $ahora->gte($d->copy()->setTimeFromTimeString($s->hora_fin)))) {
                $dictadas++;
            }
        }

        return $total ? (int) round($dictadas * 100 / $total) : 0;
    }

    /** Módulos de la malla con sus fechas (las del grupo) y la nota de esta matrícula. */
    private function modulos(Matricula $m, ?Curso $curso, CarbonInterface $ahora): array
    {
        $notas = $m->calificaciones->keyBy('programa_modulo_id');
        $fechas = $curso ? collect($this->calificaciones->fechasModulos($curso, $ahora))->keyBy('id') : collect();
        // Cuándo estuvo en su grupo (historial de grupos, hasta que se aplazó o retiró): un módulo sin nota que no pasó en
        // esas fechas no lo cursó allí, igual que para su docente (ES10)
        // Sin ninguna ventana en el grupo (por ejemplo, se aplazó antes de que empezara) no cursó nada en él; sin grupo, los
        // módulos no tienen fechas y no se comparan
        $ventanas = $curso ? $m->ventanasEn($curso) : [];
        // Su Aula virtual en cada módulo, trabajo por trabajo, y cuánto vale en la nota (02-12-2026: el estudiante sabe cómo va)
        $aula = $curso ? $this->aula->detalleAula(collect([$curso]), $ahora)[$curso->id] : ['trabajos' => [], 'notas' => []];
        $misNotas = $aula['notas'][$m->estudiante_id] ?? [];
        $pesos = $curso ? CursoModuloPeso::where('curso_id', $curso->id)->pluck('peso_aula', 'programa_modulo_id')->all() : [];
        // El módulo que repite en otro grupo: su Aula es la de allá (02-12-2026)
        $aulaRepite = [];
        foreach ($this->aula->repeticionesDe($m, $ahora) as $r) {
            $d = $this->aula->detalleAula(collect([$r['curso']]), $ahora)[$r['curso']->id];
            $aulaRepite[$r['moduloId']] = [$d, $d['notas'][$m->estudiante_id] ?? [], CursoModuloPeso::de($r['curso']->id, $r['moduloId'])];
        }

        // Grupo finalizado (o matrícula que ya terminó): ninguna nota es parcial
        $finalizado = $curso?->estado === 'finalizado' || in_array($m->estado, ['graduado', 'retirado'], true);

        return $m->programa->modulos->values()->map(function ($mod, int $i) use ($notas, $fechas, $ventanas, $aula, $misNotas, $pesos, $aulaRepite, $finalizado) {
            $f = $fechas->get($mod->id);
            /** @var Calificacion|null $c */
            $c = $notas->get($mod->id);
            $estado = $f['estado'] ?? 'por_iniciar';
            $n = $c?->nota !== null ? round((float) $c->nota, 1) : null;
            $h = $c?->habilitacion !== null ? round((float) $c->habilitacion, 1) : null;
            $cruza = ! $f || Matricula::cruzaVentanas($ventanas, $f['ini'], $f['fin']);
            $estadoNota = $n !== null ? $c->estadoEn($estado === 'terminado' || $finalizado) : (! $cruza ? 'no_cursado' : ($estado === 'terminado' ? 'sin_nota' : $estado));
            // Lo repite (o lo repitió) en otro grupo (01-12-2026): dónde, cuándo y su nota
            $rep = $c?->repeticionDatos();
            if ($rep) {
                $g = Curso::with(['programa.modulos', 'historialSesiones'])->find($rep['grupo_id']);
                $fr = $g ? collect($this->calificaciones->fechasModulos($g))->firstWhere('id', $mod->id) : null;
                $rep += ['ini' => $fr['ini'] ?? null, 'fin' => $fr['fin'] ?? null];
            }

            return [
                'id'         => $mod->id,
                'numero'     => $i + 1,
                'nombre'     => $mod->nombre,
                'horas'      => (int) $mod->horas,
                'ini'        => $f['ini'] ?? null,
                'fin'        => $f['fin'] ?? null,
                'estado'     => $estado,
                'n'          => $n,
                'h'          => $h,
                'fechaNota'  => $c?->fecha_nota?->toDateString(),
                'fechaHab'   => $c?->fecha_habilitacion?->toDateString(),
                'nota'       => $n !== null ? ($rep['nota'] ?? $h ?? $n) : null,
                'estadoNota' => $estadoNota,
                'rep'        => $rep,
                // nd = la nota del docente y na = el promedio del Aula con que se calculó la del módulo (si el Aula pesa)
                'nd'         => $c?->nota_docente,
                'na'         => $c?->nota_aula,
                'aula'       => isset($aulaRepite[$mod->id])
                    ? $this->aulaDelModulo($aulaRepite[$mod->id][0], $aulaRepite[$mod->id][1], $mod->id, 0) + ['grupo' => $rep['grupo'] ?? null]
                    : $this->aulaDelModulo($aula, $misNotas, $mod->id, (int) ($pesos[$mod->id] ?? 0)),
            ];
        })->all();
    }

    /**
     * Su Aula virtual en un módulo: {peso, promedio, trabajos: [{tipo, titulo, cierra, nota, sinHacer}]}; nota null = todavía no
     * cuenta (abierto o entregado sin calificar). Lo que no hizo y ya cerró vale 1,0.
     */
    private function aulaDelModulo(array $aula, array $misNotas, int $moduloId, int $peso): array
    {
        $trabajos = [];
        foreach ($aula['trabajos'] as $clave => $t) {
            if ($t['moduloId'] === $moduloId) {
                $n = $misNotas[$clave] ?? null;
                $trabajos[] = ['tipo' => $t['tipo'], 'titulo' => $t['titulo'], 'cierra' => $t['cierra'], 'nota' => $n['nota'] ?? null, 'sinHacer' => $n['sinHacer'] ?? false];
            }
        }
        $conNota = array_filter($trabajos, fn ($t) => $t['nota'] !== null);

        return ['peso' => $peso, 'trabajos' => $trabajos,
            'promedio' => $conNota ? round(array_sum(array_column($conNota, 'nota')) / count($conNota), 1) : null];
    }

    /**
     * Clases que le tocan al estudiante en cada grupo por el que ha pasado con esta matrícula (historial de grupos): en
     * cada uno, solo mientras contaba allí (Matricula::ventanasEn: desde que llegó hasta que salió, se aplazó, retiró o
     * graduó), con su registro. P/T/A/E · sin_registrar (ya dictada y sin registro: no cuenta en el %) · hoy (todavía no
     * termina) · futura. Cada día con el horario que regía entonces (Curso::sesionEn).
     */
    private function clases(User $e, Matricula $m, Curso $curso, array $modulos, CarbonInterface $ahora): array
    {
        $hoy = $ahora->copy()->startOfDay();
        // Los grupos donde repite un módulo cuentan solo en las fechas de ese módulo (01-12-2026)
        $repiteEn = [];
        foreach ($m->calificaciones as $k) {
            foreach ($k->repeticiones as $r) {
                $repiteEn[$r->curso_id][] = $k->programa_modulo_id;
            }
        }
        $ids = $m->periodos()->pluck('curso_id')->push($curso->id)->merge(array_keys($repiteEn))->unique()->values();
        $cursos = $ids->count() === 1 ? collect([$curso])
            : Curso::with(['sesiones', 'historialSesiones', 'programa.modulos'])->whereIn('id', $ids)->get();
        $registros = Asistencia::whereIn('curso_id', $ids)->where('estudiante_id', $e->id)
            ->get(['curso_id', 'fecha', 'estado', 'motivo'])->keyBy(fn (Asistencia $a) => $a->curso_id.'|'.$a->fecha->toDateString());

        $out = [];
        foreach ($cursos as $c) {
            $ventanas = $m->ventanasEn($c);
            $mods = $c->id === $curso->id ? $modulos : collect($this->calificaciones->fechasModulos($c, $ahora))->all();
            foreach ($repiteEn[$c->id] ?? [] as $moduloId) {
                $x = collect($mods)->firstWhere('id', $moduloId);
                if ($x && $x['ini']) {
                    $ventanas[] = ['desde' => $x['ini'], 'hasta' => Carbon::parse($x['fin'])->addDay()->toDateString()];
                }
            }
            if (! $ventanas) {
                continue;
            }
            $fin = $c->fin();
            for ($d = $c->fecha_inicio->copy()->startOfDay(); $d->lt($fin); $d->addDay()) {
                $f = $d->toDateString();
                if (! Matricula::enVentanas($ventanas, $f)) {
                    continue;
                }
                $s = $c->claseEn($d);
                if (! $s) {
                    continue;
                }
                // Después de aplazarse o retirarse no hay clases por venir
                if ($m->estado !== 'activo' && $d->gt($hoy)) {
                    break;
                }
                $dictada = $d->lt($hoy) || ($d->equalTo($hoy) && $ahora->gte($hoy->copy()->setTimeFromTimeString($s->hora_fin)));
                $r = $registros->get($c->id.'|'.$f);
                $estado = ! $dictada ? ($d->equalTo($hoy) ? 'hoy' : 'futura')
                    : ($r ? self::ESTADO_ASISTENCIA[$r->estado] ?? 'sin_registrar' : 'sin_registrar');
                $out[] = [
                    'fecha'    => $f,
                    'dia'      => $s->dia,
                    'ini'      => $s->inicio(),
                    'fin'      => $s->fin(),
                    'moduloId' => collect($mods)->first(fn ($x) => $x['ini'] && $x['ini'] <= $f && $f <= $x['fin'])['id'] ?? null,
                    'estado'   => $estado,
                    'motivo'   => $estado === 'E' ? $r->motivo : null,
                ];
            }
        }

        return collect($out)->sortBy('fecha')->values()->all();
    }

    /* ── Pagos ─────────────────────────────────────────────────────────── */

    private function pagosDe(Matricula $m, ?Curso $curso, User $estudiante, CarbonInterface $ahora): array
    {
        $programa = $m->programa;
        $resumen = $this->pagos->resumen($m);
        $total = $m->totalCuotas($m->pagos);
        $cobros = $m->pagos->where('estado', '!=', 'anulado')
            ->sortBy(fn (Pago $p) => [$p->tipo === 'matricula' ? 0 : 1, $p->numero_cuota ?? 0])
            ->values()->map(function (Pago $p) use ($total) {
                $estado = $p->estadoActual();

                return [
                    'id'            => $p->id,
                    'tipo'          => $p->tipo,
                    'numero'        => $p->numero_cuota,
                    'total'         => $p->esCuota() ? $total : null,
                    'vence'         => $p->fecha_vencimiento?->toDateString(),
                    'valor'         => (int) round((float) $p->monto_total),
                    'valorPrograma' => $p->esCuota() ? (int) round((float) $p->monto_programa - (float) $p->descuento) : null,
                    'sistema'       => $p->esCuota() ? (int) round((float) $p->monto_sistema) : null,
                    'abonado'       => (int) round($p->disponible()),
                    'restante'      => (int) round($p->restante()),
                    'estado'        => $estado === 'pagado' ? 'pagado' : ($estado === 'vencido' ? 'vencido' : 'pendiente'),
                    'concepto'      => $p->tipo === 'matricula' ? 'Derecho de matrícula' : 'Cuota '.$p->numero_cuota.' de '.$total,
                ];
            });

        $hoy = $ahora->toDateString();
        $proxima = $cobros->filter(fn ($c) => $c['restante'] > 0 && $c['vence'] && $c['vence'] >= $hoy)->sortBy('vence')->first();
        $derecho = $m->pagos->firstWhere('tipo', 'matricula');

        return [
            'plan'          => $m->plan_pago,
            'puedeElegir'   => ! $m->plan_pago && $m->estado === 'activo' && $curso !== null,
            'precio'        => (int) round($m->precioPrograma()),
            'derecho'       => $derecho ? (int) round((float) $derecho->monto_total) : (int) round((float) $programa->matricula),
            'cuotaSistema'  => (int) round(Programa::cuotaSistemaMensual()),
            'descuentoPct'  => (float) $m->descuento_pct,
            'opciones'      => $curso ? $this->opcionesPlan($m, $curso) : null,
            'vencidasSiElige' => $curso && ! $m->plan_pago && $m->estado === 'activo' ? [
                'mensual' => $this->cuotasVencidasSiElige($m, $curso, 'mensual', $ahora),
                'periodo' => $this->cuotasVencidasSiElige($m, $curso, 'periodo', $ahora),
            ] : ['mensual' => 0, 'periodo' => 0],
            'cobros'        => $cobros->all(),
            // Las cuotas que se le generaron (B29), no la duración de hoy de la carrera
            'totalCuotas'   => $total,
            'otras'         => $this->otrasDeudas($estudiante, $m),
            'recibos'       => $m->recaudos->sortByDesc(fn (Recaudo $r) => [$r->fecha_pago->timestamp, $r->id])->values()
                ->map(fn (Recaudo $r) => [
                    'numero'     => $r->recibo,
                    'fecha'      => $r->fecha_pago->toDateString(),
                    'medio'      => $r->metodo_pago,
                    'referencia' => $r->referencia,
                    'total'      => (int) round((float) $r->valor),
                    'aplicado'   => $r->cobros->map(fn (Pago $p) => [
                        'concepto' => $p->tipo === 'matricula' ? 'Derecho de matrícula' : 'Cuota '.$p->numero_cuota.' de '.$total,
                        'monto'    => (int) round((float) $p->pivot->monto),
                    ])->values()->all(),
                    'anulado'    => $r->anulado(),
                    'motivo'     => $r->motivo_anulacion,
                ])->all(),
            'resumen'       => [
                'vencido'  => $resumen['saldo_vencido'],
                'aPagar'   => $resumen['saldo'],
                'pagado'   => $resumen['pagado'],
                'porPagar' => $resumen['por_pagar'],
                'proxima'  => $proxima,
            ],
        ];
    }

    /**
     * Lo que debe en sus otras matrículas (por ejemplo una retirada que quedó debiendo): la cartera de un estudiante suma
     * todas sus matrículas, la administración se lo cobra y sin eso no hay paz y salvo (auditoría, ES5).
     */
    private function otrasDeudas(User $estudiante, Matricula $m): array
    {
        return $estudiante->matriculas->where('id', '!=', $m->id)->where('estado', '!=', 'anulado')
            ->map(function (Matricula $o) {
                $r = $this->pagos->resumen($o);

                return ['programa' => $o->programa->nombre, 'estado' => $o->estado, 'vencido' => $r['saldo_vencido'], 'porPagar' => $r['por_pagar']];
            })
            ->filter(fn (array $o) => $o['porPagar'] > 0)->values()->all();
    }

    /** Lo que costaría cada plan (las cuotas las genera PagoService::generarCuotas con estos mismos valores). */
    private function opcionesPlan(Matricula $m, Curso $curso): array
    {
        $programa = $m->programa;
        $precio = $m->precioPrograma();
        $primera = $this->pagos->primeraCuota($curso)->toDateString();
        $op = function (string $plan) use ($programa, $precio, $primera, $m) {
            [$base, $sistema] = $this->pagos->valoresCuota($programa, $plan, $precio);
            $base -= $this->pagos->descuentoDe($base, (float) $m->descuento_pct);
            $cuotas = $plan === 'mensual' ? (int) $programa->duracion_meses : (int) $programa->duracion_periodos;

            return [
                'plan'          => $plan,
                'nombre'        => $plan === 'mensual' ? 'Mensual' : ($programa->tipo_periodo === 'semestre' ? 'Semestral' : 'Trimestral'),
                'cuotas'        => $cuotas,
                'valorPrograma' => (int) $base,
                'sistema'       => (int) $sistema,
                'meses'         => $plan === 'mensual' ? 1 : $programa->mesesDelPeriodo(0),
                'cuota'         => (int) ($base + $sistema),
                'cada'          => $plan === 'mensual' ? 'mes' : $programa->tipo_periodo,
                'primera'       => $primera,
            ];
        };

        return ['mensual' => $op('mensual'), 'periodo' => $op('periodo')];
    }

    /**
     * Cuántas cuotas quedarían vencidas de una vez si elige ese plan hoy (cuentan desde el inicio de clases): las mismas
     * fechas que crearía elegirPlan (también después de un reintegro, ES11). Una cuota en $ 0 (beca completa sin cuota del
     * sistema) no se debe, y el saldo a favor cubre las primeras (ES23).
     */
    private function cuotasVencidasSiElige(Matricula $m, Curso $curso, string $plan, CarbonInterface $ahora): int
    {
        $cuota = $this->opcionesPlan($m, $curso)[$plan]['cuota'];
        if ($cuota <= 0) {
            return 0;
        }
        $hoy = $ahora->copy()->startOfDay();
        $vencidas = count(array_filter($this->pagos->fechasCuotas($m, $plan), fn ($f) => $f->lt($hoy)));

        return max(0, $vencidas - (int) floor((float) $m->saldo_favor / $cuota));
    }

    /* ── Comunicados y foro ─────────────────────────────────────────────── */

    private function comunicados(User $estudiante, ?Matricula $m, CarbonInterface $ahora): array
    {
        return $this->comunicados->recibidosPorEstudiante($estudiante, $m, $ahora)
            ->sortByDesc(fn (Comunicado $c) => [(int) $c->fijado, ($c->publicado_en ?? $c->created_at)->timestamp])
            ->values()
            ->map(function (Comunicado $c) {
                $a = $c->autor;
                $para = match ($c->destino) {
                    'grupo'       => ($c->curso?->nombre ?? 'Tu grupo').' · '.str_replace('Técnico Laboral en ', '', $c->curso?->programa?->nombre ?? ''),
                    'estudiantes' => 'Estudiantes de la sede',
                    default       => 'Toda la sede',
                };

                return [
                    'id'      => $c->id,
                    'titulo'  => $c->titulo,
                    'cuerpo'  => (string) $c->mensaje,
                    'de'      => ['nombre' => $a ? (trim($a->nombres.' '.$a->apellidos) ?: 'Administración de la sede') : 'Administración de la sede', 'rol' => self::ROL[$a?->role->value ?? 'admin'] ?? 'Administrativo'],
                    'para'    => $para,
                    'fecha'   => ($c->publicado_en ?? $c->created_at)->format('Y-m-d H:i'),
                    'fijado'  => (bool) $c->fijado,
                    'urgente' => $c->categoria === 'urgente',
                    'leido'   => $c->lectores->isNotEmpty(),
                    'adjunto' => $c->adjunto_ruta ? [
                        'nombre' => $c->adjunto_nombre,
                        'tamano' => (int) $c->adjunto_peso,
                        'url'    => route('estudiante.comunicados.adjunto', $c),
                    ] : null,
                ];
            })->all();
    }

    /**
     * Su última inscripción en línea si está pendiente o descartada. Una descartada deja de mostrarse cuando la sede lo
     * matricula después (ya no es lo último que pasó).
     */
    private function inscripcion(User $estudiante): ?array
    {
        $i = \App\Models\Academico\Inscripcion::where('estudiante_id', $estudiante->id)->with(['programa', 'sede'])->latest('id')->first();
        if (! $i || $i->estado === 'matriculada') {
            return null;
        }
        if ($i->estado === 'descartada' && $estudiante->matriculas()->where('created_at', '>=', $i->atendido_en)->exists()) {
            return null;
        }

        return $i->datos();
    }
}
