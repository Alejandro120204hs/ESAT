<?php

namespace App\Http\Requests\Admin\Matriculas;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Descartar una inscripción en línea con motivo (09-12-2026): solo de la sede de trabajo y solo una pendiente; el
 * controlador lo vuelve a revisar con la fila bloqueada (dos personas pueden atenderla a la vez).
 */
class DescartarInscripcionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('inscripcion')->sede_id === (int) $this->user()->sedeTrabajoId();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['motivo' => preg_replace('/\s+/u', ' ', trim((string) $this->input('motivo')))]);
    }

    public function rules(): array
    {
        return ['motivo' => ['required', 'string', 'min:5', 'max:255']];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($this->route('inscripcion')->estado !== 'pendiente') {
                $v->errors()->add('motivo', 'Esta inscripción ya se atendió: no está pendiente.');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Escribe por qué se descarta la inscripción.',
            'motivo.min'      => 'El motivo debe tener al menos 5 caracteres.',
            'motivo.max'      => 'El motivo no puede pasar de 255 caracteres.',
        ];
    }
}
