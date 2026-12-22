<?php

namespace App\Http\Requests\Admin\Matriculas;

use App\Enums\RolUsuario;
use App\Models\Academico\Curso;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Finanzas\Matricula;
use App\Models\Finanzas\Pago;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Nueva matrícula: estudiante + grupo (el programa es el del grupo) y, si lo pagó en el momento,
 * el pago del derecho de matrícula. Exige los documentos requeridos entregados.
 */
class MatriculaRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'pagar_matricula' => $this->boolean('pagar_matricula'),
            'referencia'      => trim((string) $this->input('referencia')) ?: null,
            'observacion'     => trim((string) $this->input('observacion')) ?: null,
        ]);
    }

    public function rules(): array
    {
        return [
            'estudiante_id'   => ['required', 'integer'],
            'curso_id'        => ['required', 'integer'],
            'jornada_confirmada' => ['nullable', 'string', 'max:60'],
            'carrera_confirmada' => ['nullable', 'integer'],
            'programa_id' => ['nullable', 'integer'],
            'jornada_grupo' => ['nullable', 'string', 'max:60'],
            'pagar_matricula' => ['boolean'],
            'fecha_pago'      => ['exclude_unless:pagar_matricula,true', 'required', 'date', 'before_or_equal:today'],
            'metodo_pago'     => ['exclude_unless:pagar_matricula,true', 'required', Rule::in(Pago::METODOS)],
            'referencia'      => ['exclude_unless:pagar_matricula,true', 'nullable', 'required_unless:metodo_pago,Efectivo', 'string', 'max:60'],
            'observacion'     => ['exclude_unless:pagar_matricula,true', 'nullable', 'string', 'max:255'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $sedeId = (int) $this->user()->sedeTrabajoId();

            $e = $this->estudiante();
            if (! $e) {
                $v->errors()->add('estudiante_id', 'Ese estudiante no está registrado en tu sede.');
                return;
            }
            $vigente = $e->matriculas()->whereIn('estado', Matricula::VIGENTES)->first();
            if ($vigente) {
                $v->errors()->add('estudiante_id', "{$e->name} ya tiene una matrícula vigente ({$vigente->codigo}). Si cambió de carrera, primero retírala.");
                return;
            }
            if (! $e->contactoEmergencia()->exists()) {
                $v->errors()->add('estudiante_id', "{$e->name} no tiene contacto de emergencia. Regístralo en Estudiantes (Editar) antes de matricularlo.");
                return;
            }
            $faltan = EstudianteDocumento::pendientesDe($e);
            if ($faltan) {
                $v->errors()->add('estudiante_id', "A {$e->name} le faltan documentos: ".implode(', ', $faltan).'. Recíbelos en Estudiantes antes de matricularlo.');
                return;
            }

            $g = $this->grupo();
            if (! $g || $g->sede_id !== $sedeId) {
                $v->errors()->add('curso_id', 'Ese grupo no pertenece a tu sede.');
                return;
            }
            $programa = $g->programa;
            if ($programa->estado !== 'activo' || ! $programa->sedes()->whereKey($sedeId)->exists()) {
                $v->errors()->add('curso_id', "La carrera {$programa->nombre} no está activa en tu sede.");
                return;
            }
            // Sin malla no tendría notas ni podría graduarse (auditoría 02-12-2026)
            if (! $programa->modulos()->exists()) {
                $v->errors()->add('curso_id', "La carrera {$programa->nombre} no tiene malla: el Admin debe agregarle sus módulos antes de matricular.");
                return;
            }
            if ($g->cerrado()) {
                $v->errors()->add('curso_id', $g->motivoCerrado());
            } elseif ($g->cuposLibres() <= 0) {
                $v->errors()->add('curso_id', "El {$g->nombre} ({$g->codigo}) ya no tiene cupos libres.");
            }
        }];
    }

    public function estudiante(): ?User
    {
        return User::where('role', RolUsuario::Estudiante)->where('sede_id', $this->user()->sedeTrabajoId())->find($this->input('estudiante_id'));
    }

    public function grupo(): ?Curso
    {
        return Curso::with('programa')->find($this->input('curso_id'));
    }

    /** Datos del pago del derecho de matrícula, o null si no lo pagó todavía. */
    public function pagoMatricula(): ?array
    {
        return $this->boolean('pagar_matricula')
            ? $this->safe()->only(['fecha_pago', 'metodo_pago', 'referencia', 'observacion'])
            : null;
    }

    public function attributes(): array
    {
        return ['curso_id' => 'grupo', 'fecha_pago' => 'fecha del pago', 'metodo_pago' => 'medio de pago', 'referencia' => 'referencia'];
    }

    public function messages(): array
    {
        return [
            'estudiante_id.required'      => 'Selecciona el estudiante.',
            'curso_id.required'           => 'Selecciona el grupo.',
            'fecha_pago.before_or_equal'  => 'La fecha del pago no puede ser futura.',
            'referencia.required_unless'  => 'Escribe la referencia o el número de la transacción.',
        ];
    }
}
