<?php

namespace App\Services\Academico;

use App\Models\Academico\Asistencia;
use App\Models\Academico\Calificacion;
use App\Models\Academico\Curso;
use App\Models\Academico\CursoModuloCorte;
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
 * Reglas de calificaciones (panel Admin › Calificaciones, solo consulta; la nota la pone el docente).
 * - Nota por módulo de la malla (programa_modulos), de 1.0 a 5.0; aprueba 3.0. Una sola habilitación
 *   por módulo perdido (ver Calificacion::estado()).
 * - Las fechas de cada módulo no se escriben: las clases del grupo (horario, inicio → fin) se reparten
 *   en orden según las horas de cada módulo (fechasModulos()). Antes de un cambio que mueve las clases se guarda
 *   hasta dónde llegó cada módulo (congelarModulos(), DC1): lo ya pasado no se mueve y solo se reparte lo que falta.
 *   La administración puede fijar el día en que empieza un módulo que todavía no empieza (fijarInicioModulo(), 16-12-2026):
 *   los siguientes se reacomodan desde ahí.
 * - Un módulo terminado sin nota es pendiente del docente, salvo que haya terminado antes de que el
 *   estudiante se matriculara (no_cursado: no lo vio en este grupo).
 * - Graduar exige todos los módulos de la malla aprobados (pendientesParaGraduar()).
 */
class CalificacionService
{
    private const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    /**
     * Módulos de la malla del grupo con sus fechas calculadas y su estado
     * (terminado · en_curso · por_iniciar). Espera cargadas programa.modulos y sesiones.
     */
    public function fechasModulos(Curso $curso, ?CarbonInterface $ahora = null): array
    {
        $hoy = ($ahora ?? now())->copy()->startOfDay();
        $malla = $curso->programa->modulos;
        $total = (int) $malla->sum('horas');

        // Días de clase entre el inicio y el fin del grupo, con el horario que regía cada día (un cambio no mueve lo pasado)
        $fin = $curso->fin();
        $clases = [];
        for ($d = $curso->fecha_inicio->copy()->startOfDay(); $d->lt($fin); $d->addDay()) {
            if ($curso->claseEn($d)) {
                $clases[] = $d->copy();
            }
        }
        $n = count($clases);
        if (! $n || ! $total) {
            return [];
        }

        $tramos = $this->tramos($curso, $malla->values()->all(), $clases);
        $fijados = $curso->cortesModulos->whereNotNull('inicio')->keyBy('programa_modulo_id');
        $out = [];
        foreach ($malla->values() as $k => $m) {
            [$ini, $finM] = $tramos[$k];
            $out[] = [
                'id'      => $m->id,
                'nombre'  => $m->nombre,
                'horas'   => $m->horas,
                'ini'     => $ini->toDateString(),
                'fin'     => $finM->toDateString(),
                'ini_txt' => $this->corta($ini, $hoy),
                'fin_txt' => $this->corta($finM, $hoy),
                'estado'  => $finM->lt($hoy) ? 'terminado' : ($ini->lte($hoy) ? 'en_curso' : 'por_iniciar'),
                // Día desde el que la administración fijó que empieza (null = la fecha es la sugerida por las horas)
                'fijado'  => $fijados->get($m->id)?->inicio?->toDateString(),
            ];
        }

        return $out;
    }

