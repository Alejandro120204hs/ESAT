@php $active = $active ?? null; @endphp

<aside class="app-sidebar">
    <div class="app-sidebar-brand">
        <img class="app-sidebar-brand-mark" src="{{ asset('assets/img/favicon.png') }}" alt="">
        <img class="app-sidebar-brand-logo" src="{{ asset('assets/img/logo-negativo.png') }}" alt="ESAT">
    </div>

    {{-- El creador del sistema (02-12-2026): el estado técnico y la cuenta del Admin. Lo demás de ESAT es del Admin. --}}
    <ul class="app-nav">
        <li>
            <a href="{{ route('superadmin.dashboard') }}" class="app-nav-link {{ $active === 'inicio' ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                Estado del sistema
            </a>
        </li>
        <li>
            <a href="{{ route('superadmin.administradores') }}" class="app-nav-link {{ $active === 'administradores' ? 'is-active' : '' }}">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/></svg>
                Admin de ESAT
            </a>
        </li>
    </ul>

    <p class="app-sidebar-footer">© {{ date('Y') }} ESAT</p>
</aside>
