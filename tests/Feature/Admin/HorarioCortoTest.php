<?php

namespace Tests\Feature\Admin;

use App\Models\Academico\Curso;
use App\Services\Academico\HorarioService;
use App\Services\Inicio\InicioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Aviso del horario que no alcanza las horas de la carrera (pedido por el usuario el 16-12-2026): no bloquea, avisa en
 * Horarios al guardar, en la ficha del grupo y en el Inicio. Grupo de 3 meses desde el lunes 5-oct-2026 (≈ 13,1 semanas).
 */
class HorarioCortoTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-20 10:00');
        $this->prepararSede();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_avisa_cuando_falta_al_menos_una_semana_de_clase(): void
    {
        // 100 h: 7 h por semana dan ≈ 92 h (faltan ≈ 8, más de una semana); 7,5 h dan ≈ 98,6 h (alcanza: es redondeo)
        $corto = $this->grupoCon(100, 'Mañana', [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '10:00')]);
        $justo = $this->grupoCon(100, 'Mañana', [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '10:30')]);
        $sinHorario = $this->grupoCon(100, 'Mañana', []);

        $h = app(HorarioService::class);
        $this->assertStringContainsString('faltan ≈ 8 h', $h->horarioCorto($this->cargar($corto)));
        $this->assertStringNotContainsString('como máximo', $h->horarioCorto($this->cargar($corto)));
        $this->assertNull($h->horarioCorto($this->cargar($justo)));
        $this->assertNull($h->horarioCorto($this->cargar($sinHorario)));
    }

    public function test_dice_cuando_ni_la_jornada_completa_alcanza(): void
    {
        // Fines de semana: solo sábado de 6 a 24 = 18 h por semana; 600 h en 13 semanas piden ≈ 45,7 h
        $g = $this->grupoCon(600, 'Fines de semana', [$this->sesion('Sábado', '07:00', '13:00')]);

        $aviso = app(HorarioService::class)->horarioCorto($this->cargar($g));
        $this->assertStringContainsString('En jornada fines de semana caben como máximo 18 h por semana', $aviso);
    }

    public function test_se_guarda_igual_y_avisa_en_horarios_en_la_ficha_y_en_el_inicio(): void
    {
        $docente = $this->docente();
        $g = $this->grupoCon(100, 'Mañana', [], $docente);

        $r = $this->actingAs($this->admin)->putJson("/admin/horarios/{$g->id}", [
            'docente_id' => $docente->id,
            'sesiones'   => [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '10:00')],
        ])->assertOk();
        $this->assertStringContainsString('Ojo: El horario suma', $r->json('mensaje'));
        $this->assertSame(2, $g->sesiones()->count(), 'No bloquea: el horario quedó guardado');

        $this->assertStringContainsString('"horario_corto":"El horario suma', $this->actingAs($this->admin)->get('/admin/cursos')->getContent());

        $tarea = collect(app(InicioService::class)->datosSede($this->sede->id)['tareas'])->firstWhere('tag', 'Horarios');
        $this->assertSame("El horario del {$g->codigo} no alcanza las horas", $tarea['titulo']);
        $this->assertSame('Faltan ≈ 8 h para las 100 h de la carrera', $tarea['meta']);
        $this->assertSame(route('admin.horarios'), $tarea['url']);
    }

    private function grupoCon(int $horas, string $jornada, array $sesiones, $docente = null): Curso
    {
        $p = $this->programa([$jornada], $horas, 3);

        return $this->grupo($p, $jornada, $docente, 'planificacion', '2026-10-05', $sesiones);
    }

    private function cargar(Curso $g): Curso
    {
        return Curso::with(['programa', 'sesiones', 'historialSesiones'])->findOrFail($g->id);
    }
}