    /**
     * [ini, fin] de cada módulo (en el orden de la malla). Lo ya pasado no se mueve (DC1): los módulos que terminaron antes
     * del último cambio que movió las clases conservan su último día (curso_modulo_cortes.fin), el que iba en curso no
     * termina antes de lo que ya se dictó (visto_hasta), y solo lo que falta de la malla se reparte, según sus horas, entre
     * las clases que vienen. Sin cortes guardados es el reparto de siempre sobre todas las clases.
     *
     * @param  ProgramaModulo[]  $malla
     * @param  CarbonInterface[]  $clases  días de clase del grupo, en orden
     * @return array<int, array{0: CarbonInterface, 1: CarbonInterface}>
     */
    private function tramos(Curso $curso, array $malla, array $clases): array
    {
        $cortes = $curso->cortesModulos->keyBy('programa_modulo_id');
        $n = count($clases);
        $tramos = [];
        $i = 0;   // primera clase sin módulo
        $k = 0;

        // Módulos terminados: del día siguiente al anterior hasta su último día guardado (solo un prefijo de la malla)
        while ($k < count($malla) && ($c = $cortes->get($malla[$k]->id)) && $c->fin) {
            $hasta = $i - 1;
            while ($hasta + 1 < $n && $clases[$hasta + 1]->lte($c->fin)) {
                $hasta++;
            }
            // Si ya no le queda ninguna clase (las quitaron), se queda con su día guardado
            $tramos[$k] = $hasta >= $i ? [$clases[$i], $clases[$hasta]] : [$c->fin->copy(), $c->fin->copy()];
            $i = $hasta + 1;
            $k++;
        }

        // Lo que falta de la malla, en las clases que vienen; el módulo en curso conserva las que ya se dictaron
        $resto = array_slice($clases, $i);
        $faltan = array_slice($malla, $k);
        $visto = $k < count($malla) ? $cortes->get($malla[$k]->id)?->visto_hasta : null;
        $ultima = $clases[$n - 1];

        // Inicios fijados por la administración (16-12-2026): cada uno abre un tramo que empieza en la primera clase desde
        // ese día, y dentro de cada tramo los módulos se reparten según sus horas. Un inicio que ya no sirve (no queda
        // clase desde ese día, o no deja al menos una clase a cada módulo de antes) no se tiene en cuenta.
        $tramosMalla = [];          // [primer módulo, módulo siguiente al último, primera clase, clase siguiente a la última]
        [$jDesde, $cDesde] = [0, 0];
        foreach ($faltan as $j => $m) {
            $fijo = $cortes->get($m->id)?->inicio;
            if (! $fijo) {
                continue;
            }
            $idx = $this->primeraDesde($resto, $fijo);
            if ($idx === null || $idx < $cDesde + ($j - $jDesde)) {
                continue;
            }
            if ($j > $jDesde) {
                $tramosMalla[] = [$jDesde, $j, $cDesde, $idx];
            }
            [$jDesde, $cDesde] = [$j, $idx];   // si es el primero que falta, las clases de antes no son de ningún módulo
        }
        $tramosMalla[] = [$jDesde, count($faltan), $cDesde, count($resto)];

        foreach ($tramosMalla as [$j0, $j1, $c0, $c1]) {
            $reparto = $this->repartirTramo(
                array_slice($resto, $c0, $c1 - $c0), array_slice($faltan, $j0, $j1 - $j0), $ultima, $j0 === 0 ? $visto : null,
            );
            foreach ($reparto as $j => $t) {
                $tramos[$k + $j0 + $j] = $t;
            }
        }

        return $tramos;
    }

    /** Índice de la primera clase desde ese día (null si no queda ninguna). */
    private function primeraDesde(array $clases, CarbonInterface $dia): ?int
    {
        foreach ($clases as $x => $d) {
            if ($d->gte($dia)) {
                return $x;
            }
        }

        return null;
    }

    /**
     * Reparte un tramo de la malla en sus clases; si el primer módulo es el que va en curso, no termina antes de lo que ya
     * se dictó (visto_hasta).
     */
    private function repartirTramo(array $clases, array $modulos, CarbonInterface $ultima, ?CarbonInterface $visto): array
    {
        $reparto = $this->repartir($clases, $modulos, $ultima);
        if ($visto && $modulos) {
            $minimo = -1;
            while ($minimo + 1 < count($clases) && $clases[$minimo + 1]->lte($visto)) {
                $minimo++;
            }
            if ($minimo >= 0 && $reparto[0][1]->lt($clases[$minimo])) {
                $reparto = array_merge(
                    [[$clases[0], $clases[$minimo]]],
                    $this->repartir(array_slice($clases, $minimo + 1), array_slice($modulos, 1), $ultima),
                );
            }
        }

        return $reparto;
    }

