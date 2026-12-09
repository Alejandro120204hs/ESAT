<?php

namespace App\Models\Academico;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un intento de repetir un módulo perdido (perdió también la habilitación) en otro grupo de la misma carrera
 * (01-12-2026). Una sola nota, sin habilitación; si la pierde se le asigna otra. La última de su calificación es la que cuenta.
 */
class Repeticion extends Model
{
    protected $table = 'repeticiones';

    protected $fillable = ['calificacion_id', 'curso_id', 'nota', 'fecha_nota', 'registrado_por', 'asignado_por'];

    protected function casts(): array
    {
        return ['nota' => 'float', 'fecha_nota' => 'date'];
    }

    /**
     * Las repeticiones vigentes en esos grupos (la que cuenta de su nota, con la matrícula activa y la cuenta activa): quien
     * repite allí un módulo recibe los comunicados de ese grupo y cuenta en "quién lo leyó" (02-12-2026).
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function vigentesEn(iterable $cursoIds): \Illuminate\Support\Collection
    {
        return static::whereIn('curso_id', collect($cursoIds)->all())
            ->whereHas('calificacion.matricula', fn ($m) => $m->where('estado', 'activo')->whereHas('estudiante', fn ($e) => $e->where('activo', true)))
            ->with('calificacion.matricula.estudiante.contactoEmergencia')->get()
            ->filter(fn (self $r) => $r->calificacion->repeticion?->id === $r->id)->values();
    }

    public function calificacion(): BelongsTo
    {
        return $this->belongsTo(Calificacion::class);
    }

    /** El grupo donde lo repite. */
    public function curso(): BelongsTo
    {
        return $this->belongsTo(Curso::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function asignadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_por');
    }
}
