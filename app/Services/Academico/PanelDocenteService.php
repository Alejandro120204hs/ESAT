<?php

namespace App\Services\Academico;

use App\Models\Academico\Asistencia;
use App\Models\Academico\Calificacion;
use App\Models\Academico\ClaseSuspendida;
use App\Models\Academico\Curso;
use App\Models\Academico\CursoDocentePeriodo;
use App\Models\Academico\CursoModuloPeso;
use App\Models\Academico\CursoSesion;
use App\Models\Academico\ProgramaModulo;
use App\Models\Academico\Repeticion;
use App\Models\Finanzas\Matricula;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Support\Festivos;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Panel Docente: los grupos que el docente tiene a cargo (curso_docente) con lo que leen sus cuatro
 * pantallas, y lo único que escribe: la asistencia de una clase y las notas de un módulo.
 * Usa las mismas reglas de AsistenciaService y CalificacionService, así lo que ve el docente cuadra con
 * Admin › Asistencia y Admin › Calificaciones.
 * - Registra y corrige mientras el grupo no esté finalizado; un grupo finalizado es solo consulta.
 * - Los grupos que dictó y ya no tiene a cargo (curso_docente_periodos) también son solo consulta, con la asistencia,
 *   los estudiantes, los módulos y las notas de las fechas en que los tuvo (01-12-2026).
 * - Asistencia: solo días de clase del horario, entre el inicio y el fin del grupo, y nunca futuros. La lista
 *   de una clase son las matrículas del grupo vigentes ese día (desde que se matriculó hasta que se aplazó,
 *   retiró o graduó).
 * - Notas: por matrícula y módulo, de 1.0 a 5.0 con un decimal; no en módulos por iniciar; habilitación solo en
 *   un módulo terminado y con nota menor a 3.0; solo matrículas activas y módulos que cursó en el grupo.
 */
class PanelDocenteService
{
    public const DIA_ISO = ['Lunes' => 1, 'Martes' => 2, 'Miércoles' => 3, 'Jueves' => 4, 'Viernes' => 5, 'Sábado' => 6];

    private const DIA_CORTO = [1 => 'lun', 2 => 'mar', 3 => 'mié', 4 => 'jue', 5 => 'vie', 6 => 'sáb', 7 => 'dom'];

    private const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __construct(private CalificacionService $calificaciones) {}

    /** Grupos del docente con horario, cargados para el panel: vigentes primero. Son los únicos en los que escribe. */
    public function cursos(User $docente): Collection
    {
        return $this->cargar($docente->cursosComoDocente())
            ->sortBy(fn (Curso $c) => [$c->estado === 'finalizado' ? 1 : 0, $c->programa->nombre, $c->nombre])
            ->values();
    }

    /** Un grupo del docente, cargado igual que en cursos(); null si no es suyo o no tiene horario. */
    public function curso(User $docente, int $cursoId): ?Curso
    {
        return $this->cursos($docente)->firstWhere('id', $cursoId);
    }

    /**
     * Los grupos que dictó y ya no tiene a cargo (curso_docente_periodos, decidido con el usuario el 01-12-2026): solo
     * consulta, con lo de las fechas en que estuvo a cargo. [curso_id => {desde, hasta, ultimo}] (hasta sin incluir;
     * ultimo = su último día a cargo), los más recientes primero.
     */
    public function aCargoAntes(User $docente): array
    {
        $actuales = $docente->cursosComoDocente()->pluck('cursos.id')->all();

        return CursoDocentePeriodo::where('docente_id', $docente->id)->whereNotNull('hasta')->whereNotIn('curso_id', $actuales)
            ->get()->groupBy('curso_id')
            // periodos: cada vez que lo tuvo, por separado (Ríos → Gómez → Ríos no ve lo de cuando lo tenía Gómez, auditoría general)
            ->map(fn (Collection $ps) => ['desde' => $ps->min('desde')->toDateString(), 'hasta' => $ps->max('hasta')->toDateString(),
                'ultimo' => $ps->max('hasta')->copy()->subDay()->toDateString(),
                'periodos' => $ps->sortBy('desde')->map(fn ($p) => [$p->desde->toDateString(), $p->hasta->toDateString()])->values()->all()])
            ->sortByDesc('hasta')->all();
    }

