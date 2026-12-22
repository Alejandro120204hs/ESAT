<?php

// Solo CLI, desde la raíz, con una base desechable en MariaDB local. Ver DESPLIEGUE.md.
use App\Models\Finanzas\Matricula;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Feature\Admin\DatosAcademicos;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || getenv('DB_PORT') !== '35467'
    || !preg_match('/^esat_prueba_[a-z0-9]+$/', (string) getenv('DB_DATABASE'))) {
    exit(2);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$config = config('database.connections.mysql');
if ($app->configurationIsCached() || config('database.default') !== 'mysql' || $config['host'] !== '127.0.0.1'
    || $config['database'] !== getenv('DB_DATABASE') || $config['port'] != 35467 || $config['url'] || $config['unix_socket']) {
    exit(3);
}

Carbon::setTestNow('2026-12-22 10:00');

class Escenario
{
    use DatosAcademicos;

    public function preparar(): void
    {
        $this->prepararSede();
        auth()->setUser($this->admin);
        User::factory()->create(['role' => 'admin', 'sede_id' => $this->sede->id]);
        $p = $this->programa();
        for ($i = 1; $i <= 3; $i++) {
            $grupos[$i] = $this->grupo($p, 'Mañana', null, 'planificacion', '2027-02-08');
        }
        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]);
        app(MatriculaService::class)->matricular($e, $grupos[1], null);
        $this->docente();
        User::factory()->create(['role' => 'superadmin']);
        User::factory()->count(2)->create(['role' => 'admin_general', 'activo' => true]);
    }
}

if (isset($argv[1])) {
    $tipo = $argv[1];
    $id = (int) $argv[2];
    [$ruta, $metodo, $datos] = match ($tipo) {
        'abono' => ['/admin/matriculas/1/pagos', 'POST', ['valor' => 50000, 'metodo_pago' => 'Transferencia',
            'referencia' => 'TEST-123', 'fecha_pago' => '2026-12-22']],
        'grupo' => ['/admin/matriculas/1/grupo', 'PATCH', ['curso_id' => $id + 1, 'origen_id' => 1]],
        'horario' => ["/admin/horarios/$id", 'PUT', ['docente_id' => 4,
            'sesiones' => [['dia' => 'Lunes', 'hora_inicio' => '08:00', 'hora_fin' => '10:00']]]],
        'admin' => ['/superadmin/administradores/'.($id + 5).'/toggle', 'PATCH', []],
        'lectura' => ['/admin/matriculas', 'GET', []],
    };
    $request = Request::create($ruta, $metodo, $datos, [], [], ['HTTP_ACCEPT' => 'application/json']);
    $app->instance('request', $request);
    auth()->setUser(User::findOrFail($tipo === 'admin' ? 5 : min(2, $id)));
    // Barrera previa a la transacción. Nunca esperar a otro proceso con el bloqueo tomado.
    DB::table('barrera_prueba')->insert(['tipo' => $tipo]);
    $inicio = microtime(true);
    while (DB::table('barrera_prueba')->where('tipo', $tipo)->count() < (int) $argv[3]) {
        if (microtime(true) - $inicio > 15) {
            exit(5);
        }
        usleep(10000);
    }
    $r = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    echo 'HTTP '.$r->getStatusCode();
    if ($r->getStatusCode() >= 500) {
        echo substr($r->getContent(), 0, 300);
        exit(6);
    }
    exit(0);
}

$pdo = new PDO('mysql:host=127.0.0.1;port=35467', $config['username'], $config['password']);
// CREATE falla si ya existe. Nunca se vacía una base anterior.
$pdo->exec('CREATE DATABASE '.$config['database']);
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}
DB::statement('CREATE TABLE barrera_prueba (tipo varchar(20))');
(new Escenario)->preparar();
foreach (['abono' => [200, 422], 'grupo' => [200, 409], 'horario' => [200, 422],
    'admin' => [200, 422], 'lectura' => array_fill(0, 6, 200)] as $tipo => $esperado) {
    $procesos = $codigos = [];
    $inicio = microtime(true);
    foreach ($esperado as $i => $codigo) {
        $proceso = new Process([PHP_BINARY, __FILE__, $tipo, $i + 1, count($esperado)]);
        $proceso->start();
        $procesos[] = $proceso;
    }
    foreach ($procesos as $proceso) {
        $proceso->wait();
        if (!$proceso->isSuccessful() || !preg_match('/HTTP (\d+)/', $proceso->getOutput(), $m)) {
            throw new RuntimeException($proceso->getOutput().$proceso->getErrorOutput());
        }
        $codigos[] = (int) $m[1];
    }
    sort($codigos);
    echo $tipo.' '.implode(', ', $codigos).' · '.round(microtime(true) - $inicio, 2)." s\n";
    if ($codigos !== $esperado) {
        throw new RuntimeException("Respuestas inesperadas en $tipo");
    }
}
$m = Matricula::sole();
if ($m->recaudos()->count() !== 1 || $m->pagos()->sum('abonado') != 50000
    || DB::table('curso_estudiante')->sole()->curso_id != $m->curso_id
    || DB::table('matricula_grupos')->whereNull('hasta')->sole()->curso_id != $m->curso_id
    || DB::table('curso_sesiones')->count() !== 1
    || User::where('role', 'admin_general')->where('activo', true)->count() !== 1) {
    throw new RuntimeException('Estado final incoherente');
}
echo "Estado final correcto.\n";
