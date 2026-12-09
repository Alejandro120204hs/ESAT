<?php

namespace App\Models\Academico;

use App\Models\Finanzas\Matricula;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Nota de un módulo de la malla en una matrícula. La pone el docente; el Admin solo la consulta.
 * Escala de 1.0 a 5.0, aprueba con 3.0. Quien pierde un módulo tiene una sola habilitación:
 * si la aprueba, el módulo queda aprobado; si la pierde, repite el módulo en otro grupo (Repeticion, 01-12-2026).
 */
class Calificacion extends Model
{
    public const MINIMA = 1.0;
    public const MAXIMA = 5.0;
    public const APRUEBA = 3.0;

    protected $table = 'calificaciones';

    /** El estado depende de la repetición: viene siempre con la nota (y su grupo, para mostrarlo). */
    protected $with = ['repeticion.curso:id,nombre,codigo'];

    protected $fillable = [
        'matricula_id',
        'programa_modulo_id',
        'curso_id',
        'nota',
        'nota_docente',
        'nota_aula',
        'peso_aula',
        'fecha_nota',
        'habilitacion',
        'fecha_habilitacion',
        'registrado_por',
    ];

    protected function casts(): array
    {
        return [
            'nota'               => 'float',
            'nota_docente'       => 'float',
            'nota_aula'          => 'float',
            'habilitacion'       => 'float',
            'fecha_nota'         => 'date',
            'fecha_habilitacion' => 'date',
        ];
    }

    public function matricula(): BelongsTo
    {
        return $this->belongsTo(Matricula::class);
    }

    public function modulo(): BelongsTo
    {
        return $this->belongsTo(ProgramaModulo::class, 'programa_modulo_id');
    }

    public function curso(): BelongsTo
    {
        return $this->belongsTo(Curso::class);
    }

    /** El docente que la registró. */
    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    /** Los intentos de repetir el módulo (perdió la habilitación), del primero al último. */
    public function repeticiones(): HasMany
    {
        return $this->hasMany(Repeticion::class)->orderBy('id');
    }

    /** La repetición que cuenta: la última. Se carga siempre con la nota ($with): de ella sale el estado. */
    public function repeticion(): HasOne
    {
        return $this->hasOne(Repeticion::class)->latestOfMany();
    }

    /** La que cuenta: la de la repetición si ya la calificaron, si no la de la habilitación, si no la nota. */
    public function notaFinal(): float
    {
        return $this->repeticion?->nota ?? $this->habilitacion ?? $this->nota;
    }

    /**
     * aprobado · habilito (aprobó en habilitación) · por_habilitar · reprobado (perdió la habilitación, o la repetición, y
     * no tiene otra asignada) · repite (lo está repitiendo en otro grupo) · repitio (aprobó al repetirlo).
     */
    public function estado(): string
    {
        $r = $this->repeticion;

        return match (true) {
            $this->nota >= self::APRUEBA         => 'aprobado',
            $this->habilitacion === null         => 'por_habilitar',
            $this->habilitacion >= self::APRUEBA => 'habilito',
            ! $r                                 => 'reprobado',
            $r->nota === null                    => 'repite',
            $r->nota >= self::APRUEBA            => 'repitio',
            default                              => 'reprobado',
        };
    }

    /**
     * El estado que se muestra (02-12-2026, decidido con el usuario): mientras el módulo no termina, la nota es **parcial**
     * (todavía cambia con el Aula y con lo que corrija el docente): no cuenta como aprobada ni como perdida. Antes de que
     * termine no puede haber habilitación ni repetición, así que solo aplica a la nota.
     */
    public function estadoEn(bool $moduloTerminado): string
    {
        return ! $moduloTerminado && $this->habilitacion === null && ! $this->repeticion ? 'parcial' : $this->estado();
    }

    public function aprobada(): bool
    {
        return in_array($this->estado(), ['aprobado', 'habilito', 'repitio'], true);
    }

    /** Lo que leen las pantallas de la repetición que cuenta: {id, grupo_id, grupo, nota, fecha} o null. */
    public function repeticionDatos(): ?array
    {
        $r = $this->repeticion;

        return $r ? [
            'id'       => $r->id,
            'grupo_id' => $r->curso_id,
            'grupo'    => $r->curso?->nombre,
            'codigo'   => $r->curso?->codigo,
            'nota'     => $r->nota,
            'fecha'    => $r->fecha_nota?->toDateString(),
        ] : null;
    }
}
