<?php

namespace App\Http\Requests\Estudiante\Documentos;

use App\Services\Academico\DocumentosService;
use Illuminate\Foundation\Http\FormRequest;

/** El estudiante sube un documento suyo (PDF, JPG o PNG de hasta 5 MB). Que no esté aprobado lo revisa el servicio. */
class SubirRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('documento')?->estudiante_id === $this->user()->id;
    }

    public function rules(): array
    {
        return ['archivo' => ['required', 'file', 'mimes:'.implode(',', DocumentosService::EXTENSIONES), 'max:'.DocumentosService::MAX_KB]];
    }

    public function messages(): array
    {
        return [
            'archivo.required' => 'Elige el archivo del documento.',
            'archivo.uploaded' => 'El archivo no se pudo subir: debe pesar máximo 5 MB.',
            'archivo.file'     => 'Elige el archivo del documento.',
            'archivo.mimes'    => 'El documento debe ser PDF, JPG o PNG.',
            'archivo.max'      => 'El archivo pesa más de 5 MB: escanéalo con menos calidad o tómale una foto.',
        ];
    }
}
