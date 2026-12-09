{{-- Estudiante › Mis documentos (Estudiante/Documentos/DocumentoController, 02-12-2026, decidido con el usuario): los
     documentos que pide la matrícula. Los sube escaneados (PDF, JPG o PNG de hasta 5 MB, DocumentosService) y la
     administración de su sede los aprueba o los rechaza con motivo; también se pueden entregar en papel. Todo real. --}}
@extends('estudiante.layout')

@section('title', 'Mis documentos')
@section('active', 'documentos')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/estudiante/documentos.css') }}?v={{ filemtime(public_path('assets/css/estudiante/documentos.css')) }}">
@endpush

@php
    $aprobados = $documentos->where('estado', 'aprobado')->count();
    $revision = $documentos->where('estado', 'en_revision')->count();
    $total = $documentos->count();
    $tag = ['aprobado' => 'Aprobado', 'en_revision' => 'En revisión', 'rechazado' => 'Rechazado', 'pendiente' => 'Falta'];
    $fecha = fn (?string $f) => $f ? \Illuminate\Support\Carbon::parse($f)->locale('es')->translatedFormat('j \d\e F \d\e Y') : '';
    $peso = fn (int $b) => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.').' MB' : max(1, (int) round($b / 1024)).' KB';
@endphp

@section('content')
<div class="mdo-wrap app-anim" id="mdo-app">

    <header class="mdo-header">
        <h2 class="mdo-title">Mis documentos</h2>
        <p class="mdo-sub">Los que pide ESAT para matricularte. Súbelos escaneados o tómales una foto con el celular (PDF, JPG o PNG de hasta 5 MB) y la administración de tu sede los revisa. También puedes entregarlos en papel en la sede.</p>
    </header>

    <div class="mdo-aviso" data-aviso role="status" hidden></div>

    @if ($total === 0)
        <div class="mdo-vacio">
            <p class="mdo-vacio-ttl">No tienes documentos pedidos</p>
            <p class="mdo-vacio-sub">La administración de tu sede te los asigna al registrarte.</p>
        </div>
    @else
        <p class="mdo-resumen">
            @if ($aprobados === $total)
                <strong class="is-bien">Documentación completa.</strong> Todos tus documentos están aprobados.
            @else
                <strong>{{ $aprobados }} de {{ $total }}</strong> aprobados{{ $revision ? ' · '.$revision.' en revisión' : '' }}.
                Sin todos aprobados no te pueden matricular.
            @endif
        </p>

        <ul class="mdo-lista">
            @foreach ($documentos as $d)
                <li class="mdo-item is-{{ $d['estado'] }}" data-id="{{ $d['id'] }}">
                    <div class="mdo-item-txt">
                        <p class="mdo-nombre">{{ $d['nombre'] }}</p>
                        @if ($d['estado'] === 'aprobado')
                            <p class="mdo-det">{{ $d['papel'] ? 'Recibido en papel el '.$fecha($d['fecha']) : 'Aprobado el '.$fecha($d['fecha']) }}.</p>
                        @elseif ($d['estado'] === 'en_revision')
                            <p class="mdo-det">Lo subiste el {{ $fecha($d['archivo']['subido']) }}. La administración lo está revisando.</p>
                        @elseif ($d['estado'] === 'rechazado')
                            <p class="mdo-det mdo-det-mal"><strong>No fue aprobado:</strong> {{ rtrim($d['motivo'], '. ') }}. Sube otro archivo.</p>
                        @else
                            <p class="mdo-det">Todavía no lo has subido ni entregado.</p>
                        @endif
                        @if ($d['archivo'])
                            <a class="mdo-archivo" href="{{ route('estudiante.documentos.archivo', $d['id']) }}">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
                                {{ $d['archivo']['nombre'] }} · {{ $peso($d['archivo']['tamano']) }}
                            </a>
                        @endif
                    </div>
                    <span class="mdo-tag is-{{ $d['estado'] }}">{{ $tag[$d['estado']] }}</span>
                    @if ($d['estado'] !== 'aprobado')
                        <div class="mdo-acciones">
                            <input type="file" id="mdo-arch-{{ $d['id'] }}" class="mdo-file" accept=".pdf,.jpg,.jpeg,.png" data-subir="{{ $d['id'] }}" data-nombre="{{ $d['nombre'] }}">
                            <label for="mdo-arch-{{ $d['id'] }}" class="mdo-btn mdo-btn-ghost" tabindex="0" role="button">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M17 8l-5-5-5 5"/><path d="M12 3v12"/></svg>
                                {{ $d['archivo'] ? 'Subir otro archivo' : 'Subir archivo' }}
                            </label>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/estudiante/documentos.js') }}?v={{ filemtime(public_path('assets/js/estudiante/documentos.js')) }}" defer></script>
@endpush
