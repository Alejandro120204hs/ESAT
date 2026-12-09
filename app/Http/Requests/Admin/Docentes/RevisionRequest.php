<?php

namespace App\Http\Requests\Admin\Docentes;

use App\Http\Requests\Admin\Estudiantes\RevisionRequest as RevisionEstudiante;

/** Aprobar o rechazar un documento que subió el docente: las mismas reglas que los del estudiante (02-12-2026). */
class RevisionRequest extends RevisionEstudiante
{
}
