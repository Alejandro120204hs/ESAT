{{-- Exportar a Excel, Word o PDF (exportar.js): datos del encabezado de los documentos (Admin › Configuración y quién lo
     genera). El panel general es de todo ESAT: la sede sale en los filtros. Se incluye en cada pantalla con "Exportar". --}}
@php
    $expInst = \App\Models\Institucional\Configuracion::institucion();
    $expCfg = [
        'institucion' => ['nombre' => $expInst['nombre'], 'sigla' => $expInst['sigla'], 'nit' => $expInst['nit'], 'licencia' => $expInst['licencia']],
        'sede'        => null,
        'usuario'     => trim(auth()->user()->nombres.' '.auth()->user()->apellidos),
        'logo'        => asset('assets/img/logo.png'),
    ];
@endphp
@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin_general/exportar.css') }}?v={{ filemtime(public_path('assets/css/admin_general/exportar.css')) }}">
@endpush
@prepend('scripts')
    <script>window.GEN_EXPORTAR_CFG = @json($expCfg);</script>
    <script src="{{ asset('assets/js/admin_general/exportar.js') }}?v={{ filemtime(public_path('assets/js/admin_general/exportar.js')) }}"></script>
@endprepend