    /** Los grupos de aCargoAntes(), cargados como cursos(). */
    public function cursosAnteriores(User $docente, ?array $aCargo = null): Collection
    {
        $aCargo ??= $this->aCargoAntes($docente);

        return $aCargo ? $this->cargar(Curso::whereIn('id', array_keys($aCargo)))->sortByDesc(fn (Curso $c) => $aCargo[$c->id]['hasta'])->values() : collect();
    }

    private function cargar($query): Collection
    {
        return $query->whereHas('sesiones')
            ->with([
                'programa.escuela', 'programa.modulos', 'sesiones', 'historialSesiones',
                'matriculas' => fn ($q) => $q->where('estado', '!=', 'anulado')->with(['estudiante.contactoEmergencia', 'grupos']),
                'matriculasDelHistorial' => fn ($q) => $q->where('estado', '!=', 'anulado')->with(['estudiante.contactoEmergencia', 'grupos']),
            ])
            ->get();
    }

    /**
     * Lo que leen las cuatro pantallas (window.DOC_SERVIDOR; panel docente › datos.js arma DOC_DATOS):
     * hoy, grupos[] con horario, módulos (fechas calculadas) y estudiantes, registros de asistencia
     * {grupo: {fecha: {estudiante: {estado, motivo}}}} y notas {grupo: {módulo: {estudiante: {n, h}}}}.
     */
    public function datos(User $docente, ?CarbonInterface $ahora = null): array
    {
        $ahora ??= now();
        // Los suyos y, después, los que dictó antes (solo consulta, con lo de las fechas en que estuvo a cargo)
        $aCargo = $this->aCargoAntes($docente);
        $cursos = $this->cursos($docente)->concat($this->cursosAnteriores($docente, $aCargo));

        $registros = [];
        Asistencia::whereIn('curso_id', $cursos->pluck('id'))
            ->get(['curso_id', 'estudiante_id', 'fecha', 'estado', 'motivo'])
            ->each(function (Asistencia $a) use (&$registros, $aCargo) {
                $f = $a->fecha->toDateString();
                if (! isset($aCargo[$a->curso_id]) || self::enPeriodo($aCargo[$a->curso_id], $f)) {
                    $registros[$a->curso_id][$f][$a->estudiante_id] = ['estado' => $a->estado, 'motivo' => $a->motivo];
                }
            });

        $grupos = [];
        $notas = [];
        foreach ($cursos as $curso) {
            $periodo = $aCargo[$curso->id] ?? null;
            $estudiantes = $this->estudiantes($curso);
            if ($periodo) {
                // Solo quienes estuvieron en el grupo mientras lo tuvo a cargo
                $estudiantes = $estudiantes->filter(fn (array $e) => collect($e['ventanas'])
                    ->contains(fn ($v) => self::cruzaPeriodo($periodo, $v['desde'], $v['hasta'] ?: null)))
                    // Un grupo que ya no tiene: no le llegan celulares ni contactos de emergencia (no le toca llamar, auditoría general)
                    ->map(fn (array $e) => ['telefono' => '', 'contacto' => null, 'sinContacto' => true] + $e)->values();
            }
            $grupo = $this->grupo($curso, $estudiantes, $ahora, $periodo);
            $grupos[] = $grupo;
            $notas[$curso->id] = $this->notasDelGrupo($estudiantes, $grupo['modulos']->pluck('id')->all());
        }

        return [
            'hoy'       => $ahora->toDateString(),
            'grupos'    => $grupos,
            'registros' => (object) $registros,
            'notas'     => (object) $notas,
            // Lo calificado en el Aula virtual por estudiante y módulo: Notas lo muestra como referencia (27-11-2026)
            'aula'      => (object) $this->aulaEnSusFechas(app(AulaService::class)->notasPorModulo($cursos), $aCargo, $grupos),
            // Festivos de Colombia en las fechas de sus grupos: no son clase salvo que tome asistencia (Curso::claseEn)
            'festivos'  => (object) ($cursos->isEmpty() ? [] : Festivos::entre(
                $cursos->min(fn (Curso $c) => $c->fecha_inicio->toDateString()),
                $cursos->max(fn (Curso $c) => $c->fin()->toDateString()),
            )),
        ];
    }

