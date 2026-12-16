<?php

namespace App\Models\Academico;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hasta dónde llegó un módulo en un grupo, guardado antes de un cambio que mueve las clases (DC1, 01-12-2026):
 * fin = último día de un módulo terminado; visto_hasta = el módulo en curso no termina antes de ese día; inicio = el día
 * desde el que la administración fijó que empieza el módulo (16-12-2026, CalificacionService::fijarInicioModulo).
 * Lo escribe CalificacionService::congelarModulos y lo lee fechasModulos.
 */
class CursoModuloCorte extends Model
{
    protected $table = 'curso_modulo_cortes';

    protected $fillable = ['curso_id', 'programa_modulo_id', 'inicio', 'fin', 'visto_hasta'];

    protected function casts(): array
    {
        return ['inicio' => 'date', 'fin' => 'date', 'visto_hasta' => 'date'];
    }

    public function curso(): BelongsTo
    {
        return $this->belongsTo(Curso::class);
    }

    public function modulo(): BelongsTo
    {
        return $this->belongsTo(ProgramaModulo::class, 'programa_modulo_id');
    }
}
