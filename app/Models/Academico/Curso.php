<?php

namespace App\Models\Academico;

use App\Models\Finanzas\Matricula;
use App\Models\Institucional\Sede;
use App\Models\User;
use App\Support\Festivos;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use App\Enums\RolUsuario;

/**
 * Un grupo de un programa en una sede (panel Admin › Grupos).
 * "nombre" es el nombre del grupo: Grupo A, Grupo B...
 * La modalidad y el cupo son los del programa (programa->modalidad / programa->cupo_grupo).
 * fecha_fin no se escribe: siempre es fecha_inicio + duración del programa (ver finPara()). Un grupo finalizado
 * conserva la suya aunque después cambie la duración del programa (ver fin()).
 */
class Curso extends Model
{
    public const ESTADOS = [
        'planificacion' => 'En planificación',
        'activo'        => 'Activo',
        'finalizado'    => 'Finalizado',
    ];

    public const JORNADAS = ['Mañana', 'Tarde', 'Noche', 'Fines de semana'];

    /**
     * Horas y días que admite cada jornada: el horario de un grupo no puede salirse
     * de la jornada que se le eligió en Grupos. 'dias' null = cualquier día.
     */
    public const RANGOS_JORNADA = [
        'Mañana'          => ['desde' => '06:00', 'hasta' => '12:00', 'dias' => null],
        'Tarde'           => ['desde' => '12:00', 'hasta' => '18:00', 'dias' => null],
        'Noche'           => ['desde' => '18:00', 'hasta' => '24:00', 'dias' => null],
        'Fines de semana' => ['desde' => '06:00', 'hasta' => '24:00', 'dias' => ['Sábado']],
    ];

    protected $fillable = [
        'programa_id',
        'periodo_academico_id',
        'sede_id',
        'codigo',
        'nombre',
        'jornada',
        'fecha_inicio',
        'fecha_fin',
        'estado',
    ];

    protected function casts(): array
    {
        return [
            'fecha_inicio' => 'date',
            'fecha_fin'    => 'date',
        ];
    }

    public function programa(): BelongsTo
    {
        return $this->belongsTo(Programa::class);
    }