    /**
     * Estudiantes del grupo: una fila por estudiante con su matrícula en el grupo (la más reciente si volvió), también
     * quien ya se cambió a otro grupo (estado "trasladado": su historial aquí se conserva, solo de consulta). ventanas =
     * las fechas en que cuenta en este grupo (Matricula::ventanasEn: desde que entró hasta que salió, se aplazó, retiró o
     * graduó); desde y hasta son la primera y la última. Quien salió antes de empezar no aparece.
     */
    public function estudiantes(Curso $curso): Collection
    {
        return $curso->matriculasEnGrupo()->sortByDesc('id')->unique('estudiante_id')
            ->map(function (Matricula $m) use ($curso) {
                $e = $m->estudiante;
                $ventanas = $m->ventanasEn($curso);
                if (! $ventanas) {
                    return null;
                }
                $desde = $ventanas[0]['desde'];
                $hasta = end($ventanas)['hasta'];
                // Se cambió a otro grupo y sigue activa allá: aquí cuenta como que salió (consulta)
                $trasladado = $m->curso_id !== $curso->id && in_array($m->estado, Matricula::VIGENTES, true);
                $edad = $e->fecha_nacimiento?->age;

                return [
                    'id'          => $e->id,
                    'matriculaId' => $m->id,
                    'nombres'     => $e->nombres,
                    'apellidos'   => $e->apellidos,
                    'tipoDoc'     => $e->tipo_documento,
                    'documento'   => $e->numero_documento,
                    'edad'        => $edad,
                    'menor'       => $edad !== null && $edad < 18,
                    'telefono'    => preg_replace('/\D/', '', (string) $e->telefono),
                    'contacto'    => $e->contactoEmergencia?->paraVista(),
                    'matricula'   => [
                        'codigo'      => $m->codigo,
                        'fecha'       => $m->fecha_inicio->toDateString(),
                        'estado'      => $trasladado ? 'trasladado' : $m->estado,
                        'estadoFecha' => $hasta,
                    ],
                    'desde'       => $desde,
                    'hasta'       => $hasta,
                    'ventanas'    => $ventanas,
                ];
            })
            ->filter()
            ->concat($this->repitentes($curso))
            ->unique('id')
            ->sortBy(fn (array $e) => [$e['apellidos'], $e['nombres']])
            ->values();
    }

    /**
     * Quienes repiten aquí un módulo que perdieron en otro grupo (01-12-2026): matricula.estado "repite", solo en las
     * fechas de ese módulo en este grupo (ventanas: la lista de cada clase y las notas salen de ahí). repite = {módulo:
     * {id, nota, vigente}}; vigente = la repetición que cuenta y la matrícula sigue activa (el docente la califica).
     */
    private function repitentes(Curso $curso): Collection
    {
        $reps = Repeticion::where('curso_id', $curso->id)
            ->with(['calificacion.matricula.estudiante.contactoEmergencia', 'calificacion.modulo'])->get();
        if ($reps->isEmpty()) {
            return collect();
        }
        $mods = collect($this->calificaciones->fechasModulos($curso))->keyBy('id');

        return $reps->groupBy(fn (Repeticion $r) => $r->calificacion->matricula->estudiante_id)
            ->map(function (Collection $rs) use ($mods) {
                $m = $rs->first()->calificacion->matricula;
                $e = $m->estudiante;
                $ventanas = [];
                $repite = [];
                // Si se aplazó, retiró o graduó, desde ese día ya no está en las listas (antes la asistencia exigía marcarlo, AG16)
                $corte = $m->estado !== 'activo' && $m->estado_fecha ? $m->estado_fecha->toDateString() : null;
                foreach ($rs as $r) {
                    $mod = $mods->get($r->calificacion->programa_modulo_id);
                    if (! $mod) {
                        continue;
                    }
                    $hasta = Carbon::parse($mod['fin'])->addDay()->toDateString();
                    if ($corte && $corte < $hasta) {
                        $hasta = $corte;
                    }
                    if ($hasta > $mod['ini']) {
                        $ventanas[] = ['desde' => $mod['ini'], 'hasta' => $hasta];
                    }
                    $repite[$mod['id']] = ['id' => $r->id, 'nombre' => $mod['nombre'], 'nota' => $r->nota,
                        'vigente' => $m->estado === 'activo' && $r->calificacion->repeticion?->id === $r->id];
                }
                if (! $ventanas) {
                    return null;
                }
                usort($ventanas, fn ($a, $b) => strcmp($a['desde'], $b['desde']));
                $edad = $e->fecha_nacimiento?->age;

                return [
                    'id'          => $e->id,
                    'matriculaId' => $m->id,
                    'nombres'     => $e->nombres,
                    'apellidos'   => $e->apellidos,
                    'tipoDoc'     => $e->tipo_documento,
                    'documento'   => $e->numero_documento,
                    'edad'        => $edad,
                    'menor'       => $edad !== null && $edad < 18,
                    'telefono'    => preg_replace('/\D/', '', (string) $e->telefono),
                    'contacto'    => $e->contactoEmergencia?->paraVista(),
                    'matricula'   => ['codigo' => $m->codigo, 'fecha' => $m->fecha_inicio->toDateString(), 'estado' => 'repite', 'estadoFecha' => null],
                    'desde'       => $ventanas[0]['desde'],
                    'hasta'       => end($ventanas)['hasta'],
                    'ventanas'    => $ventanas,
                    'repite'      => (object) $repite,
                    'repiteTxt'   => 'Repite '.implode(' y ', array_column($repite, 'nombre')),
                ];
            })
            ->filter()->values();
    }