    /**
     * Reparte las clases entre los módulos en orden, cada uno según sus horas. Si no alcanzan, los últimos se quedan en la
     * última clase que hay (como siempre); sin ninguna clase, en la última del grupo.
     *
     * @param  CarbonInterface[]  $clases
     * @param  ProgramaModulo[]  $modulos
     */
    private function repartir(array $clases, array $modulos, CarbonInterface $ultima): array
    {
        $n = count($clases);
        $total = array_sum(array_map(fn ($m) => (int) $m->horas, $modulos));
        if (! $n || ! $total) {
            return array_map(fn () => [$ultima->copy(), $ultima->copy()], $modulos);
        }
        $acum = 0;
        $out = [];
        foreach ($modulos as $m) {
            $desde = min((int) floor($n * $acum / $total), $n - 1);
            $acum += $m->horas;
            $hasta = min(max($desde, (int) floor($n * $acum / $total) - 1), $n - 1);
            $out[] = [$clases[$desde], $clases[$hasta]];
        }

        return $out;
    }

    /**
     * Guarda hasta dónde llegó cada módulo que ya empezó (DC1). Se llama antes de cualquier cambio que mueva las clases
     * del grupo (horario con algo registrado, "No hubo clase" o deshacerlo, asistencia en un festivo, duración de la
     * carrera): así ese cambio solo reparte lo que falta. Los que terminaron guardan su último día; el que va en curso,
     * que no termina antes de hoy.
     */
    public function congelarModulos(Curso $curso, ?CarbonInterface $ahora = null): void
    {
        $hoy = ($ahora ?? now())->copy()->startOfDay();
        $c = Curso::with(['programa.modulos', 'historialSesiones', 'cortesModulos'])->find($curso->id);
        if ($c && $c->fecha_inicio && $c->fecha_inicio->lte($hoy)) {
            foreach ($this->fechasModulos($c, $hoy) as $m) {
                if ($m['ini'] > $hoy->toDateString()) {
                    break;
                }
                $terminado = $m['fin'] < $hoy->toDateString();
                CursoModuloCorte::updateOrCreate(
                    ['curso_id' => $c->id, 'programa_modulo_id' => $m['id']],
                    ['fin' => $terminado ? $m['fin'] : null, 'visto_hasta' => $terminado ? null : $hoy->toDateString()],
                );
            }
        }
        $curso->unsetRelation('cortesModulos');
    }

    /**
     * Borra lo guardado (el grupo vuelve a empezar: cambió su fecha de inicio o su horario se corrigió sin nada registrado).
     * Los inicios que fijó la administración se conservan (siguen siendo fechas del calendario), salvo que cambie la carrera
     * del grupo ($inicios: sus módulos ya son otros).
     */
    public function olvidarModulos(Curso $curso, bool $inicios = false): void
    {
        if ($inicios) {
            CursoModuloCorte::where('curso_id', $curso->id)->delete();
        } else {
            CursoModuloCorte::where('curso_id', $curso->id)->whereNull('inicio')->delete();
            CursoModuloCorte::where('curso_id', $curso->id)->update(['fin' => null, 'visto_hasta' => null]);
        }
        $curso->unsetRelation('cortesModulos');
    }

