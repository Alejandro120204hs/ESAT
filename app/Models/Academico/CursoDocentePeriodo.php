<?php

namespace App\Models\Academico;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un paso de un docente por un grupo: desde (incluido) hasta (sin incluir; null = sigue a cargo). Lo escribe
 * Curso::asignarDocente; el panel Docente lo usa para mostrar como solo consulta los grupos que ya no tiene (01-12-2026).
 */
class CursoDocentePeriodo extends Model
{
    protected $table = 'curso_docente_periodos';

    protected $fillable = ['curso_id', 'docente_id', 'desde', 'hasta'];

    protected function casts(): array
    {
        return ['desde' => 'date', 'hasta' => 'date'];
    }

    public function curso(): BelongsTo
    {
        return $this->belongsTo(Curso::class);
    }

    public function docente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'docente_id');
    }
}
