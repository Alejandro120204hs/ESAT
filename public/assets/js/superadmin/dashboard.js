/* =========================================================
   ESAT — Panel Superadmin: "Estado del sistema" (02-12-2026)
   Correo de prueba y modo mantenimiento (SistemaController). Lo demás lo pinta el servidor.
   ========================================================= */
(function () {
    'use strict';

    var R = window.SIS_RUTAS || {};
    var AVISO = 'sis-aviso';
    var avisoEl = document.querySelector('[data-aviso]');
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;

    // Lo que se hizo antes de recargar
    try {
        var guardado = sessionStorage.getItem(AVISO);
        if (guardado && avisoEl) { avisoEl.textContent = guardado; avisoEl.hidden = false; }
        sessionStorage.removeItem(AVISO);
    } catch (e) { /* sin sessionStorage la página sigue igual */ }

    function aviso(texto) {
        if (!avisoEl) return;
        avisoEl.textContent = texto;
        avisoEl.hidden = false;
        avisoEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    function recargarCon(texto) {
        try { sessionStorage.setItem(AVISO, texto); } catch (e) { /* nada */ }
        location.reload();
    }
    function enviar(url, cuerpo) {
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(cuerpo || {})
        }).then(function (r) {
            if (r.status === 401 || r.status === 419) { location.reload(); return new Promise(function () {}); }
            if (r.status === 429) throw new Error('Espera un momento antes de volver a intentarlo.');
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok) throw new Error(j.message || 'No se pudo completar. Intenta de nuevo.');
                return j;
            });
        });
    }

    document.querySelectorAll('[data-accion]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            btn.disabled = true;
            if (btn.dataset.accion === 'correo') {
                enviar(R.correo).then(function (j) { btn.disabled = false; aviso(j.mensaje); })
                    .catch(function (e) { btn.disabled = false; aviso(e.message); });
                return;
            }
            var prender = btn.dataset.activo === '1';
            enviar(R.mantenimiento, { activo: prender }).then(function (j) {
                // Al prenderlo, primero se toma el pase (cookie) para que el Superadmin siga entrando
                if (j.bypass) return fetch(j.bypass, { credentials: 'same-origin' }).then(function () { recargarCon(j.mensaje); });
                recargarCon(j.mensaje);
            }).catch(function (e) { btn.disabled = false; aviso(e.message); });
        });
    });
})();
