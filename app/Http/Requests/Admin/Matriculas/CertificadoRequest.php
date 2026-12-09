<?php

namespace App\Http\Requests\Admin\Matriculas;

use App\Services\Academico\CertificadoService;
use Illuminate\Foundation\Http\FormRequest;

/** El diploma de grado escaneado (PDF, JPG o PNG de hasta 5 MB). Que la matrícula esté graduada lo revisa el servicio. */
class CertificadoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['archivo' => ['required', 'file', 'mimes:'.implode(',', CertificadoService::EXTENSIONES), 'max:'.CertificadoService::MAX_KB]];
    }

    public function messages(): array
    {
        return [
            'archivo.required' => 'Elige el archivo del diploma.',
            'archivo.uploaded' => 'El archivo no se pudo subir: debe pesar máximo 5 MB.',
            'archivo.file'     => 'Elige el archivo del diploma.',
            'archivo.mimes'    => 'El diploma debe ser PDF, JPG o PNG.',
            'archivo.max'      => 'El archivo pesa más de 5 MB: escanéalo con menos calidad.',
        ];
    }
}
