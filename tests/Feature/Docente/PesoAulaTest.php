<?php

namespace Tests\Feature\Docente;

use App\Models\Academico\Actividad;
use App\Models\Academico\Calificacion;
use App\Models\Academico\Curso;
use App\Models\Academico\Entrega;
use App\Models\Academico\Evaluacion;
use App\Models\Academico\Programa;
use App\Models\Finanzas\Matricula;
use App\Models\User;
use App\Services\Academico\PanelEstudianteService;
use App\Services\Reportes\ReporteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Admin\DatosAcademicos;
use Tests\TestCase;

/**
 * El Aula virtual en la nota del módulo (decidido con el usuario el 01-12-2026): el docente elige cuánto vale (0–50 %);
 * la nota = Aula × peso + la suya × el resto; lo no hecho y cerrado cuenta 1,0. Grupo de lunes desde el 3-ago-2026 (3 meses,
 * 3 módulos: el primero termina a fines de agosto). Hoy es el 21-oct.
 */
class PesoAulaTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private Programa $programa;
    private User $docente;
    private Curso $grupo;
    private Matricula $laura;
    private int $modulo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->prepararSede();
        $this->programa = $this->programa(['Mañana'], 400, 3);
        $this->programa->modulos()->createMany([
            ['nombre' => 'Fundamentos', 'horas' => 100, 'orden' => 1],
            ['nombre' => 'Normativa', 'horas' => 100, 'orden' => 2],
            ['nombre' => 'Práctica', 'horas' => 200, 'orden' => 3],
        ]);
        $this->modulo = $this->programa->modulos()->where('orden', 1)->value('id');
        $this->docente = $this->docente();
        $this->grupo = $this->grupo($this->programa, 'Mañana', $this->docente, 'activo', '2026-08-03', [$this->sesion('Lunes', '07:00', '11:00')]);
        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]);
        $this->grupo->estudiantes()->attach($e->id);
        $this->laura = Matricula::create([
            'codigo' => 'MAT-'.$e->id, 'estudiante_id' => $e->id, 'programa_id' => $this->programa->id, 'curso_id' => $this->grupo->id,
            'sede_id' => $this->sede->id, 'estado' => 'activo', 'estado_fecha' => '2026-08-01', 'fecha_inicio' => '2026-08-01',
            'precio_programa' => $this->programa->precio_total,
        ]);

        // En el Aula del módulo 1: un quiz que sacó 5,0 y una actividad que no entregó (ya cerró: cuenta 1,0) → promedio 3,0
        $this->actingAs($this->docente)->postJson("/docente/aula/{$this->grupo->id}/evaluaciones", [
            'titulo' => 'Quiz de fundamentos', 'modulo_id' => $this->modulo, 'cierra' => '2026-10-25 23:59', 'duracion' => null,
            'preguntas' => [['enunciado' => '¿Pregunta?', 'opciones' => [['texto' => 'Bien', 'correcta' => true], ['texto' => 'Mal', 'correcta' => false]]]],
        ])->assertOk();
        $ev = Evaluacion::with('preguntas.opciones')->firstOrFail();
        $this->actingAs($e)->postJson("/estudiante/aula/evaluaciones/{$ev->id}/respuestas", ['respuestas' => [
            $ev->preguntas[0]->id => $ev->preguntas[0]->opciones->firstWhere('es_correcta', true)->id,
        ]])->assertOk();
        Actividad::create(['curso_id' => $this->grupo->id, 'docente_id' => $this->docente->id, 'programa_modulo_id' => $this->modulo,
            'titulo' => 'Informe', 'instrucciones' => 'Entrega el informe.', 'fecha_limite' => '2026-10-15 23:59']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function nota(): Calificacion
    {
        return Calificacion::where('matricula_id', $this->laura->id)->where('programa_modulo_id', $this->modulo)->firstOrFail();
    }

    public function test_el_aula_cuenta_con_el_peso_que_elige_el_docente(): void
    {
        $url = "/docente/notas/{$this->grupo->id}/{$this->modulo}";
        $est = $this->laura->estudiante_id;
        // Sin peso: la nota es la del docente
        $this->actingAs($this->docente)->postJson($url, ['notas' => [$est => ['n' => '4,0', 'h' => null]]])->assertOk();
        $this->assertSame(4.0, $this->nota()->nota);

        // El Aula vale 30 %: Aula 3,0 (5,0 y 1,0 sin entregar) × 30 % + 4,0 × 70 % = 3,7
        $this->patchJson("$url/peso", ['peso' => 25])->assertJsonValidationErrors('peso');
        $this->patchJson("$url/peso", ['peso' => 30])->assertOk()->assertJsonPath("notas.$est.n", 3.7);
        $c = $this->nota();
        $this->assertSame([3.7, 4.0, 3.0, 30], [$c->nota, $c->nota_docente, $c->nota_aula, $c->peso_aula]);

        // Llega la entrega y el docente la califica con 4,0: el Aula pasa a 4,5 y la nota del módulo se recalcula sola
        $a = Actividad::firstOrFail();
        Entrega::create(['actividad_id' => $a->id, 'estudiante_id' => $est, 'archivo_path' => 'x.pdf', 'archivo_nombre' => 'x.pdf', 'fecha_entrega' => now()]);
        $this->patchJson("/docente/aula/entregas/".Entrega::firstOrFail()->id, ['nota' => '4,0'])->assertOk();
        $this->assertSame([4.5, 4.2], [$this->nota()->nota_aula, $this->nota()->nota]);   // 4,5 × 30 % + 4,0 × 70 % = 4,15 → 4,2

        // El estudiante ve cómo va: cada trabajo, el promedio, cuánto vale y la nota de su docente (02-12-2026)
        $mod = collect(app(PanelEstudianteService::class)->datos($this->laura->estudiante)['modulos'])->firstWhere('id', $this->modulo);
        $this->assertSame([30, 4.5, 2, 4.0, 4.5, 4.2], [$mod['aula']['peso'], $mod['aula']['promedio'], count($mod['aula']['trabajos']), $mod['nd'], $mod['na'], $mod['nota']]);
        // Y Reportes recibe el Aula del grupo trabajo por trabajo
        $aula = (array) app(ReporteService::class)->datosSede($this->sede->id)['aula'];
        $this->assertCount(2, $aula[$this->grupo->id]['trabajos']);
        $this->assertSame(4.0, $aula[$this->grupo->id]['notas'][$est]['a'.$a->id]['nota']);

        // Vuelve a 0 %: queda la del docente
        $this->patchJson("$url/peso", ['peso' => 0])->assertOk();
        $c = $this->nota();
        $this->assertSame([4.0, null, null], [$c->nota, $c->nota_docente, $c->peso_aula]);
    }

    public function test_la_habilitacion_es_para_quien_pierde_con_la_nota_calculada(): void
    {
        $url = "/docente/notas/{$this->grupo->id}/{$this->modulo}";
        $est = $this->laura->estudiante_id;
        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->actingAs($this->docente)->patchJson("$url/peso", ['peso' => 50])->assertOk();
        // La suya 3,0 y el Aula 3,0: 3,0, aprobó → no lleva habilitación
        $this->postJson($url, ['notas' => [$est => ['n' => '3,0', 'h' => '3,5']]])->assertJsonValidationErrors(['notas' => 'no perdió']);
        // La suya 2,8 y el Aula 3,0: 2,9, perdió → sí
        $this->postJson($url, ['notas' => [$est => ['n' => '2,8', 'h' => '3,5']]])->assertOk();
        $this->assertSame(['habilito', 2.9, 2.8], [$this->nota()->estado(), $this->nota()->nota, $this->nota()->nota_docente]);
        // Otro docente no cambia el peso
        $this->actingAs($this->docente())->patchJson("$url/peso", ['peso' => 10])->assertForbidden();
    }
}
