<?php

namespace App\Models\Academico;

use App\Models\Institucional\Sede;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Inscripción en línea (03-12-2026): carrera, sede y jornada que pidió el aspirante desde el sitio público. Pendiente hasta
 * que la administración de la sede lo matricula (matriculada) o la descarta con motivo (descartada).
 */
class Inscripcion extends Model
{
    protected $table = 'inscripciones';

    protected $fillable = ['estudiante_id', 'programa_id', 'sede_id', 'jornada', 'estado', 'motivo', 'atendido_por', 'atendido_en'];

    protected function casts(): array
    {
        return ['atendido_en' => 'datetime'];
    }

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estudiante_id');
    }

    public function programa(): BelongsTo
    {
        return $this->belongsTo(Programa::class);
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class);
    }

    /** Lo que leen las pantallas de la administración y del estudiante. */
    public function datos(): array
    {
        return [
            'id'       => $this->id,
            'programa' => $this->programa?->nombre,
            'programa_id' => $this->programa_id,
            'sede'     => $this->sede?->nombre,
            'jornada'  => $this->jornada,
            'estado'   => $this->estado,
            'motivo'   => $this->motivo,
            'fecha'    => $this->created_at?->format('Y-m-d H:i'),
        ];
    }
}
