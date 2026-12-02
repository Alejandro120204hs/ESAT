<?php

namespace Tests\Feature\Admin;

use App\Models\Academico\Curso;
use App\Models\Academico\DocentePerfil;
use App\Models\Academico\Escuela;
use App\Models\Academico\Programa;
use App\Models\Institucional\Sede;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Datos mínimos del panel Admin para las pruebas: sede con su admin, escuela,
 * programas ofertados, docentes y grupos. Llamar prepararSede() en setUp().
 */
trait DatosAcademicos
{
    /** Nombre del módulo de relleno de las carreras de prueba (ver programa()). */
    private const RELLENO = 'Módulo de relleno';

    protected Sede $sede;
    protected User $admin;
    protected Escuela $escuela;
    private int $consecutivo = 0;

    /**
     * Corre $accion (matricular) el día en que empieza $grupo si el grupo ya empezó, y vuelve a la fecha de la prueba:
     * nadie se matricula en un grupo en curso (MatriculaService::noAlcanza), así que se matricula cuando de verdad se podía.
     */
    protected function alIniciar(Curso $grupo, callable $accion): mixed
    {
        if (! $grupo->fecha_inicio || $grupo->fecha_inicio->gte(today())) {
            return $accion();
        }
        $ahora = now()->copy();
        Carbon::setTestNow($grupo->fecha_inicio->copy()->setTime(8, 0));
        try {
            return $accion();
        } finally {
            Carbon::setTestNow($ahora);
        }
    }

    protected function prepararSede(): void
    {
        $this->sede    = $this->otraSede('Sede de prueba', 'Sasaima');
        $this->admin   = User::factory()->create(['role' => 'admin', 'sede_id' => $this->sede->id]);
        $this->escuela = Escuela::create(['nombre' => 'Administrativa', 'sigla' => 'ADM']);
    }

    protected function otraSede(string $nombre = 'Otra sede', string $ciudad = 'La Dorada'): Sede
    {
        return Sede::create(['nombre' => $nombre, 'departamento' => 'Cundinamarca', 'ciudad' => $ciudad, 'direccion' => 'Calle 1 # 2-3']);
    }

    protected function programa(array $jornadas = ['Mañana', 'Tarde'], int $horas = 1600, int $meses = 12, int $cupo = 25): Programa
    {
        $n = ++$this->consecutivo;
        $programa = Programa::create([
            'escuela_id'        => $this->escuela->id,
            'codigo'            => sprintf('ESA-ADM-%03d', $n),
            'nombre'            => "Programa de prueba {$n}",
            'nivel'             => 'Técnico Laboral',
            'modalidad'         => 'Presencial',
            'horas'             => $horas,
            'jornadas'          => $jornadas,
            'cupo_grupo'        => $cupo,
            'precio_total'      => 3000000,
            'matricula'         => 200000,
            'duracion_meses'    => $meses,
            'tipo_periodo'      => 'semestre',
            'duracion_periodos' => Programa::calcularPeriodos($meses, 'semestre'),
            'estado'            => 'activo',
        ]);
        $programa->sedes()->attach($this->sede->id);
        // Sin malla no se abren grupos ni se matricula (auditoría 02-12-2026): un módulo de relleno con todas las horas, que
        // se quita solo en cuanto la prueba le pone su propia malla
        \App\Models\Academico\ProgramaModulo::creating(function ($m) {
            if ($m->nombre !== self::RELLENO) {
                \App\Models\Academico\ProgramaModulo::where('programa_id', $m->programa_id)->where('nombre', self::RELLENO)->delete();
            }
        });
        $programa->modulos()->create(['nombre' => self::RELLENO, 'horas' => $horas, 'orden' => 1]);
        $programa->unsetRelation('modulos');

        return $programa;
    }

    /** Quita la malla de relleno, para las pruebas que no dependen de los módulos (sin horario, sin malla). */
    protected function sinMalla(Programa $programa): void
    {
        $programa->modulos()->delete();
        $programa->unsetRelation('modulos');
    }

    protected function docente(string $estado = 'activo', ?Sede $sede = null): User
    {
        $docente = User::factory()->create(['role' => 'docente', 'sede_id' => ($sede ?? $this->sede)->id]);
        DocentePerfil::create(['user_id' => $docente->id, 'escuela_id' => $this->escuela->id, 'vinculacion' => 'hora_catedra', 'estado' => $estado]);

        return $docente;
    }

    protected function grupo(
        Programa $programa,
        string $jornada,
        ?User $docente = null,
        string $estado = 'activo',
        string $inicio = '2026-02-02',
        array $sesiones = [],
        ?Sede $sede = null,
    ): Curso {
        $n     = ++$this->consecutivo;
        $fecha = Carbon::parse($inicio);
        $grupo = Curso::create([
            'programa_id'  => $programa->id,
            'sede_id'      => ($sede ?? $this->sede)->id,
            'codigo'       => "CUR-ADM-{$n}-A",
            'nombre'       => "Grupo {$n}",
            'jornada'      => $jornada,
            'fecha_inicio' => $fecha,
            'fecha_fin'    => Curso::finPara($fecha, $programa),
            'estado'       => $estado,
        ]);
        if ($docente) {
            $grupo->docentes()->attach($docente->id);
        }
        if ($sesiones) {
            $grupo->sesiones()->createMany($sesiones);
        }

        return $grupo;
    }

    protected function sesion(string $dia, string $inicio, string $fin): array
    {
        return ['dia' => $dia, 'hora_inicio' => $inicio, 'hora_fin' => $fin];
    }
}
