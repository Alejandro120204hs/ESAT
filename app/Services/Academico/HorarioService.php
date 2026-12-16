<?php

namespace App\Services\Academico;

use App\Models\Academico\Curso;
use App\Models\Academico\CursoSesion;
use App\Models\Academico\Programa;
use Carbon\CarbonInterface;

/**
 * Reglas del horario de un grupo. Lo usan Grupos y Horarios.
 *
 * Una sesión se maneja como ['dia' => 'Lunes', 'hora_inicio' => '08:00', 'hora_fin' => '12:00'].
 */
class HorarioService
{
    /** Minutos de clase por semana. */
    public function minutosSemanales(iterable $sesiones): int
    {
        $total = 0;
        foreach ($sesiones as $s) {
            $total += CursoSesion::aMinutos($s['hora_fin']) - CursoSesion::aMinutos($s['hora_inicio']);
        }

        return $total;
    }

    /** Semanas de clase entre el inicio y el fin del grupo. */
    public function semanas(CarbonInterface $inicio, CarbonInterface $fin): float
    {
        return max(0, $inicio->diffInDays($fin)) / 7;
    }

    /** Horas que suma el horario durante toda la duración del grupo. */
    public function horasProgramadas(iterable $sesiones, CarbonInterface $inicio, CarbonInterface $fin): float
    {
        return $this->minutosSemanales($sesiones) / 60 * $this->semanas($inicio, $fin);
    }

    /**
     * Horas del grupo con todos los horarios que ha tenido, cada uno en el tiempo en que rigió, hasta $hasta (por
     * defecto, su fin). Espera cargados historialSesiones y programa.
     */
    public function horasDelGrupo(Curso $curso, ?CarbonInterface $hasta = null): float
    {
        $fin = $curso->fin();
        $hasta = $hasta && $hasta->lt($fin) ? $hasta : $fin;
        $horas = 0.0;
        foreach ($curso->historialSesiones as $s) {
            $desde = $s->desde && $s->desde->gt($curso->fecha_inicio) ? $s->desde : $curso->fecha_inicio;
            $tope = $s->hasta && $s->hasta->copy()->addDay()->lt($hasta) ? $s->hasta->copy()->addDay() : $hasta;
            if ($tope->gt($desde)) {
                $horas += $s->minutos() / 60 * $this->semanas($desde, $tope);
            }
        }

        return $horas;
    }

    /**
     * Tope: el horario no puede sumar más horas que las del programa. $previas: horas que ya se dictaron con el horario
     * de antes, cuando el nuevo rige desde $inicio (HALLAZGOS A7). Devuelve el mensaje de error o null si cumple.
     */
    public function excedeTope(Programa $programa, iterable $sesiones, CarbonInterface $inicio, CarbonInterface $fin, float $previas = 0): ?string
    {
        $horas = $previas + $this->horasProgramadas($sesiones, $inicio, $fin);
        if ($horas <= $programa->horas) {
            return null;
        }

        $semanales = $this->minutosSemanales($sesiones) / 60;
        $maxSemana = max(0, $programa->horas - $previas) / max(0.01, $this->semanas($inicio, $fin));

        return sprintf(
            'El horario suma %s horas (%s h por semana durante %s semanas) y la carrera tiene %s horas. Con estas fechas el máximo es %s h por semana.',
            $this->fmt($horas), $this->fmt($semanales), $this->fmt($this->semanas($inicio, $fin)),
            $this->fmt($programa->horas), $this->fmt(floor($maxSemana * 10) / 10)
        );
    }

    /**
     * Las sesiones deben caber en la jornada del grupo (Curso::RANGOS_JORNADA).
     * Devuelve el mensaje del primer día que se sale o null.
     */
    public function fueraDeJornada(string $jornada, iterable $sesiones): ?string
    {
        $rango = Curso::RANGOS_JORNADA[$jornada] ?? null;
        if (! $rango) {
            return null;
        }
        $nombre = mb_strtolower($jornada);

        foreach ($sesiones as $s) {
            if ($rango['dias'] && ! in_array($s['dia'], $rango['dias'], true)) {
                return "El grupo es de jornada {$nombre}: solo puede tener clase el ".mb_strtolower(implode(' y el ', $rango['dias'])).'.';
            }
            if (CursoSesion::aMinutos($s['hora_inicio']) < CursoSesion::aMinutos($rango['desde'])
                || CursoSesion::aMinutos($s['hora_fin']) > CursoSesion::aMinutos($rango['hasta'])) {
                return "El grupo es de jornada {$nombre}: las clases van entre las {$rango['desde']} y las {$rango['hasta']}"
                    ." y el ".mb_strtolower($s['dia'])." quedó de {$s['hora_inicio']} a {$s['hora_fin']}.";
            }
        }

        return null;
    }

