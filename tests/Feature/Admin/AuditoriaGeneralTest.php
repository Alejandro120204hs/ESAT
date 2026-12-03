<?php

namespace Tests\Feature\Admin;

use App\Models\Finanzas\Matricula;
use App\Models\Finanzas\Pago;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use App\Services\Finanzas\PagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Auditoría general (02-12-2026, HALLAZGOS §13): una prueba por cada hallazgo alto y medio corregido que vive en el
 * servidor. Programa de prueba: 10 meses, $ 3.000.000 y derecho de $ 200.000 (los de DatosAcademicos).
 */
class AuditoriaGeneralTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    private PagoService $pagos;
    private MatriculaService $matriculas;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-11 10:00');
        $this->prepararSede();
        $this->actingAs($this->admin);
        $this->pagos = app(PagoService::class);
        $this->matriculas = app(MatriculaService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ── Dinero en los cambios de carrera ── */

    public function test_ag3_el_saldo_a_favor_de_un_cambio_de_carrera_se_puede_devolver(): void
    {
        $a = $this->matriculaConPlan();
        $this->pagarHasta($a, '2027-02-10');
        $b = $this->matriculas->cambiarPrograma($a->fresh(), $this->grupoNuevo(), 'Prefiere otra carrera');
        $saldo = (int) round($b->fresh()->saldo_favor);
        $this->assertGreaterThan(0, $saldo, 'B no tiene plan: el dinero queda como saldo a favor');

        // Se retira de B antes de elegir el plan: ese dinero se puede devolver y el comprobante lo muestra
        $this->matriculas->cambiarEstado($b->fresh(), 'retirado', today(), 'Se va de la institución');
        $this->assertSame($saldo, $this->pagos->totalAdelantado($b->fresh()));
        [$devolucion] = $this->pagos->registrarDevolucion($b->fresh(), ['fecha' => today()->toDateString(), 'metodo_pago' => 'Efectivo', 'motivo' => 'Se retiró']);
        $this->assertSame($saldo, (int) round($devolucion->valor));
        $this->assertSame(0, (int) round($b->fresh()->saldo_favor));
        $this->get("/admin/matriculas/devoluciones/{$devolucion->id}")->assertOk()->assertSee('Saldo a favor (de la carrera anterior)');
    }

    public function test_ag3_con_dos_cambios_de_carrera_el_saldo_pasa_a_la_ultima(): void
    {
        $a = $this->matriculaConPlan();
        $this->pagarHasta($a, '2027-02-10');
        $b = $this->matriculas->cambiarPrograma($a->fresh(), $this->grupoNuevo(), 'Prefiere otra carrera');
        $saldo = (int) round($b->fresh()->saldo_favor);

        $c = $this->matriculas->cambiarPrograma($b->fresh(), $this->grupoNuevo(), 'Tampoco era esa');
        $this->assertSame($saldo, (int) round($c->fresh()->saldo_favor + $c->pagos()->get()->sum(fn (Pago $p) => $p->disponible())));
        $this->assertSame(0, (int) round($b->fresh()->saldo_favor));
    }

    public function test_ag7_con_dos_cambios_de_carrera_el_derecho_no_se_cobra_otra_vez(): void
    {
        $a = $this->matriculaConPlan('2026-12-07');
        $this->pagos->registrarPago($a, 200000, ['fecha_pago' => today()->toDateString(), 'metodo_pago' => 'Efectivo']);
        $b = $this->matriculas->cambiarPrograma($a->fresh(), $this->grupoNuevo(), 'Prefiere otra carrera');
        $c = $this->matriculas->cambiarPrograma($b->fresh(), $this->grupoNuevo(), 'Tampoco era esa');

        $this->assertFalse($b->pagos()->where('tipo', 'matricula')->exists());
        $this->assertFalse($c->pagos()->where('tipo', 'matricula')->exists(), 'El derecho ya se pagó en A');
    }

    public function test_ag8_no_se_anula_el_recibo_del_derecho_que_la_carrera_nueva_dio_por_pagado(): void
    {
        $a = $this->matriculaConPlan('2026-12-07');
        $recibo = $this->pagos->registrarPago($a, 200000, ['fecha_pago' => today()->toDateString(), 'metodo_pago' => 'Efectivo']);
        $this->matriculas->cambiarPrograma($a->fresh(), $this->grupoNuevo(), 'Prefiere otra carrera');

        $this->assertStringContainsString('se dio por pagado en la carrera', (string) $this->pagos->motivoNoAnulable($recibo->fresh()));
        $this->expectException(ValidationException::class);
        $this->pagos->anularRecaudo($recibo->fresh(), 'La transferencia no llegó');
    }

    public function test_ag9_cambiar_de_grupo_revisa_otra_vez_la_matricula_bloqueada(): void
    {
        $m = $this->matriculaConPlan();
        $otro = $this->grupo($m->programa, 'Mañana', null, 'activo', '2026-11-16');   // todavía no empieza: sí le sirve
        $vieja = $m->fresh();   // la que validó la Form Request
        // Mientras tanto otra persona la aplaza
        $this->matriculas->cambiarEstado($m->fresh(), 'aplazado', today(), 'Viaje');

        try {
            $this->matriculas->cambiarGrupo($vieja, $otro);
            $this->fail('Movió de grupo una matrícula aplazada');
        } catch (ValidationException) {
            $this->assertSame('aplazado', $m->fresh()->estado);
            $this->assertSame($vieja->curso_id, $m->fresh()->curso_id);
        }
    }

    /* ── Grupos, estados y malla ── */

    public function test_ag10_un_grupo_con_historia_no_cambia_de_carrera(): void
    {
        $docente = $this->docente();
        $otra = $this->programa(['Mañana'], 1600, 10);
        $grupo = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', $docente, 'activo', '2026-09-07', [$this->sesion('Lunes', '07:00', '11:00')]);
        // Ya dictó clases (aunque hoy no tenga a nadie inscrito)
        $this->putJson("/admin/cursos/{$grupo->id}", ['programa_id' => $otra->id, 'docente_id' => $docente->id, 'jornada' => 'Mañana',
            'fecha_inicio' => '2026-09-07', 'estado' => 'activo'])->assertJsonValidationErrors(['programa_id' => 'ya tiene historia']);
        $this->assertNotSame($otra->id, $grupo->fresh()->programa_id);

        // Uno en planificación sin nada todavía sí cambia
        $nuevo = $this->grupo($grupo->programa, 'Mañana', $docente, 'planificacion', '2027-01-11', [$this->sesion('Martes', '07:00', '11:00')]);
        $this->putJson("/admin/cursos/{$nuevo->id}", ['programa_id' => $otra->id, 'docente_id' => $docente->id, 'jornada' => 'Mañana',
            'fecha_inicio' => '2027-01-11', 'estado' => 'planificacion'])->assertOk();
    }

    public function test_ag11_un_boton_de_estado_desde_una_pagina_vieja_no_hace_lo_contrario(): void
    {
        $grupo = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', $this->docente(), 'planificacion', '2027-01-11');
        $this->patchJson("/admin/cursos/{$grupo->id}/estado", ['cerrar' => true, 'desde' => 'planificacion'])->assertOk();
        $this->assertSame('finalizado', $grupo->fresh()->estado);
        // La otra pestaña todavía lo ve en planificación: antes este segundo "Cerrar sin abrir" lo reabría y lo dejaba activo
        $this->patchJson("/admin/cursos/{$grupo->id}/estado", ['cerrar' => true, 'desde' => 'planificacion'])->assertStatus(409);
        $this->assertSame('finalizado', $grupo->fresh()->estado);

        $e = User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id, 'activo' => false]);
        $this->patchJson("/admin/estudiantes/{$e->id}/estado", ['desde' => 'activo'])->assertStatus(409);
        $this->assertFalse($e->fresh()->activo, 'Pidió desactivar una cuenta que ya estaba inactiva: no la activa');
    }

    public function test_ag18_un_modulo_que_ya_empezo_no_se_cambia_en_la_malla(): void
    {
        $p = $this->programa(['Mañana'], 400, 3);
        $p->modulos()->createMany([
            ['nombre' => 'Fundamentos', 'horas' => 100, 'orden' => 1],
            ['nombre' => 'Normativa', 'horas' => 100, 'orden' => 2],
            ['nombre' => 'Práctica', 'horas' => 200, 'orden' => 3],
        ]);
        $this->grupo($p, 'Mañana', $this->docente(), 'activo', '2026-11-02', [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00')]);
        $general = User::factory()->create(['role' => 'admin_general', 'sede_id' => null]);
        $malla = fn (array $nombres) => $this->actingAs($general)->putJson("/general/programas/{$p->id}", [
            'nombre' => $p->nombre, 'codigo' => $p->codigo, 'escuela_id' => $p->escuela_id, 'nivel' => $p->nivel, 'modalidad' => $p->modalidad,
            'estado' => 'activo', 'resolucion' => $p->resolucion ?: 'En trámite', 'jornadas' => ['Mañana'], 'cupo_grupo' => $p->cupo_grupo,
            'duracion_meses' => $p->duracion_meses, 'tipo_periodo' => $p->tipo_periodo, 'precio_total' => (int) $p->precio_total, 'matricula' => (int) $p->matricula,
            'modulos' => [['nombre' => $nombres[0], 'horas' => 100], ['nombre' => $nombres[1], 'horas' => 100], ['nombre' => $nombres[2], 'horas' => 200]],
        ]);

        $malla(['Fundamentos del oficio', 'Normativa', 'Práctica'])->assertJsonValidationErrors(['modulos' => 'El módulo «Fundamentos» ya empezó']);
        $malla(['Fundamentos', 'Normativa', 'Práctica final'])->assertOk();
        $this->assertSame(['Fundamentos', 'Normativa', 'Práctica final'], $p->modulos()->pluck('nombre')->all());
    }

    /* ── Cuentas y auditoría ── */

    public function test_ag6_administracion_admin_y_superadmin_cambian_su_correo_con_la_contrasena(): void
    {
        $cuentas = [
            'admin'         => $this->admin,
            'admin_general' => User::factory()->create(['role' => 'admin_general', 'sede_id' => null]),
            'superadmin'    => User::factory()->create(['role' => 'superadmin', 'sede_id' => null]),
        ];
        foreach ($cuentas as $rol => $u) {
            $datos = ['nombres' => 'Ana', 'apellidos' => 'Pérez', 'email' => "otro.$rol@esat.test"];
            $this->actingAs($u)->patch('/profile', $datos)->assertSessionHasErrors(['clave_actual' => 'Para cambiar tu correo escribe tu contraseña actual.']);
            $this->assertNotSame("otro.$rol@esat.test", $u->fresh()->email);
            $this->patch('/profile', $datos + ['clave_actual' => 'password'])->assertSessionHasNoErrors();
            $this->assertSame("otro.$rol@esat.test", $u->fresh()->email);
        }
    }

    public function test_ag17_lo_que_el_admin_hace_en_el_panel_general_no_queda_en_la_ultima_sede_a_la_que_entro(): void
    {
        $general = User::factory()->create(['role' => 'admin_general', 'sede_id' => null]);
        $this->actingAs($general)->post("/general/sedes/{$this->sede->id}/entrar")->assertRedirect();
        // Sin pulsar "Volver al panel general", crea una escuela desde el panel general
        $this->postJson('/general/escuelas', ['nombre' => 'Belleza'])->assertCreated();
        $this->assertNull(\App\Models\Sistema\Auditoria::where('user_id', $general->id)->where('descripcion', 'like', '%Belleza%')->value('sede_id'));
    }

    /* ── Ayudas ── */

    /** Matrícula mensual en un grupo que empezó el 7-sep (cuotas del 10-sep al 10-jun). */
    private function matriculaConPlan(string $inicioGrupo = '2026-09-07'): Matricula
    {
        $grupo = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', null, 'activo', $inicioGrupo);
        $m = $this->alIniciar($grupo, fn () => $this->matriculas->matricular(User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id]), $grupo, null));
        $m->update(['plan_pago' => 'mensual']);
        $this->pagos->generarCuotas($m->fresh(), $grupo->fecha_inicio);

        return $m->fresh();
    }

    /** Un grupo de otra carrera que empieza en enero. */
    private function grupoNuevo()
    {
        return $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', null, 'activo', '2027-01-11');
    }

    /** Paga todo lo que vence hasta $hasta (derecho y cuotas) en un solo recibo. */
    private function pagarHasta(Matricula $m, string $hasta)
    {
        $valor = $this->pagos->cobrosPorPagar($m)->filter(fn (Pago $p) => ! $p->fecha_vencimiento || $p->fecha_vencimiento->toDateString() <= $hasta)
            ->sum(fn (Pago $p) => $p->restante());

        return $this->pagos->registrarPago($m, $valor, ['fecha_pago' => today()->toDateString(), 'metodo_pago' => 'Efectivo']);
    }
}
