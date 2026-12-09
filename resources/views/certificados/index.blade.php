@extends('layouts.app')

{{-- Consulta de certificados (decidido con el usuario el 09-12-2026; Sitio/CertificadoController): con el número de documento,
     las carreras que la persona terminó en ESAT y su diploma de grado para descargar, sin iniciar sesión. El enlace de descarga
     vence a los 30 minutos. --}}

@section('title', 'Consulta tu certificado · ESAT')
@section('meta_description', 'Consulta y descarga tu diploma de grado de ESAT con tu número de documento.')

@push('styles')
    <link rel="stylesheet" href="{{ $recurso('assets/css/sitio/certificados.css') }}">
@endpush

@section('content')
    <nav class="migas" aria-label="Estás en">
        <ol class="section-inner">
            <li><a href="{{ route('home') }}">Inicio</a><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#ico-chev"/></svg></li>
            <li aria-current="page">Consulta tu certificado</li>
        </ol>
    </nav>

    <section class="cer">
        <div class="section-inner cer-grid">
            <div class="cer-principal">
                <header class="cer-cabeza">
                    <h1>Consulta tu <em>certificado</em></h1>
                    <p class="cer-lead">Escribe tu número de documento para ver las carreras que terminaste en ESAT y descargar tu diploma de grado.</p>
                </header>

                <form class="cer-form" method="POST" action="{{ route('certificados.consultar') }}">
                    @csrf
                    <div class="cer-campo">
                        <label for="cer-documento">Número de documento</label>
                        <div class="cer-buscar">
                            <input id="cer-documento" name="documento" inputmode="numeric" autocomplete="off" maxlength="20" required
                                   value="{{ old('documento', $consulta['documento'] ?? '') }}" placeholder="Sin puntos ni espacios"
                                   @error('documento') aria-invalid="true" aria-describedby="cer-documento-error" @enderror>
                            <button type="submit" class="btn btn-accent btn-lg">
                                Consultar
                                <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#ico-arrow"/></svg>
                            </button>
                        </div>
                        @error('documento')<p class="cer-error" id="cer-documento-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                </form>

                @if ($consulta)
                    <section class="cer-resultado" aria-live="polite" tabindex="-1" id="cer-resultado">
                        @if ($consulta['terminadas'])
                            <h2>{{ $consulta['nombre'] }}</h2>
                            <p class="cer-texto">{{ count($consulta['terminadas']) === 1 ? 'Terminó esta carrera' : 'Terminó estas carreras' }} en ESAT:</p>
                            <ul class="cer-lista">
                                @foreach ($consulta['terminadas'] as $c)
                                    <li class="cer-item">
                                        <span class="cer-item-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></span>
                                        <div class="cer-item-datos">
                                            <strong>{{ $c['programa'] }}</strong>
                                            <span>
                                                @if ($c['grado']) Graduado el {{ \Illuminate\Support\Carbon::parse($c['grado'])->translatedFormat('j \d\e F \d\e Y') }} @endif
                                                @if ($c['numero']) · Diploma {{ $c['numero'] }} @endif
                                            </span>
                                        </div>
                                        @if ($c['url'])
                                            <a href="{{ $c['url'] }}" class="btn btn-ghost cer-descargar" download>
                                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v12m0 0-5-5m5 5 5-5M5 20h14"/></svg>
                                                Descargar diploma
                                            </a>
                                        @else
                                            <span class="cer-pendiente">Diploma por cargar: pregúntalo en tu sede</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <h2>No encontramos certificados</h2>
                            <p class="cer-texto">Con el documento <strong>{{ $consulta['documento'] }}</strong> no hay carreras terminadas en ESAT. Revisa que esté bien escrito; si terminaste hace poco, puede que tu sede todavía no haya registrado tu grado.</p>
                        @endif
                    </section>
                @endif
            </div>

            <aside class="cer-lado">
                <h2>Antes de consultar</h2>
                <ul class="cer-notas">
                    <li>Aparecen las carreras en las que ya <strong>te graduaste</strong>.</li>
                    <li>El diploma lo carga la <strong>administración de tu sede</strong> después del grado.</li>
                    <li>Si tienes cuenta en ESAT, también lo encuentras en <strong>Mis certificados</strong>.</li>
                </ul>
                <p class="cer-lado-nota">¿No aparece tu diploma o hay un error?</p>
                <a href="{{ $wa('consultar mi certificado') }}" target="_blank" rel="noopener" class="btn btn-whatsapp">
                    <svg class="ico-relleno" viewBox="0 0 448 512" aria-hidden="true"><use href="#ico-whatsapp"/></svg>
                    Escríbenos por WhatsApp
                </a>
            </aside>
        </div>
    </section>
@endsection
