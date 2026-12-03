<?php

namespace App\Models\Academico;

use Illuminate\Database\Eloquent\Model;

/**
 * Cuánto pesa el Aula virtual en la nota de un módulo en un grupo (0–50 %; sin fila = 0 %). Lo elige su docente en Notas
 * (decidido con el usuario el 01-12-2026). Ver AulaService::recalcularModulo.
 */
class CursoModuloPeso extends Model
{
    public const PESOS = [0, 10, 20, 30, 40, 50];

    protected $table = 'curso_modulo_pesos';

    protected $fillable = ['curso_id', 'programa_modulo_id', 'peso_aula'];

    /** El peso de ese módulo en ese grupo (0 si no lo ha elegido). */
    public static function de(int $cursoId, int $moduloId): int
    {
        return (int) static::where('curso_id', $cursoId)->where('programa_modulo_id', $moduloId)->value('peso_aula');
    }

    /** Nota del módulo: el promedio del Aula pesa $peso %; sin nada en el Aula (o con 0 %) cuenta solo la del docente. */
    public static function nota(float $docente, ?float $aula, int $peso): float
    {
        // La misma cuenta que docente/datos.js, en décimas enteras y mitad hacia arriba: con flotantes, PHP y el navegador
        // redondeaban distinto (3,0 aquí y 2,9 allá) y la pantalla ofrecía habilitaciones que el servidor rechazaba (AG15)
        if ($aula === null || ! $peso) {
            return round($docente, 1);
        }

        return intdiv(self::decimas($aula) * $peso + self::decimas($docente) * (100 - $peso) + 50, 100) / 10;
    }

    /** Promedio de notas (de un decimal) con un decimal, en décimas enteras y mitad hacia arriba (igual que datos.js). */
    public static function promedio(array $notas): ?float
    {
        if (! $notas) {
            return null;
        }
        $suma = array_sum(array_map(fn ($n) => self::decimas((float) $n), $notas));
        $n = count($notas);

        return intdiv(2 * $suma + $n, 2 * $n) / 10;
    }

    /** Una nota de un decimal en décimas enteras (3,1 → 31). */
    private static function decimas(float $nota): int
    {
        return (int) round($nota * 10);
    }
}
