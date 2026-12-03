<?php

namespace App\Services\Sistema;

use App\Models\Institucional\Configuracion;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * "Estado del sistema" del Superadmin (02-12-2026, decidido con el usuario): el tablero técnico de quien creó el sistema.
 * No maneja ESAT (eso es del Admin); solo dice si el correo, la tarea diaria, los errores, el espacio y la configuración
 * de producción están bien. Cada bloque trae `estado` = bien | aviso | mal para pintarlo con su color.
 */
class EstadoSistemaService
{
    /** Clave de `configuraciones` donde `pagos:vencer` deja la hora en que corrió. */
    public const TAREA = 'sistema_ultima_tarea_pagos';

    /** Cuántos errores recientes se muestran y cuánto se lee de cada registro (los más nuevos están al final). */
    private const ERRORES = 10;
    private const BYTES_LOG = 512 * 1024;

    public function datos(?CarbonInterface $ahora = null): array
    {
        $ahora ??= now();

        return [
            'ahora'         => $ahora->format('Y-m-d H:i'),
            'correo'        => $this->correo(),
            'tarea'         => $this->tarea($ahora),
            'errores'       => $this->errores($ahora),
            'espacio'       => $this->espacio(),
            'configuracion' => $this->configuracion(),
            'mantenimiento' => app()->maintenanceMode()->active(),
        ];
    }

    public function correo(): array
    {
        $mailer = (string) config('mail.default');
        $real = ! in_array($mailer, ['log', 'array'], true);

        return [
            'estado'    => $real ? 'bien' : 'mal',
            'mailer'    => $mailer,
            'servidor'  => $real ? config("mail.mailers.{$mailer}.host") : null,
            'remitente' => config('mail.from.address'),
            'texto'     => $real
                ? 'Configurado: los correos salen por '.(config("mail.mailers.{$mailer}.host") ?: $mailer).'.'
                : 'Sin configurar: "¿Olvidaste tu contraseña?" no le envía nada a nadie (MAIL_MAILER='.$mailer.').',
        ];
    }

    /** La tarea diaria (`pagos:vencer`, 00:10): bien si corrió en las últimas 26 horas. */
    public function tarea(CarbonInterface $ahora): array
    {
        $valor = Configuracion::valor(self::TAREA);
        $ultima = $valor ? Carbon::parse($valor) : null;
        $estado = ! $ultima ? 'mal' : ($ultima->diffInHours($ahora) <= 26 ? 'bien' : 'aviso');

        return [
            'estado' => $estado,
            'ultima' => $ultima?->format('Y-m-d H:i'),
            'texto'  => match ($estado) {
                'bien'  => 'Corrió '.$ultima->locale('es')->diffForHumans($ahora).'.',
                'aviso' => 'No corre desde '.$ultima->locale('es')->diffForHumans($ahora).': revisa el cron del servidor.',
                default => 'Nunca ha corrido: falta programar el cron del servidor (ver DESPLIEGUE.md, paso 7).',
            },
        ];
    }

    /** Los últimos errores del registro de Laravel (ERROR o peor), del más nuevo al más viejo. */
    public function errores(CarbonInterface $ahora): array
    {
        $lista = [];
        $archivos = collect(File::glob(storage_path('logs/*.log')))->sortByDesc(fn ($f) => filemtime($f))->take(3);
        foreach ($archivos as $archivo) {
            $tam = filesize($archivo);
            $h = fopen($archivo, 'r');
            if (! $h) {
                continue;
            }
            fseek($h, max(0, $tam - self::BYTES_LOG));
            $texto = stream_get_contents($h) ?: '';
            fclose($h);
            preg_match_all('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m', $texto, $m, PREG_SET_ORDER);
            foreach ($m as $x) {
                $lista[] = ['fecha' => Carbon::parse($x[1])->format('Y-m-d H:i'), 'nivel' => $x[2], 'mensaje' => mb_strimwidth(trim($x[3]), 0, 300, '…')];
            }
        }
        $lista = collect($lista)->sortByDesc('fecha')->values();
        $semana = $lista->filter(fn ($e) => $e['fecha'] >= $ahora->copy()->subDays(7)->format('Y-m-d H:i'))->count();

        return [
            'estado'  => $semana === 0 ? 'bien' : ($semana < 10 ? 'aviso' : 'mal'),
            'semana'  => $semana,
            'ultimos' => $lista->take(self::ERRORES)->all(),
        ];
    }

