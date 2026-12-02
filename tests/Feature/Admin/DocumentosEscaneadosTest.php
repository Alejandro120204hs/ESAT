<?php

namespace Tests\Feature\Admin;

use App\Models\Academico\DocenteDocumento;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Documentos escaneados (decidido con el usuario el 02-12-2026): el estudiante y el docente los suben desde su panel (PDF,
 * JPG o PNG de hasta 5 MB), quedan "en revisión" y la administración de la sede (o el Admin) los aprueba o los rechaza con
 * motivo. Se siguen pudiendo entregar en papel. Sin todos aprobados el estudiante no se matricula.
 */
class DocumentosEscaneadosTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private User $estudiante;
    private User $docente;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
        Storage::fake('local');
        $this->prepararSede();
        $this->estudiante = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'fecha_nacimiento' => '2000-01-01']);
        $this->estudiante->documentos()->createMany(array_map(fn ($d) => ['documento' => $d], EstudianteDocumento::REQUERIDOS));
        $this->docente = $this->docente();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function doc(int $i = 0): EstudianteDocumento
    {
        return $this->estudiante->documentos()->orderBy('id')->get()[$i];
    }

    private function subir(EstudianteDocumento $d, ?UploadedFile $f = null, ?User $quien = null)
    {
        return $this->actingAs($quien ?? $this->estudiante)->post("/estudiante/documentos/{$d->id}",
            ['archivo' => $f ?? UploadedFile::fake()->create('cedula.pdf', 300, 'application/pdf')], ['Accept' => 'application/json']);
    }

    public function test_el_estudiante_sube_queda_en_revision_y_la_administracion_lo_aprueba(): void
    {
        $this->actingAs($this->estudiante)->get('/estudiante/documentos')->assertOk()->assertSee('Mis documentos')->assertSee('Falta');
        $this->subir($this->doc())->assertOk();
        $d = $this->doc()->fresh();
        $this->assertSame('en_revision', $d->estado());
        Storage::disk('local')->assertExists($d->archivo_path);
        $this->get("/estudiante/documentos/{$d->id}/archivo")->assertOk();

        // La administración lo ve por revisar, lo descarga y lo aprueba
        $this->actingAs($this->admin)->get("/admin/estudiantes/{$this->estudiante->id}/documentos/{$d->id}/archivo")->assertOk();
        $this->patchJson("/admin/estudiantes/{$this->estudiante->id}/documentos/{$d->id}/revision", ['aprobar' => true])->assertOk()
            ->assertJsonPath('documento.estado', 'aprobado');
        $this->assertNotNull($d->fresh()->entregado_en);
        $this->assertSame($this->admin->id, $d->fresh()->revisado_por);
        // Aprobado ya no se cambia desde el panel
        $this->subir($this->doc())->assertJsonValidationErrors(['archivo' => 'ya está aprobado']);
        $this->assertTrue(Auditoria::where('descripcion', 'like', 'Aprobó «%')->exists());
    }

    public function test_rechazar_pide_motivo_y_el_estudiante_sube_otro(): void
    {
        $this->subir($this->doc(1))->assertOk();
        $d = $this->doc(1);
        $url = "/admin/estudiantes/{$this->estudiante->id}/documentos/{$d->id}/revision";
        $this->actingAs($this->admin)->patchJson($url, ['aprobar' => false])->assertJsonValidationErrors('motivo');
        $this->patchJson($url, ['aprobar' => false, 'motivo' => 'La foto está borrosa'])->assertOk()->assertJsonPath('documento.estado', 'rechazado');
        $this->patchJson($url, ['aprobar' => true])->assertJsonValidationErrors('revision');   // ya no espera revisión

        $viejo = $d->fresh()->archivo_path;
        $this->actingAs($this->estudiante)->get('/estudiante/documentos')->assertSee('La foto está borrosa');
        $this->subir($d->fresh(), UploadedFile::fake()->image('certificado.jpg'))->assertOk();
        $this->assertSame('en_revision', $d->fresh()->estado());
        $this->assertNull($d->fresh()->motivo_rechazo);
        Storage::disk('local')->assertMissing($viejo);
    }

    public function test_archivos_permitidos_y_quien_puede_verlos(): void
    {
        $this->subir($this->doc(), UploadedFile::fake()->create('virus.exe', 10))->assertJsonValidationErrors('archivo');
        $this->subir($this->doc(), UploadedFile::fake()->create('grande.pdf', 6000, 'application/pdf'))->assertJsonValidationErrors(['archivo' => '5 MB']);
        $this->subir($this->doc())->assertOk();
        $d = $this->doc();

        // Otro estudiante no sube ni ve el documento ajeno; otra sede tampoco
        $otro = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]);
        $this->subir($d, null, $otro)->assertForbidden();
        $this->actingAs($otro)->get("/estudiante/documentos/{$d->id}/archivo")->assertNotFound();
        $otraSede = User::factory()->create(['role' => 'admin', 'sede_id' => $this->otraSede()->id]);
        $this->actingAs($otraSede)->get("/admin/estudiantes/{$this->estudiante->id}/documentos/{$d->id}/archivo")->assertNotFound();
        $this->patchJson("/admin/estudiantes/{$this->estudiante->id}/documentos/{$d->id}/revision", ['aprobar' => true])->assertNotFound();
    }

    public function test_en_papel_sigue_sirviendo_y_cierra_la_revision_pendiente(): void
    {
        $this->subir($this->doc())->assertOk();
        $d = $this->doc();
        $this->actingAs($this->admin)->patchJson("/admin/estudiantes/{$this->estudiante->id}/documentos/{$d->id}", ['entregado' => true])->assertOk();
        $this->assertSame('aprobado', $d->fresh()->estado());
        $this->assertNotNull($d->fresh()->revisado_en);
        // Uno sin archivo, en papel
        $this->patchJson("/admin/estudiantes/{$this->estudiante->id}/documentos/{$this->doc(2)->id}", ['entregado' => true])->assertOk();
        $this->assertTrue($this->doc(2)->datos()['papel']);
    }

    public function test_sin_todos_aprobados_no_se_matricula(): void
    {
        $grupo = $this->grupo($this->programa(), 'Mañana', $this->docente, 'activo', '2026-12-07');
        foreach ([0, 1, 2] as $i) {
            $this->subir($this->doc($i))->assertOk();
        }
        // Subidos pero sin aprobar: todavía no
        $this->actingAs($this->admin)->postJson('/admin/matriculas', ['estudiante_id' => $this->estudiante->id, 'curso_id' => $grupo->id])
            ->assertJsonValidationErrors('estudiante_id');
        foreach ([0, 1, 2] as $i) {
            $this->patchJson("/admin/estudiantes/{$this->estudiante->id}/documentos/{$this->doc($i)->id}/revision", ['aprobar' => true])->assertOk();
        }
        $this->postJson('/admin/matriculas', ['estudiante_id' => $this->estudiante->id, 'curso_id' => $grupo->id])->assertOk();
    }

    public function test_el_inicio_de_la_administracion_avisa_los_documentos_por_revisar(): void
    {
        $this->subir($this->doc())->assertOk();
        $this->actingAs($this->docente)->post('/docente/documentos', ['documento' => 'RUT', 'archivo' => UploadedFile::fake()->create('rut.pdf', 100, 'application/pdf')],
            ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($this->admin)->get('/admin')->assertOk()->assertSee('2 documentos por revisar')->assertSee('1 de estudiantes · 1 de docentes');
    }

    public function test_el_docente_sube_sus_documentos_y_la_administracion_los_revisa(): void
    {
        $subir = fn (array $datos) => $this->actingAs($this->docente)->post('/docente/documentos',
            $datos + ['archivo' => UploadedFile::fake()->create('doc.pdf', 200, 'application/pdf')], ['Accept' => 'application/json']);
        $this->actingAs($this->docente)->get('/docente/documentos')->assertOk()->assertSee('Mis documentos')->assertSee('Hoja de vida');

        // Los antecedentes piden la fecha del documento (vencen al año)
        $subir(['documento' => 'Antecedentes judiciales (Policía)'])->assertJsonValidationErrors('fecha');
        $subir(['documento' => 'Antecedentes judiciales (Policía)', 'fecha' => '2026-11-20'])->assertOk();
        $subir(['documento' => 'Hoja de vida'])->assertOk();
        $lista = collect(DocenteDocumento::de($this->docente->documentosDocente()->get(), today())['lista'])->keyBy('nombre');
        $this->assertSame('en_revision', $lista['Hoja de vida']['estado']);

        $ant = DocenteDocumento::where('documento', 'Antecedentes judiciales (Policía)')->first();
        $this->actingAs($this->admin)->get("/admin/docentes/{$this->docente->id}/documentos/{$ant->id}/archivo")->assertOk();
        $r = $this->patchJson("/admin/docentes/{$this->docente->id}/documentos/{$ant->id}/revision", ['aprobar' => true])->assertOk();
        $ant = collect($r->json('documentos.lista'))->firstWhere('nombre', 'Antecedentes judiciales (Policía)');
        $this->assertSame(['recibido', '2026-11-20', '2027-11-20'], [$ant['estado'], $ant['fecha'], $ant['vence']]);
        // Recibido y vigente: no se cambia desde el panel
        $subir(['documento' => 'Antecedentes judiciales (Policía)', 'fecha' => '2026-11-25'])->assertJsonValidationErrors(['archivo' => 'recibido y vigente']);

        $hoja = DocenteDocumento::where('documento', 'Hoja de vida')->first();
        $this->actingAs($this->admin)->patchJson("/admin/docentes/{$this->docente->id}/documentos/{$hoja->id}/revision", ['aprobar' => false, 'motivo' => 'Falta la segunda página'])->assertOk();
        $this->actingAs($this->docente)->get('/docente/documentos')->assertSee('Falta la segunda página');
        // Otro docente no ve el archivo ajeno
        $this->actingAs($this->docente())->get("/docente/documentos/{$hoja->id}/archivo")->assertNotFound();
    }
}
