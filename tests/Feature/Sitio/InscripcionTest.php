<?php

namespace Tests\Feature\Sitio;

use App\Models\Academico\Inscripcion;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Admin\DatosAcademicos;
use Tests\TestCase;

/**
 * Inscripción en línea (03-12-2026): crea la cuenta del estudiante y su inscripción (carrera, sede y jornada de la oferta
 * real), inicia su sesión, la administración la ve y al matricularlo queda atendida.
 */
class InscripcionTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private $programa;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->prepararSede();
        $this->programa = $this->programa(['Mañana', 'Noche']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function datos(array $cambios = []): array
    {
        return array_replace_recursive([
            'programa_id' => $this->programa->id, 'sede_id' => $this->sede->id, 'jornada' => 'Noche',
            'nombres' => 'Valentina', 'apellidos' => 'Gómez Ruiz', 'tipo_documento' => 'CC', 'numero_documento' => '1070612345',
            'fecha_expedicion' => '2025-06-01', 'departamento_expedicion' => 'Cundinamarca', 'lugar_expedicion' => 'Sasaima',
            'fecha_nacimiento' => '2007-05-14', 'genero' => 'femenino', 'departamento_nacimiento' => 'Cundinamarca', 'lugar_nacimiento' => 'Villeta',
            'telefono' => '3104567890', 'email' => 'valentina.gomez@gmail.com', 'direccion' => 'Calle 5 # 3-20',
            'departamento_residencia' => 'Cundinamarca', 'ciudad_residencia' => 'Sasaima',
            'contacto' => ['nombre' => 'Martha Ruiz', 'celular' => '3127654321', 'parentesco' => 'Madre'],
            'acepto' => true,
        ], $cambios);
    }

    public function test_la_pagina_ofrece_las_carreras_reales_con_sus_sedes_y_jornadas(): void
    {
        $this->grupo($this->programa, 'Noche', null, 'planificacion', '2027-02-08');
        $this->get('/inscripcion')->assertOk()->assertSee($this->programa->nombre, false)->assertSee('2027-02-08')->assertSee('Sede de prueba');
    }

    public function test_crea_la_cuenta_y_la_inscripcion_e_inicia_la_sesion(): void
    {
        $this->postJson('/inscripcion', $this->datos())->assertOk()->assertJsonPath('usuario', 'valentina.gomez@gmail.com');

        $e = User::where('numero_documento', '1070612345')->sole();
        $this->assertSame('estudiante', $e->role->value);
        $this->assertSame($this->sede->id, $e->sede_id);
        $this->assertAuthenticatedAs($e);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('1070612345', $e->password));
        $this->assertSame(3, $e->documentos()->count());
        $this->assertNotNull($e->contactoEmergencia);
        $this->assertDatabaseHas('inscripciones', ['estudiante_id' => $e->id, 'programa_id' => $this->programa->id, 'jornada' => 'Noche', 'estado' => 'pendiente']);

        // Ya con sesión, su panel muestra la inscripción
        $this->get('/estudiante')->assertOk()->assertSee('"inscripcion":{', false);
    }

    public function test_no_inscribe_fuera_de_la_oferta_ni_con_datos_que_ya_tienen_cuenta(): void
    {
        $this->postJson('/inscripcion', $this->datos(['jornada' => 'Tarde']))->assertJsonValidationErrors(['jornada']);
        $this->postJson('/inscripcion', $this->datos(['sede_id' => $this->otraSede()->id]))->assertJsonValidationErrors(['sede_id']);
        $this->postJson('/inscripcion', $this->datos(['acepto' => false]))->assertJsonValidationErrors(['acepto']);
        $this->postJson('/inscripcion', $this->datos(['email' => $this->admin->email]))->assertJsonValidationErrors(['email']);
        $this->postJson('/inscripcion', $this->datos(['numero_documento' => $this->admin->numero_documento]))->assertJsonValidationErrors(['numero_documento']);
        $this->assertSame(0, Inscripcion::count());
        $this->assertGuest();
    }

    public function test_cambiar_de_carrera_al_matricular_exige_confirmar_el_destino(): void
    {
        $this->postJson('/inscripcion', $this->datos())->assertOk();
        auth()->logout();
        $e = User::where('numero_documento', '1070612345')->sole();
        $e->documentos()->update(['entregado_en' => now()]);
        $otra = $this->programa(['Noche']);
        $grupo = $this->grupo($otra, 'Noche', null, 'planificacion', '2027-02-08');
        $datos = ['estudiante_id' => $e->id, 'curso_id' => $grupo->id];
        $this->actingAs($this->admin)->postJson('/admin/matriculas', $datos)->assertJsonValidationErrors('curso_id');
        $this->postJson('/admin/matriculas', $datos + ['carrera_confirmada' => $otra->id])->assertOk();
        $this->assertSame($this->programa->id, Inscripcion::sole()->programa_id);
        $this->assertSame($otra->id, $e->matriculas()->sole()->programa_id);
    }

    public function test_cambiar_jornada_exige_confirmar_la_del_grupo(): void
    {
        $this->postJson('/inscripcion', $this->datos())->assertOk();
        auth()->logout();
        $e = User::where('numero_documento', '1070612345')->sole();
        $e->documentos()->update(['entregado_en' => now()]);
        $grupo = $this->grupo($this->programa, 'Mañana', null, 'planificacion', '2027-02-08');
        $this->actingAs($this->admin);
        $datos = ['estudiante_id' => $e->id, 'curso_id' => $grupo->id];
        foreach ([null, 'Tarde'] as $confirmada) {
            $this->postJson('/admin/matriculas', $datos + ['jornada_confirmada' => $confirmada])
                ->assertUnprocessable()->assertJsonValidationErrors('curso_id');
        }
        $this->assertDatabaseMissing('matriculas', ['estudiante_id' => $e->id]);
        $this->assertSame('pendiente', Inscripcion::sole()->estado);
        $this->postJson('/admin/matriculas', $datos + ['jornada_confirmada' => 'Mañana'])->assertOk();
        $this->assertDatabaseHas('matriculas', $datos);
        $this->assertSame('matriculada', Inscripcion::sole()->estado);
    }

    public function test_la_administracion_la_ve_y_al_matricular_queda_atendida(): void
    {
        $this->postJson('/inscripcion', $this->datos())->assertOk();
        auth()->logout();
        $e = User::where('numero_documento', '1070612345')->sole();

        $this->actingAs($this->admin)->get('/admin')->assertSee('1 inscripción en línea por atender');
        $this->get('/admin/matriculas')->assertSee('"inscripcion":{', false);

        $e->documentos()->update(['entregado_en' => now()]);
        $grupo = $this->grupo($this->programa, 'Noche', null, 'planificacion', '2027-02-08');
        app(MatriculaService::class)->matricular($e->fresh(), $grupo, null);
        $this->assertSame('matriculada', Inscripcion::sole()->estado);
        $this->get('/admin')->assertDontSee('inscripción en línea por atender');
    }

    public function test_la_administracion_la_descarta_con_motivo_y_el_estudiante_lo_ve(): void
    {
        $this->postJson('/inscripcion', $this->datos())->assertOk();
        auth()->logout();
        $e = User::where('numero_documento', '1070612345')->sole();
        $i = Inscripcion::sole();
        $url = "/admin/matriculas/inscripciones/{$i->id}/descartar";

        // El motivo es obligatorio
        $this->actingAs($this->admin)->patchJson($url, ['motivo' => ' '])->assertJsonValidationErrors(['motivo']);
        $this->patchJson($url, ['motivo' => 'No respondió en dos semanas'])->assertOk();

        $i->refresh();
        $this->assertSame('descartada', $i->estado);
        $this->assertSame('No respondió en dos semanas', $i->motivo);
        $this->assertSame($this->admin->id, $i->atendido_por);
        $this->assertDatabaseHas('auditorias', ['entidad_tipo' => 'User', 'entidad_id' => $e->id, 'sede_id' => $this->sede->id]);
        $this->get('/admin')->assertDontSee('inscripción en línea por atender');
        // Una ya atendida no se vuelve a descartar
        $this->patchJson($url, ['motivo' => 'Otra vez'])->assertJsonValidationErrors(['motivo']);

        // El estudiante conserva su cuenta y ve el motivo en su panel
        $this->actingAs($e->fresh())->get('/estudiante')->assertOk()
            ->assertSee('"estado":"descartada","motivo":"No respondi', false);

        // Si después lo matriculan, la descartada ya no se le muestra
        $e->documentos()->update(['entregado_en' => now()]);
        Carbon::setTestNow('2026-12-04 10:00:00');
        app(MatriculaService::class)->matricular($e->fresh(), $this->grupo($this->programa, 'Noche', null, 'planificacion', '2027-02-08'), null);
        $this->get('/estudiante')->assertOk()->assertSee('"inscripcion":null', false);
    }

    public function test_otra_sede_no_descarta_la_inscripcion(): void
    {
        $this->postJson('/inscripcion', $this->datos())->assertOk();
        auth()->logout();
        $otra = $this->otraSede();
        $admin = User::factory()->create(['role' => 'admin', 'sede_id' => $otra->id]);

        $this->actingAs($admin)->patchJson('/admin/matriculas/inscripciones/'.Inscripcion::sole()->id.'/descartar', ['motivo' => 'No es de esta sede'])
            ->assertForbidden();
        $this->assertSame('pendiente', Inscripcion::sole()->estado);
    }
}
