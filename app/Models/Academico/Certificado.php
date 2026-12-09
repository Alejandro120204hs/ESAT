<?php

namespace App\Models\Academico;

use App\Models\Finanzas\Matricula;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * El diploma de grado de una carrera terminada (03-12-2026): uno por matrícula graduada, con número (CG-AAAA-NNNNN).
 * El archivo lo sube la administración (CertificadoService); reemplazarlo conserva el número.
 */
class Certificado extends Model
{
    protected $table = 'certificados';

    protected $fillable = ['matricula_id', 'numero', 'fecha_grado', 'archivo_path', 'archivo_nombre', 'archivo_tamano', 'subido_por'];

    protected function casts(): array
    {
        return ['fecha_grado' => 'date'];
    }

    public function matricula(): BelongsTo
    {
        return $this->belongsTo(Matricula::class);
    }

    public function subidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por');
    }

    /** Lo que leen las pantallas; $url = la ruta de descarga de quien lo mira. */
    public function datos(?string $url = null): array
    {
        return [
            'id'      => $this->id,
            'numero'  => $this->numero,
            'fecha'   => $this->fecha_grado->toDateString(),
            'nombre'  => $this->archivo_nombre,
            'tamano'  => (int) $this->archivo_tamano,
            'subido'  => $this->updated_at?->format('Y-m-d H:i'),
            'url'     => $url,
        ];
    }
}