    /** Lo que ocupan la base de datos y los archivos subidos, y lo que queda libre en el disco. */
    public function espacio(): array
    {
        $base = null;
        try {
            if (DB::getDriverName() === 'mysql') {
                $base = (int) DB::selectOne('SELECT COALESCE(SUM(data_length + index_length), 0) AS b FROM information_schema.tables WHERE table_schema = DATABASE()')->b;
            } elseif (DB::getDriverName() === 'sqlite' && is_file($f = DB::connection()->getDatabaseName())) {
                $base = filesize($f);
            }
        } catch (\Throwable) {
            $base = null;
        }
        $archivos = 0;
        $dir = storage_path('app/private');
        if (is_dir($dir)) {
            foreach (File::allFiles($dir) as $f) {
                $archivos += $f->getSize();
            }
        }
        $libre = @disk_free_space(base_path());
        $libre = $libre === false ? null : (int) $libre;

        return [
            'estado'   => $libre !== null && $libre < 1024 ** 3 ? 'aviso' : 'bien',   // menos de 1 GB libre
            'base'     => $base,
            'archivos' => $archivos,
            'libre'    => $libre,
        ];
    }

    /** Lo que debe estar así en producción (DESPLIEGUE.md). Cada punto: [texto, valor, bien?]. */
    public function configuracion(): array
    {
        $produccion = app()->environment('production');
        $https = str_starts_with((string) config('app.url'), 'https://');
        $subida = $this->bytes((string) ini_get('upload_max_filesize'));
        $envio = $this->bytes((string) ini_get('post_max_size'));
        $nivel = (string) (config('logging.channels.'.config('logging.default').'.level') ?? env('LOG_LEVEL', 'debug'));
        // Lo de DESPLIEGUE.md §4 que antes no se revisaba: el envío completo, la clave de la app, las cookies y el registro
        // (auditoría general). Con post_max_size en 8M, un archivo de 10 MB daba 413 y el panel decía "Bien"
        $puntos = [
            ['Entorno', (string) config('app.env'), $produccion],
            ['Errores técnicos ocultos', config('app.debug') ? 'No: APP_DEBUG está prendido' : 'Sí', ! config('app.debug')],
            ['Clave de la aplicación (APP_KEY)', config('app.key') ? 'Sí' : 'Falta: php artisan key:generate', (bool) config('app.key')],
            ['Dirección con HTTPS', (string) config('app.url'), $https],
            ['Cookie de sesión solo por HTTPS', config('session.secure') ? 'Sí' : 'No: SESSION_SECURE_COOKIE=true', (bool) config('session.secure')],
            ['Sesiones cifradas', config('session.encrypt') ? 'Sí' : 'No: SESSION_ENCRYPT=true', (bool) config('session.encrypt')],
            ['Registro sin detalle de depuración', 'LOG_LEVEL = '.$nivel, ! in_array(strtolower($nivel), ['debug', 'info'], true)],
            ['Archivos de hasta 10 MB', 'upload_max_filesize = '.ini_get('upload_max_filesize'), $subida >= 10 * 1024 ** 2],
            ['Envío de formularios de hasta 11 MB', 'post_max_size = '.ini_get('post_max_size'), $envio === 0 || $envio >= 11 * 1024 ** 2],
            ['Versión de PHP', PHP_VERSION, version_compare(PHP_VERSION, '8.2.0', '>=')],
            ['Versión de Laravel', app()->version(), true],
            ['Zona horaria', (string) config('app.timezone'), config('app.timezone') === 'America/Bogota'],
        ];

        return [
            'estado' => collect($puntos)->every(fn ($p) => $p[2]) ? 'bien' : 'aviso',
            'puntos' => array_map(fn ($p) => ['texto' => $p[0], 'valor' => $p[1], 'bien' => $p[2]], $puntos),
        ];
    }

    private function bytes(string $v): int
    {
        $n = (int) $v;

        return match (strtoupper(substr(trim($v), -1))) {
            'G'     => $n * 1024 ** 3,
            'M'     => $n * 1024 ** 2,
            'K'     => $n * 1024,
            default => $n,
        };
    }
}