    /**
     * Fija el día desde el que empieza un módulo, o lo quita ($fecha null: vuelve a la fecha sugerida por las horas).
     * Decidido con el usuario el 16-12-2026: lo hace la administración de la sede en la ficha del grupo; solo en módulos
     * que todavía no empiezan (lo dictado no se mueve), nunca el primero (ese empieza con el grupo), en un día de clase del
     * grupo desde mañana y antes de su fin. Los módulos siguientes se reacomodan desde ahí según sus horas, y a cada
     * módulo le debe quedar al menos una clase. Se revisa con el grupo bloqueado y se guarda en la auditoría del grupo.
     */
    public function fijarInicioModulo(Curso $curso, ProgramaModulo $modulo, ?string $fecha, ?CarbonInterface $ahora = null): string
    {
        $hoy = ($ahora ?? now())->copy()->startOfDay();
        $falla = function (string $m) {
            throw ValidationException::withMessages(['inicio' => $m]);
        };
        $cargar = fn () => Curso::with(['programa.modulos', 'historialSesiones', 'cortesModulos'])->findOrFail($curso->id);

        Curso::whereKey($curso->id)->lockForUpdate()->first();
        $c = $cargar();
        $grupo = "{$c->nombre} ({$c->codigo})";
        if ($c->estado === 'finalizado') {
            $falla("El {$grupo} ya finalizó: las fechas de sus módulos no cambian.");
        }
        $malla = $c->programa->modulos->values();
        $pos = $malla->search(fn (ProgramaModulo $m) => $m->id === $modulo->id);
        if ($pos === false) {
            $falla('Ese módulo no es de la malla de este grupo.');
        }
        if ($pos === 0) {
            $falla('El primer módulo empieza con el grupo: para moverlo, cambia la fecha de inicio del grupo.');
        }
        $antes = $this->fechasModulos($c, $hoy);
        if (! $antes) {
            $falla("El {$grupo} todavía no tiene horario: asígnale los días y las horas de clase en Horarios.");
        }
        if ($antes[$pos]['ini'] <= $hoy->toDateString()) {
            $falla("{$modulo->nombre} ya empezó el ".Carbon::parse($antes[$pos]['ini'])->format('d/m/Y').': lo ya dictado no se mueve.');
        }
        $corte = $c->cortesModulos->firstWhere('programa_modulo_id', $modulo->id);

        if ($fecha === null) {
            if (! $corte?->inicio) {
                $falla("{$modulo->nombre} no tiene una fecha fijada.");
            }
        } else {
            $f = Carbon::parse($fecha)->startOfDay();
            if ($f->lte($hoy)) {
                $falla('El módulo debe empezar desde mañana: lo de hoy y lo pasado no se mueve.');
            }
            if ($f->gte($c->fin())) {
                $falla("El {$grupo} termina el {$c->fin()->format('d/m/Y')}: elige una fecha antes.");
            }
            if (! $c->claseEn($f)) {
                $dias = $c->historialSesiones->whereNull('hasta')->pluck('dia')->unique()->implode(', ');
                $falla('Ese día el grupo no tiene clase'.(Festivos::es($f->toDateString()) ? ' (es festivo)' : '').": elige un día de su horario ({$dias}).");
            }
            $previo = $malla[$pos - 1];
            if ($f->toDateString() <= $antes[$pos - 1]['ini']) {
                $falla("Debe empezar después de que empiece {$previo->nombre} (el ".Carbon::parse($antes[$pos - 1]['ini'])->format('d/m/Y').').');
            }
        }

        // Lo pasado se guarda antes (DC1): así fijar una fecha solo reacomoda lo que viene
        $this->congelarModulos($c, $hoy);
        $c = $cargar();
        $corte = $c->cortesModulos->firstWhere('programa_modulo_id', $modulo->id)
            ?? new CursoModuloCorte(['curso_id' => $c->id, 'programa_modulo_id' => $modulo->id]);
        $corte->inicio = $fecha;

        // Se prueba el resultado antes de guardarlo: cada fecha fijada debe valer y a cada módulo le debe quedar al menos una clase
        $c->setRelation('cortesModulos', $c->cortesModulos->reject(fn ($x) => $x->programa_modulo_id === $modulo->id)->push($corte)->values());
        $despues = $this->fechasModulos($c, $hoy);
        foreach ($despues as $x => $m) {
            if ($m['estado'] !== 'por_iniciar') {
                continue;
            }
            $fijo = $m['fijado'] ? $c->claseEn(Carbon::parse($m['fijado'])) : null;
            if (($fijo && $m['ini'] !== $m['fijado']) || ($x > 0 && $m['ini'] <= $despues[$x - 1]['fin'])) {
                $falla('Con esa fecha no alcanzan las clases para los módulos de en medio: elige otra fecha.');
            }
        }

        if ($fecha === null && ! $corte->fin && ! $corte->visto_hasta) {
            $corte->exists && $corte->delete();
        } else {
            $corte->save();
        }

        $nuevo = Carbon::parse($despues[$pos]['ini'])->format('d/m/Y');
        Auditoria::registrar('editar', $c, $fecha === null
            ? "Quitó la fecha fijada de {$modulo->nombre} en el {$grupo}: vuelve a la sugerida, el {$nuevo}."
            : "Fijó el inicio de {$modulo->nombre} en el {$grupo} el {$nuevo}.");

        return $fecha === null
            ? "{$modulo->nombre} vuelve a la fecha sugerida: empieza el {$nuevo}."
            : "{$modulo->nombre} empieza el {$nuevo}. Los módulos siguientes se reacomodaron desde ahí.";
    }