    /** Estudiantes que van en la lista de esa clase (los que contaban en el grupo ese día). */
    public function planilla(Curso $curso, string $fecha): Collection
    {
        return $this->estudiantes($curso)
            ->filter(fn (array $e) => Matricula::enVentanas($e['ventanas'], $fecha))
            ->values();
    }

    /** ¿Ese día hay clase en el horario del grupo, entre su inicio y su fin? */
    public function esDiaDeClase(Curso $curso, string $fecha): bool
    {
        $d = Carbon::parse($fecha)->startOfDay();
        $fin = $curso->fin();

        return $d->gte($curso->fecha_inicio->copy()->startOfDay()) && $d->lt($fin) && $curso->sesionEn($d) !== null
            && ! isset($curso->sinClase()[$d->toDateString()]);
    }

    /** El módulo de la malla del grupo con sus fechas y estado (terminado · en_curso · por_iniciar), o null. */
    public function moduloDelGrupo(Curso $curso, int $moduloId, ?CarbonInterface $ahora = null): ?array
    {
        return collect($this->calificaciones->fechasModulos($curso, $ahora))->firstWhere('id', $moduloId);
    }

    /** registros: {estudiante_id: {estado, motivo}} ya validados (AsistenciaRequest). Devuelve el mensaje para el docente. */
    public function guardarAsistencia(User $docente, Curso $curso, string $fecha, array $registros): string
    {
        $corrige = false;
        DB::transaction(function () use ($docente, $curso, $fecha, $registros, &$corrige) {
            // Con el grupo bloqueado: que no lo hayan finalizado ni marcado "No hubo clase" ese día mientras tanto (M13)
            $this->bloquearGrupo($curso);
            if (ClaseSuspendida::where('curso_id', $curso->id)->whereDate('fecha', $fecha)->exists()) {
                throw ValidationException::withMessages(['fecha' => 'Ese día está marcado "No hubo clase": deshazlo antes de tomar la asistencia.']);
            }
            $existentes = Asistencia::where('curso_id', $curso->id)->whereDate('fecha', $fecha)->get()->keyBy('estudiante_id');
            $corrige = $existentes->isNotEmpty();
            // Asistencia en un festivo: ese día pasa a ser clase; los módulos ya pasados conservan sus fechas (DC1)
            if (! $corrige && Festivos::es($fecha)) {
                $this->calificaciones->congelarModulos($curso);
            }

            foreach ($registros as $estudianteId => $x) {
                $a = $existentes->get($estudianteId) ?? new Asistencia(['curso_id' => $curso->id, 'estudiante_id' => $estudianteId, 'fecha' => $fecha]);
                $a->estado = $x['estado'];
                $a->motivo = $x['estado'] === 'excusa' ? $x['motivo'] : null;
                if (! $a->exists || $a->isDirty()) {
                    $a->registrado_por = $docente->id;
                    $a->save();
                }
            }

            $cuenta = collect($registros)->countBy('estado');
            $partes = array_filter([
                $this->cuantos($cuenta['presente'] ?? 0, 'presente', 'presentes'),
                $this->cuantos($cuenta['tarde'] ?? 0, 'llegó tarde', 'llegaron tarde'),
                $this->cuantos($cuenta['ausente'] ?? 0, 'ausente', 'ausentes'),
                $this->cuantos($cuenta['excusa'] ?? 0, 'con excusa', 'con excusa'),
            ]);
            Auditoria::registrar($corrige ? 'editar' : 'crear', $curso, sprintf(
                '%s la asistencia de %s · %s del %s: %s.',
                $corrige ? 'Corrigió' : 'Registró', $curso->programa->nombre, $curso->nombre, $this->fechaTexto($fecha),
                $this->lista($partes),
            ));
        });

        return ($corrige ? 'Corregiste' : 'Guardaste').' la asistencia del '.$this->fechaTexto($fecha).'.';
    }

