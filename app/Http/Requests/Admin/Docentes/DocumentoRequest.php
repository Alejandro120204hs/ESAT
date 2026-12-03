<?php

namespace App\Http\Requests\Admin\Docentes;

use App\Models\Academico\DocenteDocumento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Marcar un documento del docente (01-12-2026): recibido (con la fecha del documento, no futura ni de hace más de dos
 * años), pendiente o "no aplica" (solo los que pueden no aplicar). Que el docente sea de la sede lo revisa el controlador.
 */
class DocumentoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'documento' => ['required', 'string', Rule::in(array_keys(DocenteDocumento::LISTA))],
            'estado'    => ['required', Rule::in(['recibido', 'pendiente', 'no_aplica'])],
            // Los que vencen al año no se reciben ya vencidos (auditoría general)
            'fecha'     => ['nullable', 'required_if:estado,recibido', 'date_format:Y-m-d', 'before_or_equal:today',
                'after:'.((DocenteDocumento::LISTA[$this->input('documento')][1] ?? false) ? now()->subYear() : now()->subYears(2))->toDateString()],
        ];
    }

    public function messages(): array
    {
        return [
            'documento.*'           => 'Recarga la página e intenta de nuevo.',
            'estado.*'              => 'Recarga la página e intenta de nuevo.',
            'fecha.required_if'     => 'Escribe la fecha del documento.',
            'fecha.date_format'     => 'Escribe la fecha del documento.',
            'fecha.before_or_equal' => 'La fecha no puede ser futura.',
            'fecha.after'           => DocenteDocumento::LISTA[$this->input('documento')][1] ?? false
                ? 'Ese documento ya venció: tiene más de un año.'
                : 'La fecha debe ser de los últimos dos años.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if (! $v->errors()->isNotEmpty() && $this->input('estado') === 'no_aplica' && ! DocenteDocumento::LISTA[$this->input('documento')][2]) {
                $v->errors()->add('estado', 'Ese documento se le pide a todo docente.');
            }
        }];
    }
}
