<?php

namespace App\Services\Sistema;

use Illuminate\Support\Facades\DB;

class ConsistenciaService
{
    public function conteos(): array
    {
        $referencias = DB::table('recaudos')->whereNull('anulado_en')->where('metodo_pago', '!=', 'Efectivo')
            ->whereNotNull('referencia')->selectRaw('metodo_pago, LOWER(TRIM(referencia)) as ref')
            ->groupByRaw('metodo_pago, LOWER(TRIM(referencia))')->havingRaw('COUNT(*) > 1');
        $activas = DB::table('matriculas as m')->where('m.estado', 'activo');

        return [
            'Referencias repetidas por medio de pago' => DB::query()->fromSub($referencias, 'refs')->count(),
            'Matrículas activas sin grupo o con otra carrera o sede' => (clone $activas)
                ->leftJoin('cursos as c', 'm.curso_id', '=', 'c.id')
                ->where(fn ($q) => $q->whereNull('c.id')->orWhereColumn('m.programa_id', '!=', 'c.programa_id')
                    ->orWhereColumn('c.sede_id', '!=', 'm.sede_id'))->count(),
            'Matrículas activas ausentes de su lista' => (clone $activas)->whereNotExists(fn ($q) => $q
                ->selectRaw('1')->from('curso_estudiante as ce')->whereColumn('ce.curso_id', 'm.curso_id')
                ->whereColumn('ce.estudiante_id', 'm.estudiante_id'))->count(),
            'Vínculos de lista sin matrícula que los justifique' => DB::table('curso_estudiante as ce')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('matriculas as m')
                    ->whereColumn('ce.curso_id', 'm.curso_id')->whereColumn('ce.estudiante_id', 'm.estudiante_id')
                    ->where('m.estado', '!=', 'anulado'))->count(),
            'Tramos abiertos incompatibles con la matrícula' => DB::table('matricula_grupos as h')
                ->join('matriculas as m', 'h.matricula_id', '=', 'm.id')->whereNull('h.hasta')
                ->where(fn ($q) => $q->whereColumn('m.curso_id', '!=', 'h.curso_id')->orWhere('m.estado', '!=', 'activo'))->count(),
            'Posibles cruces semanales entre grupos sin finalizar' => $this->cruces(),
        ];
    }

    private function cruces(): int
    {
        return DB::table('curso_docente as a')
            ->join('curso_docente as b', fn ($j) => $j->on('a.docente_id', '=', 'b.docente_id')->on('a.curso_id', '<', 'b.curso_id'))
            ->join('cursos as x', 'x.id', '=', 'a.curso_id')->join('cursos as y', 'y.id', '=', 'b.curso_id')
            ->join('curso_sesiones as s', 'x.id', '=', 's.curso_id')->join('curso_sesiones as t', 'y.id', '=', 't.curso_id')
            ->where('x.estado', '!=', 'finalizado')->where('y.estado', '!=', 'finalizado')
            ->whereNull('s.hasta')->whereNull('t.hasta')->whereColumn('s.dia', 't.dia')
            ->whereColumn('s.hora_inicio', '<', 't.hora_fin')->whereColumn('t.hora_inicio', '<', 's.hora_fin')
            ->whereRaw('COALESCE(s.desde, x.fecha_inicio) < y.fecha_fin AND COALESCE(t.desde, y.fecha_inicio) < x.fecha_fin')
            ->count();
    }
}
