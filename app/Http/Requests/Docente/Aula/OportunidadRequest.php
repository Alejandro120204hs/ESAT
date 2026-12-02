<?php

namespace App\Http\Requests\Docente\Aula;

use App\Models\Academico\Entrega;
use App\Models\Academico\Evaluacion;

/**
 * Otra oportunidad para un estudiante (01-12-2026): "Dar otro intento" en una evaluación (estudiante_id) o "Pedir
 * corrección" de una entrega ya calificada. Motivo obligatorio y nueva fecha límite futura (hasta 60 días). Que el
 * estudiante tenga la matrícula activa y que de verdad la necesite lo revisa AulaService con su fila bloqueada.
 */
class OportunidadRequest extends AulaRequest
{
    protected function cursoId(): ?int
    {
        $ev = $this->route('evaluacion');
        if ($ev instanceof Evaluacion) {
            return $ev->curso_id;
        }
        $e = $this->route('entrega');
        $e?->loadMissing('actividad');

        return $e instanceof Entrega ? $e->actividad?->curso_id : null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['motivo' => $this->texto('motivo'), 'hasta' => $this->fechaHora($this->input('hasta'))]);
    }

    public function rules(): array
    {
        return array_merge(
            $this->route('evaluacion') instanceof Evaluacion ? ['estudiante_id' => ['required', 'integer']] : [],
            [
                'motivo' => ['required', 'string', 'min:3', 'max:200'],
                'hasta'  => ['required', 'date_format:Y-m-d H:i', 'after:now', 'before:'.now()->addDays(60)->toDateTimeString()],
            ],
        );
    }

    public function messages(): array
    {
        return [
            'estudiante_id.required' => 'Elige el estudiante.',
            'motivo.required'        => 'Escribe por qué le das otra oportunidad.',
            'motivo.min'             => 'Escribe por qué le das otra oportunidad.',
            'motivo.max'             => 'El motivo puede tener hasta 200 caracteres.',
            'hasta.required'         => 'Elige hasta cuándo tiene la nueva oportunidad.',
            'hasta.date_format'      => 'Elige la fecha y la hora.',
            'hasta.after'            => 'La nueva fecha límite debe ser después de ahora.',
            'hasta.before'           => 'La nueva fecha límite puede ser de hasta 60 días.',
        ];
    }
}
