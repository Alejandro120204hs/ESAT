<?php

namespace App\Models\Academico;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Otra oportunidad del Aula virtual para un estudiante (01-12-2026): otro intento de una evaluación o la corrección de
 * una actividad ya calificada, con motivo y nueva fecha límite (`hasta`). Guarda lo que tenía antes: aciertos y nota de la
 * evaluación (cuenta la mejor de sus intentos) o la calificación y el comentario de la actividad (la nueva la reemplaza).
 */
class Oportunidad extends Model
{
    protected $table = 'oportunidades';

    protected $fillable = [
        'evaluacion_id', 'actividad_id', 'estudiante_id', 'motivo', 'hasta',
        'aciertos', 'nota', 'respondida_en', 'comentario', 'otorgado_por',
    ];

    protected function casts(): array
    {
        return ['hasta' => 'datetime', 'respondida_en' => 'datetime', 'nota' => 'float'];
    }

    public function evaluacion(): BelongsTo
    {
        return $this->belongsTo(Evaluacion::class);
    }

    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class);
    }

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estudiante_id');
    }

    public function otorgadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'otorgado_por');
    }

    /** Lo que leen las pantallas: {motivo, hasta, nota, aciertos, fecha, comentario}. */
    public function datos(): array
    {
        return [
            'motivo'     => $this->motivo,
            'hasta'      => $this->hasta->format('Y-m-d H:i'),
            'nota'       => $this->nota,
            'aciertos'   => $this->aciertos,
            'fecha'      => $this->respondida_en?->format('Y-m-d H:i'),
            'comentario' => $this->comentario,
            'dada'       => $this->created_at?->format('Y-m-d H:i'),
        ];
    }
}
