<?php

namespace App\Http\Requests\AdminGeneral\Secretarias;

use Carbon\Carbon;
use App\Http\Requests\Concerns\ValidaExpedicion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Cuenta de secretaría (rol admin) de una sede: datos personales, identificación, contacto y sede. */
class SecretariaRequest extends FormRequest
{
    use ValidaExpedicion;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $limpio = fn (string $k) => preg_replace('/\s+/u', ' ', trim((string) $this->input($k)));
        $this->merge([
            'nombres'          => $limpio('nombres'),
            'apellidos'        => $limpio('apellidos'),
            // El pasaporte admite letras (como en Docentes); los demás documentos, solo dígitos
            'numero_documento' => $this->input('tipo_documento') === 'PA'
                ? mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $this->input('numero_documento')))
                : preg_replace('/\D/', '', (string) $this->input('numero_documento')),
            'telefono'         => preg_replace('/\D/', '', (string) $this->input('telefono')),
            'email'            => mb_strtolower(trim((string) $this->input('email'))),
        ]);
        $this->limpiarExpedicion();
    }

    public function rules(): array
    {
        $id = $this->route('secretaria')?->id;

        return $this->reglasExpedicion() + [
            'nombres'          => ['required', 'string', 'min:2', 'max:60'],
            'apellidos'        => ['required', 'string', 'min:2', 'max:60'],
            'genero'           => ['required', Rule::in(['femenino', 'masculino', 'otro'])],
            'fecha_nacimiento' => ['required', 'date', 'before:today'],
            'tipo_documento'   => ['required', Rule::in(['CC', 'CE', 'PA', 'PPT'])],
            'numero_documento' => ['required', $this->input('tipo_documento') === 'PA' ? 'regex:/^[A-Z0-9]{5,15}$/' : 'digits_between:6,12', Rule::unique('users')->ignore($id)],
            'telefono'         => ['required', 'regex:/^3\d{9}$/'],
            'email'            => ['required', 'email', 'max:120', Rule::unique('users')->ignore($id)],
            'sede_id'          => ['required', 'integer', Rule::exists('sedes', 'id')],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $this->validarExpedicion($v);
            if ($v->errors()->has('fecha_nacimiento')) {
                return;
            }
            $edad = Carbon::parse($this->input('fecha_nacimiento'))->age;
            if ($edad < 18) {
                $v->errors()->add('fecha_nacimiento', 'El administrativo debe ser mayor de edad.');
            } elseif ($edad > 90) {
                $v->errors()->add('fecha_nacimiento', 'Revisa la fecha de nacimiento.');
            }
        }];
    }

    public function attributes(): array
    {
        return [
            'genero' => 'género', 'fecha_nacimiento' => 'fecha de nacimiento', 'tipo_documento' => 'tipo de documento',
            'numero_documento' => 'número de documento', 'telefono' => 'celular', 'email' => 'correo', 'sede_id' => 'sede',
        ] + $this->atributosExpedicion();
    }

    public function messages(): array
    {
        return [
            'numero_documento.unique' => 'Ya hay una cuenta con ese número de documento.',
            'numero_documento.regex'  => 'El pasaporte lleva solo letras y números (de 5 a 15).',
            'email.unique'            => 'Ya hay una cuenta con ese correo.',
            'telefono.regex'          => 'Escribe un celular de 10 dígitos que empiece por 3.',
        ] + $this->mensajesExpedicion();
    }
}
