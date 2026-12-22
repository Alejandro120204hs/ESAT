document.addEventListener('DOMContentLoaded', function () {
    var shell   = document.querySelector('.app-shell');
    var toggle  = document.querySelector('.app-menu-toggle');
    var backdrop = document.querySelector('.app-sidebar-backdrop');
    var userBtn  = document.querySelector('.app-user-trigger');
    var userEl   = document.querySelector('.app-user');

    // Flyout lateral del sidebar (Finanzas, Comunicación)
    var flyoutBtns = document.querySelectorAll('.app-nav-flyout-btn');

    function closeAllFlyouts() {
        document.querySelectorAll('.app-nav-flyout.is-visible').forEach(function (f) {
            f.classList.remove('is-visible');
        });
        flyoutBtns.forEach(function (b) { b.classList.remove('is-open'); });
    }

    flyoutBtns.forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            var flyout = document.getElementById(btn.dataset.flyout);
            if (!flyout) return;
            var isOpen = flyout.classList.contains('is-visible');
            closeAllFlyouts();
            if (!isOpen) {
                var rect = btn.getBoundingClientRect();
                flyout.style.top = rect.top + 'px';
                flyout.classList.add('is-visible');
                // Al lado del menú (también cuando el menú se abre con ☰); si no cabe, pegado al borde derecho de la pantalla
                var margen = 12, menu = btn.closest('.app-sidebar').getBoundingClientRect();
                flyout.style.left = Math.max(margen, Math.min(menu.right + 8, window.innerWidth - margen - flyout.offsetWidth)) + 'px';
                flyout.style.right = 'auto';
                btn.classList.add('is-open');
            }
        });
    });

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.app-nav-flyout') && !e.target.closest('.app-nav-flyout-btn')) {
            closeAllFlyouts();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeAllFlyouts();
    });

    if (toggle && shell) {
        toggle.addEventListener('click', function () {
            shell.classList.toggle('is-nav-open');
        });
    }

    if (backdrop && shell) {
        backdrop.addEventListener('click', function () {
            shell.classList.remove('is-nav-open');
        });
    }

    if (userBtn && userEl) {
        userBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            userEl.classList.toggle('is-open');
        });
        document.addEventListener('click', function () {
            userEl.classList.remove('is-open');
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') userEl.classList.remove('is-open');
        });
    }
});
// Identificador estable mientras se reintenta un mismo formulario de pago, incluso en HTTP local.
window.nuevaOperacionPago = function () {
    var bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    return Array.from(bytes, function (x, i) {
        return ([4, 6, 8, 10].includes(i) ? '-' : '') + x.toString(16).padStart(2, '0');
    }).join('');
};
