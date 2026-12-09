<?php

namespace App\Http\Requests\Sitio;

use App\Http\Controllers\Sitio\InscripcionController;
use App\Http\Requests\Admin\Estudiantes\EstudianteRequest;
use Illuminate\Validation\Validator;

/**
 * Inscripción en línea (03-12-2026): los datos de la persona con las mismas reglas con que la registra la administración
 * (EstudianteRequest: documento según la edad, expedición, nacimiento, residencia, contacto de emergencia, documento y correo
 * sin cuenta), más la carrera, la sede y la jornada, que deben ser de la oferta real (InscripcionController::oferta).
 */
class InscripcionRequest extends EstudianteRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** La sede la elige el aspirante (la de la administración no aplica: no hay nadie con sesión). */
    protected function sedeId(): int
    {
        return (int) $this->input('sede_id');
    }

    public function rules(): array
    {
        return parent::rules() + [
            'programa_id' => ['required', 'integer'],
            'sede_id'     => ['required', 'integer'],
            'jornada'     => ['required', 'string', 'max:30'],
            'acepto'      => ['accepted'],
        ];
    }

    public function after(): array
    {
        return array_merge(parent::after(), [function (Validator $v) {
            if ($v->errors()->hasAny(['programa_id', 'sede_id', 'jornada'])) {
                return;
            }
            $carrera = collect(InscripcionController::oferta())->firstWhere('id', (int) $this->input('programa_id'));
            $sede = $carrera ? collect($carrera['sedes'])->firstWhere('id', (int) $this->input('sede_id')) : null;
            if (! $carrera) {
                $v->errors()->add('programa_id', 'Esa carrera no tiene inscripciones abiertas. Elige otra de la lista.');
            } elseif (! $sede) {
                $v->errors()->add('sede_id', 'Esa sede no ofrece la carrera que elegiste.');
            } elseif (! collect($sede['jornadas'])->contains('jornada', $this->input('jornada'))) {
                $v->errors()->add('jornada', 'Esa carrera no tiene esa jornada en la sede elegida.');
            }
        }]);
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'acepto.accepted'         => 'Para inscribirte debes autorizar el tratamiento de tus datos.',
            'numero_documento.unique' => 'Ya hay una cuenta en ESAT con ese número de documento. Si es tuya, entra con «Iniciar sesión».',
            'email.unique'            => 'Ese correo ya es el usuario de otra cuenta en ESAT. Usa otro correo o, si es tuyo, entra con «Iniciar sesión».',
        ]);
    }
}
