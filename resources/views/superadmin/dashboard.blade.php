@extends('superadmin.layout')

{{-- Superadmin › Estado del sistema (02-12-2026, decidido con el usuario): el tablero técnico de quien creó el sistema.
     Todo sale de EstadoSistemaService (nada de ejemplo). No maneja ESAT: eso es del Admin. --}}

@section('title', 'Estado del sistema')
@section('page-title', 'Estado del sistema')
@section('active', 'inicio')
@section('content-class', 'app-sis-content')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/superadmin/dashboard.css') }}">
@endpush

@php
    $d = $datos;
    $tam = function (?int $b) {
        if ($b === null) return 'No disponible';
        foreach (['GB' => 1024 ** 3, 'MB' => 1024 ** 2, 'KB' => 1024] as $u => $n) {
            if ($b >= $n) return number_format($b / $n, 1, ',', '.').' '.$u;
        }
        return $b.' bytes';
    };
    $etiqueta = ['bien' => 'Bien', 'aviso' => 'Revisar', 'mal' => 'Falta'];
    $bloques = [$d['correo']['estado'], $d['tarea']['estado'], $d['grupos']['estado'], $d['errores']['estado'], $d['espacio']['estado'], $d['configuracion']['estado']];
    $porRevisar = count(array_filter($bloques, fn ($e) => $e !== 'bien'));
@endphp

