<?php

namespace Tests\Feature\Superadmin;

use App\Models\Institucional\Configuracion;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Sistema\EstadoSistemaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Superadmin › Estado del sistema (02-12-2026, decidido con el usuario): el tablero técnico del creador del sistema. Sus
 * pantallas de antes (sedes, estudiantes, auditoría, configuración) pasaron al Admin y ya no existen aquí.
 */
class SistemaTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superadmin = User::factory()->create(['role' => 'superadmin', 'email' => 'creador@esat.test']);
    }

    protected function tearDown(): void
    {
        if (app()->maintenanceMode()->active()) {
            Artisan::call('up');
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_solo_el_superadmin_ve_el_estado_del_sistema_y_ya_no_estan_las_maquetas(): void
    {
        $this->actingAs($this->superadmin)->get('/superadmin')->assertOk()->assertSee('Estado del sistema')->assertSee('Tarea diaria');
        foreach (['/superadmin/sedes', '/superadmin/estudiantes', '/superadmin/auditoria', '/superadmin/configuracion'] as $url) {
            $this->get($url)->assertNotFound();
        }
        foreach (['admin_general', 'admin', 'docente', 'estudiante'] as $rol) {
            $this->actingAs(User::factory()->create(['role' => $rol]))->get('/superadmin')->assertForbidden();
            $this->postJson('/superadmin/sistema/mantenimiento', ['activo' => true])->assertForbidden();
        }
        $this->assertFalse(app()->maintenanceMode()->active());
    }

    public function test_la_simulacion_no_oculta_un_fallo_del_cron_de_grupos(): void
    {
        $estado = app(EstadoSistemaService::class);
        Artisan::call('grupos:estados', ['--simular' => true]);
        $this->assertSame('mal', $estado->tarea(now(), EstadoSistemaService::GRUPOS)['estado']);
        Artisan::call('grupos:estados');
        $this->assertSame('bien', $estado->tarea(now(), EstadoSistemaService::GRUPOS)['estado']);
        $this->assertSame('aviso', $estado->tarea(now()->addDays(2), EstadoSistemaService::GRUPOS)['estado']);
    }

    public function test_la_tarea_diaria_deja_su_hora_y_el_tablero_la_lee(): void
    {
        Carbon::setTestNow('2026-12-02 00:10:00');
        $estado = app(EstadoSistemaService::class);
        $this->assertSame('mal', $estado->tarea(now())['estado'], 'Nunca ha corrido');

        Artisan::call('pagos:vencer');
        $this->assertSame('2026-12-02 00:10:00', Configuracion::valor(EstadoSistemaService::TAREA));
        $this->assertSame('bien', $estado->tarea(now()->addHours(20))['estado']);
        $this->assertSame('aviso', $estado->tarea(now()->addDays(3))['estado'], 'El cron dejó de correr');
    }

    public function test_correo_de_prueba_y_aviso_si_el_correo_no_esta_configurado(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);
        $this->assertSame('mal', app(EstadoSistemaService::class)->correo()['estado']);

        $this->actingAs($this->superadmin)->postJson('/superadmin/sistema/correo-prueba')->assertOk()
            ->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'sin configurar'));

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.hostinger.com']);
        $this->assertSame('bien', app(EstadoSistemaService::class)->correo()['estado']);
        $this->postJson('/superadmin/sistema/correo-prueba')->assertOk()->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'creador@esat.test'));
        $this->assertSame(2, Auditoria::where('descripcion', 'like', 'Envió un correo de prueba%')->count());
    }

    public function test_modo_mantenimiento_deja_entrar_solo_al_superadmin_con_su_pase(): void
    {
        // Artisan también escribe framework/maintenance.php aun con el controlador de caché.
        $temporal = sys_get_temp_dir().'/esat-mantenimiento-'.bin2hex(random_bytes(12));
        mkdir($temporal.'/framework', 0700, true);
        app()->useStoragePath($temporal);
        $this->beforeApplicationDestroyed(function () use ($temporal) {
            rmdir($temporal.'/framework');
            rmdir($temporal);
        });
        $r = $this->actingAs($this->superadmin)->postJson('/superadmin/sistema/mantenimiento', ['activo' => true])->assertOk();
        $this->assertTrue(app()->maintenanceMode()->active());
        $pase = $r->json('bypass');
        $this->assertStringStartsWith('/', $pase);

        // Sin el pase, cualquiera ve la página de mantenimiento, sin el botón hacia el panel del Superadmin
        auth()->logout();
        $this->get('/login')->assertStatus(503)->assertDontSee('/superadmin');
        $this->actingAs($this->superadmin);
        // Con el pase (la cookie que deja), sigue entrando
        // (la cookie del pase no va cifrada; en las pruebas, las peticiones JSON solo mandan cookies con withCredentials)
        $cookie = $this->get($pase)->assertRedirect()->getCookie('laravel_maintenance', false);
        $this->withUnencryptedCookie('laravel_maintenance', $cookie->getValue())->get('/superadmin')->assertOk()->assertSee('está en mantenimiento');

        $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $cookie->getValue())
            ->postJson('/superadmin/sistema/mantenimiento', ['activo' => false])->assertOk();
        $this->assertFalse(app()->maintenanceMode()->active());
        $this->assertSame(2, Auditoria::where('descripcion', 'like', '%modo mantenimiento%')->count());
    }

    public function test_los_errores_del_registro_salen_del_mas_nuevo_al_mas_viejo(): void
    {
        $log = storage_path('logs/prueba-sistema.log');
        file_put_contents($log, "[2099-12-01 08:00:00] local.ERROR: Primer error de prueba\n#0 detalle\n"
            ."[2099-12-01 09:00:00] local.INFO: Esto no es error\n[2099-12-02 10:00:00] local.CRITICAL: Segundo error de prueba\n");
        try {
            $e = app(EstadoSistemaService::class)->errores(Carbon::parse('2099-12-02 12:00'));
            $mios = collect($e['ultimos'])->filter(fn ($x) => str_contains($x['mensaje'], 'de prueba'))->pluck('mensaje')->values()->all();
            $this->assertSame(['Segundo error de prueba', 'Primer error de prueba'], $mios);
        } finally {
            @unlink($log);
        }
    }
}
