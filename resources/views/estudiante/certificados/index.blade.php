{{-- Estudiante › Mis certificados (Estudiante/Certificados/CertificadoController, 03-12-2026, decidido con el usuario): las
     carreras que terminó en ESAT, cada una con el diploma de grado que sube la administración (para descargar), su número.
     También las que está cursando. Todo real. --}}
@extends('estudiante.layout')

@section('title', 'Mis certificados')
@section('active', 'certificados')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/estudiante/certificados.css') }}?v={{ filemtime(public_path('assets/css/estudiante/certificados.css')) }}">
@endpush

@php
    $fecha = fn (?string $f) => $f ? \Illuminate\Support\Carbon::parse($f)->locale('es')->translatedFormat('j \d\e F \d\e Y') : '—';
    $corto = fn (string $p) => str_replace('Técnico Laboral en ', '', $p);
@endphp

@section('content')
<div class="mce-wrap app-anim">

    <header class="mce-header">
        <h2 class="mce-title">Mis certificados</h2>
        <p class="mce-sub">Las carreras que terminaste en ESAT con tu diploma de grado. Descárgalo cuando lo necesites.</p>
    </header>

    @if ($terminadas->isEmpty())
        <div class="mce-vacio">
            <p class="mce-vacio-ttl">Todavía no tienes carreras terminadas</p>
            <p class="mce-vacio-sub">Cuando te gradúes, aquí estará tu diploma para descargarlo.</p>
        </div>
    @else
        <p class="mce-resumen"><strong>{{ $terminadas->count() === 1 ? '1 carrera terminada' : $terminadas->count().' carreras terminadas' }}</strong> en ESAT.</p>
        <ul class="mce-lista">
            @foreach ($terminadas as $t)
                <li class="mce-item">
                    <div class="mce-sello" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><circle cx="12" cy="9" r="6"/><path d="M8.5 13.5 7 22l5-3 5 3-1.5-8.5"/></svg>
                    </div>
                    <div class="mce-txt">
                        <p class="mce-nivel">Técnico Laboral</p>
                        <h3 class="mce-programa">{{ $corto($t['programa']) }}</h3>
                        <p class="mce-det">Graduado el {{ $fecha($t['grado']) }} · {{ number_format($t['horas'], 0, ',', '.') }} horas{{ $t['grupo'] ? ' · '.$t['grupo'] : '' }}</p>
                        @if ($t['certificado'])
                            <dl class="mce-datos">
                                <div><dt>Número</dt><dd>{{ $t['certificado']['numero'] }}</dd></div>
                            </dl>
                        @else
                            <p class="mce-pendiente">La administración de tu sede todavía no ha subido tu diploma. Cuando lo suba, aparece aquí para descargarlo.</p>
                        @endif
                    </div>
                    @if ($t['certificado'])
                        <a class="mce-btn" href="{{ $t['certificado']['url'] }}">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/></svg>
                            Descargar diploma
                        </a>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($enCurso->isNotEmpty())
        <section class="mce-curso">
            <h3 class="mce-curso-ttl">Cursando ahora</h3>
            @foreach ($enCurso as $c)
                @php $termino = $c['fin'] && $c['fin'] < now()->toDateString(); @endphp
                <p class="mce-curso-item"><strong>{{ $corto($c['programa']) }}</strong> ·
                    @if ($c['estado'] === 'aplazado')
                        aplazada. Tu diploma estará aquí cuando te gradúes.
                    @elseif ($termino)
                        terminaste las clases el {{ $fecha($c['fin']) }}: falta que la administración de tu sede registre tu grado. Después tu diploma estará aquí.
                    @else
                        termina el {{ $fecha($c['fin']) }}. Tu diploma estará aquí cuando te gradúes.
                    @endif
                </p>
            @endforeach
        </section>
    @endif
</div>
@endsection
