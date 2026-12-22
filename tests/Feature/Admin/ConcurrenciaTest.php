<?php

namespace Tests\Feature\Admin;

use App\Models\Finanzas\Matricula;
use App\Models\Institucional\Configuracion;
use App\Models\Institucional\Sede;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use App\Services\Finanzas\PagoService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * M13: dos personas (o dos clics) haciendo lo mismo a la vez. SQLite no corre en paralelo, así que aquí se prueba lo que
 * lo hace seguro: cada servicio vuelve a revisar con la fila bloqueada (un segundo envío o un objeto desactualizado se
 * rechazan), la BD no admite dos matrículas vigentes, cada petición que escribe es una transacción y un choque de
 * índice único responde 409. Las carreras reales (dos procesos contra MariaDB) se corrieron el 11-11-2026: HALLAZGOS.md §10.
 */
class ConcurrenciaTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-11 10:00');
        $this->prepararSede();
        $this->actingAs($this->admin);
    }

    private function matricula(): Matricula
    {
        $grupo = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', null, 'activo', '2026-09-07');

        return $this->alIniciar($grupo, fn () => app(MatriculaService::class)->matricular(User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]), $grupo, null));
    }

    public function test_reintentos_y_dos_cajas_no_duplican_un_abono(): void
    {
        $m = $this->matricula();
        $url = "/admin/matriculas/{$m->id}/pagos";
        $datos = ['valor' => 50000, 'fecha_pago' => today()->toDateString(), 'metodo_pago' => 'Transferencia',
            'referencia' => 'TEST-123', 'operacion' => (string) \Illuminate\Support\Str::uuid()];
        $recibo = $this->postJson($url, $datos)->assertOk()->json('recibo');
        $this->postJson($url, $datos)->assertOk()->assertJsonPath('recibo', $recibo);
        $this->postJson($url, ['valor' => 40000] + $datos)->assertStatus(409);
        $datos['operacion'] = (string) \Illuminate\Support\Str::uuid();
        $this->postJson($url, ['referencia' => ' test-123 '] + $datos)->assertJsonValidationErrors('referencia');
        $this->assertSame(1, $m->recaudos()->count());
        $this->assertEquals(50000, $m->pagos()->sum('abonado'));
        app(PagoService::class)->anularRecaudo($m->recaudos()->sole(), 'Corregir caja');
        $this->postJson($url, $datos)->assertOk();
        $this->assertEquals(50000, $m->pagos()->sum('abonado'));
    }

    public function test_efectivo_permite_dos_abonos_reales_y_reintentar_el_ultimo_sin_deuda(): void
    {
        $m = $this->matricula();
        $url = "/admin/matriculas/{$m->id}/pagos";
        $datos = ['valor' => 100000, 'fecha_pago' => today()->toDateString(), 'metodo_pago' => 'Efectivo'];
        foreach ([1, 2] as $i) {
            $datos['operacion'] = (string) \Illuminate\Support\Str::uuid();
            $this->postJson($url, $datos)->assertOk();
        }
        $this->postJson($url, $datos)->assertOk();
        $this->assertSame(2, $m->recaudos()->count());
    }

    public function test_dos_traslados_desde_el_mismo_origen_dejan_una_lista(): void
    {
        $m = $this->matricula();
        $a = $this->grupo($m->programa, 'Mañana', null, 'planificacion', '2027-02-01');
        $b = $this->grupo($m->programa, 'Mañana', null, 'planificacion', '2027-02-02');
        $url = "/admin/matriculas/{$m->id}/grupo";
        $this->patchJson($url, ['curso_id' => $a->id, 'origen_id' => $m->curso_id])->assertOk();
        $this->patchJson($url, ['curso_id' => $b->id, 'origen_id' => $m->curso_id])->assertStatus(409);
        $this->assertSame($a->id, $m->fresh()->curso_id);
        $this->assertSame([$a->id], $m->estudiante->cursosComoEstudiante()->pluck('cursos.id')->all());
        $this->assertDatabaseHas('matricula_grupos', ['matricula_id' => $m->id, 'curso_id' => $a->id, 'hasta' => null]);
    }

    public function test_el_control_de_consistencia_detecta_una_lista_sobrante_sin_corregirla(): void
    {
        $m = $this->matricula();
        $this->artisan('esat:consistencia')->assertExitCode(0);
        $otro = $this->grupo($m->programa, 'Mañana', null, 'planificacion', '2027-02-01');
        $m->estudiante->cursosComoEstudiante()->attach($otro->id);
        $this->artisan('esat:consistencia')->expectsOutput('Vínculos de lista sin matrícula que los justifique · 1')->assertExitCode(1);
        $this->assertDatabaseHas('curso_estudiante', ['curso_id' => $otro->id, 'estudiante_id' => $m->estudiante_id]);
    }

    public function test_un_segundo_envio_no_crea_otra_matricula_vigente(): void
    {
        $m = $this->matricula();
        $this->expectException(ValidationException::class);
        $this->alIniciar($m->curso, fn () => app(MatriculaService::class)->matricular($m->estudiante, $m->curso, null));
    }

    public function test_la_bd_no_admite_dos_matriculas_vigentes_del_mismo_estudiante(): void
    {
        $m = $this->matricula();
        $this->expectException(UniqueConstraintViolationException::class);
        Matricula::create(['codigo' => 'EST-2026-9999', 'estudiante_id' => $m->estudiante_id, 'programa_id' => $m->programa_id, 'curso_id' => $m->curso_id,
            'sede_id' => $m->sede_id, 'estado' => 'aplazado', 'fecha_inicio' => today()]);
    }

    public function test_una_matricula_que_ya_no_esta_vigente_no_cuenta(): void
    {
        $m = $this->matricula();
        app(MatriculaService::class)->cambiarEstado($m, 'retirado', today(), 'Cambio de ciudad');
        $nueva = $this->alIniciar($m->curso, fn () => app(MatriculaService::class)->matricular($m->estudiante, $m->curso, null));   // vuelve con otra matrícula
        $this->assertSame('activo', $nueva->estado);
    }

    public function test_un_cambio_de_estado_sobre_datos_viejos_se_rechaza(): void
    {
        $m = $this->matricula();
        $vieja = Matricula::find($m->id);                                   // la pantalla de otra persona
        app(MatriculaService::class)->cambiarEstado($m, 'retirado', today(), 'Cambio de ciudad');

        $this->expectException(ValidationException::class);
        app(MatriculaService::class)->cambiarEstado($vieja, 'aplazado', today(), 'Viaje');
    }

    public function test_el_mismo_cambio_de_programa_dos_veces_crea_una_sola_matricula(): void
    {
        $m = $this->matricula();
        // Una carrera nueva se empieza en un grupo que todavía no empieza
        $otro = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', null, 'activo', today()->addWeek()->toDateString());
        $vieja = Matricula::find($m->id);
        app(MatriculaService::class)->cambiarPrograma($m, $otro, 'Prefiere el otro programa');

        try {
            app(MatriculaService::class)->cambiarPrograma($vieja, $otro, 'Prefiere el otro programa');
            $this->fail('El segundo cambio de programa debía rechazarse');
        } catch (ValidationException) {
        }
        $this->assertSame(1, Matricula::where('estudiante_id', $m->estudiante_id)->where('estado', 'activo')->count());
    }

    public function test_el_mismo_pago_no_se_anula_dos_veces(): void
    {
        $m = $this->matricula();
        $pagos = app(PagoService::class);
        $r = $pagos->registrarPago($m, 100000, ['fecha_pago' => '2026-11-10', 'metodo_pago' => 'Efectivo']);
        $vieja = $r->fresh();
        $pagos->anularRecaudo($r, 'Error de digitación');

        $this->expectException(ValidationException::class);
        $pagos->anularRecaudo($vieja, 'Error de digitación');
    }

    public function test_cada_peticion_que_escribe_es_una_transaccion(): void
    {
        Route::middleware(['web', 'auth', 'transaccion'])->group(function () {
            Route::post('/_prueba/escribe-y-falla', function () {
                Sede::create(['nombre' => 'A medias', 'departamento' => 'Cundinamarca', 'ciudad' => 'Sasaima', 'direccion' => 'Calle 1 # 2-3']);

                return response()->json(['message' => 'Algo salió mal después de escribir'], 422);
            });
            Route::post('/_prueba/escribe-y-revienta', function () {
                Sede::create(['nombre' => 'Rota', 'departamento' => 'Cundinamarca', 'ciudad' => 'Sasaima', 'direccion' => 'Calle 1 # 2-3']);
                throw new \RuntimeException('falla');
            });
            Route::post('/_prueba/escribe-bien', function () {
                Sede::create(['nombre' => 'Completa', 'departamento' => 'Cundinamarca', 'ciudad' => 'Sasaima', 'direccion' => 'Calle 1 # 2-3']);

                return response()->json(['mensaje' => 'ok']);
            });
        });

        $this->postJson('/_prueba/escribe-y-falla')->assertStatus(422);
        $this->postJson('/_prueba/escribe-y-revienta')->assertStatus(500);
        $this->postJson('/_prueba/escribe-bien')->assertOk();
        $this->assertSame(['Completa'], Sede::whereIn('nombre', ['A medias', 'Rota', 'Completa'])->pluck('nombre')->all());
    }

    public function test_un_choque_de_indice_unico_avisa_en_vez_de_error_500(): void
    {
        Configuracion::guardar('ya_existe', 1);
        Route::middleware(['web', 'auth'])->post('/_prueba/duplica', fn () => Configuracion::create(['clave' => 'ya_existe', 'valor' => '2']));

        $this->postJson('/_prueba/duplica')->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'Recarga la página'));
    }

    public function test_los_consecutivos_no_se_repiten(): void
    {
        $codigos = collect(range(1, 3))->map(fn () => $this->matricula()->codigo);
        $this->assertSame(['EST-2026-0001', 'EST-2026-0002', 'EST-2026-0003'], $codigos->all());
        $this->assertSame(1, Configuracion::where('clave', 'codigo_matricula')->count());
    }
}
