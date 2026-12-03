<?php

namespace Tests\Feature\Admin;

use App\Models\Finanzas\Matricula;
use App\Models\Finanzas\Pago;
use App\Models\User;
use App\Services\Academico\MatriculaService;
use App\Services\Finanzas\PagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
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
        SymfonyRequest::setTrustedHosts([]);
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

    /* ── Bajos: cuentas, sesiones, publicación y sitio ── */

    public function test_bajos_confirmar_la_clave_tiene_limite(): void
    {
        $this->actingAs($this->admin);
        for ($i = 0; $i < 6; $i++) {
            $this->post('/confirm-password', ['password' => "mala$i"])->assertSessionHasErrors('password');
        }
        $this->post('/confirm-password', ['password' => 'mala7'])->assertStatus(429);
    }

    public function test_bajos_cambiar_la_clave_cierra_las_otras_sesiones(): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert(['id' => 'sesion-en-otro-computador', 'user_id' => $this->admin->id, 'payload' => '', 'last_activity' => time()]);
        $this->actingAs($this->admin)->put('/password', ['current_password' => 'password', 'password' => 'Nueva-clave-2026', 'password_confirmation' => 'Nueva-clave-2026'])
            ->assertSessionHasNoErrors();
        $this->assertFalse(DB::table('sessions')->where('id', 'sesion-en-otro-computador')->exists());
    }

    public function test_bajos_estado_del_sistema_revisa_lo_de_despliegue(): void
    {
        $textos = collect(app(\App\Services\Sistema\EstadoSistemaService::class)->configuracion()['puntos'])->pluck('texto')->all();
        foreach (['Clave de la aplicación (APP_KEY)', 'Cookie de sesión solo por HTTPS', 'Sesiones cifradas', 'Registro sin detalle de depuración', 'Envío de formularios de hasta 11 MB'] as $t) {
            $this->assertContains($t, $textos);
        }
    }

    public function test_bajos_publicacion_sin_rutas_storage_con_hsts_y_sin_el_brief_ni_el_correo_en_la_url(): void
    {
        $this->assertFalse(collect(app('router')->getRoutes())->contains(fn ($r) => str_starts_with($r->uri(), 'storage/')), 'Sin rutas /storage del disco privado');

        // En producción solo se atiende el dominio de APP_URL (AG5): la petición va a ese dominio, por HTTPS
        $this->app['env'] = 'production';
        $this->get('https://'.parse_url((string) config('app.url'), PHP_URL_HOST).'/')->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $this->get('https://atacante.example/')->assertStatus(400);
        $this->app['env'] = 'testing';
        SymfonyRequest::setTrustedHosts([]);   // la lista de dominios es estática: no debe pasar a las otras peticiones
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('THESIS:', $html, 'El contrato de diseño no sale en el HTML');
        $this->assertDoesNotMatchRegularExpression('/id="newsletterEmail"[^>]*name=/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="email"[^>]*id="newsletterEmail"/', $html);
    }

    public function test_bajos_una_redireccion_que_viene_de_un_error_deshace_lo_escrito(): void
    {
        $antes = DB::table('configuraciones')->count();
        $request = \Illuminate\Http\Request::create('/admin/algo', 'POST');
        $respuesta = (new \App\Http\Middleware\TransaccionEscritura)->handle($request, function () {
            DB::table('configuraciones')->insert(['clave' => 'prueba_transaccion', 'valor' => '1']);

            return redirect('/')->withException(ValidationException::withMessages(['x' => 'mal']));
        });
        $this->assertTrue($respuesta->isRedirection());
        $this->assertSame($antes, DB::table('configuraciones')->count());
    }

    /* ── Bajos: grupos, académico y documentos impresos ── */

    public function test_bajos_reabrir_un_grupo_revisa_que_la_sede_siga_ofreciendo_la_carrera(): void
    {
        $p = $this->programa(['Mañana'], 1600, 10);
        $grupo = $this->grupo($p, 'Mañana', $this->docente(), 'planificacion', '2027-01-11');
        $this->patchJson("/admin/cursos/{$grupo->id}/estado", ['cerrar' => true, 'desde' => 'planificacion'])->assertOk();
        $p->sedes()->detach($this->sede->id);
        $r = $this->patchJson("/admin/cursos/{$grupo->id}/estado", ['desde' => 'finalizado'])->assertStatus(422);
        $this->assertStringContainsString('ya no ofrece esta carrera', $r->json('message'));
        $this->assertSame('finalizado', $grupo->fresh()->estado);
    }

    public function test_bajos_grupos_revisa_el_tope_de_horas_con_lo_ya_dictado(): void
    {
        // 400 h en 12 meses; empezó el 7-sep con 4 h los lunes y ya tiene asistencia
        $docente = $this->docente();
        $p = $this->programa(['Mañana'], 400, 12);
        $grupo = $this->grupo($p, 'Mañana', $docente, 'activo', '2026-09-07', [$this->sesion('Lunes', '07:00', '11:00')]);
        \App\Models\Academico\Asistencia::create(['curso_id' => $grupo->id, 'estudiante_id' => User::factory()->create(['role' => 'estudiante', 'sede_id' => $this->sede->id])->id,
            'fecha' => '2026-09-07', 'estado' => 'presente', 'registrado_por' => $docente->id]);
        // Desde mañana, 8 h por semana: lo dictado más lo que viene cabe en las 400 h (con el horario nuevo sobre todo el año no)
        $this->putJson("/admin/horarios/{$grupo->id}", ['docente_id' => $docente->id,
            'sesiones' => [$this->sesion('Lunes', '07:00', '11:00'), $this->sesion('Miércoles', '07:00', '11:00')]])->assertOk();
        // Cambiarle algo al grupo ya no choca con el tope
        $this->putJson("/admin/cursos/{$grupo->id}", ['programa_id' => $p->id, 'docente_id' => $docente->id, 'jornada' => 'Mañana',
            'fecha_inicio' => '2026-09-07', 'estado' => 'activo'])->assertOk();
    }

    public function test_bajos_editar_un_grupo_o_un_docente_de_otra_sede_no_muestra_sus_datos(): void
    {
        $otra = $this->otraSede();
        $grupo = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', null, 'activo', '2026-09-07', [], $otra);
        $this->putJson("/admin/cursos/{$grupo->id}", ['estado' => 'finalizado'])->assertForbidden();
        $docente = $this->docente('activo', $otra);
        $this->putJson("/admin/docentes/{$docente->id}", [])->assertForbidden();
    }

    public function test_bajos_los_documentos_impresos_usan_los_datos_de_configuracion(): void
    {
        \App\Models\Institucional\Configuracion::guardar('institucion_nombre', 'Escuela de Prueba ESAT');
        // El encabezado de la hoja de Reportes y el del recibo de Finanzas (antes escritos a mano)
        $this->get('/admin/reportes')->assertOk()->assertSee('institucion: {"nombre":"Escuela de Prueba ESAT"', false);
        $general = User::factory()->create(['role' => 'admin_general', 'sede_id' => null]);
        $this->actingAs($general)->get('/general/finanzas')->assertOk()->assertSee('<p class="fin-modal-sub">Escuela de Prueba ESAT · NIT', false);
    }

    /* ── Bajos: concurrencia (M13), con una instancia vieja como la que validó la Form Request ── */

    public function test_bajos_un_egreso_no_se_anula_dos_veces(): void
    {
        $e = \App\Models\Finanzas\Egreso::create(['sede_id' => $this->sede->id, 'comprobante' => 'CE-2026-00001', 'fecha' => '2026-11-01',
            'categoria' => 'arriendo', 'concepto' => 'Arriendo de noviembre', 'beneficiario' => 'Inmobiliaria', 'valor' => 900000,
            'metodo_pago' => 'Efectivo', 'registrado_por' => $this->admin->id]);
        $vieja = $e->fresh();
        app(\App\Services\Finanzas\ContabilidadService::class)->anular($e, 'Se registró dos veces');
        $this->expectException(ValidationException::class);
        app(\App\Services\Finanzas\ContabilidadService::class)->anular($vieja, 'Otro motivo');
    }

    public function test_bajos_un_comunicado_archivado_no_cambia_su_motivo(): void
    {
        $c = \App\Models\Comunicacion\Comunicado::create(['sede_id' => $this->sede->id, 'autor_id' => $this->admin->id, 'titulo' => 'Aviso',
            'mensaje' => 'Texto', 'destino' => 'sede', 'estado' => 'publicado', 'publicado_en' => now()]);
        $vieja = $c->fresh();
        app(\App\Services\Comunicacion\ComunicadoService::class)->archivar($c, 'Ya pasó la fecha');
        try {
            app(\App\Services\Comunicacion\ComunicadoService::class)->archivar($vieja, 'Otro motivo');
            $this->fail('Archivó dos veces');
        } catch (ValidationException) {
            $this->assertSame('Ya pasó la fecha', $c->fresh()->motivo_archivo);
        }
    }

    public function test_bajos_no_se_asigna_un_docente_que_ya_no_esta_activo(): void
    {
        $docente = $this->docente();
        $grupo = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', null, 'planificacion', '2027-01-11');
        $docente->docentePerfil()->update(['estado' => 'inactivo']);   // otra persona lo desactivó mientras tanto
        $this->expectException(ValidationException::class);
        $grupo->asignarDocente($docente->id);
    }

    /* ── Bajos: comunicados y Admin general ── */

    public function test_bajos_la_administracion_no_descarga_el_adjunto_del_borrador_de_un_docente(): void
    {
        \Illuminate\Support\Facades\Storage::fake(\App\Services\Comunicacion\ComunicadoService::disco());
        \Illuminate\Support\Facades\Storage::disk(\App\Services\Comunicacion\ComunicadoService::disco())->put('comunicados/prueba.pdf', '%PDF');
        $grupo = $this->grupo($this->programa(['Mañana'], 1600, 10), 'Mañana', $this->docente(), 'activo', '2026-09-07');
        $c = \App\Models\Comunicacion\Comunicado::create(['sede_id' => $this->sede->id, 'autor_id' => $grupo->docente()->id, 'titulo' => 'Borrador',
            'destino' => 'grupo', 'curso_id' => $grupo->id, 'estado' => 'borrador', 'adjunto_ruta' => 'comunicados/prueba.pdf', 'adjunto_nombre' => 'a.pdf']);
        $this->get("/admin/comunicados/{$c->id}/adjunto")->assertNotFound();
        $c->update(['estado' => 'publicado', 'publicado_en' => now()]);
        $this->get("/admin/comunicados/{$c->id}/adjunto")->assertOk();
    }

    public function test_bajos_el_admin_no_borra_copias_archivadas_ni_borradores_de_otro_admin(): void
    {
        $a = User::factory()->create(['role' => 'admin_general', 'sede_id' => null]);
        $b = User::factory()->create(['role' => 'admin_general', 'sede_id' => null]);
        $otra = $this->otraSede();
        $datos = ['autor_id' => $a->id, 'titulo' => 'Para todas', 'destino' => 'sede', 'lote' => 'lote-prueba'];
        $aqui = \App\Models\Comunicacion\Comunicado::create($datos + ['sede_id' => $this->sede->id, 'estado' => 'borrador']);
        $archivada = \App\Models\Comunicacion\Comunicado::create($datos + ['sede_id' => $otra->id, 'estado' => 'archivado', 'archivado_en' => now(),
            'archivado_por' => $this->admin->id, 'motivo_archivo' => 'No aplica en esta sede']);

        $this->actingAs($b)->deleteJson("/general/comunicados/{$aqui->id}")->assertForbidden();
        $this->actingAs($a)->deleteJson("/general/comunicados/{$aqui->id}")->assertOk();
        $this->assertFalse(\App\Models\Comunicacion\Comunicado::whereKey($aqui->id)->exists());
        $this->assertTrue(\App\Models\Comunicacion\Comunicado::whereKey($archivada->id)->exists(), 'La copia archivada por la sede se queda');
    }

    public function test_bajos_el_admin_ve_por_que_volvio_al_panel_general(): void
    {
        $general = User::factory()->create(['role' => 'admin_general', 'sede_id' => null]);
        $this->actingAs($general)->get('/admin/matriculas')->assertRedirect(route('general.dashboard'));
        $this->get(route('general.dashboard'))->assertOk()->assertSee('Primero elige en qué sede vas a trabajar.');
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
