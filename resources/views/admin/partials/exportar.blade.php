{{-- Exportar a Excel, Word o PDF (exportar.js): datos del encabezado de los documentos (Admin › Configuración, la sede
     en la que se trabaja y quién lo genera). Se incluye en cada pantalla que tiene el botón "Exportar". --}}
@php
    $expInst = \App\Models\Institucional\Configuracion::institucion();
    $expSede = auth()->user()->sedeTrabajo();
    $expCfg = [
        'institucion' => ['nombre' => $expInst['nombre'], 'sigla' => $expInst['sigla'], 'nit' => $expInst['nit'], 'licencia' => $expInst['licencia']],
        'sede'        => $expSede ? ['nombre' => $expSede->nombre, 'direccion' => $expSede->direccion, 'ciudad' => $expSede->ciudad] : null,
        'usuario'     => trim(auth()->user()->nombres.' '.auth()->user()->apellidos),
        'logo'        => asset('assets/img/logo.png'),
    ];
@endphp
@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin/exportar.css') }}?v={{ filemtime(public_path('assets/css/admin/exportar.css')) }}">
@endpush
@prepend('scripts')
    <script>window.ADM_EXPORTAR_CFG = @json($expCfg);</script>
    <script src="{{ asset('assets/js/admin/exportar.js') }}?v={{ filemtime(public_path('assets/js/admin/exportar.js')) }}"></script>
@endprepend
