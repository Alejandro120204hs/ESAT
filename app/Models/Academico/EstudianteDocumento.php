<?php

namespace App\Models\Academico;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un documento de la lista de chequeo del estudiante (de la persona, no de una matrícula). entregado_en = aprobado o recibido
 * en papel (lo que exige la matrícula). Desde el 02-12-2026 el estudiante también lo sube escaneado desde su panel y la
 * administración lo aprueba o lo rechaza con motivo (ver estado()).
 */
class EstudianteDocumento extends Model
{
    /** Lo que se le pide a todo estudiante al registrarlo. */
    public const REQUERIDOS = [
        'Copia del documento de identidad',
        'Certificado de estudios',
        'Certificado de afiliación a salud',
    ];

    protected $table = 'estudiante_documentos';

    /** Requeridos que el estudiante todavía no ha entregado (sin todos, no se matricula). */
    public static function pendientesDe(User $estudiante): array
    {
        $entregados = $estudiante->documentos->whereNotNull('entregado_en')->pluck('documento')->all();

        return array_values(array_diff(self::REQUERIDOS, $entregados));
    }

    protected $fillable = ['estudiante_id', 'documento', 'entregado_en', 'archivo_path', 'archivo_nombre', 'archivo_tamano', 'subido_en',
        'revisado_en', 'revisado_por', 'motivo_rechazo'];

    protected function casts(): array
    {
        return [
            'entregado_en' => 'datetime',
            'subido_en'    => 'datetime',
            'revisado_en'  => 'datetime',
        ];
    }

    /** aprobado · en_revision (subió un archivo que nadie ha revisado) · rechazado (con motivo; sube otro) · pendiente. */
    public function estado(): string
    {
        return match (true) {
            (bool) $this->entregado_en  => 'aprobado',
            self::porRevisar($this)     => 'en_revision',
            (bool) $this->motivo_rechazo => 'rechazado',
            default                     => 'pendiente',
        };
    }

    /** Hay un archivo que nadie ha revisado: subir uno nuevo borra la revisión anterior (lo usa también DocenteDocumento). */
    public static function porRevisar(Model $d): bool
    {
        return $d->archivo_path && ! $d->revisado_en;
    }

    /** Como lo leen las pantallas (estudiante, administración y Admin). */
    public function datos(): array
    {
        return [
            'id'       => $this->id,
            'nombre'   => $this->documento,
            'estado'   => $this->estado(),
            'entregado' => (bool) $this->entregado_en,
            'fecha'    => $this->entregado_en?->toDateString(),
            'papel'    => $this->entregado_en && ! $this->archivo_path,
            'archivo'  => $this->archivo_path ? ['nombre' => $this->archivo_nombre, 'tamano' => (int) $this->archivo_tamano,
                'subido' => $this->subido_en?->format('Y-m-d H:i')] : null,
            'motivo'   => $this->estado() === 'rechazado' ? $this->motivo_rechazo : null,
        ];
    }

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estudiante_id');
    }
}
