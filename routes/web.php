<?php

use App\Http\Controllers\AdminGeneral\Academico\AcademicoController as GeneralAcademicoController;
use App\Http\Controllers\AdminGeneral\Auditoria\AuditoriaController as GeneralAuditoriaController;
use App\Http\Controllers\AdminGeneral\Comunicados\ComunicadoController as GeneralComunicadoController;
use App\Http\Controllers\AdminGeneral\Configuracion\ConfiguracionController as GeneralConfiguracionController;
use App\Http\Controllers\AdminGeneral\Docentes\DocenteController as GeneralDocenteController;
use App\Http\Controllers\AdminGeneral\Estudiantes\EstudianteController as GeneralEstudianteController;
use App\Http\Controllers\AdminGeneral\Finanzas\FinanzasController as GeneralFinanzasController;
use App\Http\Controllers\AdminGeneral\Foro\ForoController as GeneralForoController;
use App\Http\Controllers\AdminGeneral\Inicio\InicioController as GeneralInicioController;
use App\Http\Controllers\AdminGeneral\Programas\EscuelaController as GeneralEscuelaController;
use App\Http\Controllers\AdminGeneral\Programas\ProgramaController as GeneralProgramaController;
use App\Http\Controllers\AdminGeneral\Reportes\ReporteController as GeneralReporteController;
use App\Http\Controllers\AdminGeneral\Secretarias\SecretariaController as GeneralSecretariaController;
use App\Http\Controllers\AdminGeneral\Sedes\EntrarSedeController;
use App\Http\Controllers\AdminGeneral\Sedes\SedeController as GeneralSedeController;
use App\Http\Controllers\Admin\Asistencia\AsistenciaController;
use App\Http\Controllers\Admin\Calificaciones\CalificacionController;
use App\Http\Controllers\Admin\Docentes\DocenteController;
use App\Http\Controllers\Admin\Estudiantes\EstudianteController;
use App\Http\Controllers\Admin\Grupos\GrupoController;
use App\Http\Controllers\Admin\Horarios\HorarioController;
use App\Http\Controllers\Admin\Matriculas\DocumentoController;
use App\Http\Controllers\Admin\Matriculas\MatriculaController;
use App\Http\Controllers\Admin\Matriculas\PagoController;
use App\Http\Controllers\Admin\Comunicados\ComunicadoController;
use App\Http\Controllers\Admin\Foro\ForoController;
use App\Http\Controllers\Admin\Inicio\InicioController;
use App\Http\Controllers\Admin\Reportes\ReporteController;
use App\Http\Controllers\Admin\Contabilidad\ContabilidadController;
use App\Http\Controllers\Admin\Contabilidad\EgresoController;
use App\Http\Controllers\Admin\Pagos\CarteraController;
use App\Http\Controllers\Admin\Programas\ProgramaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Sitio\PaginaController;
use App\Http\Controllers\Superadmin\Administradores\AdministradorController;
use App\Http\Controllers\Superadmin\Sistema\SistemaController;
use App\Http\Controllers\Docente\Asistencia\AsistenciaController as DocenteAsistenciaController;
use App\Http\Controllers\Docente\Grupos\GrupoController as DocenteGrupoController;
use App\Http\Controllers\Docente\Inicio\InicioController as DocenteInicioController;
use App\Http\Controllers\Docente\Notas\NotaController as DocenteNotaController;
use App\Http\Controllers\Docente\Aula\AulaController as DocenteAulaController;
use App\Http\Controllers\Docente\Comunicados\ComunicadoController as DocenteComunicadoController;
use App\Http\Controllers\Docente\Foro\ForoController as DocenteForoController;
use App\Http\Controllers\Docente\Documentos\DocumentoController as DocenteDocumentoController;
use App\Http\Controllers\Estudiante\Aula\AulaController as EstudianteAulaController;
use App\Http\Controllers\Estudiante\Comunicados\ComunicadoController as EstudianteComunicadoController;
use App\Http\Controllers\Estudiante\Foro\ForoController as EstudianteForoController;
use App\Http\Controllers\Estudiante\Certificados\CertificadoController as EstudianteCertificadoController;
use App\Http\Controllers\Admin\Matriculas\CertificadoController as MatriculaCertificadoController;
use App\Http\Controllers\AdminGeneral\Estudiantes\CertificadoController as GeneralCertificadoController;
use App\Http\Controllers\Estudiante\Documentos\DocumentoController as EstudianteDocumentoController;
use App\Http\Controllers\Estudiante\Inicio\InicioController as EstudianteInicioController;
use App\Http\Controllers\Estudiante\Pagos\PagoController as EstudiantePagoController;
use App\Http\Controllers\Estudiante\Programa\ProgramaController as EstudianteProgramaController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('home');

