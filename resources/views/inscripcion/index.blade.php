@extends('layouts.app')

{{-- Inscripción en línea (decidido con el usuario el 03-12-2026; Sitio/InscripcionController): el aspirante elige carrera, sede
     y jornada de la oferta real (la administración le asigna el grupo al matricularlo), llena sus datos y su contacto de
     emergencia, y queda con su cuenta de estudiante y la sesión iniciada para subir los documentos. Es gratis. --}}

@section('title', 'Inscríbete en línea · ESAT')
@section('meta_description', 'Inscríbete gratis en una carrera técnica de ESAT: elige la carrera, la sede y la jornada, y sube tus documentos desde tu cuenta.')

@push('styles')
    <link rel="stylesheet" href="{{ $recurso('assets/css/sitio/inscripcion.css') }}">
@endpush
@push('scripts')
    <script>window.INS = @json($datos);</script>
    <script src="{{ $recurso('assets/js/sitio/inscripcion.js') }}" defer></script>
@endpush

@section('content')
    <nav class="migas" aria-label="Estás en">
        <ol class="section-inner">
            <li><a href="{{ route('home') }}">Inicio</a><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#ico-chev"/></svg></li>
            <li aria-current="page">Inscripción en línea</li>
        </ol>
    </nav>

    <section class="ins">
        <div class="section-inner ins-grid">
            <div class="ins-principal">
                <header class="ins-cabeza">
                    <h1>Inscríbete en <em>línea</em></h1>
                    <p class="ins-lead">Es gratis y toma unos minutos. Elige tu carrera, llena tus datos y después sube tus documentos desde tu cuenta: la sede te confirma tu grupo.</p>
                </header>

                <ol class="ins-pasos" id="ins-pasos">
                    <li class="is-actual"><span>1</span>Carrera</li>
                    <li><span>2</span>Datos personales</li>
                    <li><span>3</span>Contacto</li>
                    <li><span>4</span>Emergencia</li>
                    <li><span>5</span>Confirmar</li>
                </ol>

                <form class="ins-form" id="ins-form" novalidate>
                    {{-- Paso 1 --}}
                    <fieldset class="ins-paso" data-paso="1">
                        <legend>¿Qué quieres estudiar?</legend>
                        <div class="ins-campo">
                            <label for="ins-carrera">Carrera</label>
                            <select id="ins-carrera" name="carrera" required><option value="">Elige una carrera</option></select>
                        </div>
                        <div class="ins-campo">
                            <span class="ins-lbl" id="ins-sede-lbl">Sede</span>
                            <div class="ins-sedes" id="ins-sedes" role="radiogroup" aria-labelledby="ins-sede-lbl"></div>
                        </div>
                        <div class="ins-campo">
                            <span class="ins-lbl" id="ins-jornada-lbl">Jornada</span>
                            <div class="ins-jornadas" id="ins-jornadas" role="radiogroup" aria-labelledby="ins-jornada-lbl">
                                <p class="ins-ayuda">Elige primero la carrera y la sede.</p>
                            </div>
                            <p class="ins-ayuda">El grupo exacto te lo asigna la sede al matricularte, según los cupos de esa jornada.</p>
                        </div>
                    </fieldset>

                    {{-- Pasos 2 a 4: los mismos campos, en el mismo orden y con las mismas reglas que el registro de estudiantes de la
                         administración (admin/estudiantes, EstudianteRequest), alineados el 16-12-2026 --}}
                    {{-- Paso 2 --}}
                    <fieldset class="ins-paso" data-paso="2" hidden>
                        <legend>Datos personales</legend>
                        <div class="ins-fila">
                            <div class="ins-campo"><label for="ins-nombres">Nombres</label><input id="ins-nombres" name="nombres" autocomplete="given-name" maxlength="100" required></div>
                            <div class="ins-campo"><label for="ins-apellidos">Apellidos</label><input id="ins-apellidos" name="apellidos" autocomplete="family-name" maxlength="100" required></div>
                        </div>
                        <div class="ins-fila">
                            <div class="ins-campo">
                                <label for="ins-tipo">Tipo de documento</label>
                                <select id="ins-tipo" name="tipo_documento" required>
                                    <option value="">Elige</option>
                                    @foreach ($tipos as $clave => $texto)
                                        <option value="{{ $clave }}">{{ $texto }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ins-campo"><label for="ins-documento">Número de documento</label><input id="ins-documento" name="numero_documento" inputmode="numeric" maxlength="11" required></div>
                        </div>
                        {{-- Expedición del documento (03-12-2026): los municipios agrupados por departamento, con buscador --}}
                        <div class="ins-fila">
                            <div class="ins-campo"><label for="ins-expedicion">Fecha de expedición</label><input id="ins-expedicion" name="fecha_expedicion" type="date" required></div>
                            <div class="ins-campo">
                                <label for="ins-exp">Lugar de expedición</label>
                                <select id="ins-exp" name="lugar_expedicion" data-uno="municipio" data-varios="municipios" required><option value="">Elige el municipio</option></select>
                            </div>
                        </div>
                        <div class="ins-fila">
                            <div class="ins-campo">
                                <label for="ins-nacimiento">Fecha de nacimiento</label>
                                <input id="ins-nacimiento" name="fecha_nacimiento" type="date" required>
                                <span class="ins-ayuda" id="ins-edad" aria-live="polite"></span>
                            </div>
                            <div class="ins-campo">
                                <label for="ins-genero">Género</label>
                                <select id="ins-genero" name="genero" required>
                                    <option value="">Elige</option>
                                    @foreach ($generos as $clave => $texto)
                                        <option value="{{ $clave }}">{{ $texto }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        {{-- Solo con cédula de extranjería o PPT (EstudianteRequest::DOCUMENTOS_EXTRANJERO), como en la administración --}}
                        <div class="ins-campo" id="ins-nac-donde" hidden>
                            <span class="ins-lbl" id="ins-nac-lbl">¿Dónde naciste?</span>
                            <div class="ins-donde" role="radiogroup" aria-labelledby="ins-nac-lbl">
                                <label class="ins-op"><input type="radio" name="nacio" value="co" checked><strong>En Colombia</strong></label>
                                <label class="ins-op"><input type="radio" name="nacio" value="fuera"><strong>En otro país</strong></label>
                            </div>
                        </div>
                        <div class="ins-fila" id="ins-nac-col">
                            <div class="ins-campo"><label for="ins-nac-depto">Departamento de nacimiento</label><select id="ins-nac-depto" name="departamento_nacimiento" required><option value="">Elige</option></select></div>
                            <div class="ins-campo"><label for="ins-nac-ciudad">Ciudad de nacimiento</label><select id="ins-nac-ciudad" name="lugar_nacimiento" required disabled><option value="">Elige el departamento</option></select></div>
                        </div>
                        <div class="ins-fila" id="ins-nac-ext" hidden>
                            <div class="ins-campo"><label for="ins-pais">País de nacimiento</label><select id="ins-pais" name="pais_nacimiento"><option value="">Elige</option></select></div>
                            <div class="ins-campo"><label for="ins-nac-ext-ciudad">Ciudad de nacimiento</label><input id="ins-nac-ext-ciudad" name="lugar_nacimiento_ext" maxlength="100"></div>
                        </div>
                    </fieldset>

                    {{-- Paso 3 --}}
                    <fieldset class="ins-paso" data-paso="3" hidden>
                        <legend>Contacto</legend>
                        <div class="ins-fila">
                            <div class="ins-campo"><label for="ins-correo">Correo electrónico</label><input id="ins-correo" name="email" type="email" autocomplete="email" maxlength="255" required></div>
                            <div class="ins-campo"><label for="ins-celular">Celular</label><input id="ins-celular" name="telefono" type="tel" inputmode="numeric" autocomplete="tel-national" maxlength="12" placeholder="3001234567" required></div>
                        </div>
                        <div class="ins-campo"><label for="ins-direccion">Dirección de residencia</label><input id="ins-direccion" name="direccion" autocomplete="street-address" maxlength="255" required></div>
                        <div class="ins-fila">
                            <div class="ins-campo"><label for="ins-res-depto">Departamento de residencia</label><select id="ins-res-depto" name="departamento_residencia" required><option value="">Elige</option></select></div>
                            <div class="ins-campo"><label for="ins-res-ciudad">Ciudad de residencia</label><select id="ins-res-ciudad" name="ciudad_residencia" required disabled><option value="">Elige el departamento</option></select></div>
                        </div>
                        <p class="ins-texto">Tu correo será tu usuario para entrar a tu cuenta y tu contraseña inicial, tu número de documento. Podrás cambiarla desde tu perfil.</p>
                    </fieldset>

                    {{-- Paso 4 --}}
                    <fieldset class="ins-paso" data-paso="4" hidden>
                        <legend>Contacto de emergencia</legend>
                        <p class="ins-texto" id="ins-contacto-nota">A quién llamar si te pasa algo. Su celular debe ser distinto al tuyo.</p>
                        <div class="ins-fila">
                            <div class="ins-campo"><label for="ins-c-nombre">Nombre completo</label><input id="ins-c-nombre" name="contacto_nombre" maxlength="120" required></div>
                            <div class="ins-campo"><label for="ins-c-celular">Celular</label><input id="ins-c-celular" name="contacto_celular" type="tel" inputmode="numeric" maxlength="12" required></div>
                        </div>
                        <div class="ins-campo"><label for="ins-c-parentesco">Parentesco</label><select id="ins-c-parentesco" name="contacto_parentesco" required><option value="">Elige</option></select></div>
                    </fieldset>

                    {{-- Paso 5 --}}
                    <fieldset class="ins-paso" data-paso="5" hidden>
                        <legend>Revisa y confirma</legend>
                        <dl class="ins-resumen" id="ins-resumen"></dl>
                        <label class="ins-check">
                            <input type="checkbox" id="ins-acepto" name="acepto" required>
                            <span>Autorizo a ESAT a tratar mis datos personales para gestionar mi inscripción y mi matrícula, según la Ley 1581 de 2012.</span>
                        </label>
                    </fieldset>

                    <p class="ins-error" id="ins-error" role="alert" hidden></p>

                    <div class="ins-acciones">
                        <button type="button" class="btn btn-ghost" id="ins-atras" hidden>
                            <svg viewBox="0 0 24 24" aria-hidden="true" class="ins-flecha-atras"><use href="#ico-arrow"/></svg>
                            Atrás
                        </button>
                        <button type="submit" class="btn btn-accent btn-lg" id="ins-siguiente">
                            <span id="ins-siguiente-txt">Siguiente</span>
                            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#ico-arrow"/></svg>
                        </button>
                    </div>
                </form>

                {{-- Confirmación (después de enviar) --}}
                <section class="ins-listo" id="ins-listo" hidden tabindex="-1">
                    <div class="ins-listo-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></div>
                    <h2 id="ins-listo-titulo">¡Listo! Tu inscripción quedó recibida</h2>
                    <p class="ins-lead" id="ins-listo-texto"></p>
                    <dl class="ins-cuenta">
                        <div><dt>Usuario</dt><dd id="ins-listo-usuario"></dd></div>
                        <div><dt>Contraseña</dt><dd id="ins-listo-clave"></dd></div>
                    </dl>
                    <p class="ins-texto">Sube en <strong>Mis documentos</strong> la copia de tu documento de identidad, tu certificado de estudios y tu certificado de afiliación a salud. Sin ellos no te pueden matricular.</p>
                    <a href="{{ route('login') }}" class="btn btn-accent btn-lg" id="ins-listo-ir">
                        Subir mis documentos
                        <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#ico-arrow"/></svg>
                    </a>
                </section>
            </div>

            <aside class="ins-lado">
                <h2>Cómo sigue</h2>
                <ol class="ins-ruta">
                    <li><strong>Te inscribes</strong><span>Con esto se crea tu cuenta en ESAT.</span></li>
                    <li><strong>Subes tus documentos</strong><span>Desde tu cuenta, escaneados o en foto.</span></li>
                    <li><strong>La sede los revisa</strong><span>Si falta algo, te dice qué corregir.</span></li>
                    <li><strong>Te matriculan</strong><span>En un grupo de la jornada que elegiste.</span></li>
                </ol>
                <p class="ins-lado-nota">¿Tienes dudas antes de inscribirte?</p>
                <a href="{{ $wa('inscribirme en una carrera') }}" target="_blank" rel="noopener" class="btn btn-whatsapp">
                    <svg class="ico-relleno" viewBox="0 0 448 512" aria-hidden="true"><use href="#ico-whatsapp"/></svg>
                    Escríbenos por WhatsApp
                </a>
            </aside>
        </div>
    </section>
@endsection
