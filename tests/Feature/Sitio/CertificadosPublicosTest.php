<?php

namespace Tests\Feature\Sitio;

use App\Models\Academico\Certificado;
use App\Models\Finanzas\Matricula;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Admin\DatosAcademicos;
use Tests\TestCase;

/**
 * Consulta pública de certificados (decidido con el usuario el 09-12-2026): con el número de documento, las carreras
 * terminadas y el diploma para descargar por un enlace firmado que vence, sin iniciar sesión.
 */
class CertificadosPublicosTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private User $estudiante;
    private Matricula $graduada;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:00:00');
        Storage::fake('local');
        $this->prepararSede();
        $this->estudiante = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'numero_documento' => '1070123456',
            'nombres' => 'Laura Sofía', 'apellidos' => 'Pérez Gómez']);
        $p = $this->programa();
        $viejo = $this->grupo($p, 'Mañana', null, 'activo', '2024-02-05');
        $this->graduada = $this->alIniciar($viejo, fn () => app(MatriculaService::class)->matricular($this->estudiante, $viejo, null));
        $viejo->update(['estado' => 'finalizado']);
        $this->graduada->update(['estado' => 'graduado', 'estado_fecha' => '2025-02-10']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function subirDiploma(): Certificado
    {
        $this->actingAs($this->admin)->post("/admin/matriculas/{$this->graduada->id}/certificado",
            ['archivo' => UploadedFile::fake()->create('diploma.pdf', 300, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        auth()->logout();

        return Certificado::sole();
    }

    public function test_la_pagina_abre_sin_sesion_y_el_sitio_la_enlaza(): void
    {
        $this->get('/certificados')->assertOk()->assertSee('Consulta tu')->assertSee('Número de documento');
        $this->get('/')->assertOk()->assertSee(route('certificados'), false);
    }

    public function test_con_el_documento_muestra_la_carrera_y_descarga_el_diploma(): void
    {
        $c = $this->subirDiploma();

        $r = $this->post('/certificados', ['documento' => '1.070.123.456'])->assertOk()
            ->assertSee('Laura Sofía Pérez Gómez')->assertSee($this->graduada->programa->nombre)->assertSee($c->numero)->assertSee('Descargar diploma');

        $url = $r->viewData('consulta')['terminadas'][0]['url'];
        $this->get($url)->assertOk()->assertDownload('diploma.pdf');
    }

    public function test_la_descarga_exige_el_enlace_firmado_y_vence(): void
    {
        $c = $this->subirDiploma();

        $this->get("/certificados/{$c->id}/descargar")->assertForbidden();
        $url = URL::temporarySignedRoute('certificados.descargar', now()->addMinutes(30), $c);
        Carbon::setTestNow(now()->addMinutes(31));
        $this->get($url)->assertForbidden();
    }

    public function test_graduado_sin_diploma_cargado_y_cuenta_desactivada(): void
    {
        $this->estudiante->update(['activo' => false]);

        $this->post('/certificados', ['documento' => '1070123456'])->assertOk()
            ->assertSee($this->graduada->programa->nombre)->assertSee('Diploma por cargar')->assertDontSee('Descargar diploma');
    }

    public function test_sin_carreras_terminadas_no_dice_si_la_persona_existe(): void
    {
        $vigente = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'numero_documento' => '1070999888', 'nombres' => 'Mario']);
        $docente = User::factory()->create(['role' => 'docente', 'sede_id' => $this->sede->id, 'numero_documento' => '80111222', 'nombres' => 'Rocío']);

        foreach (['1070999888', '80111222', '5555555555'] as $doc) {
            $this->post('/certificados', ['documento' => $doc])->assertOk()->assertSee('No encontramos certificados')
                ->assertDontSee('Mario')->assertDontSee('Rocío');
        }
    }

    public function test_valida_el_documento_y_limita_las_consultas(): void
    {
        $this->post('/certificados', ['documento' => ''])->assertSessionHasErrors('documento');
        $this->post('/certificados', ['documento' => "1070'; DROP"])->assertSessionHasErrors('documento');

        for ($i = 0; $i < 8; $i++) {
            $this->post('/certificados', ['documento' => '1070123456']);
        }
        $this->post('/certificados', ['documento' => '1070123456'])->assertStatus(429);
    }
}
