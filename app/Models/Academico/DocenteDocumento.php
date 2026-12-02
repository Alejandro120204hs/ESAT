<?php

namespace App\Models\Academico;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Un documento de la contratación de un docente (decidido con el usuario el 01-12-2026): recibido con su fecha, "no aplica"
 * (solo los que pueden no aplicar) o, sin fila, pendiente. Los antecedentes vencen al año de su fecha. Solo avisa.
 */
class DocenteDocumento extends Model
{
    /** nombre => [grupo, vence (antecedentes: al año), puede no aplicar]. */
    public const LISTA = [
        'Hoja de vida'                                          => ['Identidad y formación', false, false],
        'Copia de la cédula'                                    => ['Identidad y formación', false, false],
        'Diploma o acta de grado del título profesional'        => ['Identidad y formación', false, false],
        'Diploma o acta de grado de la especialización'         => ['Identidad y formación', false, true],
        'Tarjeta profesional'                                   => ['Identidad y formación', false, true],
        'Certificados de experiencia laboral'                   => ['Identidad y formación', false, false],
        'Antecedentes disciplinarios (Procuraduría)'            => ['Antecedentes', true, false],
        'Antecedentes fiscales (Contraloría)'                   => ['Antecedentes', true, false],
        'Antecedentes judiciales (Policía)'                     => ['Antecedentes', true, false],
        'Registro Nacional de Medidas Correctivas (Policía)'    => ['Antecedentes', true, false],
        'Inhabilidades por delitos sexuales contra menores (Ley 1918 de 2018)' => ['Antecedentes', true, false],
        'RUT'                                                   => ['Pago y seguridad social', false, false],
        'Certificación bancaria'                                => ['Pago y seguridad social', false, false],
        'Afiliación a EPS'                                      => ['Pago y seguridad social', false, false],
        'Afiliación a pensión'                                  => ['Pago y seguridad social', false, false],
        'Afiliación a ARL'                                      => ['Pago y seguridad social', false, false],
        'Examen médico de ingreso'                              => ['Pago y seguridad social', false, false],
        'Contrato firmado'                                      => ['Contratación', false, false],
    ];

    protected $table = 'docente_documentos';

    protected $fillable = ['docente_id', 'documento', 'entregado_en', 'no_aplica'];

    protected function casts(): array
    {
        return ['entregado_en' => 'date', 'no_aplica' => 'boolean'];
    }

    public function docente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'docente_id');
    }

    /**
     * La lista completa de un docente como la leen las pantallas: [{nombre, grupo, estado (recibido · pendiente · vencido ·
     * no_aplica), fecha, vence, puedeNoAplicar}] y cuántos faltan (pendientes + vencidos).
     */
    public static function de(Collection $filas, CarbonInterface $hoy): array
    {
        $filas = $filas->keyBy('documento');
        $lista = [];
        foreach (self::LISTA as $nombre => [$grupo, $vence, $opcional]) {
            $f = $filas->get($nombre);
            $vencimiento = $f?->entregado_en && $vence ? $f->entregado_en->copy()->addYear() : null;
            $estado = match (true) {
                (bool) $f?->no_aplica                         => 'no_aplica',
                ! $f?->entregado_en                           => 'pendiente',
                $vencimiento && $vencimiento->lte($hoy)       => 'vencido',
                default                                       => 'recibido',
            };
            $lista[] = ['nombre' => $nombre, 'grupo' => $grupo, 'estado' => $estado, 'fecha' => $f?->entregado_en?->toDateString(),
                'vence' => $vencimiento?->toDateString(), 'puedeNoAplicar' => $opcional];
        }
        $faltan = collect($lista)->whereIn('estado', ['pendiente', 'vencido']);

        return ['lista' => $lista, 'faltan' => $faltan->count(), 'vencidos' => $faltan->where('estado', 'vencido')->count()];
    }
}
