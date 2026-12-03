<?php

namespace Tests\Feature\Admin;

use App\Models\Academico\Calificacion;
use App\Models\Academico\Curso;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Academico\Repeticion;
use App\Models\Finanzas\Matricula;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Academico\CalificacionService;
use App\Services\Academico\MatriculaService;
use App\Services\Academico\PanelDocenteService;
use App\Services\Academico\PanelEstudianteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Repetir un módulo perdido (decidido con el usuario el 01-12-2026). Grupo A (lunes y miércoles desde el 5-oct-2026, 3 módulos
 * de 100 h; el Módulo 1 termina el 2-nov). Laura lo pierde con 2,0 y pierde la habilitación con 2,4. El grupo B de la misma
 * carrera empieza el 7-dic: su Módulo 1 va del 7 al 30-dic. Hoy es el 18-nov.
 */
class RepeticionTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private User $docA;
    private User $docB;
    private Curso $grupoA;
    private Curso $grupoB;
    private Matricula $laura;
    private int $modulo1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['academico.festivos' => false]);
        Carbon::setTestNow('2026-10-05 06:00');
        $this->prepararSede();
        $p = $this->programa(['Mañana'], 300, 3);
        $p->modulos()->createMany([
            ['nombre' => 'Primeros auxilios', 'horas' => 100, 'orden' => 1],
            ['nombre' => 'Módulo 2', 'horas' => 100, 'orden' => 2],
            ['nombre' => 'Módulo 3', 'horas' => 100, 'orden' => 3],
        ]);
        $this->modulo1 = $p->modulos()->where('orden', 1)->value('id');
        $lunMie = [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00')];
        $this->docA = $this->docente();
        $this->docB = $this->docente();
        $this->grupoA = $this->grupo($p, 'Mañana', $this->docA, 'activo', '2026-10-05', $lunMie);
        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'nombres' => 'Laura']);
        $e->documentos()->createMany(array_map(fn ($d) => ['documento' => $d, 'entregado_en' => now()], EstudianteDocumento::REQUERIDOS));
        $this->laura = app(MatriculaService::class)->matricular($e, $this->grupoA, null);
        Carbon::setTestNow('2026-11-18 12:00');
        $this->grupoB = $this->grupo($p, 'Mañana', $this->docB, 'planificacion', '2026-12-07', $lunMie);

        // Pierde el módulo y la habilitación con el docente del grupo A
        $this->actingAs($this->docA)->postJson("/docente/notas/{$this->grupoA->id}/{$this->modulo1}", ['notas' => [
            $e->id => ['n' => '2,0', 'h' => '2,4'],
        ]])->assertOk();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function calificacion(): Calificacion
    {
        return Calificacion::where('matricula_id', $this->laura->id)->where('programa_modulo_id', $this->modulo1)->firstOrFail();
    }

    private function asignar(Curso $g)
    {
        return $this->actingAs($this->admin)->postJson("/admin/calificaciones/{$this->calificacion()->id}/repeticiones", ['curso_id' => $g->id]);
    }

    public function test_calificaciones_ofrece_los_grupos_donde_puede_repetirlo(): void
    {
        $this->assertSame('reprobado', $this->calificacion()->estado());
        $this->actingAs($this->admin)->get('/admin/calificaciones')->assertOk()->assertViewHas('estudiantes', function ($es) {
            $nota = collect($es)->firstWhere('id', $this->laura->id)['notas'][0];

            return $nota['opciones'][0]['id'] === $this->grupoB->id && $nota['opciones'][0]['ini'] === '2026-12-07' && $nota['opciones'][0]['fin'] === '2026-12-30';
        });
        // Su propio grupo no sirve (ya pasó el módulo) ni uno que ya empezó el módulo
        $this->asignar($this->grupoA)->assertJsonValidationErrors('curso_id');
    }

    public function test_asignar_la_repeticion_y_el_docente_del_otro_grupo_la_califica(): void
    {
        $this->asignar($this->grupoB)->assertOk();
        $c = $this->calificacion();
        $this->assertSame('repite', $c->estado());
        $this->assertFalse($c->aprobada());
        $this->assertTrue(Auditoria::where('entidad_tipo', 'Matricula')->where('descripcion', 'like', '%repetición de Primeros auxilios%')->exists());
        // No se asigna dos veces, y el docente del grupo A ya no cambia su nota
        $this->asignar($this->grupoB)->assertJsonValidationErrors(['curso_id' => 'Ya tiene una repetición']);
        $this->actingAs($this->docA)->postJson("/docente/notas/{$this->grupoA->id}/{$this->modulo1}", ['notas' => [
            $this->laura->estudiante_id => ['n' => '3,0', 'h' => null],
        ]])->assertJsonValidationErrors(['notas' => 'ya repite este módulo']);

        // En el grupo B va en la lista solo en las clases de ese módulo
        $panel = app(PanelDocenteService::class);
        $cargado = $panel->curso($this->docB, $this->grupoB->id);
        $fila = $panel->estudiantes($cargado)->firstWhere('id', $this->laura->estudiante_id);
        $this->assertSame('repite', $fila['matricula']['estado']);
        $this->assertTrue($panel->planilla($cargado, '2026-12-07')->contains('id', $this->laura->estudiante_id));
        $this->assertFalse($panel->planilla($cargado, '2027-01-06')->contains('id', $this->laura->estudiante_id));

        // Termina el módulo en B: el docente le pone la nota, sin habilitación
        Carbon::setTestNow('2027-01-08 12:00');
        Curso::whereKey($this->grupoB->id)->update(['estado' => 'activo']);
        $url = "/docente/notas/{$this->grupoB->id}/{$this->modulo1}";
        $this->actingAs($this->docB)->postJson($url, ['notas' => [$this->laura->estudiante_id => ['n' => '2,0', 'h' => '3,5']]])
            ->assertJsonValidationErrors(['notas' => 'no lleva habilitación']);
        $this->postJson($url, ['notas' => [$this->laura->estudiante_id => ['n' => '3,6', 'h' => null]]])->assertOk();

        $c = $this->calificacion()->fresh();
        $this->assertSame('repitio', $c->estado());
        $this->assertTrue($c->aprobada());
        $this->assertSame(3.6, $c->notaFinal());
        $this->assertNotContains('Primeros auxilios', app(CalificacionService::class)->pendientesParaGraduar($this->laura->fresh()));

        // La estudiante lo ve en su panel
        $mod = collect(app(PanelEstudianteService::class)->datos($this->laura->estudiante)['modulos'])->firstWhere('id', $this->modulo1);
        $this->assertSame(['repitio', 3.6, $this->grupoB->nombre], [$mod['estadoNota'], $mod['nota'], $mod['rep']['grupo']]);
    }

    public function test_si_pierde_la_repeticion_se_le_asigna_otra(): void
    {
        $this->asignar($this->grupoB)->assertOk();
        Carbon::setTestNow('2027-01-08 12:00');
        Curso::whereKey($this->grupoB->id)->update(['estado' => 'activo']);
        $this->actingAs($this->docB)->postJson("/docente/notas/{$this->grupoB->id}/{$this->modulo1}", ['notas' => [
            $this->laura->estudiante_id => ['n' => '2,2', 'h' => null],
        ]])->assertOk();
        $this->assertSame('reprobado', $this->calificacion()->estado());

        $c = $this->grupo($this->grupoA->programa, 'Mañana', $this->docB, 'planificacion', '2027-02-01', [$this->sesion('Lunes', '07:00', '11:00')]);
        $this->asignar($c)->assertOk();
        $this->assertSame(2, Repeticion::where('calificacion_id', $this->calificacion()->id)->count());
        $this->assertSame('repite', $this->calificacion()->estado());
        // La repetición vieja sigue en el grupo B como consulta: su docente ya no la cambia
        $this->actingAs($this->docB)->postJson("/docente/notas/{$this->grupoB->id}/{$this->modulo1}", ['notas' => [
            $this->laura->estudiante_id => ['n' => '4,0', 'h' => null],
        ]])->assertJsonValidationErrors(['notas' => 'ya no se califica']);
    }

    /** Quien repite un módulo participa en el Aula de ese módulo en el otro grupo, y solo en ese módulo (02-12-2026). */
    public function test_quien_repite_participa_en_el_aula_y_recibe_los_comunicados_del_otro_grupo(): void
    {
        $this->asignar($this->grupoB)->assertOk();
        Carbon::setTestNow('2026-12-09 10:00');
        Curso::whereKey($this->grupoB->id)->update(['estado' => 'activo']);
        $otroModulo = $this->grupoB->programa->modulos()->where('orden', 2)->value('id');
        $publicar = fn ($modulo, $titulo) => $this->actingAs($this->docB)->postJson("/docente/aula/{$this->grupoB->id}/evaluaciones", [
            'titulo' => $titulo, 'modulo_id' => $modulo, 'cierra' => '2026-12-20 23:59', 'duracion' => null,
            'preguntas' => [['enunciado' => '¿Pregunta?', 'opciones' => [['texto' => 'Bien', 'correcta' => true], ['texto' => 'Mal', 'correcta' => false]]]],
        ])->assertOk();
        $publicar($this->modulo1, 'Quiz de primeros auxilios');
        $publicar($otroModulo, 'Quiz del módulo 2');
        $evs = \App\Models\Academico\Evaluacion::with('preguntas.opciones')->orderBy('id')->get();
        $laura = $this->laura->estudiante;

        // La ve en su Aula (solo la de su módulo) y puede responderla
        $this->actingAs($laura)->get('/estudiante/aula')->assertViewHas('datos', function (array $d) {
            $titulos = collect($d['evaluaciones'])->pluck('titulo')->all();

            return in_array('Quiz de primeros auxilios', $titulos, true) && ! in_array('Quiz del módulo 2', $titulos, true)
                && collect($d['evaluaciones'])->firstWhere('titulo', 'Quiz de primeros auxilios')['participa'] === true;
        });
        $marca = fn ($ev) => [$ev->preguntas[0]->id => $ev->preguntas[0]->opciones->firstWhere('es_correcta', true)->id];
        $this->postJson("/estudiante/aula/evaluaciones/{$evs[0]->id}/respuestas", ['respuestas' => $marca($evs[0])])->assertOk();
        $this->postJson("/estudiante/aula/evaluaciones/{$evs[1]->id}/respuestas", ['respuestas' => $marca($evs[1])])->assertForbidden();

        // El docente del grupo B la ve en el Aula de ese módulo, y su nota cuenta allá
        $this->actingAs($this->docB)->get('/docente/aula')->assertViewHas('datos', fn (array $d) => collect($d['grupos'][0]['estudiantes'])
            ->contains(fn ($e) => $e['id'] === $laura->id && $e['modulos'] === [$this->modulo1]));
        $aula = app(\App\Services\Academico\AulaService::class)->detalleAula(Curso::whereKey($this->grupoB->id)->get());
        $this->assertSame(['e'.$evs[0]->id], array_keys($aula[$this->grupoB->id]['notas'][$laura->id]));

        // Un comunicado del docente B a su grupo le llega; y su horario trae las clases de allá
        $this->actingAs($this->docB)->postJson('/docente/comunicados', ['accion' => 'publicar', 'grupos' => [$this->grupoB->id],
            'titulo' => 'Práctica el viernes', 'categoria' => 'academico', 'mensaje' => 'Traigan el botiquín para la práctica.'])->assertOk();
        $d = app(PanelEstudianteService::class)->datos($laura);
        $this->assertContains('Práctica el viernes', collect($d['comunicados'])->pluck('titulo')->all());
        $this->assertSame($this->grupoB->nombre, $d['matricula']['repite'][0]['grupo']);

        // Cuenta en "quién lo leyó": en el panel del docente y en el de la administración
        $envio = collect(app(\App\Services\Comunicacion\ComunicadoDocenteService::class)->datos($this->docB)['mios'])->firstWhere('titulo', 'Práctica el viernes');
        $this->assertContains($laura->id, collect($envio['grupos'][0]['personas'])->pluck('id')->all());
        $p = collect(app(\App\Services\Comunicacion\ComunicadoService::class)->personas($this->grupoB->sede_id)['estudiantes'])->firstWhere('id', $laura->id);
        $this->assertContains($this->grupoB->id, $p['grupos']);
    }

    public function test_quitar_una_repeticion_solo_antes_de_que_empiece_y_solo_en_su_sede(): void
    {
        $this->asignar($this->grupoB)->assertOk();
        $r = Repeticion::firstOrFail();
        // Otra sede no la ve
        $otra = User::factory()->create(['role' => 'admin', 'sede_id' => $this->otraSede()->id]);
        $this->actingAs($otra)->postJson("/admin/calificaciones/{$this->calificacion()->id}/repeticiones", ['curso_id' => $this->grupoB->id])->assertForbidden();
        $this->actingAs($otra)->deleteJson("/admin/calificaciones/repeticiones/{$r->id}")->assertNotFound();

        Carbon::setTestNow('2026-12-09 12:00');
        $this->actingAs($this->admin)->deleteJson("/admin/calificaciones/repeticiones/{$r->id}")->assertJsonValidationErrors(['repeticion' => 'ya empezó']);
        Carbon::setTestNow('2026-12-01 12:00');
        $this->deleteJson("/admin/calificaciones/repeticiones/{$r->id}")->assertOk();
        $this->assertSame('reprobado', $this->calificacion()->estado());
    }

    /* ── Auditoría general (02-12-2026, HALLAZGOS §13) ── */

    /** AG14: pasarla al grupo donde repite el módulo dejaría la repetición sin quién la califique. */
    public function test_ag14_no_se_cambia_de_grupo_al_grupo_donde_repite(): void
    {
        $this->asignar($this->grupoB)->assertOk();
        $msg = app(MatriculaService::class)->noAlcanza($this->grupoB, $this->laura->fresh(), true);
        $this->assertStringContainsString('Repite el módulo «Primeros auxilios» en este grupo', (string) $msg);

        $this->expectException(ValidationException::class);
        app(MatriculaService::class)->cambiarGrupo($this->laura->fresh(), $this->grupoB);
    }

    /** AG16: quien repite y se retira sale de las listas de ese módulo desde ese día. */
    public function test_ag16_el_repitente_que_se_retira_sale_de_la_lista(): void
    {
        $this->asignar($this->grupoB)->assertOk();
        Carbon::setTestNow('2026-12-10 12:00');
        app(MatriculaService::class)->cambiarEstado($this->laura->fresh(), 'retirado', today(), 'Se va de la institución');

        $panel = app(PanelDocenteService::class);
        $cargado = $panel->curso($this->docB, $this->grupoB->id);
        $this->assertTrue($panel->planilla($cargado, '2026-12-07')->contains('id', $this->laura->estudiante_id));
        $this->assertFalse($panel->planilla($cargado, '2026-12-14')->contains('id', $this->laura->estudiante_id));
    }

    /** AG12: el grupo donde alguien repite un módulo y todavía no tiene la nota no se cierra ni se finaliza. */
    public function test_ag12_no_se_cierra_el_grupo_donde_alguien_repite_sin_nota(): void
    {
        $this->asignar($this->grupoB)->assertOk();
        $r = $this->actingAs($this->admin)->patchJson("/admin/cursos/{$this->grupoB->id}/estado", ['cerrar' => true])->assertStatus(422);
        $this->assertStringContainsString('repite un módulo', $r->json('message'));
        $this->assertSame('planificacion', $this->grupoB->fresh()->estado);
    }
}
