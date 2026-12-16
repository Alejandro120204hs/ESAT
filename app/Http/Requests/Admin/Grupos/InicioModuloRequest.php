<?php

namespace App\Http\Requests\Admin\Grupos;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Fijar el día en que empieza un módulo del grupo (16-12-2026). Aquí solo la forma del dato; las reglas que dependen del
 * grupo (módulo sin empezar, día de clase, que alcancen las clases) se revisan con el grupo bloqueado en
 * CalificacionService::fijarInicioModulo. Vacío = volver a la fecha sugerida.
 */
class InicioModuloRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'inicio' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'inicio.date_format' => 'Escribe la fecha de inicio del módulo.',
        ];
    }
}
