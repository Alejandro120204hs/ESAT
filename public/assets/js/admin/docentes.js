/* ESAT — Admin: Docentes */
(function () {
    'use strict';

    var data  = window.DOC_DATA || [];
    var csrf  = (document.querySelector('meta[name="csrf-token"]') || {}).content;
    var FLASH = 'esat.admin.docentes.aviso';

    /* ── Backend ──────────────────────────────── */
    function enviar(metodo, url, cuerpo) {
        return fetch(url, {
            method: metodo,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: cuerpo ? JSON.stringify(cuerpo) : undefined
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok) {
                    var err = new Error(j.message || 'No se pudo guardar. Intenta de nuevo.');
                    err.errores = j.errors || null;
                    throw err;
                }
                return j;
            });
        });
    }
    /* Guarda el aviso y recarga: tabla y KPI salen del servidor */
    function recargarConAviso(msg) {
        try { sessionStorage.setItem(FLASH, msg); } catch (e) {}
        location.reload();
    }
    var toastEl = document.getElementById('doc-toast');
    function toast(msg) {
        toastEl.textContent = msg;
        toastEl.hidden = false;
        requestAnimationFrame(function () { toastEl.classList.add('is-visible'); });
        setTimeout(function () {
            toastEl.classList.remove('is-visible');
            setTimeout(function () { toastEl.hidden = true; }, 220);
        }, 5000);
    }
    try {
        var aviso = sessionStorage.getItem(FLASH);
        if (aviso) { sessionStorage.removeItem(FLASH); toast(aviso); }
    } catch (e) {}

    /* ── Utilidades ───────────────────────────── */
    function badge(estado) {
        var map = {
            activo:     '<span class="app-status-tag app-status-active">Activo</span>',
            en_proceso: '<span class="app-status-tag app-status-warn">En proceso</span>',
            inactivo:   '<span class="app-status-tag app-status-muted">Inactivo</span>',
        };
        return map[estado] || '';
    }
    function vincBadge(v) {
        var map = {
            tiempo_completo: '<span class="doc-vinc-tag doc-vinc-tc">Tiempo completo</span>',
            hora_catedra:    '<span class="doc-vinc-tag doc-vinc-hc">Hora cátedra</span>',
            medio_tiempo:    '<span class="doc-vinc-tag doc-vinc-mt">Medio tiempo</span>',
        };
        return map[v] || '';
    }
    /* El color de la escuela sale de su sigla (sal, tur, adm...) */
    function escClass(d) {
        return d.sigla || 'adm';
    }
    function esc(str) {
        return String(str == null ? '' : str).replace(/[&<>"']/g, function (c) {
            return { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c];
        });
    }
    function initials(d) {
        return ((d.nombres || '').charAt(0) + (d.apellidos || '').charAt(0)).toUpperCase();
    }

    /* ── Filtros / búsqueda / paginación ─────── */
    var search       = document.getElementById('doc-search');
    var selEsc       = document.getElementById('doc-filter-escuela');
    var selVinc      = document.getElementById('doc-filter-vinc');
    var selEst       = document.getElementById('doc-filter-estado');
    var countBdg     = document.getElementById('doc-count');
    var emptyEl      = document.getElementById('doc-empty');
    var paginationEl = document.getElementById('doc-pagination');
    var pagesEl      = document.getElementById('doc-pg-pages');
    var btnPrev      = document.getElementById('doc-pg-prev');
    var btnNext2     = document.getElementById('doc-pg-next');

    var PAGE_SIZE    = 10;
    var currentPage  = 1;
    var filteredRows = [];

    function applyFilters() {
        var q    = (search.value || '').toLowerCase().trim();
        var esc  = selEsc.value;
        var vinc = selVinc.value;
        var est  = selEst.value;
        var allRows = document.querySelectorAll('#doc-table .doc-row');

        filteredRows = [];
        allRows.forEach(function (row) {
            var match =
                (!q    || row.dataset.nombre.includes(q)) &&
                (!esc  || row.dataset.escuela    === esc) &&
                (!vinc || row.dataset.vinculacion === vinc) &&
                (!est  || row.dataset.estado      === est);
            if (match) filteredRows.push(row);
        });
        currentPage = 1;
        renderPage();
    }

    function renderPage() {
        var total  = filteredRows.length;
        var pages  = Math.max(1, Math.ceil(total / PAGE_SIZE));
        var allRows = document.querySelectorAll('#doc-table .doc-row');
        var start  = (currentPage - 1) * PAGE_SIZE;
        var end    = start + PAGE_SIZE;

        allRows.forEach(function (row) { row.classList.add('is-hidden'); });
        filteredRows.forEach(function (row, i) {
            if (i >= start && i < end) row.classList.remove('is-hidden');
        });

        countBdg.textContent = total + ' docente' + (total !== 1 ? 's' : '');
        emptyEl.style.display = total === 0 ? 'block' : 'none';

        if (!paginationEl) return;
        paginationEl.style.display = pages <= 1 ? 'none' : '';
        if (pages > 1) {
            btnPrev.disabled  = currentPage === 1;
            btnNext2.disabled = currentPage === pages;
            pagesEl.innerHTML = '';
            buildPageRange(currentPage, pages).forEach(function (p) {
                if (p === '...') {
                    var sp = document.createElement('span');
                    sp.className   = 'doc-pg-ellipsis';
                    sp.textContent = '…';
                    pagesEl.appendChild(sp);
                } else {
                    var btn = document.createElement('button');
                    btn.className   = 'doc-pg-num' + (p === currentPage ? ' is-active' : '');
                    btn.textContent = p;
                    (function (pg) {
                        btn.addEventListener('click', function () { goToPage(pg); });
                    }(p));
                    pagesEl.appendChild(btn);
                }
            });
        }
    }

    function buildPageRange(current, total) {
        if (total <= 7) {
            var r = [];
            for (var i = 1; i <= total; i++) r.push(i);
            return r;
        }
        var range = [1];
        if (current > 3) range.push('...');
        for (var i = Math.max(2, current - 1); i <= Math.min(total - 1, current + 1); i++) range.push(i);
        if (current < total - 2) range.push('...');
        range.push(total);
        return range;
    }

    function goToPage(p) {
        currentPage = p;
        renderPage();
        var wrap = document.querySelector('.doc-table-wrap');
        if (wrap) wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    if (btnPrev)  btnPrev.addEventListener('click',  function () { if (currentPage > 1) goToPage(currentPage - 1); });
    if (btnNext2) btnNext2.addEventListener('click', function () {
        var pages = Math.ceil(filteredRows.length / PAGE_SIZE);
        if (currentPage < pages) goToPage(currentPage + 1);
    });

    /* ── Exportar lo que se ve con los filtros a Excel, Word o PDF (menú de exportar.js) ── */
    function exportar() {
        var VINC = { tiempo_completo: 'Tiempo completo', medio_tiempo: 'Medio tiempo', hora_catedra: 'Hora cátedra' };
        var EST  = { activo: 'Activo', en_proceso: 'En proceso', inactivo: 'Inactivo' };
        var filas = [['Nombres', 'Apellidos', 'Tipo doc.', 'Documento', 'Escuela', 'Título profesional', 'Especialidad', 'Vinculación', 'Estado',
            'Carreras que dicta', 'Celular', 'Correo', 'Departamento', 'Ciudad', 'Dirección', 'Fecha de nacimiento']]
            .concat(filteredRows.map(function (row) {
                var d = data.find(function (x) { return String(x.id) === row.dataset.id; }) || {};
                return [d.nombres, d.apellidos, d.tipo_doc, d.documento, d.escuela, d.titulo, d.especialidad, VINC[d.vinculacion] || d.vinculacion,
                    EST[d.estado] || d.estado, (d.programas || []).join(', '), d.telefono_raw, d.email, d.depto, d.ciudad, d.direccion_raw, d.fecha_nac_iso];
            }));
        return { base: 'docentes-' + ADM_EXPORTAR.hoy(), titulo: 'Docentes', filas: filas };
    }
    ADM_EXPORTAR.conectar(document.getElementById('doc-exportar'), exportar, toast);

    if (search)  search.addEventListener('input',  applyFilters);
    if (selEsc)  selEsc.addEventListener('change', applyFilters);
    if (selVinc) selVinc.addEventListener('change', applyFilters);
    if (selEst)  selEst.addEventListener('change', applyFilters);

    /* ── Drawer ───────────────────────────────── */
    var drawer        = document.getElementById('doc-drawer');
    var drawerOverlay = document.getElementById('doc-drawer-overlay');
    var drawerClose   = document.getElementById('doc-drawer-close');
    var currentDoc    = null;

    function openDrawer(id) {
        currentDoc = data.find(function (d) { return d.id === id; });
        if (!currentDoc) return;
        fillDrawer(currentDoc);
        pintarDocumentos(currentDoc);
        setDrawerTab('general');
        drawer.classList.add('is-open');
        drawer.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }
    function closeDrawer() {
        drawer.classList.remove('is-open');
        drawer.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
    }
    if (drawerOverlay) drawerOverlay.addEventListener('click', closeDrawer);
    if (drawerClose)   drawerClose.addEventListener('click', closeDrawer);
    /* Escape: se revisa antes que los combobox (fase de captura); con una lista abierta solo se cierra la lista */
    window.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || document.querySelector('.app-combobox.is-open')) return;
        closeDrawer(); closeModal();
    }, true);

    function fillDrawer(d) {
        var sig = escClass(d);
        var ini = initials(d);

        // Header avatar
        var avatarEl = document.getElementById('dw-avatar');
        if (avatarEl) {
            avatarEl.textContent = ini;
            avatarEl.className   = 'doc-drawer-avatar doc-avatar doc-esc-' + sig;
        }

        set('dw-nombre',    d.nombres + ' ' + d.apellidos);
        set('dw-cedula-txt', d.tipo_doc + ' ' + d.cedula);

        html('dw-badges', badge(d.estado) + ' ' + vincBadge(d.vinculacion) +
            ' <span class="doc-esc-tag doc-esc-' + sig + '">' + esc(d.escuela) + '</span>');

        // Tab General
        set('dw-email',     d.email);
        set('dw-telefono',  d.telefono);
        set('dw-fecha-nac', d.fecha_nac);
        set('dw-tipo-doc',  TIPOS_DOC[d.tipo_doc] || d.tipo_doc);
        set('dw-num-doc',   d.cedula);
        set('dw-expedicion', d.lugar_exp ? d.lugar_exp + (d.depto_exp ? ' (' + d.depto_exp + ')' : '') + ' · ' + fechaExp(d.fecha_exp) : 'Sin registrar: complétala con «Editar docente»');
        set('dw-direccion', d.direccion);

        // Tab Académico
        set('dw-titulo',      d.titulo);
        set('dw-especialidad',d.especialidad);
        set('dw-escuela-txt', d.escuela);
        set('dw-vinc-txt',    { tiempo_completo: 'Tiempo completo', hora_catedra: 'Hora cátedra', medio_tiempo: 'Medio tiempo' }[d.vinculacion] || d.vinculacion);

        var progList = document.getElementById('dw-programas-list');
        if (progList) {
            progList.innerHTML = (d.programas || []).length
                ? d.programas.map(function (p) { return '<span class="doc-prog-chip">' + esc(p) + '</span>'; }).join('')
                : '<span class="doc-person-cedula">Todavía no tiene cursos asignados en ninguna carrera.</span>';
        }

        // Tab Cursos
        var tbody    = document.getElementById('dw-cursos-body');
        var emptyMsg = document.getElementById('dw-cursos-empty');
        if (tbody) {
            var cursos = d.cursos || [];
            tbody.innerHTML = cursos.map(function (c) {
                return '<tr>'
                    + '<td><div class="doc-curso-nombre">' + esc(c.nombre) + '</div></td>'
                    + '<td><span class="doc-curso-prog">' + esc(c.programa) + '</span></td>'
                    + '<td>' + esc(c.grupo) + '</td>'
                    + '<td>' + esc(c.horario) + '</td>'
                    + '</tr>';
            }).join('');
            if (emptyMsg) emptyMsg.style.display = cursos.length === 0 ? 'block' : 'none';
        }

        // Footer toggle btn
        var toggleBtn = document.getElementById('doc-drawer-toggle-btn');
        if (toggleBtn) {
            toggleBtn.textContent = d.estado === 'activo' ? 'Desactivar docente' : 'Activar docente';
            toggleBtn.className   = 'doc-btn ' + (d.estado === 'activo' ? 'doc-btn-danger' : 'doc-btn-secondary');
        }
    }

    function set(id, text) {
        var el = document.getElementById(id);
        if (el) el.textContent = text;
    }
    function html(id, markup) {
        var el = document.getElementById(id);
        if (el) el.innerHTML = markup;
    }

    /* ── Documentos de la contratación (01-12-2026) ──
       Pendiente, recibido (con la fecha del documento), vencido (antecedentes, al año) o "no aplica". Solo avisa. */
    var DOC_ESTADO = {
        recibido:    ['doc-dst-ok', 'Recibido'],
        pendiente:   ['doc-dst-warn', 'Pendiente'],
        vencido:     ['doc-dst-bad', 'Vencido'],
        no_aplica:   ['doc-dst-neutro', 'No aplica'],
        en_revision: ['doc-dst-warn', 'Por revisar'],
        rechazado:   ['doc-dst-bad', 'Rechazado']
    };
    var MES_C = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    function fCorta(iso) { var p = iso.split('-'); return +p[2] + ' ' + MES_C[+p[1] - 1] + ' ' + p[0]; }
    function hoyIso() { var d = new Date(), z = function (n) { return (n < 10 ? '0' : '') + n; }; return d.getFullYear() + '-' + z(d.getMonth() + 1) + '-' + z(d.getDate()); }
    function pintarDocumentos(d) {
        var docs = d.documentos, grupo = null, out = '';
        docs.lista.forEach(function (x, i) {
            if (x.grupo !== grupo) { out += (grupo ? '</ul>' : '') + '<p class="doc-docs-grupo">' + esc(x.grupo) + '</p><ul class="doc-docs-lista">'; grupo = x.grupo; }
            var st = DOC_ESTADO[x.estado] || DOC_ESTADO.pendiente;
            var sub = x.fecha ? 'Del ' + fCorta(x.fecha) + (x.vence ? ' · ' + (x.estado === 'vencido' ? 'venció el ' : 'vence el ') + fCorta(x.vence) : '') : '';
            // Subido escaneado por el docente desde su panel (02-12-2026): se aprueba o se rechaza con motivo
            if (x.estado === 'en_revision') sub = 'Lo subió el ' + fCorta(x.archivo.subido.slice(0, 10)) + (x.archivo.fecha ? ' · documento del ' + fCorta(x.archivo.fecha) : '');
            if (x.estado === 'rechazado') sub = 'Rechazado: ' + x.motivo;
            var acc = '';
            if (x.archivo && x.id) {
                acc += '<a class="doc-link" href="/admin/docentes/' + d.id + '/documentos/' + x.id + '/archivo" target="_blank" rel="noopener">Ver archivo</a>';
            }
            if (x.estado === 'en_revision') {
                acc += '<button type="button" class="doc-btn doc-btn-primary doc-btn-sm" data-doc-revisar="1" data-doc-i="' + i + '">Aprobar</button>' +
                    '<button type="button" class="doc-btn doc-btn-secondary doc-btn-sm" data-doc-rechazar="' + i + '">Rechazar</button>' +
                    '<span class="doc-docs-rechazo" id="dw-doc-r-' + i + '" hidden><input type="text" class="doc-docs-motivo" id="dw-doc-m-' + i + '" maxlength="255" placeholder="¿Por qué lo rechazas?" aria-label="' + esc('Motivo del rechazo de ' + x.nombre) + '">' +
                    '<button type="button" class="doc-btn doc-btn-secondary doc-btn-sm" data-doc-revisar="0" data-doc-i="' + i + '">Rechazar documento</button></span>';
            } else if (x.estado === 'pendiente' || x.estado === 'vencido' || x.estado === 'rechazado') {
                acc = '<input type="date" class="doc-docs-fecha" id="dw-doc-f-' + i + '" value="' + hoyIso() + '" max="' + hoyIso() + '" aria-label="' + esc('Fecha de ' + x.nombre) + '">' +
                    '<button type="button" class="doc-btn doc-btn-secondary doc-btn-sm" data-doc-marcar="recibido" data-doc-i="' + i + '">Recibido en papel</button>';
            } else if (x.estado === 'recibido') {
                acc = '<button type="button" class="doc-link" data-doc-marcar="pendiente" data-doc-i="' + i + '">Marcar pendiente</button>';
            }
            if (x.puedeNoAplicar) {
                acc += x.estado === 'no_aplica'
                    ? '<button type="button" class="doc-link" data-doc-marcar="pendiente" data-doc-i="' + i + '">Sí aplica</button>'
                    : '<button type="button" class="doc-link" data-doc-marcar="no_aplica" data-doc-i="' + i + '">No aplica</button>';
            }
            out += '<li class="doc-docs-item"><div class="doc-docs-txt"><span class="doc-docs-nombre">' + esc(x.nombre) + '</span>' +
                (sub ? '<span class="doc-docs-sub">' + esc(sub) + '</span>' : '') + '</div>' +
                '<span class="doc-dst ' + st[0] + '">' + st[1] + '</span><div class="doc-docs-acc">' + acc + '</div></li>';
        });
        document.getElementById('dw-docs').innerHTML = out + '</ul>';
        var num = document.getElementById('dw-docs-num');
        num.textContent = docs.faltan + (docs.porRevisar || 0);
        num.hidden = !(docs.faltan + (docs.porRevisar || 0));
        // La fila de la tabla
        var tag = document.querySelector('.doc-row[data-id="' + d.id + '"] [data-docs-tag]');
        if (tag) { tag.textContent = docs.faltan + (docs.faltan === 1 ? ' documento pendiente' : ' documentos pendientes'); tag.hidden = !docs.faltan; }
    }
    document.getElementById('dw-docs').addEventListener('click', function (e) {
        // Rechazar: primero se pide el motivo (le llega al docente para que suba otro)
        var rch = e.target.closest('[data-doc-rechazar]');
        if (rch) { var caja = document.getElementById('dw-doc-r-' + rch.dataset.docRechazar); caja.hidden = false; caja.querySelector('input').focus(); return; }
        var rev = e.target.closest('[data-doc-revisar]');
        if (rev && currentDoc) {
            var ri = +rev.dataset.docI, rx = currentDoc.documentos.lista[ri], aprobar = rev.dataset.docRevisar === '1';
            var cuerpoR = { aprobar: aprobar };
            if (!aprobar) {
                cuerpoR.motivo = document.getElementById('dw-doc-m-' + ri).value.trim();
                if (cuerpoR.motivo.length < 5) { toast('Escribe por qué lo rechazas (al menos 5 letras).'); return; }
            }
            rev.disabled = true;
            enviar('PATCH', '/admin/docentes/' + currentDoc.id + '/documentos/' + rx.id + '/revision', cuerpoR)
                .then(function (r) { currentDoc.documentos = r.documentos; pintarDocumentos(currentDoc); toast(r.mensaje); })
                .catch(function (err) { rev.disabled = false; toast(err.message); });
            return;
        }
        var b = e.target.closest('[data-doc-marcar]');
        if (!b || !currentDoc) return;
        var i = +b.dataset.docI, x = currentDoc.documentos.lista[i], estado = b.dataset.docMarcar;
        var cuerpo = { documento: x.nombre, estado: estado };
        if (estado === 'recibido') cuerpo.fecha = document.getElementById('dw-doc-f-' + i).value;
        b.disabled = true;
        enviar('PATCH', '/admin/docentes/' + currentDoc.id + '/documentos', cuerpo)
            .then(function (r) { currentDoc.documentos = r.documentos; pintarDocumentos(currentDoc); })
            .catch(function (err) { b.disabled = false; toast(err.message); });
    });

    // Tabs del drawer
    function setDrawerTab(tab) {
        document.querySelectorAll('.doc-dtab').forEach(function (btn) {
            btn.classList.toggle('is-active', btn.dataset.tab === tab);
        });
        document.querySelectorAll('.doc-tab-panel').forEach(function (panel) {
            panel.classList.toggle('is-active', panel.dataset.panel === tab);
        });
    }
    document.querySelectorAll('.doc-dtab').forEach(function (btn) {
        btn.addEventListener('click', function () { setDrawerTab(btn.dataset.tab); });
    });

    // Acciones de la tabla
    document.querySelectorAll('[data-action="ver"]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            openDrawer(Number(btn.dataset.id));
        });
    });
    document.querySelectorAll('[data-action="editar"]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            openModal(Number(btn.dataset.id));
        });
    });
    document.querySelectorAll('.doc-row').forEach(function (row) {
        row.addEventListener('click', function () {
            openDrawer(Number(row.dataset.id));
        });
    });

    // Editar desde drawer
    var editFromDrawer = document.getElementById('doc-drawer-edit-btn');
    if (editFromDrawer) {
        editFromDrawer.addEventListener('click', function () {
            if (currentDoc) { closeDrawer(); openModal(currentDoc.id); }
        });
    }

    // Activar / desactivar desde el drawer
    var toggleEstadoBtn = document.getElementById('doc-drawer-toggle-btn');
    toggleEstadoBtn.addEventListener('click', function () {
        if (!currentDoc) return;
        toggleEstadoBtn.disabled = true;
        enviar('PATCH', '/admin/docentes/' + currentDoc.id + '/estado')
            .then(function (r) { recargarConAviso(r.mensaje); })
            .catch(function (err) { toggleEstadoBtn.disabled = false; toast(err.message); });
    });

    /* ── Modal wizard ─────────────────────────── */
    var modal        = document.getElementById('doc-modal');
    var modalOverlay = document.getElementById('doc-modal-overlay');
    var modalClose   = document.getElementById('doc-modal-close');
    var btnNext      = document.getElementById('doc-btn-next');
    var btnBack      = document.getElementById('doc-btn-back');
    var stepLbl      = document.getElementById('doc-step-lbl');
    var modalTitle   = document.getElementById('doc-modal-title');
    var currentStep  = 1;
    var totalSteps   = 3;
    var editandoId   = null;
    var formError    = document.getElementById('doc-form-error');
    var TIPOS_DOC    = { CC: 'Cédula de ciudadanía', CE: 'Cédula de extranjería', PA: 'Pasaporte', PPT: 'Permiso por protección temporal' };
    var VINC_LBL     = { tiempo_completo: 'Tiempo completo', medio_tiempo: 'Medio tiempo', hora_catedra: 'Hora cátedra' };
    var ESTADO_LBL   = { activo: 'Activo', en_proceso: 'En proceso', inactivo: 'Inactivo' };

    function campo(id) { return document.getElementById(id); }
    function valor(id) { return (campo(id).value || '').trim(); }

    function openModal(id) {
        currentStep = 1;
        editandoId = id || null;
        limpiarErrores();
        var d = id ? data.find(function (x) { return x.id === id; }) : null;
        modalTitle.textContent = d ? 'Editar docente' : 'Nuevo docente';
        document.getElementById('doc-nota-clave').hidden = !!d;

        campo('doc-inp-nombres').value      = d ? d.nombres : '';
        campo('doc-inp-apellidos').value    = d ? d.apellidos : '';
        campo('doc-inp-cedula').value       = d ? d.documento : '';
        campo('doc-inp-email').value        = d ? d.email : '';
        campo('doc-inp-telefono').value     = d ? d.telefono : '';
        campo('doc-inp-fecha-nac').value    = d ? (d.fecha_nac_iso || '') : '';
        campo('doc-inp-direccion').value    = d ? (d.direccion_raw || '') : '';
        campo('doc-inp-titulo').value       = d ? (d.titulo || '') : '';
        campo('doc-inp-especialidad').value = d ? (d.especialidad || '') : '';

        var tipo = d ? d.tipo_doc : 'CC';
        cbTipoDoc.setValue(tipo, TIPOS_DOC[tipo], { silent: true });
        campo('doc-inp-expedicion').value = d ? (d.fecha_exp || '') : '';
        expListo.then(function () {
            opcionesExp(tipo);
            if (d && d.lugar_exp) cbExp.setValue((d.depto_exp || '') + '|' + d.lugar_exp, d.depto_exp ? d.lugar_exp + ' · ' + d.depto_exp : d.lugar_exp, { silent: true });
        });
        if (d) cbEscuela.setValue(String(d.escuela_id), d.escuela, { silent: true });
        else cbEscuela.reset(null, { keepOptions: true });
        var vinc = d ? d.vinculacion : 'tiempo_completo';
        cbVinc.setValue(vinc, VINC_LBL[vinc], { silent: true });
        var est = d ? d.estado : 'activo';
        cbEstado.setValue(est, ESTADO_LBL[est], { silent: true });

        // Residencia: el departamento llena las ciudades y luego se marca la ciudad
        docCbDepto.reset(null, { keepOptions: true });
        docCbCiudad.reset('Elige el departamento primero');
        if (d && d.depto) {
            colombiaListo.then(function () {
                docCbDepto.setValue(d.depto, d.depto);
                if (d.ciudad) docCbCiudad.setValue(d.ciudad, d.ciudad, { silent: true });
            });
        }

        renderStep();
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }
    function closeModal() {
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
    }
    if (modalOverlay) modalOverlay.addEventListener('click', closeModal);
    if (modalClose)   modalClose.addEventListener('click', closeModal);

    var btnNuevo = document.getElementById('btn-nuevo-doc');
    if (btnNuevo) btnNuevo.addEventListener('click', function () { openModal(null); });

    function renderStep() {
        document.querySelectorAll('.doc-mstep').forEach(function (s) {
            s.classList.toggle('is-active', Number(s.dataset.step) === currentStep);
        });
        document.querySelectorAll('.doc-wstep').forEach(function (s) {
            var n = Number(s.dataset.step);
            s.classList.toggle('is-active', n === currentStep);
            s.classList.toggle('is-done',   n < currentStep);
        });
        if (stepLbl) stepLbl.textContent = 'Paso ' + currentStep + ' de ' + totalSteps;
        if (btnBack) btnBack.style.visibility = currentStep === 1 ? 'hidden' : 'visible';
        if (btnNext) btnNext.textContent = currentStep === totalSteps ? (editandoId ? 'Guardar cambios' : 'Guardar docente') : 'Siguiente';
        // La nota de la contraseña acompaña el último paso al registrar
        var nota = document.getElementById('doc-nota-clave');
        if (nota) nota.hidden = !!editandoId || currentStep !== totalSteps;
        if (formError) formError.hidden = true;
        var body = modal.querySelector('.doc-modal-body');
        if (body) body.scrollTop = 0;
    }

    /* ── Validación por paso (el servidor vuelve a validar todo) ── */
    function limpiarErrores() {
        if (formError) formError.hidden = true;
        modal.querySelectorAll('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
    }
    function marcarError(msg, id) {
        formError.textContent = msg;
        formError.hidden = false;
        var el = id && campo(id);
        if (el) {
            el.classList.add('is-invalid');
            (el.querySelector ? (el.querySelector('[data-combobox-trigger]') || el) : el).focus();
        }
        return false;
    }
    function validarPaso(paso) {
        limpiarErrores();
        if (paso === 1) {
            if (valor('doc-inp-nombres').length < 2) return marcarError('Escribe los nombres del docente.', 'doc-inp-nombres');
            if (valor('doc-inp-apellidos').length < 2) return marcarError('Escribe los apellidos del docente.', 'doc-inp-apellidos');
            if (!cbTipoDoc.value()) return marcarError('Selecciona el tipo de documento.', 'doc-cb-tipo-doc');
            var doc = valor('doc-inp-cedula').replace(cbTipoDoc.value() === 'PA' ? /[^A-Za-z0-9]/g : /\D/g, '');
            if (doc.length < 5 || doc.length > 15) return marcarError('El número de documento debe tener entre 5 y 15 caracteres.', 'doc-inp-cedula');
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(valor('doc-inp-email'))) return marcarError('Escribe un correo válido.', 'doc-inp-email');
            if (!/^3\d{9}$/.test(valor('doc-inp-telefono').replace(/\D/g, ''))) return marcarError('El teléfono debe ser un celular de 10 dígitos que empiece por 3.', 'doc-inp-telefono');
            var nac = valor('doc-inp-fecha-nac');
            if (nac) {
                var lim = new Date(); lim.setFullYear(lim.getFullYear() - 18);
                if (new Date(nac + 'T00:00:00') > lim) return marcarError('El docente debe ser mayor de edad.', 'doc-inp-fecha-nac');
            }
            var exp = valor('doc-inp-expedicion');
            if (!exp) return marcarError('Indica la fecha de expedición del documento.', 'doc-inp-expedicion');
            if (exp > hoyExp()) return marcarError('La fecha de expedición no puede ser futura.', 'doc-inp-expedicion');
            if (nac && exp < nac) return marcarError('La fecha de expedición no puede ser anterior a la de nacimiento.', 'doc-inp-expedicion');
            if (nac && cbTipoDoc.value() === 'CC' && anosEntre(nac, exp) < 18) return marcarError('La cédula de ciudadanía se expide desde los 18 años: revisa la fecha de expedición.', 'doc-inp-expedicion');
            if (!cbExp.value()) return marcarError(cbTipoDoc.value() === 'PA' ? 'Selecciona el país que expidió el pasaporte.' : 'Selecciona el municipio donde se expidió el documento.', 'doc-cb-exp');
            if (docCbDepto.value() && !docCbCiudad.value()) return marcarError('Selecciona la ciudad de residencia.', 'doc-cb-ciudad');
        }
        if (paso === 2) {
            if (valor('doc-inp-titulo').length < 3) return marcarError('Escribe el título profesional.', 'doc-inp-titulo');
            if (valor('doc-inp-especialidad').length < 3) return marcarError('Escribe la especialidad o énfasis.', 'doc-inp-especialidad');
            if (!cbEscuela.value()) return marcarError('Selecciona la escuela.', 'doc-cb-escuela');
        }
        if (paso === 3) {
            if (!cbVinc.value()) return marcarError('Selecciona el tipo de vinculación.', 'doc-cb-vinculacion');
            if (!cbEstado.value()) return marcarError('Selecciona el estado.', 'doc-cb-estado');
        }
        return true;
    }

    /* Campo del servidor → campo del formulario y paso donde está */
    var CAMPOS = {
        nombres: ['doc-inp-nombres', 1], apellidos: ['doc-inp-apellidos', 1], tipo_documento: ['doc-cb-tipo-doc', 1],
        numero_documento: ['doc-inp-cedula', 1], email: ['doc-inp-email', 1], telefono: ['doc-inp-telefono', 1],
        fecha_expedicion: ['doc-inp-expedicion', 1], departamento_expedicion: ['doc-cb-exp', 1], lugar_expedicion: ['doc-cb-exp', 1],
        fecha_nacimiento: ['doc-inp-fecha-nac', 1], direccion: ['doc-inp-direccion', 1],
        departamento_residencia: ['doc-cb-depto', 1], ciudad_residencia: ['doc-cb-ciudad', 1],
        profesion: ['doc-inp-titulo', 2], titulo_academico: ['doc-inp-especialidad', 2], escuela_id: ['doc-cb-escuela', 2],
        vinculacion: ['doc-cb-vinculacion', 3], estado: ['doc-cb-estado', 3]
    };

    function guardar() {
        var cuerpo = {
            nombres: valor('doc-inp-nombres'), apellidos: valor('doc-inp-apellidos'),
            tipo_documento: cbTipoDoc.value(), numero_documento: valor('doc-inp-cedula'),
            fecha_expedicion: valor('doc-inp-expedicion'),
            departamento_expedicion: cbExp.value().split('|')[0] || null, lugar_expedicion: cbExp.value().split('|')[1] || '',
            email: valor('doc-inp-email'), telefono: valor('doc-inp-telefono'),
            fecha_nacimiento: valor('doc-inp-fecha-nac') || null, direccion: valor('doc-inp-direccion') || null,
            departamento_residencia: docCbDepto.value() || null, ciudad_residencia: docCbCiudad.value() || null,
            profesion: valor('doc-inp-titulo'), titulo_academico: valor('doc-inp-especialidad'),
            escuela_id: cbEscuela.value(), vinculacion: cbVinc.value(), estado: cbEstado.value()
        };
        btnNext.disabled = true;
        enviar(editandoId ? 'PUT' : 'POST', editandoId ? '/admin/docentes/' + editandoId : '/admin/docentes', cuerpo)
            .then(function (r) { recargarConAviso(r.mensaje); })
            .catch(function (err) {
                btnNext.disabled = false;
                var clave = err.errores && Object.keys(err.errores)[0];
                if (clave && CAMPOS[clave]) {
                    currentStep = CAMPOS[clave][1];
                    renderStep();
                    marcarError(err.errores[clave][0], CAMPOS[clave][0]);
                } else {
                    marcarError(err.message);
                }
            });
    }

    if (btnNext) btnNext.addEventListener('click', function () {
        if (!validarPaso(currentStep)) return;
        if (currentStep < totalSteps) { currentStep++; renderStep(); }
        else { guardar(); }
    });
    modal.addEventListener('input', function (e) { e.target.classList.remove('is-invalid'); formError.hidden = true; });
    modal.addEventListener('change', function (e) {
        var cb = e.target.closest('.app-combobox');
        if (cb) cb.classList.remove('is-invalid');
        formError.hidden = true;
    });
    if (btnBack) btnBack.addEventListener('click', function () {
        if (currentStep > 1) { currentStep--; renderStep(); }
    });

    /* ── Combobox (departamento / ciudad de residencia) ──── */
    function initCombobox(root) {
        var trigger     = root.querySelector('[data-combobox-trigger]');
        var label       = root.querySelector('[data-combobox-label]');
        var panel       = root.querySelector('[data-combobox-panel]');
        var searchInput = root.querySelector('[data-combobox-search]');
        var list        = root.querySelector('[data-combobox-list]');
        var hidden      = root.querySelector('[data-combobox-value]');
        var placeholder = label.textContent;

        /* Abre hacia donde quepa: mide el alto real del panel (buscador + márgenes)
           y decide en cada apertura. data-direction="up" es solo una preferencia. */
        function posicionar() {
            var rect   = trigger.getBoundingClientRect();
            var margen = 12;
            panel.style.left  = rect.left + 'px';
            panel.style.width = rect.width + 'px';

            var abajo  = window.innerHeight - rect.bottom - 6 - margen;
            var arriba = rect.top - 6 - margen;
            list.style.maxHeight = '';
            var extra = panel.offsetHeight - list.offsetHeight;
            var tope  = parseInt(root.dataset.listMaxHeight) || 320;
            var necesario = Math.min(list.scrollHeight, tope) + extra;
            var haciaArriba = root.dataset.direction === 'up'
                ? (arriba >= necesario || arriba > abajo)
                : (abajo < necesario && arriba > abajo);
            var espacio = haciaArriba ? arriba : abajo;

            panel.style.top    = haciaArriba ? '' : (rect.bottom + 6) + 'px';
            panel.style.bottom = haciaArriba ? (window.innerHeight - rect.top + 6) + 'px' : '';
            list.style.maxHeight = Math.max(Math.min(tope, espacio - extra), 40) + 'px';
        }
        var esAbsoluto = root.dataset.position === 'absolute';
        /* Se recoloca cuando la página se desplaza, pero no con el scroll de su propia
           lista: recolocar reinicia el alto de la lista y la devolvía al inicio. */
        function alScroll(e) {
            if (panel.contains(e.target)) return;
            posicionar();
        }
        function abrir() {
            panel.hidden = false;
            root.classList.add('is-open');
            if (!esAbsoluto) {
                posicionar();
                window.addEventListener('scroll', alScroll, true);
                window.addEventListener('resize', posicionar);
            }
            if (searchInput) {
                searchInput.value = '';
                filtrar('');
                searchInput.focus();
            }
        }
        function cerrar() {
            panel.hidden = true;
            root.classList.remove('is-open');
            if (!esAbsoluto) {
                window.removeEventListener('scroll', alScroll, true);
                window.removeEventListener('resize', posicionar);
            }
        }
        function filtrar(q) {
            var qq = q.trim().toLowerCase();
            var vis = 0;
            list.querySelectorAll('li[data-value]').forEach(function (li) {
                var ok = qq === '' || li.textContent.toLowerCase().indexOf(qq) !== -1;
                li.hidden = !ok;
                if (ok) vis++;
            });
            var empty = list.querySelector('.app-combobox-empty');
            if (empty) empty.hidden = vis > 0;
        }

        trigger.addEventListener('click', function () { if (panel.hidden) abrir(); else cerrar(); });
        if (searchInput) searchInput.addEventListener('input', function () { filtrar(searchInput.value); });
        document.addEventListener('click', function (e) { if (!root.contains(e.target)) cerrar(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') cerrar(); });

        root.setOptions = function (opciones) {
            list.innerHTML = '';
            opciones.forEach(function (opcion) {
                var val = typeof opcion === 'object' ? opcion.value : opcion;
                var lbl = typeof opcion === 'object' ? opcion.label : opcion;
                var li   = document.createElement('li');
                li.setAttribute('role', 'option');
                li.dataset.value = val;
                li.dataset.label = lbl;
                var span = document.createElement('span');
                span.textContent = lbl;
                var svg  = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('viewBox', '0 0 24 24');
                svg.innerHTML = '<path d="M20 6 9 17l-5-5"/>';
                li.appendChild(span);
                li.appendChild(svg);
                li.addEventListener('click', function () { root.setValue(val, lbl); cerrar(); });
                list.appendChild(li);
            });
            var empty = document.createElement('li');
            empty.className   = 'app-combobox-empty';
            empty.hidden      = opciones.length > 0;
            empty.textContent = 'Sin resultados';
            list.appendChild(empty);
        };
        root.setValue = function (valor, etiqueta, opts) {
            hidden.value      = valor || '';
            label.textContent = etiqueta || valor || placeholder;
            list.querySelectorAll('li[data-value]').forEach(function (li) {
                li.classList.toggle('is-selected', li.dataset.value === valor);
            });
            if (!(opts && opts.silent)) {
                hidden.dispatchEvent(new Event('change', { bubbles: true }));
            }
        };
        root.reset = function (nuevoPlaceholder, opts) {
            if (nuevoPlaceholder) placeholder = nuevoPlaceholder;
            if (!(opts && opts.keepOptions)) { list.innerHTML = ''; }
            else { list.querySelectorAll('li[data-value]').forEach(function (li) { li.classList.remove('is-selected'); }); }
            hidden.value    = '';
            label.textContent = placeholder;
            root.classList.remove('is-invalid');
        };
        root.value = function () { return hidden.value; };
    }

    // Tipo de documento
    var cbTipoDoc = document.getElementById('doc-cb-tipo-doc');
    if (cbTipoDoc) {
        initCombobox(cbTipoDoc);
        cbTipoDoc.setOptions([
            { value: 'CC', label: 'Cédula de ciudadanía' },
            { value: 'CE', label: 'Cédula de extranjería' },
            { value: 'PA', label: 'Pasaporte' },
            { value: 'PPT', label: 'Permiso por protección temporal' }
        ]);
        cbTipoDoc.setValue('CC', 'Cédula de ciudadanía', { silent: true });
    }

    /* Lugar de expedición (03-12-2026): todos los municipios de Colombia en una lista con buscador ("Sasaima ·
       Cundinamarca"); con pasaporte, el país. El valor es "departamento|lugar" (sin departamento con pasaporte). */
    var cbExp = document.getElementById('doc-cb-exp');
    initCombobox(cbExp);
    var expOpc = { co: [], paises: [] };
    var expListo = Promise.all([
        fetch('/assets/data/co-departamentos-ciudades.json').then(function (r) { return r.json(); }).then(function (d) {
            d.forEach(function (x) { x.ciudades.forEach(function (c) { expOpc.co.push({ value: x.departamento + '|' + c, label: c + ' · ' + x.departamento }); }); });
        }),
        fetch('/assets/data/paises.json').then(function (r) { return r.json(); }).then(function (p) {
            expOpc.paises = ['Colombia'].concat(p).map(function (x) { return { value: '|' + x, label: x }; });
        })
    ]);
    function opcionesExp(tipo) {
        cbExp.reset(tipo === 'PA' ? 'Busca el país' : 'Busca el municipio');
        cbExp.setOptions(tipo === 'PA' ? expOpc.paises : expOpc.co);
        document.getElementById('doc-lbl-exp').textContent = tipo === 'PA' ? 'País de expedición *' : 'Lugar de expedición *';
    }
    // Al cambiar el tipo, el lugar se vuelve a elegir (municipio o país)
    cbTipoDoc.querySelector('[data-combobox-value]').addEventListener('change', function () { expListo.then(function () { opcionesExp(cbTipoDoc.value()); }); });
    function hoyExp() { var h = new Date(); return h.getFullYear() + '-' + String(h.getMonth() + 1).padStart(2, '0') + '-' + String(h.getDate()).padStart(2, '0'); }
    function anosEntre(desde, hasta) { var a = +hasta.slice(0, 4) - +desde.slice(0, 4); return hasta.slice(5) < desde.slice(5) ? a - 1 : a; }
    function fechaExp(f) {
        if (!f) return '';
        var p = f.split('-'), m = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        return +p[2] + ' ' + m[+p[1] - 1] + ' ' + p[0];
    }

    // Escuela asignada
    var cbEscuela = document.getElementById('doc-cb-escuela');
    initCombobox(cbEscuela);
    // Escuelas reales del catálogo
    cbEscuela.setOptions((window.DOC_ESCUELAS || []).map(function (e) { return { value: String(e.id), label: e.nombre }; }));

    // Tipo de vinculación
    var cbVinc = document.getElementById('doc-cb-vinculacion');
    if (cbVinc) {
        initCombobox(cbVinc);
        cbVinc.setOptions([
            { value: 'tiempo_completo', label: 'Tiempo completo' },
            { value: 'medio_tiempo',    label: 'Medio tiempo' },
            { value: 'hora_catedra',    label: 'Hora cátedra' }
        ]);
        cbVinc.setValue('tiempo_completo', 'Tiempo completo', { silent: true });
    }

    // Estado
    var cbEstado = document.getElementById('doc-cb-estado');
    if (cbEstado) {
        initCombobox(cbEstado);
        cbEstado.setOptions([
            { value: 'activo',     label: 'Activo' },
            { value: 'en_proceso', label: 'En proceso' },
            { value: 'inactivo',   label: 'Inactivo' }
        ]);
        cbEstado.setValue('activo', 'Activo', { silent: true });
    }

    var docCbDepto  = document.getElementById('doc-cb-depto');
    var docCbCiudad = document.getElementById('doc-cb-ciudad');
    if (docCbDepto)  initCombobox(docCbDepto);
    if (docCbCiudad) initCombobox(docCbCiudad);

    var colombiaData = null;
    var colombiaListo = Promise.resolve();
    if (docCbDepto) {
        colombiaListo = fetch('/assets/data/co-departamentos-ciudades.json')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                colombiaData = data;
                docCbDepto.setOptions(data.map(function (d) { return d.departamento; }));
            });

        var deptoHidden = docCbDepto.querySelector('[data-combobox-value]');
        deptoHidden.addEventListener('change', function () {
            if (!docCbCiudad) return;
            var nombre = deptoHidden.value;
            if (!nombre || !colombiaData) { docCbCiudad.reset('Elige el departamento primero'); return; }
            var depto   = colombiaData.find(function (d) { return d.departamento === nombre; });
            var ciudades = depto ? depto.ciudades : [];
            docCbCiudad.reset('Selecciona una ciudad');
            docCbCiudad.setOptions(ciudades);
        });
    }

    // Filtros de la tabla
    var cbFiltEsc  = document.getElementById('doc-cb-filter-escuela');
    var cbFiltVinc = document.getElementById('doc-cb-filter-vinc');
    var cbFiltEst  = document.getElementById('doc-cb-filter-estado');

    if (cbFiltEsc) {
        initCombobox(cbFiltEsc);
        var escOpts = JSON.parse(cbFiltEsc.dataset.options || '[]');
        cbFiltEsc.setOptions([{value:'', label:'Todas las escuelas'}].concat(escOpts.map(function(v){return {value:v, label:v};})));
        cbFiltEsc.setValue('', 'Todas las escuelas', {silent:true});
    }
    if (cbFiltVinc) {
        initCombobox(cbFiltVinc);
        cbFiltVinc.setOptions([
            {value:'', label:'Todas las vinculaciones'},
            {value:'tiempo_completo', label:'Tiempo completo'},
            {value:'hora_catedra', label:'Hora cátedra'},
            {value:'medio_tiempo', label:'Medio tiempo'},
        ]);
        cbFiltVinc.setValue('', 'Todas las vinculaciones', {silent:true});
    }
    if (cbFiltEst) {
        initCombobox(cbFiltEst);
        cbFiltEst.setOptions([
            {value:'', label:'Todos los estados'},
            {value:'activo', label:'Activo'},
            {value:'en_proceso', label:'En proceso'},
            {value:'inactivo', label:'Inactivo'},
        ]);
        cbFiltEst.setValue('', 'Todos los estados', {silent:true});
    }

    // Inicializar
    applyFilters();
    renderStep();

}());
