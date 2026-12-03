<?php

namespace Tests\Feature\Docente;

use App\Models\Academico\Actividad;
use App\Models\Academico\Asistencia;
use App\Models\Academico\Curso;
use App\Models\Academico\CursoDocentePeriodo;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Finanzas\Matricula;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use App\Services\Academico\PanelDocenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Admin\DatosAcademicos;
use Tests\TestCase;

/**
 * El docente que deja un grupo lo sigue viendo como solo consulta (decidido con el usuario el 01-12-2026). Grupo de lunes
 * y miércoles desde el lunes 5-oct-2026 con Ríos; el miércoles 4-nov la secretaría se lo pasa a Gómez.
 */
class DocenteAnteriorTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private User $rios;
    private User $gomez;
    private Curso $grupo;
    private Matricula $laura;

    protected function setUp(): void
    {
        parent::setUp();
        config(['academico.festivos' => false]);
        Storage::fake('local');
        Carbon::setTestNow('2026-10-05 06:00');
        $this->prepararSede();
        $p = $this->programa(['Mañana'], 300, 3);
        $p->modulos()->createMany([
            ['nombre' => 'Módulo 1', 'horas' => 100, 'orden' => 1],
            ['nombre' => 'Módulo 2', 'horas' => 100, 'orden' => 2],
            ['nombre' => 'Módulo 3', 'horas' => 100, 'orden' => 3],
        ]);
        $this->rios = $this->docente();
        $this->gomez = $this->docente();
        $this->grupo = $this->grupo($p, 'Mañana', null, 'activo', '2026-10-05', [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00')]);
        $this->grupo->asignarDocente($this->rios->id);
        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'nombres' => 'Laura']);
        $e->documentos()->createMany(array_map(fn ($d) => ['documento' => $d, 'entregado_en' => now()], EstudianteDocumento::REQUERIDOS));
        $this->laura = app(MatriculaService::class)->matricular($e, $this->grupo, null);

        // Ríos toma asistencia y publica una actividad con guía
        Carbon::setTestNow('2026-10-14 12:00');
        Asistencia::create(['curso_id' => $this->grupo->id, 'estudiante_id' => $e->id, 'fecha' => '2026-10-12', 'estado' => 'presente', 'registrado_por' => $this->rios->id]);
        $this->actingAs($this->rios)->post("/docente/aula/{$this->grupo->id}/actividades", [
            'titulo' => 'Informe de la práctica', 'instrucciones' => 'Lee el caso y entrega el informe.',
            'modulo_id' => $p->modulos[0]->id, 'cierra' => '2026-10-30T23:59', 'adjunto' => UploadedFile::fake()->create('guia.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();

        // El 4-nov la secretaría le pasa el grupo a Gómez, que toma asistencia el 9-nov
        Carbon::setTestNow('2026-11-04 08:00');
        $this->actingAs($this->admin)->putJson("/admin/horarios/{$this->grupo->id}", [
            'docente_id' => $this->gomez->id,
            'sesiones'   => [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00')],
        ])->assertOk();
        Asistencia::create(['curso_id' => $this->grupo->id, 'estudiante_id' => $e->id, 'fecha' => '2026-11-09', 'estado' => 'ausente', 'registrado_por' => $this->gomez->id]);
        Carbon::setTestNow('2026-11-18 12:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_el_cambio_de_docente_queda_en_el_historial(): void
    {
        $p = CursoDocentePeriodo::where('curso_id', $this->grupo->id)->orderBy('id')->get();
        $this->assertSame([$this->rios->id, '2026-10-05', '2026-11-04'], [$p[0]->docente_id, $p[0]->desde->toDateString(), $p[0]->hasta->toDateString()]);
        $this->assertSame([$this->gomez->id, '2026-11-04', null], [$p[1]->docente_id, $p[1]->desde->toDateString(), $p[1]->hasta]);
        $this->assertSame([$this->gomez->id], $this->grupo->docentes()->pluck('users.id')->all());
    }

    public function test_el_docente_anterior_ve_el_grupo_solo_con_lo_de_sus_fechas(): void
    {
        $d = app(PanelDocenteService::class)->datos($this->rios);
        $this->assertCount(1, $d['grupos']);
        $g = $d['grupos'][0];
        $this->assertTrue($g['soloConsulta']);
        $this->assertSame(['desde' => '2026-10-05', 'hasta' => '2026-11-04', 'ultimo' => '2026-11-03', 'periodos' => [['2026-10-05', '2026-11-04']]], $g['aCargo']);
        // Su asistencia sí; la que tomó Gómez después, no
        $registros = (array) $d['registros'];
        $this->assertArrayHasKey('2026-10-12', $registros[$this->grupo->id]);
        $this->assertArrayNotHasKey('2026-11-09', $registros[$this->grupo->id]);
        // Solo los módulos que pasaron mientras lo tuvo: el 1 (el 2 empezó el 4-nov, ya con Gómez)
        $this->assertSame(['Módulo 1'], $g['modulos']->pluck('nombre')->all());
        $this->assertCount(1, $g['estudiantes']);

        // Gómez lo tiene como suyo, completo
        $g2 = app(PanelDocenteService::class)->datos($this->gomez)['grupos'][0];
        $this->assertFalse($g2['soloConsulta']);
        $this->assertNull($g2['aCargo']);
    }

    public function test_el_docente_anterior_no_escribe_pero_descarga_lo_que_publico(): void
    {
        $url = "/docente/asistencia/{$this->grupo->id}";
        $this->actingAs($this->rios)->postJson($url, ['fecha' => '2026-11-16', 'registros' => [$this->laura->estudiante_id => ['estado' => 'presente']]])->assertForbidden();
        $this->postJson("$url/sin-clase", ['fecha' => '2026-11-23', 'motivo' => 'Paro'])->assertForbidden();

        $a = Actividad::firstOrFail();
        $this->get("/docente/aula/actividades/{$a->id}/guia")->assertOk();
        $this->get('/docente/aula')->assertOk()->assertViewHas('datos', fn (array $d) => $d['grupos'][0]['soloConsulta']
            && $d['grupos'][0]['aCargo']['ultimo'] === '2026-11-03' && count($d['grupos'][0]['actividades']) === 1);
        // Otro docente que nunca lo tuvo no la descarga
        $this->actingAs($this->docente())->get("/docente/aula/actividades/{$a->id}/guia")->assertNotFound();
        // Las pantallas abren
        foreach (['/docente', '/docente/grupos', '/docente/asistencia', '/docente/notas'] as $p) {
            $this->actingAs($this->rios)->get($p)->assertOk();
        }
    }

    public function test_si_el_grupo_no_habia_empezado_el_anterior_no_conserva_nada(): void
    {
        $nuevo = $this->grupo($this->grupo->programa, 'Mañana', null, 'planificacion', '2026-12-07', [$this->sesion('Lunes', '07:00', '11:00')]);
        $nuevo->asignarDocente($this->rios->id);
        $nuevo->asignarDocente($this->gomez->id);
        $this->assertSame([$this->gomez->id], CursoDocentePeriodo::where('curso_id', $nuevo->id)->pluck('docente_id')->all());
        $this->assertArrayNotHasKey($nuevo->id, app(PanelDocenteService::class)->aCargoAntes($this->rios));
    }

    /* ── Auditoría general (02-12-2026, HALLAZGOS §13, bajos) ── */

    /** Ríos → Gómez → Ríos → Gómez: Ríos ve lo de sus dos periodos, no lo de cuando lo tenía Gómez; y sin celulares ni contactos. */
    public function test_el_docente_anterior_ve_cada_periodo_por_separado_y_sin_contactos(): void
    {
        $e = $this->laura->estudiante;
        Carbon::setTestNow('2026-11-18 08:00');
        $this->grupo->asignarDocente($this->rios->id);
        Asistencia::create(['curso_id' => $this->grupo->id, 'estudiante_id' => $e->id, 'fecha' => '2026-11-18', 'estado' => 'presente', 'registrado_por' => $this->rios->id]);
        Carbon::setTestNow('2026-11-25 08:00');
        $this->grupo->fresh()->asignarDocente($this->gomez->id);
        Carbon::setTestNow('2026-11-26 12:00');

        $d = app(PanelDocenteService::class)->datos($this->rios);
        $g = $d['grupos'][0];
        $this->assertSame([['2026-10-05', '2026-11-04'], ['2026-11-18', '2026-11-25']], $g['aCargo']['periodos']);
        $fechas = array_keys((array) ((array) $d['registros'])[$this->grupo->id]);
        $this->assertContains('2026-10-12', $fechas);
        $this->assertContains('2026-11-18', $fechas);
        $this->assertNotContains('2026-11-09', $fechas, 'Esa la tomó Gómez cuando el grupo era suyo');
        // Sin celular ni contacto de emergencia de un grupo que ya no tiene
        $fila = collect($g['estudiantes'])->firstWhere('id', $e->id);
        $this->assertSame(['', null], [$fila['telefono'], $fila['contacto']]);
    }

    /** Un comunicado que publicó a un grupo que ya no tiene: no lo edita (lo leen estudiantes que ya no son suyos). */
    public function test_el_docente_anterior_no_edita_lo_que_publico_a_ese_grupo(): void
    {
        $c = \App\Models\Comunicacion\Comunicado::create(['sede_id' => $this->sede->id, 'autor_id' => $this->rios->id, 'titulo' => 'Salida',
            'mensaje' => 'Nos vemos el lunes.', 'categoria' => 'academico', 'destino' => 'grupo', 'curso_id' => $this->grupo->id,
            'estado' => 'publicado', 'publicado_en' => '2026-10-20 08:00']);
        $this->actingAs($this->rios)->putJson("/docente/comunicados/{$c->id}", ['accion' => 'publicar', 'grupos' => [$this->grupo->id],
            'titulo' => 'Salida (cambiada)', 'categoria' => 'academico', 'mensaje' => 'Otro texto.'])
            ->assertJsonValidationErrors(['grupos' => 'ya no está a tu cargo']);
        $this->assertSame('Salida', $c->fresh()->titulo);
    }
}