    /**
     * Un docente no puede tener dos clases a la misma hora en grupos cuyas
     * fechas se cruzan. Devuelve el mensaje del primer cruce o null.
     */
    public function cruceDocente(int $docenteId, iterable $sesiones, CarbonInterface $inicio, CarbonInterface $fin, ?int $excluirCursoId = null): ?string
    {
        $otros = Curso::with(['sesiones', 'docentes'])
            ->where('estado', '!=', 'finalizado')
            ->when($excluirCursoId, fn ($q) => $q->where('id', '!=', $excluirCursoId))
            ->whereHas('docentes', fn ($q) => $q->where('users.id', $docenteId))
            // Solo grupos cuyas fechas se cruzan con las de este
            ->whereDate('fecha_inicio', '<=', $fin)
            ->whereDate('fecha_fin', '>=', $inicio)
            ->get();

        foreach ($sesiones as $a) {
            $ai = CursoSesion::aMinutos($a['hora_inicio']);
            $af = CursoSesion::aMinutos($a['hora_fin']);
            foreach ($otros as $otro) {
                foreach ($otro->sesiones as $b) {
                    if ($b->dia === $a['dia'] && $ai < CursoSesion::aMinutos($b->hora_fin) && CursoSesion::aMinutos($b->hora_inicio) < $af) {
                        $nombre = $otro->docentes->first()?->name ?? 'El docente';

                        return "{$nombre} ya tiene clase el ".mb_strtolower($a['dia'])." de {$b->inicio()} a {$b->fin()} con el {$otro->nombre} ({$otro->codigo}).";
                    }
                }
            }
        }

        return null;
    }

    /**
     * Aviso de un horario que no alcanza las horas de la carrera en las fechas del grupo (pedido por el usuario el
     * 16-12-2026). No bloquea: lo muestran Horarios al guardar, la ficha del grupo y el Inicio de la administración. Cuenta
     * como corto si falta al menos una semana de clase de ese horario (menos que eso es redondeo del tope). Si ni con la
     * jornada completa se alcanza, lo dice: entonces lo que hay que revisar son las horas o la duración de la carrera.
     * Espera cargados programa, sesiones e historialSesiones. Null si alcanza o si el grupo no tiene horario.
     */
    public function horarioCorto(Curso $curso): ?string
    {
        $faltan = $this->horasQueFaltan($curso);
        if ($faltan === null) {
            return null;
        }
        $porSemana = $this->porSemana($curso);
        $carrera = (float) $curso->programa->horas;
        $horas = $carrera - $faltan;

        $semanas = $this->semanas($curso->fecha_inicio, $curso->fin());
        $necesita = $carrera / max(0.01, $semanas);
        $texto = sprintf(
            'El horario suma ≈ %s h y la carrera tiene %s h: faltan ≈ %s h. Para cubrirlas harían falta ≈ %s h de clase por semana (hoy son %s h).',
            $this->fmt(round($horas)), $this->fmt($carrera), $this->fmt(round($faltan)), $this->fmt(ceil($necesita * 10) / 10), $this->fmt($porSemana)
        );
        $max = $this->maximoSemanal($curso->jornada);
        if ($max !== null && $necesita > $max) {
            $texto .= sprintf(' En jornada %s caben como máximo %s h por semana: revisa con el Admin las horas o la duración de la carrera.',
                mb_strtolower($curso->jornada), $this->fmt($max));
        }

        return $texto;
    }

    /** Horas que le faltan al horario del grupo para las de la carrera (null si alcanza o no tiene horario; ver horarioCorto). */
    public function horasQueFaltan(Curso $curso): ?float
    {
        $porSemana = $this->porSemana($curso);
        $faltan = (float) $curso->programa->horas - $this->horasDelGrupo($curso);

        return $porSemana && $faltan >= $porSemana ? $faltan : null;
    }

    private function porSemana(Curso $curso): float
    {
        return $this->minutosSemanales($curso->sesiones->map(fn ($s) => ['hora_inicio' => $s->inicio(), 'hora_fin' => $s->fin()])) / 60;
    }

    /** Horas por semana que caben en una jornada (todas sus horas, todos sus días). */
    public function maximoSemanal(string $jornada): ?float
    {
        $r = Curso::RANGOS_JORNADA[$jornada] ?? null;
        if (! $r) {
            return null;
        }
        $horasDia = (CursoSesion::aMinutos($r['hasta']) - CursoSesion::aMinutos($r['desde'])) / 60;

        return $horasDia * count($r['dias'] ?? CursoSesion::DIAS);
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, ',', '.'), '0'), ',');
    }
}
