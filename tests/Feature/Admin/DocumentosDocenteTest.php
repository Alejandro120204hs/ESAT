<?php

namespace Tests\Feature\Admin;

use App\Models\Academico\DocenteDocumento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Documentos de la contratación del docente (decidido con el usuario el 01-12-2026): la administración de la sede marca cada
 * uno como recibido (con su fecha), pendiente o "no aplica"; los antecedentes vencen al año; faltar alguno solo avisa.
 */
class DocumentosDocenteTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private User $docente;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->prepararSede();
        $this->docente = $this->docente();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function marcar(array $datos, ?User $quien = null)
    {
        return $this->actingAs($quien ?? $this->admin)->patchJson("/admin/docentes/{$this->docente->id}/documentos", $datos);
    }

    public function test_marcar_documentos_y_los_antecedentes_vencen_al_anio(): void
    {
        $total = count(DocenteDocumento::LISTA);
        $this->actingAs($this->admin)->get('/admin/docentes')->assertOk()
            ->assertViewHas('docentes', fn ($ds) => $ds->first()['documentos']['faltan'] === $total);

        $this->marcar(['documento' => 'Hoja de vida', 'estado' => 'recibido', 'fecha' => '2026-12-01'])->assertOk()
            ->assertJsonPath('documentos.faltan', $total - 1);
        // Un antecedente de hace más de un año ya está vencido: no se recibe (auditoría general)
        $this->marcar(['documento' => 'Antecedentes judiciales (Policía)', 'estado' => 'recibido', 'fecha' => '2025-11-20'])
            ->assertJsonValidationErrors(['fecha' => 'ya venció']);
        // La tarjeta profesional puede no aplicar; la hoja de vida no
        $this->marcar(['documento' => 'Tarjeta profesional', 'estado' => 'no_aplica'])->assertOk()->assertJsonPath('documentos.faltan', $total - 2);
        $this->marcar(['documento' => 'Hoja de vida', 'estado' => 'no_aplica'])->assertJsonValidationErrors('estado');
        // Fecha futura o sin fecha: no
        $this->marcar(['documento' => 'RUT', 'estado' => 'recibido', 'fecha' => '2026-12-10'])->assertJsonValidationErrors('fecha');
        $this->marcar(['documento' => 'RUT', 'estado' => 'recibido'])->assertJsonValidationErrors('fecha');
        // Volver a pendiente
        $this->marcar(['documento' => 'Hoja de vida', 'estado' => 'pendiente'])->assertOk()->assertJsonPath('documentos.faltan', $total - 1);

        // El Inicio de la administración avisa
        $this->actingAs($this->admin)->get('/admin')->assertOk()->assertSee('docente con documentos pendientes');

        // Uno vigente vence al año de su fecha
        $this->marcar(['documento' => 'Antecedentes judiciales (Policía)', 'estado' => 'recibido', 'fecha' => '2026-11-20'])->assertOk()
            ->assertJsonPath('documentos.vencidos', 0);
        Carbon::setTestNow('2027-11-21 10:00:00');
        $this->actingAs($this->admin)->get('/admin/docentes')->assertOk()
            ->assertViewHas('docentes', fn ($ds) => $ds->first()['documentos']['vencidos'] === 1);
    }

    public function test_solo_la_administracion_de_su_sede(): void
    {
        $otra = User::factory()->create(['role' => 'admin', 'sede_id' => $this->otraSede()->id]);
        $this->marcar(['documento' => 'Hoja de vida', 'estado' => 'recibido', 'fecha' => '2026-12-01'], $otra)->assertNotFound();
        $this->actingAs($this->docente)->patchJson("/admin/docentes/{$this->docente->id}/documentos", ['documento' => 'Hoja de vida', 'estado' => 'pendiente'])->assertForbidden();
    }
}
