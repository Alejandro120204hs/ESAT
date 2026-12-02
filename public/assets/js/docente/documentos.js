/* =========================================================
   ESAT — Panel Docente: Mis documentos (02-12-2026)
   Al elegir un archivo se sube de una vez (FormData + CSRF) y la página se recarga con el aviso. Lo demás lo pinta el
   servidor (Docente/Documentos/DocumentoController).
   ========================================================= */
(function () {
    'use strict';

    var AVISO = 'dmd-aviso';
    var MAX = 5 * 1024 * 1024;
    var avisoEl = document.querySelector('[data-aviso]');
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;

    function aviso(texto, mal) {
        if (!avisoEl) return;
        avisoEl.textContent = texto;
        avisoEl.classList.toggle('is-mal', !!mal);
        avisoEl.hidden = false;
        avisoEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    try {
        var guardado = sessionStorage.getItem(AVISO);
        if (guardado) aviso(guardado);
        sessionStorage.removeItem(AVISO);
    } catch (e) { /* sin sessionStorage la página sigue igual */ }

    // El label hace de botón: Enter y espacio también abren el selector de archivos
    document.querySelectorAll('.dmd-acciones label[role="button"]').forEach(function (l) {
        l.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); l.click(); }
        });
    });

    document.querySelectorAll('[data-subir]').forEach(function (input) {
        input.addEventListener('change', function () {
            var f = input.files && input.files[0];
            if (!f) return;
            if (!/\.(pdf|jpe?g|png)$/i.test(f.name)) { aviso('El documento debe ser PDF, JPG o PNG.', true); input.value = ''; return; }
            if (f.size > MAX) { aviso('El archivo pesa más de 5 MB: escanéalo con menos calidad o tómale una foto.', true); input.value = ''; return; }
            var label = document.querySelector('label[for="' + input.id + '"]');
            if (label) { label.classList.add('is-subiendo'); label.lastChild.textContent = ' Subiendo…'; }
            var datos = new FormData();
            datos.append('archivo', f);
            datos.append('documento', input.dataset.subir);
            // Los antecedentes llevan la fecha que dice el documento (vencen al año)
            if (input.dataset.fecha) {
                var fecha = document.getElementById(input.dataset.fecha).value;
                if (!fecha) {
                    input.value = '';
                    if (label) { label.classList.remove('is-subiendo'); label.lastChild.textContent = ' Subir archivo'; }
                    aviso('Escribe la fecha que dice el documento: vence al año de esa fecha.', true);
                    return;
                }
                datos.append('fecha', fecha);
            }
            fetch('/docente/documentos', {
                method: 'POST', body: datos, headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
            }).then(function (r) {
                if (r.status === 401 || r.status === 419) { location.reload(); return null; }
                return r.json().catch(function () { return {}; }).then(function (j) {
                    if (!r.ok) {
                        var errores = j.errors ? Object.keys(j.errors).map(function (k) { return j.errors[k][0]; }) : [];
                        throw new Error(errores[0] || (r.status === 429 ? 'Espera un momento antes de volver a intentarlo.' : (j.message || 'No se pudo subir el archivo. Intenta de nuevo.')));
                    }
                    return j;
                });
            }).then(function (j) {
                if (!j) return;
                try { sessionStorage.setItem(AVISO, j.mensaje); } catch (e) { /* nada */ }
                location.reload();
            }).catch(function (e) {
                input.value = '';
                if (label) { label.classList.remove('is-subiendo'); label.lastChild.textContent = ' Subir archivo'; }
                aviso(e.message, true);
            });
        });
    });
})();
