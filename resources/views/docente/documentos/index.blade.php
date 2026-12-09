{{-- Docente › Mis documentos (Docente/Documentos/DocumentoController, 02-12-2026, decidido con el usuario): los documentos de
     su contratación (DocenteDocumento::LISTA). Los sube escaneados (PDF, JPG o PNG de hasta 5 MB, DocumentosService) y la
     administración de su sede los aprueba o los rechaza con motivo; también se pueden entregar en papel. Los antecedentes
     vencen al año de la fecha del documento. Todo real. --}}
@extends('docente.layout')

@section('title', 'Mis documentos')
@section('active', 'documentos')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/docente/documentos.css') }}?v={{ filemtime(public_path('assets/css/docente/documentos.css')) }}">
@endpush

@php
    $lista = collect($documentos['lista']);
    $tag = ['recibido' => 'Recibido', 'en_revision' => 'En revisión', 'rechazado' => 'Rechazado', 'pendiente' => 'Falta', 'vencido' => 'Vencido', 'no_aplica' => 'No aplica'];
    $fecha = fn (?string $f) => $f ? \Illuminate\Support\Carbon::parse($f)->locale('es')->translatedFormat('j M Y') : '';
    $peso = fn (int $b) => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.').' MB' : max(1, (int) round($b / 1024)).' KB';
    $listos = $lista->whereIn('estado', ['recibido', 'no_aplica'])->count();
@endphp

@section('content')
<div class="dmd-wrap app-anim" id="dmd-app">

    <header class="dmd-header">
        <h2 class="dmd-title">Mis documentos</h2>
        <p class="dmd-sub">Los de tu contratación con ESAT. Súbelos escaneados o tómales una foto (PDF, JPG o PNG de hasta 5 MB) y la administración de tu sede los revisa. También puedes entregarlos en papel en la sede.</p>
    </header>

    <div class="dmd-aviso" data-aviso role="status" hidden></div>

    <p class="dmd-resumen">
        @if ($documentos['faltan'] === 0 && $documentos['porRevisar'] === 0)
            <strong class="is-bien">Documentación completa.</strong> Todos tus documentos están recibidos.
        @else
            <strong>{{ $listos }} de {{ $lista->count() }}</strong> recibidos{{ $documentos['porRevisar'] ? ' · '.$documentos['porRevisar'].' en revisión' : '' }}{{ $documentos['faltan'] ? ' · '.$documentos['faltan'].' por subir' : '' }}.
            @if ($documentos['vencidos'])
                {{ $documentos['vencidos'] === 1 ? 'Un antecedente venció' : $documentos['vencidos'].' antecedentes vencieron' }}: sube el nuevo.
            @endif
        @endif
    </p>

    @foreach ($lista->groupBy('grupo') as $grupo => $docs)
        <section class="dmd-grupo">
            <h3 class="dmd-grupo-ttl">{{ $grupo }}</h3>
            <ul class="dmd-lista">
                @foreach ($docs as $i => $d)
                    @php $puede = ! in_array($d['estado'], ['recibido', 'no_aplica'], true); $k = md5($d['nombre']); @endphp
                    <li class="dmd-item is-{{ $d['estado'] }}">
                        <div class="dmd-item-txt">
                            <p class="dmd-nombre">{{ $d['nombre'] }}</p>
                            @if ($d['estado'] === 'recibido')
                                <p class="dmd-det">Del {{ $fecha($d['fecha']) }}{{ $d['vence'] ? ' · vence el '.$fecha($d['vence']) : '' }}.</p>
                            @elseif ($d['estado'] === 'vencido')
                                <p class="dmd-det dmd-det-mal">Venció el {{ $fecha($d['vence']) }}: sube uno nuevo.</p>
                            @elseif ($d['estado'] === 'en_revision')
                                <p class="dmd-det">Lo subiste el {{ $fecha($d['archivo']['subido']) }}. La administración lo está revisando.</p>
                            @elseif ($d['estado'] === 'rechazado')
                                <p class="dmd-det dmd-det-mal"><strong>No fue aprobado:</strong> {{ rtrim($d['motivo'], '. ') }}. Sube otro archivo.</p>
                            @elseif ($d['estado'] === 'no_aplica')
                                <p class="dmd-det">La administración marcó que no aplica para ti.</p>
                            @else
                                <p class="dmd-det">{{ $d['puedeNoAplicar'] ? 'Si no lo tienes porque no aplica, avísale a la administración de tu sede.' : 'Todavía no lo has subido ni entregado.' }}</p>
                            @endif
                            @if ($d['archivo'] && $d['id'])
                                <a class="dmd-archivo" href="{{ route('docente.documentos.archivo', $d['id']) }}">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
                                    {{ $d['archivo']['nombre'] }} · {{ $peso($d['archivo']['tamano']) }}
                                </a>
                            @endif
                        </div>
                        <span class="dmd-tag is-{{ $d['estado'] }}">{{ $tag[$d['estado']] }}</span>
                        @if ($puede)
                            <div class="dmd-acciones">
                                @if ($d['venceAlAnio'])
                                    <label class="dmd-fecha">Fecha del documento
                                        <input type="date" id="dmd-fecha-{{ $k }}" max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}">
                                    </label>
                                @endif
                                <input type="file" id="dmd-arch-{{ $k }}" class="dmd-file" accept=".pdf,.jpg,.jpeg,.png"
                                    data-subir="{{ $d['nombre'] }}" data-fecha="{{ $d['venceAlAnio'] ? 'dmd-fecha-'.$k : '' }}">
                                <label for="dmd-arch-{{ $k }}" class="dmd-btn dmd-btn-ghost" tabindex="0" role="button">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M17 8l-5-5-5 5"/><path d="M12 3v12"/></svg>
                                    {{ $d['archivo'] ? 'Subir otro archivo' : 'Subir archivo' }}
                                </label>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
</div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/docente/documentos.js') }}?v={{ filemtime(public_path('assets/js/docente/documentos.js')) }}" defer></script>
@endpush
