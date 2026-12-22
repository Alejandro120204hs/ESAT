@extends('layouts.app')

{{-- El catálogo aporta la oferta real y, cuando existe, la ficha editorial. --}}

@section('title', $programa['titulo_seo'])
@section('meta_description', $programa['descripcion_seo'])

{{-- El cierre del footer se vuelve la invitación a inscribirse en este programa. --}}
@section('cierre_titulo', $programa['cierre_titulo'])
@section('cierre_texto', $programa['cierre_texto'])
@section('cierre_tema', $programa['tema_wa'])
@section('cierre_boton', 'Pedir información')

@push('styles')
    <link rel="stylesheet" href="{{ $recurso('assets/css/sitio/subpaginas.css') }}">
@endpush
@push('scripts')
    <script src="{{ $recurso('assets/js/sitio/subpaginas.js') }}" defer></script>
@endpush

@php
    $inscripcion = $programa['abierta'] ? route('inscripcion', ['carrera' => $slug]) : null;
    [$practicaFoto, $practicaTitulo, $practicaTexto] = $programa['practica'];
    $fotoPractica = $foto($practicaFoto);
@endphp

@section('content')
    @include('paginas.partes.migas', ['migas' => [
        ['Inicio', route('home')],
        [$escuela['nombre'], $urlEscuela($escuela['slug'])],
        [$programa['nombre'], null],
    ]])

    @include('paginas.partes.hero', ['hero' => ['foto' => $programa['foto_portada'], 'inscribir' => $inscripcion] + $programa + ['secundario' => ['Ver el programa', '#formacion']]])

    @include('paginas.partes.barra', ['antes' => $escuela['nombre'], 'nombre' => $programa['nombre'], 'tema' => $programa['tema_wa'], 'inscribir' => $inscripcion])

    <section class="sub-formacion" id="formacion">
        <div class="section-inner sub-formacion-grid">
            <div class="sub-formacion-cabeza" data-revelar>
                <h2>Información de la carrera</h2>
                <p>{{ $programa['resumen'] }}</p>
            </div>
            <ul class="sub-competencias" data-revelar="escalonar">
                @foreach ([['ico-building', 'Sedes', $programa['sedes']], ['ico-cert', 'Jornadas', $programa['jornadas']]] as [$icono, $titulo, $datos])
                    @if ($datos)
                        <li>
                            <span class="sub-competencia-nodo"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#{{ $icono }}"/></svg></span>
                            <div><h3>{{ $titulo }}</h3><p>{{ implode(' · ', $datos) }}</p></div>
                        </li>
                    @endif
                @endforeach
                @unless ($programa['abierta'])
                    <li><div><p>Las inscripciones en línea aún no están disponibles para esta carrera.</p></div></li>
                @endunless
            </ul>
        </div>
    </section>

    @if ($programa['editorial'])
    {{-- ============ FORMACIÓN PRÁCTICA ============ --}}
    <section class="sub-formacion">
        <div class="section-inner sub-formacion-grid">
            <div class="sub-formacion-cabeza" data-revelar>
                <h2>{{ $programa['formacion'][0] }}</h2>
                <p>{{ $programa['formacion'][1] }}</p>
            </div>
            <ul class="sub-competencias" data-revelar="escalonar">
                @foreach ($programa['competencias'] as [$icono, $titulo, $texto])
                    <li>
                        <span class="sub-competencia-nodo"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#{{ $icono }}"/></svg></span>
                        <div>
                            <h3>{{ $titulo }}</h3>
                            <p>{{ $texto }}</p>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- ============ PROYECCIÓN ============ --}}
    <section class="sub-proyeccion">
        <div class="section-inner">
            <div class="section-head es-dividida" data-revelar>
                <h2>{{ $programa['proyeccion'][0] }}</h2>
                <p>{{ $programa['proyeccion'][1] }}</p>
            </div>
            <div class="sub-salidas">
                @foreach ($programa['salidas'] as [$titulo, $texto, $icono, $acento, $archivo])
                    @php $f = $foto($archivo); @endphp
                    <article class="sub-salida acento-{{ $acento }} {{ $f ? '' : 'sin-foto' }}" data-revelar="mascara" data-retraso="{{ $loop->index * 0.1 }}">
                        @if ($f)
                            <img src="{{ $f['src'] }}" @if ($f['srcset']) srcset="{{ $f['srcset'] }}" sizes="(max-width: 900px) 100vw, 33vw" @endif alt="" loading="lazy" decoding="async">
                        @endif
                        <div class="sub-salida-velo" aria-hidden="true"></div>
                        <div class="sub-salida-cuerpo">
                            <span class="sub-salida-icono"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#{{ $icono }}"/></svg></span>
                            <h3>{{ $titulo }}</h3>
                            <p>{{ $texto }}</p>
                        </div>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ============ PRÁCTICA ============
         La foto se abre con el scroll, de un marco angosto a todo el ancho. --}}
    <section class="sub-practica">
        <div class="sub-practica-marco {{ $fotoPractica ? '' : 'sin-foto' }}" id="practicaMarco">
            @if ($fotoPractica)
                <img src="{{ $fotoPractica['src'] }}" @if ($fotoPractica['srcset']) srcset="{{ $fotoPractica['srcset'] }}" sizes="100vw" @endif alt="" loading="lazy" decoding="async">
            @endif
            <div class="sub-practica-velo" aria-hidden="true"></div>
            <div class="section-inner sub-practica-texto" data-revelar>
                <h2>{{ $practicaTitulo }}</h2>
                <p>{{ $practicaTexto }}</p>
            </div>
        </div>
    </section>

    {{-- ============ GALERÍA ============
         Fotos reales del programa que envió ESAT (programas.{slug}.galeria). Son contenido,
         no fondo: cada una lleva su descripción. La cuadrícula cambia de forma según cuántas haya. --}}
    @if (! empty($programa['galeria']))
        <section class="sub-galeria" aria-labelledby="galeriaTitulo">
            <div class="section-inner">
                <div class="sub-galeria-cabeza" data-revelar>
                    <h2 id="galeriaTitulo">Nuestros estudiantes</h2>
                    <p>Fotos reales de las prácticas y salidas del programa.</p>
                </div>
                <ul class="sub-galeria-lista" data-revelar="escalonar">
                    @foreach ($programa['galeria'] as [$archivo, $descripcion, $encuadre])
                        @php $g = $foto($archivo); @endphp
                        @if ($g)
                            <li>
                                <img src="{{ $g['src'] }}" @if ($g['srcset']) srcset="{{ $g['srcset'] }}" sizes="(max-width: 600px) 100vw, (max-width: 900px) 50vw, 640px" @endif
                                     alt="{{ $descripcion }}" style="object-position: {{ $encuadre }}" loading="lazy" decoding="async">
                            </li>
                        @endif
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    @endif
    @include('paginas.partes.respaldo')

    {{-- ============ MÁS PROGRAMAS DE LA ESCUELA ============ --}}
    @if (count($hermanos))
        <section class="sub-otros">
            <div class="section-inner">
                <div class="sub-otros-cabeza" data-revelar>
                    <h2>Más programas de la {{ $escuela['nombre'] }}</h2>
                    <a href="{{ $urlEscuela($escuela['slug']) }}" class="btn btn-outline">
                        Ver la escuela
                        <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#ico-arrow"/></svg>
                    </a>
                </div>
                <ul class="sub-otros-lista" data-revelar="escalonar">
                    @foreach ($hermanos as $o)
                        @php $fo = $foto($o['foto_portada']); @endphp
                        <li>
                            <a href="{{ $urlPrograma($o['slug']) }}" class="sub-otro">
                                <span class="sub-otro-foto">
                                    @if ($fo)
                                        <img src="{{ $fo['src'] }}" @if ($fo['srcset']) srcset="{{ $fo['srcset'] }}" sizes="160px" @endif alt="" loading="lazy" decoding="async">
                                    @else
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#{{ $escuela['icono'] }}"/></svg>
                                    @endif
                                </span>
                                <span class="sub-otro-texto">
                                    <strong>{{ $o['nombre'] }}</strong>
                                    <span>{{ $o['lema'] }}</span>
                                </span>
                                <svg class="sub-otro-flecha" viewBox="0 0 24 24" aria-hidden="true"><use href="#ico-arrow"/></svg>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif
@endsection
