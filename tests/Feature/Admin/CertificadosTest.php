<?php

namespace Tests\Feature\Admin;

use App\Models\Academico\Certificado;
use App\Models\Finanzas\Matricula;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Diplomas de grado (decidido con el usuario el 03-12-2026): la administración sube el diploma firmado de una carrera
 * terminada; el estudiante lo descarga desde su panel.
 */
class CertificadosTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private User $estudiante;
    private Matricula $graduada;
    private Matricula $vigente;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
        Storage::fake('local');
        $this->prepararSede();
        $this->estudiante = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'numero_documento' => '1070123456']);
        $p = $this->programa();
        $viejo = $this->grupo($p, 'Mañana', null, 'activo', '2024-02-05');
        $this->graduada = $this->alIniciar($viejo, fn () => app(MatriculaService::class)->matricular($this->estudiante, $viejo, null));
        $viejo->update(['estado' => 'finalizado']);
        $this->graduada->update(['estado' => 'graduado', 'estado_fecha' => '2025-02-10']);
        $nuevo = $this->grupo($this->programa(), 'Tarde', null, 'planificacion', '2027-01-11');
        $this->vigente = app(MatriculaService::class)->matricular($this->estudiante, $nuevo, null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function subir(Matricula $m, ?User $quien = null, ?UploadedFile $f = null)
    {
        return $this->actingAs($quien ?? $this->admin)->post("/admin/matriculas/{$m->id}/certificado",
            ['archivo' => $f ?? UploadedFile::fake()->create('diploma.pdf', 400, 'application/pdf')], ['Accept' => 'application/json']);
    }

    public function test_la_administracion_sube_el_diploma_con_numero_y_lo_reemplaza(): void
    {
        $this->subir($this->graduada)->assertOk()->assertJsonPath('certificado.numero', 'CG-2026-00001');
        $c = Certificado::sole();
        $this->assertSame('2025-02-10', $c->fecha_grado->toDateString());
        Storage::disk('local')->assertExists($c->archivo_path);
        $viejo = $c->archivo_path;

        // Reemplazar conserva el número; el archivo viejo se borra
        $this->subir($this->graduada, null, UploadedFile::fake()->image('diploma-firmado.jpg'))->assertOk();
        $this->assertSame($c->numero, $c->fresh()->numero);
        Storage::disk('local')->assertMissing($viejo);
        $this->get("/admin/matriculas/{$this->graduada->id}/certificado")->assertOk();
    }

    public function test_solo_carreras_terminadas_archivos_permitidos_y_su_sede(): void
    {
        $this->subir($this->vigente)->assertJsonValidationErrors(['archivo' => 'carrera terminada']);
        $this->subir($this->graduada, null, UploadedFile::fake()->create('virus.exe', 10))->assertJsonValidationErrors('archivo');
        $otra = User::factory()->create(['role' => 'admin', 'sede_id' => $this->otraSede()->id]);
        $this->subir($this->graduada, $otra)->assertNotFound();
        $this->assertSame(0, Certificado::count());
    }

    public function test_el_estudiante_ve_sus_carreras_terminadas_y_descarga_su_diploma(): void
    {
        $this->actingAs($this->estudiante)->get('/estudiante/certificados')->assertOk()
            ->assertSee('1 carrera terminada')->assertSee('todavía no ha subido tu diploma')->assertSee('Cursando ahora');
        $this->subir($this->graduada)->assertOk();
        $c = Certificado::sole();
        $this->actingAs($this->estudiante)->get('/estudiante/certificados')->assertSee($c->numero)->assertSee('Descargar diploma');
        $this->get("/estudiante/certificados/{$c->id}/archivo")->assertOk();

        // Otro estudiante no lo descarga
        $otro = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]);
        $this->actingAs($otro)->get("/estudiante/certificados/{$c->id}/archivo")->assertNotFound();
        // El Admin sí, desde su panel
        $this->actingAs(User::factory()->create(['role' => 'admin_general', 'sede_id' => null]))->get("/general/certificados/{$c->id}/archivo")->assertOk();
    }

    public function test_ya_no_hay_pagina_publica_de_verificacion(): void
    {
        $this->get('/verificar?codigo=ABCD234567')->assertNotFound();
    }
}
