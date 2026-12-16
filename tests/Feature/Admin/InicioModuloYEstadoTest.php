<?php

namespace Tests\Feature\Admin;

use App\Models\Academico\Curso;
use App\Models\Academico\CursoModuloCorte;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Academico\CalificacionService;
use App\Services\Academico\EstadoGruposService;
use App\Services\Academico\MatriculaService;
use App\Services\Inicio\InicioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Fecha de inicio de un módulo y estado automático del grupo (decidido con el usuario el 16-12-2026).
 * Grupo de lunes y miércoles desde el lunes 5-oct-2026, 3 meses, 3 módulos de 100 h (sin festivos). Hoy es el miércoles
 * 18-nov: el Módulo 1 terminó (5-oct → 2-nov), el 2 va en curso (4-nov → 2-dic) y el 3 no ha empezado (7-dic → 4-ene).
 */
class InicioModuloYEstadoTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private Curso $grupo;
    private User $docenteGrupo;
    private array $malla;

    protected function setUp(): void
    {
        parent::setUp();
        config(['academico.festivos' => false]);
        Carbon::setTestNow('2026-11-18 12:00');
        $this->prepararSede();
        $p = $this->programa(['Mañana'], 300, 3);
        $this->malla = $p->modulos()->createMany([
            ['nombre' => 'Módulo 1', 'horas' => 100, 'orden' => 1],
            ['nombre' => 'Módulo 2', 'horas' => 100, 'orden' => 2],
            ['nombre' => 'Módulo 3', 'horas' => 100, 'orden' => 3],
        ])->all();
        $this->docenteGrupo = $this->docente();
        $this->grupo = $this->grupo($p, 'Mañana', $this->docenteGrupo, 'activo', '2026-10-05', $this->lunesYMiercoles());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ── Fecha de inicio de un módulo ── */

    public function test_fijar_el_inicio_reacomoda_lo_que_viene_y_no_toca_lo_pasado(): void
    {
        $this->fijar($this->malla[2]->id, '2026-12-14')->assertOk();

        $m = $this->modulos();
        $this->assertSame(['2026-10-05', '2026-11-02'], [$m[0]['ini'], $m[0]['fin']], 'Lo que ya terminó no se mueve');
        $this->assertSame(['2026-11-04', '2026-12-09'], [$m[1]['ini'], $m[1]['fin']], 'El de antes llega hasta la clase anterior');
        $this->assertSame(['2026-12-14', '2026-12-14'], [$m[2]['ini'], $m[2]['fijado']]);
        $this->assertTrue(Auditoria::where('entidad_tipo', 'Curso')->where('descripcion', 'like', 'Fijó el inicio de Módulo 3%')->exists());
    }

    public function test_quitar_la_fecha_vuelve_a_la_sugerida(): void
    {
        $this->fijar($this->malla[2]->id, '2026-12-14')->assertOk();
        $this->fijar($this->malla[2]->id, null)->assertOk();

        $m = $this->modulos();
        $this->assertSame(['2026-12-07', null], [$m[2]['ini'], $m[2]['fijado']]);
        $this->assertFalse(CursoModuloCorte::whereNotNull('inicio')->exists());
    }

    public function test_reglas_de_la_fecha(): void
    {
        $m3 = $this->malla[2]->id;
        $this->fijar($this->malla[0]->id, '2026-12-14')->assertStatus(422)->assertJsonFragment(['El primer módulo empieza con el grupo: para moverlo, cambia la fecha de inicio del grupo.']);
        $this->assertStringContainsString('ya empezó', $this->fijar($this->malla[1]->id, '2026-12-14')->assertStatus(422)->json('errors.inicio.0'));
        $this->assertStringContainsString('no tiene clase', $this->fijar($m3, '2026-12-15')->assertStatus(422)->json('errors.inicio.0'));
        $this->assertStringContainsString('desde mañana', $this->fijar($m3, '2026-11-18')->assertStatus(422)->json('errors.inicio.0'));
        $this->assertStringContainsString('termina el', $this->fijar($m3, '2027-02-01')->assertStatus(422)->json('errors.inicio.0'));
        $this->fijar($m3, 'mañana')->assertStatus(422);

        // Un grupo finalizado no cambia, uno de otra sede no se ve, y solo la administración lo hace
        $this->grupo->update(['estado' => 'finalizado']);
        $this->assertStringContainsString('ya finalizó', $this->fijar($m3, '2026-12-14')->assertStatus(422)->json('errors.inicio.0'));
        $otro = $this->grupo($this->grupo->programa, 'Mañana', null, 'activo', '2026-10-05', $this->lunesYMiercoles(), $this->otraSede());
        $this->actingAs($this->admin)->patchJson("/admin/cursos/{$otro->id}/modulos/{$m3}/inicio", ['inicio' => '2026-12-14'])->assertNotFound();
        $this->actingAs($this->docenteGrupo)->patchJson("/admin/cursos/{$this->grupo->id}/modulos/{$m3}/inicio", ['inicio' => '2026-12-14'])->assertForbidden();
        $this->assertFalse(CursoModuloCorte::whereNotNull('inicio')->exists());
    }

    public function test_la_fecha_fijada_se_conserva_si_se_corrige_el_horario(): void
    {
        $this->fijar($this->malla[2]->id, '2026-12-14')->assertOk();
        app(CalificacionService::class)->olvidarModulos($this->grupo);

        $this->assertSame('2026-12-14', $this->modulos()[2]['ini']);
    }

    public function test_la_ficha_de_grupos_trae_las_fechas_de_los_modulos(): void
    {
        $html = $this->actingAs($this->admin)->get('/admin/cursos')->assertOk()->getContent();
        $this->assertStringContainsString('"ini":"2026-12-07"', $html);
        $this->assertStringContainsString('"editable":true', $html);
    }

    /* ── Estado automático del grupo ── */

    public function test_activa_los_que_empiezan_y_finaliza_los_que_terminaron_sin_estudiantes(): void
    {
        $p = $this->grupo->programa;
        $listo     = $this->grupo($p, 'Mañana', $this->docente(), 'planificacion', '2026-11-16', $this->lunesYMiercoles());
        $sinHorario = $this->grupo($p, 'Mañana', $this->docente(), 'planificacion', '2026-11-16');
        $despues   = $this->grupo($p, 'Mañana', $this->docente(), 'planificacion', '2026-12-07', $this->lunesYMiercoles());
        $terminado = $this->grupo($p, 'Mañana', $this->docente(), 'activo', '2026-02-02', $this->lunesYMiercoles());
        $conGente  = $this->grupo($p, 'Mañana', $this->docente(), 'activo', '2026-02-02', $this->lunesYMiercoles());
        $this->alIniciar($conGente, fn () => app(MatriculaService::class)->matricular($this->estudiante(), $conGente, null));

        app(EstadoGruposService::class)->actualizar();

        $this->assertSame('activo', $listo->fresh()->estado);
        $this->assertSame('planificacion', $sinHorario->fresh()->estado);
        $this->assertSame('planificacion', $despues->fresh()->estado);
        $this->assertSame('finalizado', $terminado->fresh()->estado);
        $this->assertSame('activo', $conGente->fresh()->estado, 'Con estudiantes vigentes no se cierra');
        $this->assertSame('activo', $this->grupo->fresh()->estado);
        $this->assertTrue(Auditoria::whereNull('user_id')->where('descripcion', 'like', '%tarea automática%')->exists());

        // Lo que no pudo cambiar sale en el Inicio, con el motivo
        $tareas = collect(app(InicioService::class)->datosSede($this->sede->id)['tareas'])->where('tag', 'Grupos');
        $this->assertSame("El {$sinHorario->codigo} ya debía empezar", $tareas->first()['titulo']);
        $this->assertSame('Asígnale los días y las horas de clase en Horarios.', $tareas->first()['meta']);
        $this->assertSame("El {$conGente->codigo} terminó sus clases", $tareas->last()['titulo']);
    }

    public function test_la_tarea_programada_existe(): void
    {
        $this->artisan('grupos:estados --simular')->assertSuccessful();
    }

    /* ── Auxiliares ── */

    private function fijar(int $moduloId, ?string $fecha)
    {
        return $this->actingAs($this->admin)->patchJson("/admin/cursos/{$this->grupo->id}/modulos/{$moduloId}/inicio", ['inicio' => $fecha]);
    }

    private function modulos(): array
    {
        return app(CalificacionService::class)->fechasModulos(Curso::with(['programa.modulos', 'historialSesiones', 'cortesModulos'])->findOrFail($this->grupo->id));
    }

    private function lunesYMiercoles(): array
    {
        return [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00')];
    }

    private function estudiante(): User
    {
        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]);
        $e->documentos()->createMany(array_map(fn ($d) => ['documento' => $d, 'entregado_en' => now()], EstudianteDocumento::REQUERIDOS));

        return $e;
    }
}