    public function periodoAcademico(): BelongsTo
    {
        return $this->belongsTo(PeriodoAcademico::class);
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class);
    }

    /** En la práctica un grupo tiene un solo docente (ver docente()). Para cambiarlo, asignarDocente(). */
    public function docentes(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'curso_docente', 'curso_id', 'docente_id')->withTimestamps();
    }

    /** Quién dictó el grupo y cuándo (curso_docente_periodos). */
    public function periodosDocentes(): HasMany
    {
        return $this->hasMany(CursoDocentePeriodo::class);
    }

    /**
     * Pone (o quita, con null) el docente del grupo y deja el paso en curso_docente_periodos (01-12-2026): el de antes
     * queda a cargo hasta hoy (sin incluir) y el nuevo desde hoy, o desde el inicio si el grupo no ha empezado. Si el de
     * antes no alcanzó a dictar (el grupo no había empezado), no le queda nada que consultar.
     */
    public function asignarDocente(?int $docenteId): void
    {
        // Con la fila del docente bloqueada (M13): desactivarlo bloquea la misma fila y revisa sus grupos, así que no queda un
        // docente inactivo con un grupo vigente aunque las dos cosas pasen a la vez (auditoría general)
        if ($docenteId) {
            $docente = User::whereKey($docenteId)->lockForUpdate()->with('docentePerfil')->first();
            if (! $docente || $docente->role !== RolUsuario::Docente || $docente->docentePerfil?->estado !== 'activo') {
                throw ValidationException::withMessages(['docente_id' => 'Ese docente ya no está activo: elige otro.']);
            }
        }
        $hoy = today();
        $inicio = $this->fecha_inicio->copy()->startOfDay();
        $actual = $this->docentes()->pluck('users.id')->first();
        if ($actual === $docenteId) {
            return;
        }
        if ($actual) {
            $abierto = CursoDocentePeriodo::where('curso_id', $this->id)->where('docente_id', $actual)->whereNull('hasta')->latest('id')->first();
            $desde = $abierto?->desde ?? $inicio;
            if ($hoy->gt($desde)) {
                $abierto
                    ? $abierto->update(['hasta' => $hoy->toDateString()])
                    : CursoDocentePeriodo::create(['curso_id' => $this->id, 'docente_id' => $actual, 'desde' => $desde->toDateString(), 'hasta' => $hoy->toDateString()]);
            } else {
                $abierto?->delete();
            }
        }
        $this->docentes()->sync($docenteId ? [$docenteId] : []);
        if ($docenteId) {
            CursoDocentePeriodo::create(['curso_id' => $this->id, 'docente_id' => $docenteId, 'desde' => $hoy->max($inicio)->toDateString()]);
        }
        $this->unsetRelation('docentes');
    }

    public function estudiantes(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'curso_estudiante', 'curso_id', 'estudiante_id')->withTimestamps();
    }

    /**
     * Solo los que ocupan cupo: inscritos en el grupo cuya matrícula EN ESTE GRUPO está activa
     * (aplazados, retirados y graduados liberan el cupo; una matrícula vieja del mismo
     * programa en otro grupo no cuenta). Sirve para $curso->estudiantesActivos y withCount.
     */
    public function estudiantesActivos(): BelongsToMany
    {
        return $this->estudiantes()->whereExists(fn ($q) => $q->selectRaw('1')
            ->from('matriculas')
            ->whereColumn('matriculas.curso_id', 'curso_estudiante.curso_id')
            ->whereColumn('matriculas.estudiante_id', 'curso_estudiante.estudiante_id')
            ->where('matriculas.estado', 'activo'));
    }

    public const DIA_CORTO = ['Lunes' => 'Lun', 'Martes' => 'Mar', 'Miércoles' => 'Mié', 'Jueves' => 'Jue', 'Viernes' => 'Vie', 'Sábado' => 'Sáb'];

    /** "Lun · Mié · Vie  08:00 – 12:00", una línea por cada rango de horas distinto (espera cargadas las sesiones). */
    public function horarioTexto(): array
    {
        return $this->sesiones
            ->groupBy(fn ($s) => $s->inicio().'–'.$s->fin())
            ->map(fn ($ses) => $ses->map(fn ($s) => self::DIA_CORTO[$s->dia])->implode(' · ').'  '.$ses->first()->inicio().' – '.$ses->first()->fin())
            ->values()
            ->all();
    }

    public function matriculas(): HasMany
    {
        return $this->hasMany(Matricula::class);
    }

    /** Matrículas que pasaron por el grupo según su historial (también las que ya se cambiaron a otro; 27-11-2026). */
    public function matriculasDelHistorial(): BelongsToMany
    {
        return $this->belongsToMany(Matricula::class, 'matricula_grupos', 'curso_id', 'matricula_id');
    }

    /**
     * Todas las matrículas que estuvieron en el grupo: las que están hoy y las que pasaron por él (sin repetir). Cada una
     * con Matricula::ventanasEn($this) dice en qué fechas contaba. Carga matriculas y matriculasDelHistorial antes de usarla.
     */
    public function matriculasEnGrupo(): Collection
    {
        return $this->matriculas->concat($this->matriculasDelHistorial)->unique('id')->values();
    }

    /** Se puede matricular (o pasar) a alguien: no ha terminado y le quedan cupos. */
    public function recibeEstudiantes(): bool
    {
        return ! $this->cerrado() && $this->cuposLibres() > 0;
    }

    /**
     * Ya no recibe estudiantes: está finalizado o sus clases ya terminaron por fecha (el estado lo cambia la secretaría a
     * mano, así que un grupo vencido puede seguir "activo"). Es la regla de matricular, cambiar de grupo o de programa y
     * reintegrar.
     */
    public function cerrado(): bool
    {
        return $this->estado === 'finalizado' || ($this->fecha_inicio && $this->fin()->lte(today()));
    }

    /** Por qué no recibe estudiantes, para los mensajes ("ya finalizó" / "ya terminó sus clases el …"). */
    public function motivoCerrado(): ?string
    {
        if ($this->estado === 'finalizado') {
            return "El {$this->nombre} ({$this->codigo}) ya finalizó.";
        }

        return $this->cerrado() ? "El {$this->nombre} ({$this->codigo}) ya terminó sus clases el {$this->fin()->format('d/m/Y')}." : null;
    }

    /** Cupos que quedan: el cupo es siempre el del programa. */
    public function cuposLibres(): int
    {
        return max(0, $this->programa->cupo_grupo - $this->estudiantesActivos()->count());
    }

    /** Horario semanal vigente: una sesión por día de clase (el de antes de un cambio queda en historialSesiones). */
    public function sesiones(): HasMany
    {
        return $this->hasMany(CursoSesion::class)->whereNull('hasta')->orderByRaw(CursoSesion::ORDEN_DIAS)->orderBy('hora_inicio');
    }

    /**
     * Todos los horarios que ha tenido el grupo, con desde/hasta (HALLAZGOS A7). Lo que calcula fechas de clase
     * (asistencia, módulos, panel del docente) usa este, con sesionEn(): lo ya dictado no cambia si cambia el horario.
     */
    public function historialSesiones(): HasMany
    {
        return $this->hasMany(CursoSesion::class)->orderByRaw(CursoSesion::ORDEN_DIAS)->orderBy('hora_inicio');
    }

    /** Hasta dónde llegó cada módulo antes del último cambio que movió las clases (CalificacionService::fechasModulos). */
    public function cortesModulos(): HasMany
    {
        return $this->hasMany(CursoModuloCorte::class);
    }

    /**
     * ¿Un cambio de horario debe conservar el de antes? Solo si el grupo ya empezó y tiene algo registrado (asistencia o
     * notas): si no, cambiarlo es corregirlo y se reemplaza completo.
     */
    public function conservaHorarioAnterior(): bool
    {
        return $this->fecha_inicio && $this->fecha_inicio->lte(today())
            && (Asistencia::where('curso_id', $this->id)->exists() || Calificacion::where('curso_id', $this->id)->exists());
    }

    /** La sesión que regía ese día según el horario (null si ese día no tenía clase en el horario). */
    public function sesionEn(CarbonInterface $d): ?CursoSesion
    {
        $dia = CursoSesion::DIAS[$d->dayOfWeekIso - 1] ?? null;

        return $this->historialSesiones->first(fn (CursoSesion $s) => $s->dia === $dia && $s->rigeEn($d));
    }

    /**
     * La clase de ese día (null si no hubo): un día del horario, salvo que el docente marcara "No hubo clase" o que sea
     * festivo en Colombia sin asistencia tomada (si tomó asistencia en un festivo, sí hubo clase). Es la regla de todo lo
     * que cuenta clases: asistencia, pendientes del docente, fechas de los módulos y el panel del estudiante (27-11-2026).
     */
    public function claseEn(CarbonInterface $d): ?CursoSesion
    {
        $s = $this->sesionEn($d);
        if (! $s) {
            return null;
        }
        $f = $d->toDateString();
        if (isset($this->sinClase()[$f])) {
            return null;
        }

        return Festivos::es($f) && ! isset($this->diasConAsistencia()[$f]) ? null : $s;
    }

    /** Días marcados "No hubo clase": [fecha => motivo]. */
    public function sinClase(): array
    {
        return $this->memoSinClase ??= ClaseSuspendida::where('curso_id', $this->id)->pluck('motivo', 'fecha')
            ->mapWithKeys(fn ($m, $f) => [substr((string) $f, 0, 10) => $m])->all();
    }

    /** Días con asistencia tomada: [fecha => true]. */
    public function diasConAsistencia(): array
    {
        return $this->memoConAsistencia ??= Asistencia::where('curso_id', $this->id)->distinct()->pluck('fecha')
            ->mapWithKeys(fn ($f) => [substr((string) ($f instanceof CarbonInterface ? $f->toDateString() : $f), 0, 10) => true])->all();
    }

    /** Vuelve a leer los días sin clase y con asistencia (después de guardar). */
    public function olvidarDias(): void
    {
        $this->memoSinClase = null;
        $this->memoConAsistencia = null;
    }

    private ?array $memoSinClase = null;
    private ?array $memoConAsistencia = null;

    /**
     * Por qué no se puede finalizar todavía (null si se puede): antes de su fin, solo si no le quedan estudiantes con
     * matrícula vigente (un grupo que se cierra porque no arrancó). HALLAZGOS A8.
     */
    public function impedimentoParaFinalizar(): ?string
    {
        if (! $this->fecha_inicio || $this->fin()->lte(today())) {
            return null;
        }
        $n = $this->matriculas()->whereIn('estado', Matricula::VIGENTES)->count();
        if ($n) {
            return "El {$this->nombre} ({$this->codigo}) termina el {$this->fin()->format('d/m/Y')} y tiene {$n} "
                .($n === 1 ? 'estudiante con matrícula vigente' : 'estudiantes con matrícula vigente').': se finaliza desde ese día.';
        }
        // Quien repite aquí un módulo y todavía no tiene la nota: con el grupo cerrado nadie se la podría poner y no se gradúa
        // (auditoría general, AG12)
        $r = Repeticion::vigentesEn([$this->id])->whereNull('nota')->count();

        return $r ? "En el {$this->nombre} ({$this->codigo}) ".($r === 1 ? 'un estudiante repite un módulo' : "{$r} estudiantes repiten un módulo")
            .' y todavía no tiene la nota: quita la repetición en Calificaciones (si el módulo no ha empezado) o espera a que termine.' : null;
    }

    /**
     * Por qué el grupo ya no puede pasar a otra carrera (null si puede): con estudiantes, o con historia en la carrera de ahora
     * (ya dictó clases, alguien pasó por él, o tiene asistencia, notas, repeticiones o contenido del Aula). Antes solo miraba los
     * inscritos de hoy: si todos se cambiaban de grupo, pasaba a otra carrera con la asistencia y las notas de la anterior, y el
     * docente terminaba poniendo notas de otra carrera (auditoría general, AG10).
     */
    public function impedimentoParaCambiarCarrera(): ?string
    {
        if ($this->estudiantes()->exists()) {
            return 'El grupo ya tiene estudiantes inscritos en su carrera: no se puede pasar a otra carrera.';
        }
        $historia = ($this->estado !== 'planificacion' && $this->fecha_inicio?->lte(today()))
            || MatriculaGrupo::where('curso_id', $this->id)->exists()
            || $this->asistencias()->exists()
            || Calificacion::where('curso_id', $this->id)->exists()
            || Repeticion::where('curso_id', $this->id)->exists()
            || $this->evaluaciones()->exists()
            || $this->actividades()->exists()
            || Material::where('curso_id', $this->id)->exists();

        return $historia ? 'El grupo ya tiene historia en su carrera (clases, estudiantes que pasaron por él, asistencia, notas o Aula): '
            .'no se puede pasar a otra carrera. Abre un grupo nuevo para la otra.' : null;
    }

    public function actividades(): HasMany
    {
        return $this->hasMany(Actividad::class);
    }

    public function evaluaciones(): HasMany
    {
        return $this->hasMany(Evaluacion::class);
    }

    public function asistencias(): HasMany
    {
        return $this->hasMany(Asistencia::class);
    }

    /** El grupo termina cuando se cumple la duración del programa. */
    public static function finPara(CarbonInterface $inicio, Programa $programa): CarbonInterface
    {
        return $inicio->copy()->addMonthsNoOverflow($programa->duracion_meses);
    }

    /** Fin del grupo: el guardado si ya finalizó (su historial no cambia), si no inicio + duración del programa. */
    public function fin(): CarbonInterface
    {
        return $this->estado === 'finalizado' && $this->fecha_fin
            ? $this->fecha_fin->copy()
            : static::finPara($this->fecha_inicio, $this->programa);
    }

    public function docente(): ?User
    {
        return $this->docentes->first();
    }

    public function scopeDeSede(Builder $query, int $sedeId): Builder
    {
        return $query->where('sede_id', $sedeId);
    }
}