    /** Marca "No hubo clase" ese día (validado por SinClaseRequest) y lo deja en la auditoría. */
    public function marcarSinClase(User $docente, Curso $curso, string $fecha, string $motivo): string
    {
        DB::transaction(function () use ($docente, $curso, $fecha, $motivo) {
            // Con el grupo bloqueado: que nadie haya tomado la asistencia de ese día mientras tanto (M13)
            $this->bloquearGrupo($curso);
            if (Asistencia::where('curso_id', $curso->id)->whereDate('fecha', $fecha)->exists()) {
                throw ValidationException::withMessages(['fecha' => 'Ese día ya tiene asistencia tomada: sí hubo clase.']);
            }
            // Una clase menos: los módulos ya pasados conservan sus fechas y solo se reparte lo que falta (DC1)
            $this->calificaciones->congelarModulos($curso);
            ClaseSuspendida::updateOrCreate(['curso_id' => $curso->id, 'fecha' => $fecha], ['motivo' => $motivo, 'registrado_por' => $docente->id]);
            Auditoria::registrar('editar', $curso, sprintf('Marcó que no hubo clase en %s · %s el %s: %s.',
                $curso->programa->nombre, $curso->nombre, $this->fechaTexto($fecha), $motivo));
        });

        return 'Listo: el '.$this->fechaTexto($fecha).' no cuenta como clase.';
    }

    /** Deshace el "No hubo clase": vuelve a ser una clase del horario (por registrar). */
    public function quitarSinClase(Curso $curso, string $fecha): string
    {
        // Una clase más: lo mismo que al marcarlo (DC1)
        if (ClaseSuspendida::where('curso_id', $curso->id)->whereDate('fecha', $fecha)->exists()) {
            $this->calificaciones->congelarModulos($curso);
        }
        $borradas = ClaseSuspendida::where('curso_id', $curso->id)->whereDate('fecha', $fecha)->delete();
        if ($borradas) {
            Auditoria::registrar('editar', $curso, sprintf('Deshizo el "no hubo clase" de %s · %s del %s.',
                $curso->programa->nombre, $curso->nombre, $this->fechaTexto($fecha)));
        }

        return 'El '.$this->fechaTexto($fecha).' vuelve a ser clase: toma la asistencia.';
    }