// ============ SUBPÁGINAS DEL SITIO PÚBLICO ============
// Las direcciones históricas conservan su nombre. El controlador verifica la publicación en BD.
foreach (array_keys(config('contenido.programas')) as $slug) {
    Route::get('/' . $slug, [PaginaController::class, 'programa'])->defaults('slug', $slug)->name('programas.' . $slug);
}
foreach (config('sitio.escuelas') as $escuela) {
    Route::get('/escuelas/' . $escuela['slug'], [PaginaController::class, 'escuela'])->defaults('slug', $escuela['slug'])->name('escuelas.' . $escuela['slug']);
}
// Programas, escuelas y líneas que cambiaron de nombre o salieron: su dirección vieja lleva a la de ahora
foreach (config('sitio.redirecciones') as $antes => $ahora) {
    Route::permanentRedirect('/' . $antes, '/' . $ahora);
}

// ============ ACADEMICO (Breeze) ============
Route::get('carreras/{slug}', [PaginaController::class, 'programa'])->where('slug', 'carrera-[0-9]+')->name('sitio.carrera');
Route::get('escuelas/{slug}', [PaginaController::class, 'escuela'])->where('slug', 'escuela-[0-9]+')->name('sitio.escuela');
// Inscripción en línea (03-12-2026): crea la cuenta del estudiante y su inscripción
Route::get('inscripcion', [\App\Http\Controllers\Sitio\InscripcionController::class, 'index'])->name('inscripcion');
Route::post('inscripcion', [\App\Http\Controllers\Sitio\InscripcionController::class, 'store'])->middleware('throttle:5,1')->name('inscripcion.store');
// Revisa que el documento y el correo no tengan ya una cuenta (no guarda nada)
Route::post('inscripcion/revisar', [\App\Http\Controllers\Sitio\InscripcionController::class, 'revisar'])->middleware('throttle:10,1')->name('inscripcion.revisar');

// Consulta pública de certificados (09-12-2026): con el número de documento, las carreras terminadas y su diploma
Route::get('certificados', [\App\Http\Controllers\Sitio\CertificadoController::class, 'index'])->name('certificados');
Route::post('certificados', [\App\Http\Controllers\Sitio\CertificadoController::class, 'consultar'])->middleware('throttle:10,1')->name('certificados.consultar');
Route::get('certificados/{certificado}/descargar', [\App\Http\Controllers\Sitio\CertificadoController::class, 'descargar'])
    ->whereNumber('certificado')->middleware(['signed', 'throttle:30,1'])->name('certificados.descargar');

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');


// ============ PANEL SUPERADMIN ============
// El creador del sistema (02-12-2026, decidido con el usuario): el estado técnico del sistema y la cuenta del Admin de ESAT.
// Sedes, estudiantes, auditoría y configuración son del Admin (panel general).
Route::middleware(['auth', 'role:superadmin'])->prefix('superadmin')->name('superadmin.')->group(function () {
    Route::get('/', [SistemaController::class, 'index'])->name('dashboard');
    Route::post('/sistema/correo-prueba', [SistemaController::class, 'correoPrueba'])->middleware('throttle:5,1')->name('sistema.correo');
    Route::post('/sistema/mantenimiento', [SistemaController::class, 'mantenimiento'])->name('sistema.mantenimiento');

    Route::get('/administradores', [AdministradorController::class, 'index'])->name('administradores');
    Route::post('/administradores', [AdministradorController::class, 'store'])->name('administradores.store');
    Route::put('/administradores/{administrador}', [AdministradorController::class, 'update'])->name('administradores.update');
    Route::patch('/administradores/{administrador}/toggle', [AdministradorController::class, 'toggleActivo'])->name('administradores.toggle');
    Route::patch('/administradores/{administrador}/clave', [AdministradorController::class, 'restablecerClave'])->name('administradores.clave');
});