@section('content')
    <div class="app-alert app-alert-success" data-aviso role="status" hidden></div>
    <p class="app-page-intro">
        Lo que necesita estar bien para que la plataforma funcione: correo, tarea diaria, errores, espacio y configuración.
        @if ($porRevisar)
            <strong class="sis-resumen is-aviso">{{ $porRevisar === 1 ? '1 cosa por revisar' : $porRevisar.' cosas por revisar' }}.</strong>
        @else
            <strong class="sis-resumen is-bien">Todo está bien.</strong>
        @endif
    </p>

    @if ($d['mantenimiento'])
        <div class="sis-mant-aviso" role="status">
            <strong>La plataforma está en mantenimiento.</strong> Nadie más puede entrar hasta que lo apagues abajo.
        </div>
    @endif

    <div class="sis-grid">
        {{-- Correo --}}
        <section class="app-panel sis-card">
            <header class="sis-card-head">
                <h2>Correo</h2>
                <span class="sis-tag is-{{ $d['correo']['estado'] }}">{{ $etiqueta[$d['correo']['estado']] }}</span>
            </header>
            <p class="sis-texto">{{ $d['correo']['texto'] }}</p>
            <dl class="sis-datos">
                <div><dt>Remitente</dt><dd>{{ $d['correo']['remitente'] ?: 'Sin definir' }}</dd></div>
                <div><dt>Envío</dt><dd>{{ $d['correo']['mailer'] }}</dd></div>
            </dl>
            <div class="sis-acciones">
                <button type="button" class="app-btn-secondary" data-accion="correo">Enviar correo de prueba</button>
                <span class="sis-ayuda">Llega a {{ auth()->user()->email }}</span>
            </div>
        </section>

        {{-- Tarea diaria --}}
        <section class="app-panel sis-card">
            <header class="sis-card-head">
                <h2>Tarea diaria de pagos</h2>
                <span class="sis-tag is-{{ $d['tarea']['estado'] }}">{{ $etiqueta[$d['tarea']['estado']] }}</span>
            </header>
            <p class="sis-texto">{{ $d['tarea']['texto'] }}</p>
            <dl class="sis-datos">
                <div><dt>Qué hace</dt><dd>Marca como vencidas las cuotas que pasaron su fecha</dd></div>
                <div><dt>Última vez</dt><dd>{{ $d['tarea']['ultima'] ? \Illuminate\Support\Carbon::parse($d['tarea']['ultima'])->format('d/m/Y g:i a') : 'Nunca' }}</dd></div>
            </dl>
        </section>

        <section class="app-panel sis-card">
            <header class="sis-card-head">
                <h2>Estados de grupos</h2>
                <span class="sis-tag is-{{ $d['grupos']['estado'] }}">{{ $etiqueta[$d['grupos']['estado']] }}</span>
            </header>
            <p class="sis-texto">{{ $d['grupos']['texto'] }}</p>
            <dl class="sis-datos">
                <div><dt>Qué hace</dt><dd>Activa y finaliza grupos a las 00:15</dd></div>
                <div><dt>Última vez</dt><dd>{{ $d['grupos']['ultima'] ?? 'Nunca' }}</dd></div>
            </dl>
        </section>

        {{-- Espacio --}
        <section class="app-panel sis-card">
            <header class="sis-card-head">
                <h2>Espacio</h2>
                <span class="sis-tag is-{{ $d['espacio']['estado'] }}">{{ $etiqueta[$d['espacio']['estado']] }}</span>
            </header>
            <dl class="sis-datos sis-datos-3">
                <div><dt>Base de datos</dt><dd>{{ $tam($d['espacio']['base']) }}</dd></div>
                <div><dt>Archivos subidos</dt><dd>{{ $tam($d['espacio']['archivos']) }}</dd></div>
                <div><dt>Libre en el disco</dt><dd>{{ $tam($d['espacio']['libre']) }}</dd></div>
            </dl>
            <p class="sis-ayuda">Los archivos son las tareas, guías, material y adjuntos de comunicados y del foro.</p>
        </section>

        {{-- Mantenimiento --}}
        <section class="app-panel sis-card">
            <header class="sis-card-head">
                <h2>Modo mantenimiento</h2>
                <span class="sis-tag {{ $d['mantenimiento'] ? 'is-aviso' : 'is-bien' }}">{{ $d['mantenimiento'] ? 'Prendido' : 'Apagado' }}</span>
            </header>
            <p class="sis-texto">
                {{ $d['mantenimiento']
                    ? 'Todos ven "Estamos haciendo mantenimiento" menos tú. Apágalo cuando termines la actualización.'
                    : 'Préndelo antes de actualizar la plataforma: todos verán "Estamos haciendo mantenimiento" y solo tú podrás entrar.' }}
            </p>
            <div class="sis-acciones">
                <button type="button" class="{{ $d['mantenimiento'] ? 'app-btn-primary' : 'app-btn-secondary' }}" data-accion="mantenimiento"
                    data-activo="{{ $d['mantenimiento'] ? '0' : '1' }}">{{ $d['mantenimiento'] ? 'Apagar mantenimiento' : 'Prender mantenimiento' }}</button>
            </div>
        </section>

        {{-- Configuración de producción --}}
        <section class="app-panel sis-card sis-card-ancha">
            <header class="sis-card-head">
                <h2>Configuración</h2>
                <span class="sis-tag is-{{ $d['configuracion']['estado'] }}">{{ $etiqueta[$d['configuracion']['estado']] }}</span>
            </header>
            <ul class="sis-checks">
                @foreach ($d['configuracion']['puntos'] as $p)
                    <li class="{{ $p['bien'] ? 'is-bien' : 'is-aviso' }}">
                        <span class="sis-check" aria-hidden="true">{{ $p['bien'] ? '✓' : '!' }}</span>
                        <span class="sis-check-txt">{{ $p['texto'] }}</span>
                        <span class="sis-check-val">{{ $p['valor'] }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="sis-ayuda">En el computador de desarrollo es normal que varias salgan por revisar; en el servidor deben quedar todas bien (DESPLIEGUE.md).</p>
        </section>

        {{-- Errores --}}
        <section class="app-panel sis-card sis-card-ancha">
            <header class="sis-card-head">
                <h2>Errores recientes</h2>
                <span class="sis-tag is-{{ $d['errores']['estado'] }}">{{ $d['errores']['semana'] === 0 ? 'Ninguno esta semana' : ($d['errores']['semana'] === 1 ? '1 esta semana' : $d['errores']['semana'].' esta semana') }}</span>
            </header>
            @if (count($d['errores']['ultimos']))
                <ul class="sis-errores">
                    @foreach ($d['errores']['ultimos'] as $e)
                        <li>
                            <span class="sis-err-fecha">{{ \Illuminate\Support\Carbon::parse($e['fecha'])->format('d/m/Y g:i a') }}</span>
                            <span class="sis-err-msg">{{ $e['mensaje'] }}</span>
                        </li>
                    @endforeach
                </ul>
                <p class="sis-ayuda">Los últimos {{ count($d['errores']['ultimos']) }} del registro del servidor (storage/logs). El detalle completo está allí.</p>
            @else
                <p class="sis-texto">No hay errores en el registro del servidor.</p>
            @endif
        </section>
    </div>
@endsection

@push('scripts')
    <script>
        window.SIS_RUTAS = { correo: @json(route('superadmin.sistema.correo')), mantenimiento: @json(route('superadmin.sistema.mantenimiento')) };
    </script>
    <script src="{{ asset('assets/js/superadmin/dashboard.js') }}" defer></script>
@endpush