    /**
     * notas: {estudiante_id: {n, h}} ya validadas (NotasRequest). n null borra la nota (y su habilitación).
     * La fecha de la nota y la de la habilitación son las del día en que cambian. A quien repite aquí el módulo se le
     * guarda la nota de la repetición (01-12-2026).
     */
    public function guardarNotas(User $docente, Curso $curso, ProgramaModulo $modulo, array $notas): string
    {
        $lista = $this->estudiantes($curso);
        $repeticiones = $lista->filter(fn ($e) => isset(((array) ($e['repite'] ?? []))[$modulo->id]))
            ->mapWithKeys(fn ($e) => [$e['id'] => ((array) $e['repite'])[$modulo->id]['id']]);
        $notas = collect($notas);
        $deRepeticion = $notas->intersectByKeys($repeticiones);
        $notas = $notas->diffKeys($repeticiones)->all();
        $matriculas = $lista->reject(fn ($e) => isset($e['repite']))->pluck('matriculaId', 'id');
        $hoy = now()->toDateString();

        $peso = CursoModuloPeso::de($curso->id, $modulo->id);
        DB::transaction(function () use ($docente, $curso, $modulo, $notas, $matriculas, $hoy, $deRepeticion, $repeticiones, $peso) {
            $this->bloquearGrupo($curso, 'notas');
            $repetidas = 0;
            foreach ($deRepeticion as $estudianteId => $x) {
                $r = Repeticion::whereKey($repeticiones[$estudianteId])->lockForUpdate()->firstOrFail();
                if (($r->nota === null ? null : round($r->nota, 1)) !== $x['n']) {
                    $r->update(['nota' => $x['n'], 'fecha_nota' => $x['n'] === null ? null : $hoy, 'registrado_por' => $docente->id]);
                    $repetidas++;
                }
            }
            // La nota de un módulo que ya repite en otro grupo no se cambia aquí (lo revisa NotasRequest; otra vez con bloqueo)
            if (Calificacion::where('programa_modulo_id', $modulo->id)->whereIn('matricula_id', collect($notas)->keys()->map(fn ($id) => $matriculas[$id]))
                ->whereHas('repeticiones')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['notas' => 'Un estudiante ya repite este módulo en otro grupo: su nota de aquí no se cambia.']);
            }
            $promedios = $peso ? app(AulaService::class)->promediosAula($curso, $modulo->id) : [];   // el Aula se lee una vez
            $existentes = Calificacion::where('programa_modulo_id', $modulo->id)
                ->whereIn('matricula_id', $matriculas->values())->get()->keyBy('matricula_id');
            $puestas = 0;
            $borradas = 0;

            foreach ($notas as $estudianteId => $x) {
                $matriculaId = $matriculas[$estudianteId];
                $c = $existentes->get($matriculaId);
                if ($x['n'] === null) {
                    if ($c) {
                        $c->delete();
                        $borradas++;
                    }
                    continue;
                }
                $c ??= new Calificacion(['matricula_id' => $matriculaId, 'programa_modulo_id' => $modulo->id]);
                // Lo que escribe el docente es su parte; si el Aula pesa, la nota del módulo se calcula (01-12-2026)
                $antes = $c->exists ? round($c->nota_docente ?? $c->nota, 1) : null;
                if ($antes !== $x['n']) {
                    $c->fecha_nota = $hoy;
                }
                $aula = $peso ? ($promedios[$estudianteId] ?? null) : null;
                $c->fill(['nota' => CursoModuloPeso::nota($x['n'], $aula, $peso), 'nota_docente' => $peso ? $x['n'] : null,
                    'nota_aula' => $peso ? $aula : null, 'peso_aula' => $peso ?: null]);
                $hAntes = $c->habilitacion === null ? null : round($c->habilitacion, 1);
                if ($hAntes !== $x['h']) {
                    $c->habilitacion = $x['h'];
                    $c->fecha_habilitacion = $x['h'] === null ? null : $hoy;
                }
                if (! $c->exists || $c->isDirty()) {
                    $c->curso_id = $curso->id;
                    $c->registrado_por = $docente->id;
                    $c->save();
                    $puestas++;
                }
            }

            if ($puestas || $borradas || $repetidas) {
                $partes = array_filter([
                    $puestas ? 'puso o corrigió '.$this->cuantos($puestas, 'nota', 'notas') : null,
                    $borradas ? 'borró '.$this->cuantos($borradas, 'nota', 'notas') : null,
                    $repetidas ? 'calificó '.$this->cuantos($repetidas, 'repetición', 'repeticiones') : null,
                ]);
                Auditoria::registrar('editar', $curso, sprintf(
                    'Notas de %s en %s · %s: %s.',
                    $modulo->nombre, $curso->programa->nombre, $curso->nombre, $this->lista($partes),
                ));
            }
        });