    /**
     * Módulos de la malla que la matrícula todavía no tiene aprobados (nombres, en orden).
     * Graduar exige que no quede ninguno.
     */
    public function pendientesParaGraduar(Matricula $matricula): array
    {
        $matricula->loadMissing(['programa.modulos', 'calificaciones']);
        $aprobados = $matricula->calificaciones->filter->aprobada()->pluck('programa_modulo_id')->flip();

        return $matricula->programa->modulos
            ->reject(fn (ProgramaModulo $m) => $aprobados->has($m->id))
            ->pluck('nombre')->values()->all();
    }

    /**
     * Grupos donde puede repetir el módulo (01-12-2026): de la misma carrera y sede, sin finalizar ni cerrados, con horario,
     * que todavía no empiezan ese módulo, y en los que nunca ha estado (así su lista no lo tiene dos veces).
     * [{id, nombre, codigo, jornada, docente, ini, fin}] ordenados por cuándo empieza el módulo.
     */
    public function gruposParaRepetir(Calificacion $c, ?CarbonInterface $ahora = null): array
    {
        $hoy = ($ahora ?? now())->copy()->startOfDay()->toDateString();
        $m = $c->matricula;
        $suyos = $m->periodos()->pluck('curso_id')->all();

        return Curso::where('programa_id', $m->programa_id)->where('sede_id', $m->sede_id)->where('estado', '!=', 'finalizado')
            ->whereNotIn('id', $suyos)->whereHas('sesiones')
            ->with(['programa.modulos', 'historialSesiones', 'docentes'])->get()
            ->reject(fn (Curso $g) => $g->cerrado())
            ->map(function (Curso $g) use ($c, $hoy, $ahora) {
                $mod = collect($this->fechasModulos($g, $ahora))->firstWhere('id', $c->programa_modulo_id);
                if (! $mod || $mod['ini'] < $hoy) {
                    return null;
                }
                $d = $g->docente();

                return ['id' => $g->id, 'nombre' => $g->nombre, 'codigo' => $g->codigo, 'jornada' => $g->jornada,
                    'docente' => $d ? trim($d->nombres.' '.$d->apellidos) : null, 'ini' => $mod['ini'], 'fin' => $mod['fin']];
            })
            ->filter()->sortBy('ini')->values()->all();
    }

    /**
     * Asigna la repetición de un módulo perdido (perdió la habilitación, o la repetición anterior) en otro grupo. Sin costo.
     * Se revisa con la matrícula y la nota bloqueadas (M13); queda en la auditoría de la matrícula.
     */
    public function asignarRepeticion(User $quien, Calificacion $c, int $cursoId): Repeticion
    {
        return DB::transaction(function () use ($quien, $c, $cursoId) {
            $m = Matricula::whereKey($c->matricula_id)->lockForUpdate()->firstOrFail();
            $c = Calificacion::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $c->setRelation('matricula', $m);
            if ($m->estado !== 'activo') {
                throw ValidationException::withMessages(['curso_id' => 'La matrícula no está activa: no se le asigna una repetición.']);
            }
            if ($c->estado() !== 'reprobado') {
                throw ValidationException::withMessages(['curso_id' => $c->estado() === 'repite'
                    ? 'Ya tiene una repetición asignada de este módulo.' : 'Ese módulo no está perdido: no se repite.']);
            }
            $grupo = collect($this->gruposParaRepetir($c))->firstWhere('id', $cursoId);
            if (! $grupo) {
                throw ValidationException::withMessages(['curso_id' => 'Elige un grupo de la carrera que todavía no haya empezado ese módulo.']);
            }
            $r = Repeticion::create(['calificacion_id' => $c->id, 'curso_id' => $cursoId, 'asignado_por' => $quien->id]);
            $modulo = $c->modulo->nombre;
            Auditoria::registrar('editar', $m, sprintf('Asignó la repetición de %s en el %s (%s), del %s al %s.',
                $modulo, $grupo['nombre'], $grupo['codigo'], $this->fechaLarga($grupo['ini']), $this->fechaLarga($grupo['fin'])));

            return $r;
        });
    }

