<?php

namespace App\Http\Requests\Docente\Notas;

use App\Models\Academico\Curso;
use App\Models\Academico\CursoModuloPeso;
use App\Services\Academico\PanelDocenteService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Cuánto vale el Aula virtual en la nota de un módulo (decidido con el usuario el 01-12-2026): 0, 10, 20, 30, 40 o 50 %.
 * Solo en un grupo suyo sin finalizar y en un módulo de su malla.
 */
class PesoAulaRequest extends FormRequest
{
    private ?Curso $curso = null;

    public function authorize(): bool
    {
        $c = $this->route('curso');
        $this->curso = app(PanelDocenteService::class)->curso($this->user(), (int) ($c instanceof Curso ? $c->id : $c));

        return $this->curso !== null;
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException('Ese grupo no es tuyo.');
    }

    public function rules(): array
    {
        return ['peso' => ['required', 'integer', Rule::in(CursoModuloPeso::PESOS)]];
    }

    public function messages(): array
    {
        return ['peso.required' => 'Elige cuánto vale el Aula.', 'peso.in' => 'Elige 0, 10, 20, 30, 40 o 50 %.', 'peso.integer' => 'Elige 0, 10, 20, 30, 40 o 50 %.'];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            if ($this->curso->estado === 'finalizado') {
                $v->errors()->add('peso', 'El grupo ya terminó: sus notas solo se consultan.');
            } elseif ($this->route('modulo')->programa_id !== $this->curso->programa_id) {
                $v->errors()->add('peso', 'Ese módulo no es de este grupo.');
            }
        }];
    }

    public function curso(): Curso
    {
        return $this->curso;
    }
}
