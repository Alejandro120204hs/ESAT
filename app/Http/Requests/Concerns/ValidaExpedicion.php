<?php

namespace App\Http\Requests\Concerns;

use App\Http\Requests\Admin\Estudiantes\EstudianteRequest;
use App\Rules\CiudadDeColombia;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Fecha y lugar de expedición del documento (03-12-2026), la misma regla en todos los formularios que registran una persona
 * (estudiantes, docentes, administrativos, el Admin y la inscripción en línea). Lugar = departamento + municipio de
 * Colombia; con pasaporte (PA), el país que lo expidió. La fecha no es futura ni anterior al nacimiento, y la cédula se
 * expide desde los 18 años y la tarjeta de identidad desde los 7.
 */
trait ValidaExpedicion
{
    protected function limpiarExpedicion(): void
    {
        $pasaporte = $this->input('tipo_documento') === 'PA';
        $this->merge([
            'departamento_expedicion' => $pasaporte ? null : (trim((string) $this->input('departamento_expedicion')) ?: null),
            'lugar_expedicion'        => trim(preg_replace('/\s+/', ' ', (string) $this->input('lugar_expedicion'))) ?: null,
        ]);
    }

    protected function reglasExpedicion(): array
    {
        if ($this->input('tipo_documento') === 'PA') {
            return [
                'fecha_expedicion'        => ['required', 'date', 'before_or_equal:today'],
                'departamento_expedicion' => ['nullable'],
                'lugar_expedicion'        => ['required', 'string', Rule::in(array_merge(['Colombia'], EstudianteRequest::paises()))],
            ];
        }

        return [
            'fecha_expedicion'        => ['required', 'date', 'before_or_equal:today'],
            'departamento_expedicion' => ['required', 'string', 'max:100', new CiudadDeColombia()],
            'lugar_expedicion'        => ['required', 'string', 'max:100', new CiudadDeColombia((string) $this->input('departamento_expedicion'))],
        ];
    }

    /** Se llama desde after(): compara la fecha de expedición con el nacimiento y el tipo de documento. */
    protected function validarExpedicion(Validator $v): void
    {
        if ($v->errors()->hasAny(['fecha_expedicion', 'fecha_nacimiento']) || ! $this->filled('fecha_nacimiento')) {
            return;
        }
        $nacio = Carbon::parse($this->input('fecha_nacimiento'));
        $expedida = Carbon::parse($this->input('fecha_expedicion'));
        if ($expedida->lt($nacio)) {
            $v->errors()->add('fecha_expedicion', 'La fecha de expedición no puede ser anterior a la de nacimiento.');
        } elseif ($this->input('tipo_documento') === 'CC' && $expedida->lt($nacio->copy()->addYears(18))) {
            $v->errors()->add('fecha_expedicion', 'La cédula de ciudadanía se expide desde los 18 años: revisa la fecha de expedición.');
        } elseif ($this->input('tipo_documento') === 'TI' && $expedida->lt($nacio->copy()->addYears(7))) {
            $v->errors()->add('fecha_expedicion', 'La tarjeta de identidad se expide desde los 7 años: revisa la fecha de expedición.');
        }
    }

    protected function datosExpedicion(): array
    {
        return [
            'fecha_expedicion'        => $this->input('fecha_expedicion'),
            'departamento_expedicion' => $this->input('departamento_expedicion'),
            'lugar_expedicion'        => $this->input('lugar_expedicion'),
        ];
    }

    protected function atributosExpedicion(): array
    {
        return [
            'fecha_expedicion'        => 'fecha de expedición del documento',
            'departamento_expedicion' => 'departamento de expedición',
            'lugar_expedicion'        => 'lugar de expedición',
        ];
    }

    protected function mensajesExpedicion(): array
    {
        return [
            'fecha_expedicion.required'        => 'Escribe la fecha de expedición del documento.',
            'fecha_expedicion.before_or_equal' => 'La fecha de expedición no puede ser futura.',
            'departamento_expedicion.required' => 'Elige el departamento donde se expidió el documento.',
            'lugar_expedicion.required'        => 'Elige el lugar donde se expidió el documento.',
            'lugar_expedicion.in'              => 'Elige de la lista el país que expidió el pasaporte.',
        ];
    }
}