    /** Quita una repetición asignada por error: solo la última, sin nota y antes de que el módulo empiece en ese grupo. */
    public function quitarRepeticion(Repeticion $r): void
    {
        DB::transaction(function () use ($r) {
            $c = Calificacion::whereKey($r->calificacion_id)->lockForUpdate()->firstOrFail();
            $r = Repeticion::whereKey($r->id)->lockForUpdate()->firstOrFail();
            $ultima = Repeticion::where('calificacion_id', $c->id)->max('id') === $r->id;
            $curso = Curso::with(['programa.modulos', 'historialSesiones'])->findOrFail($r->curso_id);
            $mod = collect($this->fechasModulos($curso))->firstWhere('id', $c->programa_modulo_id);
            if (! $ultima || $r->nota !== null || ($mod && $mod['ini'] <= today()->toDateString())) {
                throw ValidationException::withMessages(['repeticion' => 'Esa repetición ya empezó o ya tiene nota: no se quita.']);
            }
            $r->delete();
            Auditoria::registrar('editar', $c->matricula, sprintf('Quitó la repetición de %s en el %s (%s).', $c->modulo->nombre, $curso->nombre, $curso->codigo));
        });
    }

    private function fechaLarga(string $f): string
    {
        $d = Carbon::parse($f);

        return $d->day.' '.self::MESES[$d->month - 1].($d->year !== now()->year ? ' '.$d->year : '');
    }