        return 'Guardaste las notas de '.$modulo->nombre.'.';
    }

    /**
     * Cuánto pesa el Aula virtual en la nota de este módulo en el grupo (0–50 %, decidido con el usuario el 01-12-2026). Las
     * notas que ya puso se vuelven a calcular con su parte (nota_docente) y el promedio del Aula de cada estudiante.
     */
    public function cambiarPeso(User $docente, Curso $curso, ProgramaModulo $modulo, int $peso): string
    {
        DB::transaction(function () use ($curso, $modulo, $peso) {
            $this->bloquearGrupo($curso, 'peso');
            $peso
                ? CursoModuloPeso::updateOrCreate(['curso_id' => $curso->id, 'programa_modulo_id' => $modulo->id], ['peso_aula' => $peso])
                : CursoModuloPeso::where('curso_id', $curso->id)->where('programa_modulo_id', $modulo->id)->delete();
            app(AulaService::class)->recalcularModulo($curso->id, null, $modulo->id);
            Auditoria::registrar('editar', $curso, sprintf('Puso que el Aula virtual vale el %d %% de la nota de %s en %s · %s.',
                $peso, $modulo->nombre, $curso->programa->nombre, $curso->nombre));
        });

        return $peso ? "Listo: el Aula vale el {$peso} % de la nota de {$modulo->nombre}." : "Listo: la nota de {$modulo->nombre} es solo la tuya.";
    }

    /** Las notas de un módulo del grupo como las lee notas.js ({estudiante: {n, h, nd, na, ...}}), después de guardar. */
    public function notasDelModulo(Curso $curso, int $moduloId): object
    {
        $notas = (array) $this->notasDelGrupo($this->estudiantes($curso), [$moduloId]);

        return (object) ($notas[$moduloId] ?? []);
    }

    /** Bloquea la fila del grupo y rechaza si lo finalizaron después de validar la petición (M13). */
    private function bloquearGrupo(Curso $curso, string $campo = 'fecha'): void
    {
        if (Curso::whereKey($curso->id)->lockForUpdate()->value('estado') === 'finalizado') {
            throw ValidationException::withMessages([$campo => 'El grupo ya terminó: solo se consulta.']);
        }
    }

    /**
     * Lo del Aula de un grupo que ya no tiene: solo lo publicado mientras lo tuvo y de quienes estaban (antes le llegaban los
     * trabajos y las notas del docente nuevo, auditoría general). Los grupos que tiene hoy, todo.
     */
    private function aulaEnSusFechas(array $aula, array $aCargo, array $grupos): array
    {
        foreach ($aCargo as $cursoId => $periodo) {
            if (! isset($aula[$cursoId])) {
                continue;
            }
            $quienes = collect($grupos)->firstWhere('id', $cursoId)['estudiantes'] ?? collect();
            $ids = collect($quienes)->pluck('id')->flip();
            $aula[$cursoId] = collect($aula[$cursoId])->filter(fn ($mods, $estId) => $ids->has($estId))
                ->map(fn ($mods) => collect($mods)->map(fn ($lista) => array_values(array_filter($lista, fn ($t) => self::enPeriodo($periodo, $t['abre'] ?? '0000-00-00'))))
                    ->filter()->all())
                ->filter()->all();
        }

        return $aula;
    }

    /** ¿La fecha cae en alguno de sus periodos a cargo ({desde, hasta, periodos}; hasta sin incluir)? */
    public static function enPeriodo(array $periodo, string $fecha): bool
    {
        foreach ($periodo['periodos'] ?? [[$periodo['desde'], $periodo['hasta']]] as [$desde, $hasta]) {
            if ($fecha >= $desde && $fecha < $hasta) {
                return true;
            }
        }

        return false;
    }

    /** ¿El rango [desde, hasta) (hasta null = sin fin) se cruza con alguno de sus periodos a cargo? */
    public static function cruzaPeriodo(array $periodo, string $desde, ?string $hasta): bool
    {
        foreach ($periodo['periodos'] ?? [[$periodo['desde'], $periodo['hasta']]] as [$d, $h]) {
            if ($desde < $h && ($hasta === null || $hasta > $d)) {
                return true;
            }
        }

        return false;
    }

    /** $aCargo = {desde, hasta} si es un grupo que ya no tiene: solo consulta y solo los módulos que pasaron en esas fechas. */
    private function grupo(Curso $curso, Collection $estudiantes, CarbonInterface $ahora, ?array $aCargo = null): array
    {
        $fin = $curso->fin();
        $pesos = CursoModuloPeso::where('curso_id', $curso->id)->pluck('peso_aula', 'programa_modulo_id')->all();

        return [
            'id'           => $curso->id,
            'codigo'       => $curso->codigo,
            'nombre'       => $curso->nombre,
            'programa'     => $curso->programa->nombre,
            'escuela'      => $curso->programa->escuela?->nombre,
            // Color de la escuela en el horario semanal (el mismo de Admin › Horarios)
            'sigla'        => mb_strtolower($curso->programa->escuela?->sigla ?? ''),
            'jornada'      => $curso->jornada,
            'estado'       => $curso->estado,
            'soloConsulta' => $curso->estado === 'finalizado' || $aCargo !== null,
            // Grupo que ya no tiene a cargo: las fechas en que lo dictó (datos.js solo arma esas clases)
            'aCargo'       => $aCargo,
            'inicio'       => $curso->fecha_inicio->toDateString(),
            'fin'          => $fin->toDateString(),
            'cupo'         => $curso->programa->cupo_grupo,
            'duracion'     => $curso->programa->duracion_meses,
            'horario'      => $curso->sesiones->map(fn (CursoSesion $s) => [
                'dia' => $s->dia, 'diaIso' => self::DIA_ISO[$s->dia], 'ini' => $s->inicio(), 'fin' => $s->fin(),
            ])->sortBy('diaIso')->values(),
            // Todos los horarios que ha tenido, con desde/hasta: datos.js arma las clases con el que regía cada día
            'historial'    => $curso->historialSesiones->map(fn (CursoSesion $s) => [
                'dia' => $s->dia, 'diaIso' => self::DIA_ISO[$s->dia], 'ini' => $s->inicio(), 'fin' => $s->fin(),
                'desde' => $s->desde?->toDateString(), 'hasta' => $s->hasta?->toDateString(),
            ])->values(),
            'modulos'      => collect($this->calificaciones->fechasModulos($curso, $ahora))
                ->filter(fn (array $m) => ! $aCargo || self::cruzaPeriodo($aCargo, $m['ini'], Carbon::parse($m['fin'])->addDay()->toDateString()))
                ->map(fn (array $m) => array_intersect_key($m, array_flip(['id', 'nombre', 'horas', 'ini', 'fin', 'estado']))
                    // Cuánto vale el Aula en la nota de este módulo (01-12-2026)
                    + ['pesoAula' => $pesos[$m['id']] ?? 0])
                ->values(),
            'estudiantes'  => $estudiantes,
            // Días marcados "No hubo clase": {fecha: motivo}
            'sinClase'     => (object) $curso->sinClase(),
        ];
    }

    /** {módulo: {estudiante: {n, h}}} con las notas de las matrículas del grupo (la nota sigue a la matrícula). */
    private function notasDelGrupo(Collection $estudiantes, array $modulos): object
    {
        $propios = $estudiantes->reject(fn (array $e) => isset($e['repite']));
        $deMatricula = $propios->pluck('id', 'matriculaId');
        $out = [];
        // rep = si ya lo repite (o repitió) en otro grupo: su nota de aquí no se cambia y el estado sale de la repetición
        Calificacion::whereIn('matricula_id', $deMatricula->keys())->whereIn('programa_modulo_id', $modulos)
            ->get(['id', 'matricula_id', 'programa_modulo_id', 'nota', 'nota_docente', 'nota_aula', 'peso_aula', 'habilitacion'])
            ->each(function (Calificacion $c) use (&$out, $deMatricula) {
                // n = la nota del módulo; nd = la parte del docente y na = el promedio del Aula, si el Aula pesa (01-12-2026)
                $out[$c->programa_modulo_id][$deMatricula[$c->matricula_id]] = ['n' => $c->nota, 'h' => $c->habilitacion, 'rep' => $c->repeticionDatos(),
                    'nd' => $c->nota_docente, 'na' => $c->nota_aula];
            });
        // Quien repite aquí un módulo: solo ese módulo, con la nota de la repetición (sin habilitación)
        foreach ($estudiantes->filter(fn (array $e) => isset($e['repite'])) as $e) {
            foreach ((array) $e['repite'] as $moduloId => $r) {
                if (in_array((int) $moduloId, $modulos, true)) {
                    $out[$moduloId][$e['id']] = ['n' => $r['nota'], 'h' => null, 'esRep' => true];
                }
            }
        }

        return (object) $out;
    }

    /** "1 presente", "3 ausentes"; null si es 0 (no se nombra). */
    private function cuantos(int $n, string $uno, string $varios): ?string
    {
        return $n ? $n.' '.($n === 1 ? $uno : $varios) : null;
    }

    /** "a, b y c". */
    private function lista(array $partes): string
    {
        $partes = array_values($partes);
        $ultima = array_pop($partes);

        return $partes ? implode(', ', $partes).' y '.$ultima : (string) $ultima;
    }

    /** "lun 9 nov" (con el año si no es el actual). */
    private function fechaTexto(string $fecha): string
    {
        $f = Carbon::parse($fecha);

        return self::DIA_CORTO[$f->dayOfWeekIso].' '.$f->day.' '.self::MESES[$f->month - 1].($f->year !== now()->year ? ' '.$f->year : '');
    }
}