// ============ PANEL ADMIN ============
// La secretaría trabaja en su sede; el Admin de ESAT también entra aquí, en la sede que eligió ("Entrar a la sede").
// Todas las pantallas leen la sede con User::sedeTrabajoId(); 'sede.trabajo' exige que el Admin ya haya elegido una.
Route::middleware(['auth', 'role:admin,admin_general', 'sede.trabajo', 'transaccion'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [InicioController::class, 'index'])->name('dashboard');

    // El catálogo (programas, precios, escuelas) lo maneja el Admin de ESAT; la sede elige cuáles ofrece
    Route::get('programas', [ProgramaController::class, 'index'])->name('programas');
    Route::patch('programas/{programa}/oferta', [ProgramaController::class, 'oferta'])->name('programas.oferta');

    Route::get('docentes', [DocenteController::class, 'index'])->name('docentes');
    Route::post('docentes', [DocenteController::class, 'store'])->name('docentes.store');
    Route::put('docentes/{docente}', [DocenteController::class, 'update'])->name('docentes.update');
    Route::patch('docentes/{docente}/estado', [DocenteController::class, 'cambiarEstado'])->name('docentes.estado');
    Route::patch('docentes/{docente}/documentos', [DocenteController::class, 'documento'])->name('docentes.documento');
    Route::patch('docentes/{docente}/documentos/{documento}/revision', [DocenteController::class, 'revisarDocumento'])->name('docentes.documento.revision');
    Route::get('docentes/{docente}/documentos/{documento}/archivo', [DocenteController::class, 'archivoDocumento'])->name('docentes.documento.archivo');

    // Panel "Grupos" (la tabla y la ruta se llaman cursos)
    Route::get('cursos', [GrupoController::class, 'index'])->name('cursos');
    Route::post('cursos', [GrupoController::class, 'store'])->name('cursos.store');
    Route::put('cursos/{curso}', [GrupoController::class, 'update'])->name('cursos.update');
    Route::patch('cursos/{curso}/estado', [GrupoController::class, 'cambiarEstado'])->name('cursos.estado');
    Route::patch('cursos/{curso}/modulos/{modulo}/inicio', [GrupoController::class, 'inicioModulo'])->name('cursos.modulos.inicio');

    Route::get('horarios', [HorarioController::class, 'index'])->name('horarios');
    Route::put('horarios/{curso}', [HorarioController::class, 'update'])->name('horarios.update');

    // Panel "Estudiantes": la persona (datos, contacto de emergencia, documentos). Matricular es de Matrículas.
    Route::get('estudiantes', [EstudianteController::class, 'index'])->name('estudiantes');
    Route::post('estudiantes', [EstudianteController::class, 'store'])->name('estudiantes.store');
    Route::put('estudiantes/{estudiante}', [EstudianteController::class, 'update'])->name('estudiantes.update');
    Route::patch('estudiantes/{estudiante}/clave', [EstudianteController::class, 'restablecerClave'])->name('estudiantes.clave');
    // La cuenta (no la matrícula): un retirado o graduado puede dejar de entrar; con matrícula vigente sigue activa
    Route::patch('estudiantes/{estudiante}/estado', [EstudianteController::class, 'cambiarEstado'])->name('estudiantes.estado');
    Route::patch('estudiantes/{estudiante}/documentos/{documento}', [EstudianteController::class, 'documento'])->name('estudiantes.documento');
    Route::patch('estudiantes/{estudiante}/documentos/{documento}/revision', [EstudianteController::class, 'revisarDocumento'])->name('estudiantes.documento.revision');
    Route::get('estudiantes/{estudiante}/documentos/{documento}/archivo', [EstudianteController::class, 'archivoDocumento'])->name('estudiantes.documento.archivo');

    // Panel "Matrículas": programa + grupo, cambio de grupo, estado de la matrícula y pagos
    Route::get('matriculas', [MatriculaController::class, 'index'])->name('matriculas');
    Route::post('matriculas', [MatriculaController::class, 'store'])->name('matriculas.store');
    Route::get('matriculas/{matricula}/historial', [MatriculaController::class, 'historial'])->name('matriculas.historial');
    Route::get('matriculas/{matricula}/destinos', [MatriculaController::class, 'destinos'])->name('matriculas.destinos');
    Route::patch('matriculas/{matricula}/grupo', [MatriculaController::class, 'cambiarGrupo'])->name('matriculas.grupo');
    Route::patch('matriculas/{matricula}/estado', [MatriculaController::class, 'cambiarEstado'])->name('matriculas.estado');
    Route::patch('matriculas/{matricula}/descuento', [MatriculaController::class, 'descuento'])->name('matriculas.descuento');
    // El plan lo elige el estudiante desde su panel; si todavía no lo eligió, la secretaría (24-11-2026)
    Route::patch('matriculas/{matricula}/plan', [MatriculaController::class, 'plan'])->name('matriculas.plan');
    Route::patch('matriculas/inscripciones/{inscripcion}/descartar', [MatriculaController::class, 'descartarInscripcion'])->name('matriculas.inscripciones.descartar');
    Route::post('matriculas/{matricula}/pagos', [PagoController::class, 'store'])->name('matriculas.pagos.store');
    Route::patch('matriculas/{matricula}/recaudos/{recaudo}/anular', [PagoController::class, 'anular'])->name('matriculas.pagos.anular');
    Route::get('matriculas/recibos/{recaudo}', [PagoController::class, 'recibo'])->name('matriculas.recibo');
    Route::patch('matriculas/{matricula}/programa', [MatriculaController::class, 'cambiarPrograma'])->name('matriculas.programa');
    Route::post('matriculas/{matricula}/devoluciones', [PagoController::class, 'devolucion'])->name('matriculas.devoluciones.store');
    Route::get('matriculas/devoluciones/{devolucion}', [PagoController::class, 'comprobanteDevolucion'])->name('matriculas.devolucion');
    Route::get('matriculas/{matricula}/constancia', [DocumentoController::class, 'constancia'])->name('matriculas.constancia');
    // Diploma de grado de una carrera terminada (03-12-2026)
    Route::post('matriculas/{matricula}/certificado', [MatriculaCertificadoController::class, 'subir'])->name('matriculas.certificado.subir');
    Route::get('matriculas/{matricula}/certificado', [MatriculaCertificadoController::class, 'archivo'])->name('matriculas.certificado.archivo');
    Route::get('matriculas/{matricula}/paz-y-salvo', [DocumentoController::class, 'pazYSalvo'])->name('matriculas.paz-y-salvo');

    // Panel "Asistencia": solo consulta (la toma el docente)
    Route::get('asistencia', [AsistenciaController::class, 'index'])->name('asistencia');

    // Panel "Calificaciones": consulta (la nota la pone el docente) y asignar la repetición de un módulo perdido (01-12-2026)
    Route::get('calificaciones', [CalificacionController::class, 'index'])->name('calificaciones');
    Route::post('calificaciones/{calificacion}/repeticiones', [CalificacionController::class, 'asignarRepeticion'])->whereNumber('calificacion')->name('calificaciones.repeticiones.store');
    Route::delete('calificaciones/repeticiones/{repeticion}', [CalificacionController::class, 'quitarRepeticion'])->whereNumber('repeticion')->name('calificaciones.repeticiones.destroy');

    // Panel "Pagos" (Finanzas): cartera, pagos recibidos, resumen de caja, por programa y devoluciones.
    // Registrar y anular un pago usan las rutas de Matrículas (matriculas.pagos.store / matriculas.pagos.anular).
    Route::get('pagos', [CarteraController::class, 'index'])->name('pagos');

    // Panel "Contabilidad" (Finanzas): ingresos (lo recaudado en Pagos) contra egresos de la sede.
    Route::get('contabilidad', [ContabilidadController::class, 'index'])->name('contabilidad');
    Route::post('contabilidad/egresos', [EgresoController::class, 'store'])->name('contabilidad.egresos.store');
    Route::put('contabilidad/egresos/{egreso}', [EgresoController::class, 'update'])->name('contabilidad.egresos.update');
    Route::patch('contabilidad/egresos/{egreso}/anular', [EgresoController::class, 'anular'])->name('contabilidad.egresos.anular');

    // Panel "Comunicados" (Comunicación): los del admin (toda la sede o un rol) y los que los docentes publican
    // a sus grupos (aquí solo se archivan). El PUT llega como POST con _method porque puede traer el adjunto.
    Route::get('comunicados', [ComunicadoController::class, 'index'])->name('comunicados');
    Route::post('comunicados', [ComunicadoController::class, 'store'])->name('comunicados.store');
    Route::put('comunicados/{comunicado}', [ComunicadoController::class, 'update'])->name('comunicados.update');
    Route::patch('comunicados/{comunicado}/archivar', [ComunicadoController::class, 'archivar'])->name('comunicados.archivar');
    Route::delete('comunicados/{comunicado}', [ComunicadoController::class, 'destroy'])->name('comunicados.destroy');
    Route::get('comunicados/{comunicado}/adjunto', [ComunicadoController::class, 'adjunto'])->name('comunicados.adjunto');

    // Panel "Foro" (Comunicación): el foro general de la sede y su moderación. Los POST pueden traer adjunto.
    Route::get('foro', [ForoController::class, 'index'])->name('foro');
    Route::post('foro/temas', [ForoController::class, 'store'])->name('foro.temas.store');
    Route::post('foro/temas/{tema}/mensajes', [ForoController::class, 'responder'])->name('foro.temas.responder');
    Route::patch('foro/temas/{tema}', [ForoController::class, 'estado'])->name('foro.temas.estado');
    Route::patch('foro/mensajes/{mensaje}/ocultar', [ForoController::class, 'ocultar'])->name('foro.mensajes.ocultar');
    Route::patch('foro/mensajes/{mensaje}/restaurar', [ForoController::class, 'restaurar'])->name('foro.mensajes.restaurar');
    Route::patch('foro/mensajes/{mensaje}/descartar', [ForoController::class, 'descartar'])->name('foro.mensajes.descartar');
    Route::get('foro/mensajes/{mensaje}/adjunto', [ForoController::class, 'adjunto'])->name('foro.adjunto');

    // Panel "Reportes": documentos formales por mes (solo consulta; reportes.js los arma al cierre del mes elegido)
    Route::get('reportes', [ReporteController::class, 'index'])->name('reportes');

});