    /** Todo lo que muestra el panel Admin › Calificaciones de una sede. */
    public function resumenSede(int $sedeId, ?CarbonInterface $ahora = null): array
    {
        $ahora ??= now();
        $hoy = $ahora->copy()->startOfDay();

        // Grupos que ya empezaron, con horario y con malla (los que tienen algo que calificar)
        $cursos = Curso::deSede($sedeId)
            ->whereDate('fecha_inicio', '<=', $hoy)
            ->whereHas('sesiones')
            ->whereHas('programa.modulos')
            ->with([
                'programa.escuela', 'programa.modulos', 'sesiones', 'historialSesiones', 'docentes',
                'matriculas' => fn ($q) => $q->whereIn('estado', ['activo', 'graduado'])->with(['estudiante', 'calificaciones', 'grupos']),
            ])
            ->get()
            ->sortBy(fn (Curso $c) => [$c->programa->nombre, $c->nombre])
            ->values();

        $asistencia = $this->asistenciaPorEstudiante($cursos->pluck('id')->all());

        $grupos = [];
        $estudiantes = [];
        foreach ($cursos as $curso) {
            $modulos = $this->fechasModulos($curso, $ahora);
            if (! $modulos) {
                continue;
            }
            $fin = $curso->fin();
            $terminado = $curso->estado === 'finalizado' || $fin->lte($hoy);

            $suyos = $curso->matriculas
                ->map(fn (Matricula $m) => $this->filaEstudiante($m, $curso, $modulos, $terminado, $asistencia))
                ->sortBy('apellidos')->values();

            // Promedio y pendientes de cada módulo, con los estudiantes del grupo
            foreach ($modulos as $i => &$mod) {
                $finales = $suyos->map(fn ($e) => $e['notas'][$i] === null ? null : ($e['notas'][$i]['r']['nota'] ?? $e['notas'][$i]['h'] ?? $e['notas'][$i]['n']))->filter(fn ($v) => $v !== null);
                $mod['prom'] = $finales->isEmpty() ? null : round($finales->avg(), 1);
                $mod['sin_nota'] = $suyos->contains(fn ($e) => $e['estados'][$i] === 'sin_nota');
            }
            unset($mod);

            $docente = $curso->docente();
            $actual = collect($modulos)->search(fn ($m) => $m['estado'] === 'en_curso');
            $proms = $suyos->pluck('prom')->filter(fn ($v) => $v !== null);

            $grupos[] = [
                'id'            => $curso->id,
                'codigo'        => $curso->codigo,
                'programa'      => $curso->programa->nombre,
                'grupo'         => $curso->nombre,
                'jornada'       => $curso->jornada,
                'sigla'         => mb_strtolower($curso->programa->escuela?->sigla ?? ''),
                'escuela'       => $curso->programa->escuela?->nombre,
                'docente'       => $docente ? $docente->nombres.' '.$docente->apellidos : 'Sin docente asignado',
                'telefono'      => $docente ? preg_replace('/\D/', '', (string) $docente->telefono) : '',
                'horario'       => $this->horario($curso),
                'inicio_txt'    => $this->corta($curso->fecha_inicio, $hoy),
                'fin_txt'       => $this->corta($fin, $hoy),
                'terminado'     => $terminado,
                'modulos'       => $modulos,
                'actual'        => $actual === false ? null : $actual,
                'terminados'    => collect($modulos)->where('estado', 'terminado')->count(),
                'activos'       => $suyos->count(),
                'prom'          => $proms->isEmpty() ? null : round($proms->avg(), 1),
                'por_habilitar' => $suyos->where('situacion', 'habilitar')->count(),
                'reprobados'    => $suyos->where('situacion', 'reprobado')->count(),
                'repiten'       => $suyos->where('situacion', 'repite')->count(),
                'listos'        => $suyos->where('situacion', 'listo')->count(),
                'graduados'     => $suyos->where('situacion', 'graduado')->count(),
                'sin_nota'      => collect($modulos)->where('sin_nota', true)->keys()->values()->all(),
            ];
            array_push($estudiantes, ...$suyos->all());
        }

        $grupos = collect($grupos);
        $estudiantes = collect($estudiantes);
        $proms = $estudiantes->pluck('prom')->filter(fn ($v) => $v !== null);
        $conSinNota = $grupos->filter(fn ($g) => count($g['sin_nota']));

        return [
            'grupos'      => $grupos->values(),
            'estudiantes' => $estudiantes->values(),
            'resumen'     => [
                'prom_sede'     => $proms->isEmpty() ? null : round($proms->avg(), 1),
                'listos'        => $estudiantes->where('situacion', 'listo')->count(),
                'por_habilitar' => $estudiantes->where('situacion', 'habilitar')->count(),
                'reprobados'    => $estudiantes->where('situacion', 'reprobado')->count(),
                'repiten'       => $estudiantes->where('situacion', 'repite')->count(),
                'mod_sin_nota'  => $grupos->sum(fn ($g) => count($g['sin_nota'])),
                'doc_sin_nota'  => $conSinNota->pluck('docente')->unique()->count(),
            ],
            'jornadas'    => $grupos->pluck('jornada')->unique()->sort()->values(),
            'hoy'         => $hoy->toDateString(),
        ];
    }

