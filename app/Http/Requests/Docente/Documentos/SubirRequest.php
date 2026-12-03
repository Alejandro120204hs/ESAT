<?php

namespace App\Http\Requests\Docente\Documentos;

use App\Models\Academico\DocenteDocumento;
use App\Services\Academico\DocumentosService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * El docente sube un documento de su lista (PDF, JPG o PNG de hasta 5 MB). Los antecedentes piden la fecha que dice el
 * documento (vencen al año); los demás la toman opcional. Si se puede cambiar (no recibido y vigente) lo revisa el servicio.
 */
class SubirRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $vence = DocenteDocumento::LISTA[$this->input('documento')][1] ?? false;

        return [
            'documento' => ['required', 'string', Rule::in(array_keys(DocenteDocumento::LISTA))],
            // Los que vencen al año no se aceptan ya vencidos: quedaban "vencidos" en el momento de aprobarlos (auditoría general)
            'fecha'     => [$vence ? 'required' : 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:'.($vence ? now()->subYear() : now()->subYears(2))->toDateString()],
            'archivo'   => ['required', 'file', 'mimes:'.implode(',', DocumentosService::EXTENSIONES), 'max:'.DocumentosService::MAX_KB],
        ];
    }

    public function messages(): array
    {
        return [
            'documento.*'           => 'Recarga la página e intenta de nuevo.',
            'fecha.required'        => 'Escribe la fecha que dice el documento: vence al año de esa fecha.',
            'fecha.date_format'     => 'Escribe la fecha del documento.',
            'fecha.before_or_equal' => 'La fecha del documento no puede ser futura.',
            'fecha.after'           => DocenteDocumento::LISTA[$this->input('documento')][1] ?? false
                ? 'Ese documento ya venció: tiene más de un año. Pide uno nuevo y súbelo.'
                : 'La fecha del documento debe ser de los últimos dos años.',
            'archivo.required' => 'Elige el archivo del documento.',
            'archivo.uploaded' => 'El archivo no se pudo subir: debe pesar máximo 5 MB.',
            'archivo.file'     => 'Elige el archivo del documento.',
            'archivo.mimes'    => 'El documento debe ser PDF, JPG o PNG.',
            'archivo.max'      => 'El archivo pesa más de 5 MB: escanéalo con menos calidad o tómale una foto.',
        ];
    }
}