// ============ PANEL ADMIN (ESAT GENERAL) ============
// Rol admin_general ("Admin"): toda ESAT, sin sede propia. Ve todo consolidado con filtro de sede, maneja la
// estructura (sedes, secretarías, catálogo), y para matricular/cobrar entra a una sede (EntrarSedeController).
Route::middleware(['auth', 'role:admin_general', 'transaccion'])->prefix('general')->name('general.')->group(function () {
    Route::post('sedes/{sede}/entrar', [EntrarSedeController::class, 'entrar'])->name('sedes.entrar');
    Route::post('salir-de-sede', [EntrarSedeController::class, 'salir'])->name('sedes.salir');

    Route::get('/', [GeneralInicioController::class, 'index'])->name('dashboard');

    // Estructura
    Route::get('sedes', [GeneralSedeController::class, 'index'])->name('sedes');
    Route::post('sedes', [GeneralSedeController::class, 'store'])->name('sedes.store');
    Route::put('sedes/{sede}', [GeneralSedeController::class, 'update'])->name('sedes.update');

    Route::get('secretarias', [GeneralSecretariaController::class, 'index'])->name('secretarias');
    Route::post('secretarias', [GeneralSecretariaController::class, 'store'])->name('secretarias.store');
    Route::put('secretarias/{secretaria}', [GeneralSecretariaController::class, 'update'])->name('secretarias.update');
    Route::patch('secretarias/{secretaria}/estado', [GeneralSecretariaController::class, 'estado'])->name('secretarias.estado');
    Route::patch('secretarias/{secretaria}/clave', [GeneralSecretariaController::class, 'restablecerClave'])->name('secretarias.clave');

    Route::get('programas', [GeneralProgramaController::class, 'index'])->name('programas');
    Route::post('programas', [GeneralProgramaController::class, 'store'])->name('programas.store');
    Route::put('programas/{programa}', [GeneralProgramaController::class, 'update'])->name('programas.update');
    Route::patch('programas/{programa}/estado', [GeneralProgramaController::class, 'estado'])->name('programas.estado');
    Route::patch('programas/{programa}/sedes/{sede}', [GeneralProgramaController::class, 'oferta'])->name('programas.oferta');
    Route::post('escuelas', [GeneralEscuelaController::class, 'store'])->name('escuelas.store');
    Route::put('escuelas/{escuela}', [GeneralEscuelaController::class, 'update'])->name('escuelas.update');
    Route::delete('escuelas/{escuela}', [GeneralEscuelaController::class, 'destroy'])->name('escuelas.destroy');

    // Personas
    Route::get('estudiantes', [GeneralEstudianteController::class, 'index'])->name('estudiantes');
    Route::post('estudiantes', [GeneralEstudianteController::class, 'store'])->name('estudiantes.store');
    Route::put('estudiantes/{estudiante}', [GeneralEstudianteController::class, 'update'])->name('estudiantes.update');

    Route::get('docentes', [GeneralDocenteController::class, 'index'])->name('docentes');
    Route::post('docentes', [GeneralDocenteController::class, 'store'])->name('docentes.store');
    Route::put('docentes/{docente}', [GeneralDocenteController::class, 'update'])->name('docentes.update');
    Route::patch('docentes/{docente}/estado', [GeneralDocenteController::class, 'estado'])->name('docentes.estado');
    Route::patch('docentes/{docente}/clave', [GeneralDocenteController::class, 'restablecerClave'])->name('docentes.clave');

    // Seguimiento (solo consulta)
    Route::get('academico', [GeneralAcademicoController::class, 'index'])->name('academico');
    Route::get('finanzas', [GeneralFinanzasController::class, 'index'])->name('finanzas');
    Route::get('reportes', [GeneralReporteController::class, 'index'])->name('reportes');

    // Comunicación
    Route::get('comunicados', [GeneralComunicadoController::class, 'index'])->name('comunicados');
    Route::post('comunicados', [GeneralComunicadoController::class, 'store'])->name('comunicados.store');
    Route::put('comunicados/{comunicado}', [GeneralComunicadoController::class, 'update'])->name('comunicados.update');
    Route::patch('comunicados/{comunicado}/archivar', [GeneralComunicadoController::class, 'archivar'])->name('comunicados.archivar');
    Route::delete('comunicados/{comunicado}', [GeneralComunicadoController::class, 'destroy'])->name('comunicados.destroy');

    Route::get('certificados/{certificado}/archivo', [GeneralCertificadoController::class, 'archivo'])->name('certificados.archivo');
    Route::get('foro', [GeneralForoController::class, 'index'])->name('foro');
    Route::post('foro/temas', [GeneralForoController::class, 'store'])->name('foro.temas.store');
    Route::post('foro/temas/{tema}/responder', [GeneralForoController::class, 'responder'])->name('foro.responder');
    Route::patch('foro/temas/{tema}/estado', [GeneralForoController::class, 'estado'])->name('foro.estado');
    Route::patch('foro/mensajes/{mensaje}/ocultar', [GeneralForoController::class, 'ocultar'])->name('foro.ocultar');
    Route::patch('foro/mensajes/{mensaje}/restaurar', [GeneralForoController::class, 'restaurar'])->name('foro.restaurar');
    Route::patch('foro/mensajes/{mensaje}/descartar', [GeneralForoController::class, 'descartar'])->name('foro.descartar');

    // Supervisión
    Route::get('auditoria', [GeneralAuditoriaController::class, 'index'])->name('auditoria');
    Route::get('configuracion', [GeneralConfiguracionController::class, 'index'])->name('configuracion');
    Route::put('configuracion/institucion', [GeneralConfiguracionController::class, 'institucion'])->name('configuracion.institucion');
    Route::put('configuracion/cobros', [GeneralConfiguracionController::class, 'cobros'])->name('configuracion.cobros');
    Route::put('configuracion/devolucion', [GeneralConfiguracionController::class, 'devolucion'])->name('configuracion.devolucion');
    Route::put('configuracion/seguridad', [GeneralConfiguracionController::class, 'seguridad'])->name('configuracion.seguridad');
    Route::patch('configuracion/bloqueadas/{usuario}', [GeneralConfiguracionController::class, 'desbloquear'])->name('configuracion.desbloquear');
});