    /**
     * Una fila por matrícula del grupo. notas[i] = {n, h, cid, r} o null (cid = la nota; r = la repetición que cuenta, con
     * su grupo y su nota; opciones = grupos donde puede repetirlo, si lo perdió); estados[i] = aprobado · habilito ·
     * por_habilitar · reprobado · repite · repitio · sin_nota · no_cursado · en_curso · por_iniciar.
     */
    private function filaEstudiante(Matricula $m, Curso $curso, array $modulos, bool $terminado, array $asistencia): array
    {
        $e = $m->estudiante;
        $porModulo = $m->calificaciones->keyBy('programa_modulo_id');
        // Cuándo estuvo en este grupo (historial de grupos, hasta que se aplazó o retiró): un módulo sin nota que no pasó en
        // esas fechas no lo cursó aquí y no es pendiente de su docente (la regla de NotasRequest y docente/datos.js, ES10)
        $ventanas = $m->ventanasEn($curso) ?: [['desde' => $m->fecha_inicio->toDateString(), 'hasta' => null]];

        $notas = []; $estados = []; $finales = [];
        $aprob = 0; $porHab = 0; $reprob = 0; $repite = 0;
        foreach ($modulos as $mod) {
            $c = $porModulo->get($mod['id']);
            if ($c) {
                $estado = $c->estadoEn($terminado || $mod['estado'] === 'terminado'); // grupo finalizado: todo terminó
                $c->setRelation('matricula', $m);
                $notas[] = ['n' => $c->nota, 'h' => $c->habilitacion, 'cid' => $c->id, 'r' => $c->repeticionDatos(),
                    // Perdido y sin repetición: dónde puede repetirlo (solo si sigue activo)
                    'opciones' => $estado === 'reprobado' && $m->estado === 'activo' ? $this->gruposParaRepetir($c) : null];
                $finales[] = $c->notaFinal();
                $aprob += in_array($estado, ['aprobado', 'habilito', 'repitio'], true) ? 1 : 0;
                $porHab += $estado === 'por_habilitar' ? 1 : 0;
                $reprob += $estado === 'reprobado' ? 1 : 0;
                $repite += $estado === 'repite' ? 1 : 0;
            } else {
                $notas[] = null;
                $estado = ! Matricula::cruzaVentanas($ventanas, $mod['ini'], $mod['fin']) ? 'no_cursado'
                    : ($mod['estado'] !== 'terminado' ? $mod['estado'] : 'sin_nota');
            }
            $estados[] = $estado;
        }
        $total = count($modulos);
        $a = $asistencia[$curso->id][$e->id] ?? ['si' => 0, 'no' => 0];

        return [
            'id'            => $m->id,
            'estudiante_id' => $e->id,
            'grupo_id'      => $curso->id,
            'nombres'       => $e->nombres,
            'apellidos'     => $e->apellidos,
            'tipo_doc'      => $e->tipo_documento,
            'documento'     => $e->numero_documento,
            'telefono'      => preg_replace('/\D/', '', (string) $e->telefono),
            'asistencia'    => AsistenciaService::porcentaje($a['si'], $a['no']),
            'notas'         => $notas,
            'estados'       => $estados,
            'prom'          => $finales ? round(array_sum($finales) / count($finales), 1) : null,
            'aprobados'     => $aprob,
            'total'         => $total,
            'por_habilitar' => $porHab,
            'reprobados'    => $reprob,
            'repiten'       => $repite,
            'situacion'     => match (true) {
                $m->estado === 'graduado'          => 'graduado',
                $reprob > 0                        => 'reprobado',
                $repite > 0                        => 'repite',
                $porHab > 0                        => 'habilitar',
                $terminado && $aprob === $total    => 'listo',
                (bool) $finales                    => 'al_dia',
                default                            => 'sin_notas',
            },
        ];
    }

    /** curso_id => estudiante_id => {si: presente + tarde, no: ausente} (misma regla que Asistencia). */
    private function asistenciaPorEstudiante(array $cursoIds): array
    {
        $out = [];
        Asistencia::whereIn('curso_id', $cursoIds)
            ->selectRaw('curso_id, estudiante_id, estado, count(*) as total')
            ->groupBy('curso_id', 'estudiante_id', 'estado')
            ->get()
            ->each(function ($r) use (&$out) {
                $out[$r->curso_id][$r->estudiante_id] ??= ['si' => 0, 'no' => 0];
                if (in_array($r->estado, ['presente', 'tarde'], true)) {
                    $out[$r->curso_id][$r->estudiante_id]['si'] += (int) $r->total;
                } elseif ($r->estado === 'ausente') {
                    $out[$r->curso_id][$r->estudiante_id]['no'] += (int) $r->total;
                }
            });

        return $out;
    }

    /** "Lun, Mié, Vie · 08:00–12:00", una línea por rango de horas (espera cargadas las sesiones). */
    private function horario(Curso $curso): string
    {
        return $curso->sesiones
            ->groupBy(fn (CursoSesion $s) => $s->inicio().'–'.$s->fin())
            ->map(fn (Collection $ses, string $horas) => $ses->map(fn ($s) => Curso::DIA_CORTO[$s->dia])->implode(', ').' · '.$horas)
            ->implode("\n");
    }

    private function corta(CarbonInterface $f, CarbonInterface $hoy): string
    {
        return $f->day.' '.self::MESES[$f->month - 1].($f->year !== $hoy->year ? ' '.$f->year : '');
    }
}
