<?php

namespace Tests\Feature\Docente;

use App\Models\Academico\Actividad;
use App\Models\Academico\Curso;
use App\Models\Academico\Entrega;
use App\Models\Academico\Evaluacion;
use App\Models\Academico\Oportunidad;
use App\Models\Academico\Programa;
use App\Models\Finanzas\Matricula;
use App\Models\User;
use App\Services\Academico\AulaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Admin\DatosAcademicos;
use Tests\TestCase;

/**
 * Otra oportunidad para un estudiante (decidido con el usuario el 01-12-2026): el docente le da otro intento de una
 * evaluación (cuenta la mejor nota) o le pide corregir una actividad ya calificada (la nueva nota reemplaza la anterior),
 * con motivo y nueva fecha límite. Hoy es el 21-oct a las 9:00 y la evaluación cierra el 25-oct.
 */
class OportunidadTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private Programa $programa;
    private User $docente;
    private Curso $grupo;
    private Matricula $laura;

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
        $this->docente = $this->docente();
        $this->grupo = $this->grupo($this->programa, 'Mañana', $this->docente, 'activo', '2026-08-03', [$this->sesion('Lunes', '07:00', '11:00')]);
        $this->laura = $this->matricula();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_otro_intento_de_una_evaluacion_y_cuenta_la_mejor_nota(): void
    {
        $ev = $this->publicar();
        $est = $this->laura->estudiante;
        // Laura acierta 1 de 2: 2,5
        $this->actingAs($est)->postJson("/estudiante/aula/evaluaciones/{$ev->id}/respuestas", ['respuestas' => $this->marcas($ev, [true, false])])->assertOk();

        $url = "/docente/aula/evaluaciones/{$ev->id}/otro-intento";
        $this->actingAs($this->docente)->postJson($url, ['estudiante_id' => $est->id, 'motivo' => '', 'hasta' => '2026-10-28 23:59'])->assertJsonValidationErrors('motivo');
        $this->postJson($url, ['estudiante_id' => $est->id, 'motivo' => 'Se le fue el internet', 'hasta' => '2026-10-20 23:59'])->assertJsonValidationErrors('hasta');
        $this->postJson($url, ['estudiante_id' => $est->id, 'motivo' => 'Se le fue el internet', 'hasta' => '2026-10-28 23:59'])->assertOk();

        $op = Oportunidad::firstOrFail();
        $this->assertSame([1, 2.5], [$op->aciertos, $op->nota]);
        $this->assertSame(0, $ev->respuestasEstudiante()->count());
        // Mientras no lo use, no se le da otro
        $this->postJson($url, ['estudiante_id' => $est->id, 'motivo' => 'Otra vez', 'hasta' => '2026-10-29 23:59'])->assertJsonValidationErrors(['estudiante_id' => 'Todavía puede responderla']);

        // Después del cierre general todavía puede responderla (su cierre es el 28) y no ve las correctas antes de tiempo
        Carbon::setTestNow('2026-10-26 10:00:00');
        $this->actingAs($est)->get('/estudiante/aula')->assertViewHas('datos', function (array $d) {
            $x = $d['evaluaciones'][0];

            return ! $x['cerrada'] && $x['cierra'] === '2026-10-28 23:59' && $x['otroIntento']['motivo'] === 'Se le fue el internet'
                && $x['preguntas'][0]['correcta'] === null && $x['notaCuenta'] === 2.5;
        });
        // Esta vez saca 1,0 (las dos malas): cuenta la mejor, 2,5
        $this->actingAs($est)->postJson("/estudiante/aula/evaluaciones/{$ev->id}/respuestas", ['respuestas' => $this->marcas($ev, [false, false])])->assertOk();
        $this->actingAs($est)->get('/estudiante/aula')->assertViewHas('datos', fn (array $d) => $d['evaluaciones'][0]['notaCuenta'] === 2.5 && $d['evaluaciones'][0]['otroIntento'] === null);
        $aula = app(AulaService::class)->notasPorModulo(Curso::whereKey($this->grupo->id)->get());
        $this->assertSame(2.5, $aula[$this->grupo->id][$est->id][$ev->programa_modulo_id][0]['nota']);
        // Ya no se elimina (tiene intentos guardados)
        $this->actingAs($this->docente)->deleteJson("/docente/aula/evaluaciones/{$ev->id}")->assertStatus(422);
    }

    public function test_quien_todavia_puede_responder_no_recibe_otro_intento_y_quien_no_respondio_si(): void
    {
        $ev = $this->publicar();
        $url = "/docente/aula/evaluaciones/{$ev->id}/otro-intento";
        $datos = ['estudiante_id' => $this->laura->estudiante_id, 'motivo' => 'Estaba incapacitada', 'hasta' => '2026-11-02 23:59'];
        $this->actingAs($this->docente)->postJson($url, $datos)->assertJsonValidationErrors(['estudiante_id' => 'Todavía puede responderla']);
        // Cerró sin que la respondiera: sí
        Carbon::setTestNow('2026-10-27 09:00:00');
        $this->postJson($url, $datos)->assertOk();
        $this->assertNull(Oportunidad::firstOrFail()->nota);
        $this->actingAs($this->laura->estudiante)->postJson("/estudiante/aula/evaluaciones/{$ev->id}/respuestas", ['respuestas' => $this->marcas($ev, [true, true])])->assertOk();
        // Otro docente no da intentos en este grupo
        $this->actingAs($this->docente())->postJson($url, $datos)->assertForbidden();
    }

    public function test_pedir_correccion_de_una_actividad_calificada(): void
    {
        $this->actingAs($this->docente)->post("/docente/aula/{$this->grupo->id}/actividades", [
            'titulo' => 'Informe de la práctica', 'instrucciones' => 'Entrega el informe en PDF.',
            'modulo_id' => $this->programa->modulos[2]->id, 'cierra' => '2026-10-25T23:59',
        ], ['Accept' => 'application/json'])->assertOk();
        $a = Actividad::firstOrFail();
        $est = $this->laura->estudiante;
        $this->actingAs($est)->post("/estudiante/aula/actividades/{$a->id}/entrega", ['archivo' => UploadedFile::fake()->create('informe.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $e = Entrega::firstOrFail();

        $url = "/docente/aula/entregas/{$e->id}/correccion";
        $this->actingAs($this->docente)->postJson($url, ['motivo' => 'Falta la conclusión', 'hasta' => '2026-10-30 23:59'])->assertJsonValidationErrors(['estudiante_id' => 'todavía no tiene nota']);
        $this->patchJson("/docente/aula/entregas/{$e->id}", ['nota' => '2,8', 'comentario' => 'Le falta la conclusión'])->assertOk();
        $this->postJson($url, ['motivo' => 'Falta la conclusión', 'hasta' => '2026-10-30 23:59'])->assertOk();
        $this->assertNull($e->fresh()->calificacion);
        $this->assertSame([2.8, 'Le falta la conclusión'], [Oportunidad::firstOrFail()->nota, Oportunidad::firstOrFail()->comentario]);

        // Después de la fecha límite general sube el archivo corregido; mientras, cuenta la nota anterior
        Carbon::setTestNow('2026-10-27 10:00:00');
        $aula = app(AulaService::class)->notasPorModulo(Curso::whereKey($this->grupo->id)->get());
        $this->assertSame(2.8, $aula[$this->grupo->id][$est->id][$a->programa_modulo_id][0]['nota']);
        $this->actingAs($est)->get('/estudiante/aula')->assertViewHas('datos', fn (array $d) => $d['actividades'][0]['correccion']['motivo'] === 'Falta la conclusión' && ! $d['actividades'][0]['cerrada']);
        $this->actingAs($est)->post("/estudiante/aula/actividades/{$a->id}/entrega", ['archivo' => UploadedFile::fake()->create('informe-v2.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($this->docente)->patchJson("/docente/aula/entregas/{$e->id}", ['nota' => '4,2'])->assertOk();
        $aula = app(AulaService::class)->notasPorModulo(Curso::whereKey($this->grupo->id)->get());
        $this->assertSame(4.2, $aula[$this->grupo->id][$est->id][$a->programa_modulo_id][0]['nota']);
        // Pasada su nueva fecha ya no recibe archivos
        Carbon::setTestNow('2026-10-31 10:00:00');
        $this->postJson($url, ['motivo' => 'Otra vez', 'hasta' => '2026-11-05 23:59'])->assertOk();
        Carbon::setTestNow('2026-11-06 10:00:00');
        $this->actingAs($est)->post("/estudiante/aula/actividades/{$a->id}/entrega", ['archivo' => UploadedFile::fake()->create('informe-v3.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors(['archivo' => 'ya pasó']);
    }

    /* ───────────── Apoyo ───────────── */

    private function publicar(): Evaluacion
    {
        $this->actingAs($this->docente)->postJson("/docente/aula/{$this->grupo->id}/evaluaciones", [
            'titulo' => 'Quiz de prácticas', 'modulo_id' => $this->programa->modulos[2]->id, 'cierra' => '2026-10-25 23:59', 'duracion' => null,
            'preguntas' => [
                ['enunciado' => '¿Primera pregunta?', 'opciones' => [['texto' => 'Correcta', 'correcta' => true], ['texto' => 'Mala', 'correcta' => false]]],
                ['enunciado' => '¿Segunda pregunta?', 'opciones' => [['texto' => 'Correcta', 'correcta' => true], ['texto' => 'Mala', 'correcta' => false]]],
            ],
        ])->assertOk();

        return Evaluacion::with('preguntas.opciones')->latest('id')->firstOrFail();
    }

    private function marcas(Evaluacion $ev, array $bien): array
    {
        return $ev->preguntas->mapWithKeys(fn ($p, $i) => [$p->id => $p->opciones->firstWhere('es_correcta', $bien[$i])->id])->all();
    }

    private function matricula(): Matricula
    {
        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]);
        $this->grupo->estudiantes()->attach($e->id);

        return Matricula::create([
            'codigo' => 'MAT-'.$e->id, 'estudiante_id' => $e->id, 'programa_id' => $this->programa->id, 'curso_id' => $this->grupo->id,
            'sede_id' => $this->sede->id, 'estado' => 'activo', 'estado_fecha' => '2026-08-01', 'fecha_inicio' => '2026-08-01',
            'precio_programa' => $this->programa->precio_total,
        ]);
    }
}