// ============ PANEL DOCENTE ============
// Los grupos que tiene a cargo (curso_docente). Toma y corrige la asistencia y las notas mientras el
// grupo no haya terminado (PanelDocenteService); Admin › Asistencia y Calificaciones solo consultan. Su perfil es
// ProfileController (docente/perfil).
Route::middleware(['auth', 'role:docente', 'transaccion'])->prefix('docente')->name('docente.')->group(function () {
    Route::get('/', [DocenteInicioController::class, 'index'])->name('dashboard');
    // Mis documentos (02-12-2026): los de su contratación, escaneados; la administración de su sede los revisa
    Route::get('documentos', [DocenteDocumentoController::class, 'index'])->name('documentos');
    Route::post('documentos', [DocenteDocumentoController::class, 'subir'])->middleware('throttle:10,1')->name('documentos.subir');
    Route::get('documentos/{documento}/archivo', [DocenteDocumentoController::class, 'archivo'])->whereNumber('documento')->name('documentos.archivo');
    Route::get('grupos', [DocenteGrupoController::class, 'index'])->name('grupos');
    Route::get('asistencia', [DocenteAsistenciaController::class, 'index'])->name('asistencia');
    Route::post('asistencia/{curso}', [DocenteAsistenciaController::class, 'store'])->whereNumber('curso')->name('asistencia.guardar');
    Route::post('asistencia/{curso}/sin-clase', [DocenteAsistenciaController::class, 'sinClase'])->whereNumber('curso')->name('asistencia.sin_clase');
    Route::post('asistencia/{curso}/con-clase', [DocenteAsistenciaController::class, 'conClase'])->whereNumber('curso')->name('asistencia.con_clase');
    Route::get('notas', [DocenteNotaController::class, 'index'])->name('notas');
    Route::patch('notas/{curso}/{modulo}/peso', [DocenteNotaController::class, 'peso'])->whereNumber(['curso', 'modulo'])->name('notas.peso');
    Route::post('notas/{curso}/{modulo}', [DocenteNotaController::class, 'store'])->whereNumber(['curso', 'modulo'])->name('notas.guardar');

    // Aula virtual: evaluaciones y actividades de sus grupos (AulaService); los estudiantes responden y entregan desde su panel
    Route::get('aula', [DocenteAulaController::class, 'index'])->name('aula');
    Route::post('aula/{curso}/evaluaciones', [DocenteAulaController::class, 'crearEvaluacion'])->whereNumber('curso')->name('aula.evaluaciones.store');
    Route::put('aula/evaluaciones/{evaluacion}', [DocenteAulaController::class, 'editarEvaluacion'])->whereNumber('evaluacion')->name('aula.evaluaciones.update');
    Route::delete('aula/evaluaciones/{evaluacion}', [DocenteAulaController::class, 'eliminarEvaluacion'])->whereNumber('evaluacion')->name('aula.evaluaciones.destroy');
    Route::post('aula/{curso}/actividades', [DocenteAulaController::class, 'crearActividad'])->whereNumber('curso')->name('aula.actividades.store');
    Route::put('aula/actividades/{actividad}', [DocenteAulaController::class, 'editarActividad'])->whereNumber('actividad')->name('aula.actividades.update');
    Route::delete('aula/actividades/{actividad}', [DocenteAulaController::class, 'eliminarActividad'])->whereNumber('actividad')->name('aula.actividades.destroy');
    Route::get('aula/actividades/{actividad}/guia', [DocenteAulaController::class, 'guia'])->whereNumber('actividad')->name('aula.guia');
    Route::post('aula/{curso}/materiales', [DocenteAulaController::class, 'crearMaterial'])->whereNumber('curso')->name('aula.materiales.store');
    Route::put('aula/materiales/{material}', [DocenteAulaController::class, 'editarMaterial'])->whereNumber('material')->name('aula.materiales.update');
    Route::delete('aula/materiales/{material}', [DocenteAulaController::class, 'eliminarMaterial'])->whereNumber('material')->name('aula.materiales.destroy');
    Route::get('aula/materiales/{material}/archivo', [DocenteAulaController::class, 'material'])->whereNumber('material')->name('aula.material');
    Route::patch('aula/entregas/{entrega}', [DocenteAulaController::class, 'calificar'])->whereNumber('entrega')->name('aula.calificar');
    // Otra oportunidad para un estudiante (01-12-2026): otro intento de una evaluación o corrección de una entrega calificada
    Route::post('aula/evaluaciones/{evaluacion}/otro-intento', [DocenteAulaController::class, 'otroIntento'])->whereNumber('evaluacion')->name('aula.otro_intento');
    Route::post('aula/entregas/{entrega}/correccion', [DocenteAulaController::class, 'correccion'])->whereNumber('entrega')->name('aula.correccion');
    Route::get('aula/entregas/{entrega}/archivo', [DocenteAulaController::class, 'archivo'])->whereNumber('entrega')->name('aula.archivo');

    // Comunicados: los que le llegan (abrir uno lo marca leído) y los que publica a uno o varios de sus grupos
    // (ComunicadoDocenteService). El PUT llega como POST con _method porque puede traer el adjunto.
    Route::get('comunicados', [DocenteComunicadoController::class, 'index'])->name('comunicados');
    Route::post('comunicados', [DocenteComunicadoController::class, 'store'])->name('comunicados.store');
    Route::put('comunicados/{comunicado}', [DocenteComunicadoController::class, 'update'])->whereNumber('comunicado')->name('comunicados.update');
    Route::patch('comunicados/{comunicado}/archivar', [DocenteComunicadoController::class, 'archivar'])->whereNumber('comunicado')->name('comunicados.archivar');
    Route::delete('comunicados/{comunicado}', [DocenteComunicadoController::class, 'destroy'])->whereNumber('comunicado')->name('comunicados.destroy');
    Route::post('comunicados/{comunicado}/leido', [DocenteComunicadoController::class, 'leido'])->whereNumber('comunicado')->name('comunicados.leido');
    Route::get('comunicados/{comunicado}/adjunto', [DocenteComunicadoController::class, 'adjunto'])->whereNumber('comunicado')->name('comunicados.adjunto');

    // Foro de su sede (ForoService): lee, abre temas, responde y reporta; moderar es de la secretaría
    Route::get('foro', [DocenteForoController::class, 'index'])->name('foro');
    Route::post('foro/temas', [DocenteForoController::class, 'tema'])->name('foro.tema');
    Route::post('foro/temas/{tema}/mensajes', [DocenteForoController::class, 'responder'])->whereNumber('tema')->name('foro.responder');
    Route::post('foro/mensajes/{mensaje}/reportes', [DocenteForoController::class, 'reportar'])->whereNumber('mensaje')->name('foro.reportar');
    Route::get('foro/mensajes/{mensaje}/adjunto', [DocenteForoController::class, 'adjunto'])->whereNumber('mensaje')->name('foro.adjunto');
});

