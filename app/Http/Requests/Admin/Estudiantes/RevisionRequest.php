<?php

namespace App\Http\Requests\Admin\Estudiantes;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Aprobar o rechazar (con motivo, que le llega a quien lo subió) un documento escaneado (02-12-2026). Que sea de la sede y
 * que siga esperando revisión lo revisan el controlador y DocumentosService.
 */
class RevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'aprobar' => ['required', 'boolean'],
            'motivo'  => ['nullable', 'required_if:aprobar,false,0', 'string', 'min:5', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'aprobar.*'          => 'Recarga la página e intenta de nuevo.',
            'motivo.required_if' => 'Escribe por qué lo rechazas: le llega a quien lo subió para que mande otro.',
            'motivo.min'         => 'Escribe por qué lo rechazas (al menos 5 letras).',
            'motivo.max'         => 'El motivo puede tener hasta 255 caracteres.',
        ];
    }
}
