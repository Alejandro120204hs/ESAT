<?php

use Illuminate\Foundation\Inspiring;
use App\Services\Academico\EstadoGruposService;
use App\Services\Finanzas\PagoService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\Institucional\Configuracion;
use App\Services\Sistema\EstadoSistemaService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Marca como vencidas las cuotas pendientes que ya pasaron su fecha (las pantallas igual lo calculan por fecha)
Artisan::command('pagos:vencer', function (PagoService $pagos) {
    $this->info('Cuotas marcadas como vencidas: '.$pagos->vencerAtrasados());
    // El Estado del sistema del Superadmin muestra cuándo corrió por última vez (si el cron del servidor funciona)
    Configuracion::guardar(EstadoSistemaService::TAREA, now()->format('Y-m-d H:i:s'));
})->purpose('Marca como vencidos los cobros pendientes cuya fecha de vencimiento ya pasó');

Schedule::command('pagos:vencer')->dailyAt('00:10');

// El estado de cada grupo sigue sus fechas (16-12-2026): Activo el día que empieza y Finalizado cuando terminó sus clases sin
// estudiantes vigentes. --simular solo dice qué cambiaría.
Artisan::command('grupos:estados {--simular}', function (EstadoGruposService $estados) {
    if ($this->option('simular')) {
        \Illuminate\Support\Facades\DB::beginTransaction();
    }
    [$activados, $finalizados] = $estados->actualizar();
    $this->info('Activados: '.(count($activados) ? implode(', ', $activados) : 'ninguno'));
    $this->info('Finalizados: '.(count($finalizados) ? implode(', ', $finalizados) : 'ninguno'));
    if ($this->option('simular')) {
        \Illuminate\Support\Facades\DB::rollBack();
        $this->comment('Simulación: no se guardó nada.');
    } else {
        Configuracion::guardar(EstadoSistemaService::GRUPOS, now()->format('Y-m-d H:i:s'));
    }
})->purpose('Activa los grupos que llegaron a su inicio y finaliza los que terminaron sin estudiantes vigentes');

Schedule::command('grupos:estados')->dailyAt('00:15');

// Solo conteos. No se presupone que una referencia repetida sea un duplicado real.
Artisan::command('esat:consistencia', function () {
    $checks = app(\App\Services\Sistema\ConsistenciaService::class)->conteos();
    foreach ($checks as $nombre => $cantidad) {
        $this->line($nombre.' · '.$cantidad);
    }

    return array_sum($checks) ? 1 : 0;
})->purpose('Cuenta posibles diferencias de cartera, listas, carreras y horarios sin modificar registros');