// ============ PANEL ESTUDIANTE ============
// Lo que ve el estudiante (PanelEstudianteService::datos) y lo poco que escribe: elegir su plan de pago (una vez),
// responder evaluaciones y entregar actividades del Aula virtual (AulaService), marcar comunicados leídos y participar en
// el foro de su sede (ForoService). Su perfil es ProfileController (estudiante/perfil).
Route::middleware(['auth', 'role:estudiante', 'transaccion'])->prefix('estudiante')->name('estudiante.')->group(function () {
    Route::get('/', [EstudianteInicioController::class, 'index'])->name('dashboard');
    // Mis documentos (02-12-2026): los que pide la matrícula, escaneados; la administración de su sede los revisa
    Route::get('documentos', [EstudianteDocumentoController::class, 'index'])->name('documentos');
    // Mis certificados (03-12-2026): sus carreras terminadas con el diploma que sube la administración
    Route::get('certificados', [EstudianteCertificadoController::class, 'index'])->name('certificados');
    Route::get('certificados/{certificado}/archivo', [EstudianteCertificadoController::class, 'archivo'])->whereNumber('certificado')->name('certificados.archivo');
    Route::post('documentos/{documento}', [EstudianteDocumentoController::class, 'subir'])->whereNumber('documento')->middleware('throttle:estudiante-publicar')->name('documentos.subir');
    Route::get('documentos/{documento}/archivo', [EstudianteDocumentoController::class, 'archivo'])->whereNumber('documento')->name('documentos.archivo');
    Route::get('programa', [EstudianteProgramaController::class, 'index'])->name('programa');

    Route::get('aula', [EstudianteAulaController::class, 'index'])->name('aula');
    // Escrituras con límite de frecuencia por estudiante (AppServiceProvider::limitarEscrituras, ES14)
    Route::post('aula/evaluaciones/{evaluacion}/iniciar', [EstudianteAulaController::class, 'iniciar'])->whereNumber('evaluacion')->middleware('throttle:estudiante')->name('aula.iniciar');
    Route::post('aula/evaluaciones/{evaluacion}/respuestas', [EstudianteAulaController::class, 'responder'])->whereNumber('evaluacion')->middleware('throttle:estudiante')->name('aula.responder');
    Route::post('aula/actividades/{actividad}/entrega', [EstudianteAulaController::class, 'entregar'])->whereNumber('actividad')->middleware('throttle:estudiante-publicar')->name('aula.entregar');
    Route::get('aula/entregas/{entrega}/archivo', [EstudianteAulaController::class, 'archivo'])->whereNumber('entrega')->name('aula.archivo');
    Route::get('aula/actividades/{actividad}/guia', [EstudianteAulaController::class, 'guia'])->whereNumber('actividad')->name('aula.guia');
    Route::get('aula/materiales/{material}/archivo', [EstudianteAulaController::class, 'material'])->whereNumber('material')->name('aula.material');

    Route::get('pagos', [EstudiantePagoController::class, 'index'])->name('pagos');
    Route::post('pagos/plan', [EstudiantePagoController::class, 'plan'])->middleware('throttle:estudiante')->name('pagos.plan');

    Route::get('comunicados', [EstudianteComunicadoController::class, 'index'])->name('comunicados');
    Route::post('comunicados/{comunicado}/leido', [EstudianteComunicadoController::class, 'leido'])->whereNumber('comunicado')->middleware('throttle:estudiante')->name('comunicados.leido');
    Route::get('comunicados/{comunicado}/adjunto', [EstudianteComunicadoController::class, 'adjunto'])->whereNumber('comunicado')->name('comunicados.adjunto');

    Route::get('foro', [EstudianteForoController::class, 'index'])->name('foro');
    Route::post('foro/temas', [EstudianteForoController::class, 'tema'])->middleware('throttle:estudiante-publicar')->name('foro.tema');
    Route::post('foro/temas/{tema}/mensajes', [EstudianteForoController::class, 'responder'])->whereNumber('tema')->middleware('throttle:estudiante-publicar')->name('foro.responder');
    Route::post('foro/mensajes/{mensaje}/reportes', [EstudianteForoController::class, 'reportar'])->whereNumber('mensaje')->middleware('throttle:estudiante-publicar')->name('foro.reportar');
    Route::get('foro/mensajes/{mensaje}/adjunto', [EstudianteForoController::class, 'adjunto'])->whereNumber('mensaje')->name('foro.adjunto');
});

Route::middleware(['auth', 'transaccion'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    // Pide la contraseña actual para cambiar el correo: con límite, para no probar claves con una sesión ajena abierta
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware('throttle:10,1')->name('profile.update');
    // Sin "eliminar mi cuenta": borraría en cascada matrículas, pagos y recibos. Desactivar es del admin.
});

require __DIR__.'/auth.php';
