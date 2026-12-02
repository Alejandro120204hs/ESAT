<?php

namespace App\Http\Requests\Admin\Calificaciones;

use App\Models\Academico\Calificacion;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Asignar la repetición de un módulo perdido (01-12-2026): solo a una nota de un estudiante de la sede en la que se trabaja.
 * Que esté perdido, que la matrícula esté activa y que el grupo sirva lo revisa CalificacionService::asignarRepeticion con
 * la matrícula bloqueada.
 */
class RepeticionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $c = $this->route('calificacion');
        $c = $c instanceof Calificacion ? $c : Calificacion::find($c);

        return $c && (int) $c->matricula?->sede_id === (int) $this->user()->sedeTrabajoId();
    }

    public function rules(): array
    {
        return ['curso_id' => ['required', 'integer']];
    }

    public function messages(): array
    {
        return ['curso_id.required' => 'Elige el grupo donde va a repetir el módulo.', 'curso_id.integer' => 'Elige el grupo donde va a repetir el módulo.'];
    }
}
