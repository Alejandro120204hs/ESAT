<?php

namespace Tests\Feature\Docente;

use App\Models\Academico\Asistencia;
use App\Models\Academico\Curso;
use App\Models\Academico\CursoModuloCorte;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Finanzas\Matricula;
use App\Models\User;
use App\Services\Academico\CalificacionService;
use App\Services\Academico\MatriculaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Admin\DatosAcademicos;
use Tests\TestCase;

/**
 * Las fechas de los módulos ya pasados no cambian (HALLAZGOS DC1, decidido con el usuario el 01-12-2026). Grupo de lunes y
 * miércoles desde el lunes 5-oct-2026, 3 meses, 3 módulos de 100 h (sin festivos). Hoy es el miércoles 18-nov: el Módulo 1
 * ya terminó y el Módulo 2 va en curso.
 */
class FechasModulosTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private User $docente;
    private Curso $grupo;
    private Matricula $laura;

    protected function setUp(): void
    {
        parent::setUp();
        config(['academico.festivos' => false]);
        Carbon::setTestNow('2026-10-05 06:00');
        $this->prepararSede();
        $p = $this->programa(['Mañana'], 300, 3);
        $p->modulos()->createMany([
            ['nombre' => 'Módulo 1', 'horas' => 100, 'orden' => 1],
            ['nombre' => 'Módulo 2', 'horas' => 100, 'orden' => 2],
            ['nombre' => 'Módulo 3', 'horas' => 100, 'orden' => 3],
        ]);
        $this->docente = $this->docente();
        $this->grupo = $this->grupo($p, 'Mañana', $this->docente, 'activo', '2026-10-05', [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00')]);
        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'nombres' => 'Laura']);
        $e->documentos()->createMany(array_map(fn ($d) => ['documento' => $d, 'entregado_en' => now()], EstudianteDocumento::REQUERIDOS));
        $this->laura = app(MatriculaService::class)->matricular($e, $this->grupo, null);
        Carbon::setTestNow('2026-11-18 12:00');
        // Algo ya dictado (la asistencia de hoy): un cambio de horario conserva lo anterior
        Asistencia::create(['curso_id' => $this->grupo->id, 'estudiante_id' => $e->id, 'fecha' => '2026-11-18', 'estado' => 'presente', 'registrado_por' => $this->docente->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sin_cambios_el_reparto_es_el_de_siempre(): void
    {
        $m = $this->modulos();
        $this->assertSame(['2026-10-05', '2026-11-02', 'terminado'], [$m[0]['ini'], $m[0]['fin'], $m[0]['estado']]);
        $this->assertSame(['2026-11-04', '2026-12-02', 'en_curso'], [$m[1]['ini'], $m[1]['fin'], $m[1]['estado']]);
        $this->assertSame(['2026-12-07', '2027-01-04', 'por_iniciar'], [$m[2]['ini'], $m[2]['fin'], $m[2]['estado']]);
        $this->assertSame(0, CursoModuloCorte::count());
    }

    public function test_no_hubo_clase_en_lunes_que_vienen_no_mueve_lo_ya_dictado(): void
    {
        $antes = $this->modulos();
        $url = "/docente/asistencia/{$this->grupo->id}/sin-clase";
        foreach (['2026-11-23', '2026-11-30', '2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'] as $f) {
            $this->actingAs($this->docente)->postJson($url, ['fecha' => $f, 'motivo' => 'Vacaciones'])->assertOk();
        }

        $m = $this->modulos();
        // El Módulo 1 terminó y no cambia; el 2 sigue en curso desde el mismo día y no termina antes de hoy
        $this->assertSame([$antes[0]['ini'], $antes[0]['fin'], 'terminado'], [$m[0]['ini'], $m[0]['fin'], $m[0]['estado']]);
        $this->assertSame([$antes[1]['ini'], 'en_curso'], [$m[1]['ini'], $m[1]['estado']]);
        $this->assertGreaterThanOrEqual('2026-11-18', $m[1]['fin']);
        // Lo que falta se reparte en las clases que quedan: el último módulo termina en la última clase del grupo
        $this->assertSame('2027-01-04', $m[2]['fin']);

        // Deshacer uno tampoco mueve el Módulo 1
        $this->actingAs($this->docente)->postJson("/docente/asistencia/{$this->grupo->id}/con-clase", ['fecha' => '2026-12-07'])->assertOk();
        $this->assertSame($antes[0]['fin'], $this->modulos()[0]['fin']);
    }

    public function test_un_dia_mas_en_el_horario_no_devuelve_el_modulo_en_curso_a_por_iniciar(): void
    {
        $antes = $this->modulos();
        $this->actingAs($this->admin)->putJson("/admin/horarios/{$this->grupo->id}", [
            'docente_id' => $this->docente->id,
            'sesiones'   => [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00'), $this->sesion('Viernes', '07:00', '11:00')],
        ])->assertOk();

        $m = $this->modulos();
        $this->assertSame([$antes[0]['ini'], $antes[0]['fin']], [$m[0]['ini'], $m[0]['fin']]);
        $this->assertSame([$antes[1]['ini'], 'en_curso'], [$m[1]['ini'], $m[1]['estado']]);

        // El docente sigue poniendo notas en el módulo en curso
        $modulo = $this->grupo->programa->modulos()->where('orden', 2)->first();
        $this->actingAs($this->docente)->postJson("/docente/notas/{$this->grupo->id}/{$modulo->id}", ['notas' => [
            $this->laura->estudiante_id => ['n' => '4.0', 'h' => null],
        ]])->assertOk();
    }

    public function test_corregir_el_horario_sin_nada_registrado_vuelve_a_repartir_desde_el_inicio(): void
    {
        app(CalificacionService::class)->congelarModulos($this->grupo);
        $this->assertSame(2, CursoModuloCorte::where('curso_id', $this->grupo->id)->count());

        Asistencia::where('curso_id', $this->grupo->id)->delete();
        $this->actingAs($this->admin)->putJson("/admin/horarios/{$this->grupo->id}", [
            'docente_id' => $this->docente->id,
            'sesiones'   => [$this->sesion('Martes', '07:00', '11:00'), $this->sesion('Jueves', '07:00', '11:00')],
        ])->assertOk();
        $this->assertSame(0, CursoModuloCorte::where('curso_id', $this->grupo->id)->count());
        $this->assertSame('2026-10-06', $this->modulos()[0]['ini']);
    }

    private function modulos(): array
    {
        return app(CalificacionService::class)->fechasModulos(Curso::with(['programa.modulos', 'historialSesiones'])->findOrFail($this->grupo->id));
    }
}
