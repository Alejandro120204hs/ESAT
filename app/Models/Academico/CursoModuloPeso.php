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
        // La misma cuenta que docente/datos.js (en décimas enteras, para redondear igual)
        return $aula === null || ! $peso ? round($docente, 1) : round(($aula * $peso + $docente * (100 - $peso)) / 10) / 10;
    }
}
