/* =========================================================
   ESAT — Inscripción en línea (03-12-2026). Cuatro pasos con validación; al enviar crea la cuenta del estudiante y su
   inscripción (Sitio/InscripcionController) y deja la sesión iniciada. La oferta (carreras, sedes, jornadas y la fecha del
   próximo grupo) es la real: window.INS.carreras.
   ========================================================= */
(function () {
    'use strict';
    var D = window.INS || {};
    var $ = function (id) { return document.getElementById(id); };
    var form = $('ins-form'), paso = 1, TOTAL = 5;
    var deptos = [], paises = [];

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function digitos(s) { return String(s || '').replace(/\D/g, ''); }

    var MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    function fechaLarga(f) { var p = f.split('-'); return +p[2] + ' de ' + MESES[+p[1] - 1] + ' de ' + p[0]; }

    /* ---- Selector con buscador (como el combobox de los paneles, con el diseño del sitio). El <select> sigue siendo el
       que guarda el valor y valida: el selector lo lee al abrirse y le escribe al elegir (dispara "change"). ---- */
    function sinTildes(t) { return String(t).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); }
    function selector(sel, buscar) {
        var caja = document.createElement('div'), boton = document.createElement('button'), panel = document.createElement('div');
        var input = document.createElement('input'), lista = document.createElement('ul'), activo = -1, items = [];
        caja.className = 'ins-sel';
        boton.type = 'button'; boton.className = 'ins-sel-boton'; boton.setAttribute('aria-haspopup', 'listbox'); boton.setAttribute('aria-expanded', 'false');
        boton.id = sel.id + '-boton';
        panel.className = 'ins-sel-panel'; panel.hidden = true;
        // Lenis (scroll suave del sitio) se queda con la rueda del mouse: sin esto la lista no baja y la página salta
        panel.setAttribute('data-lenis-prevent', '');
        // Sin buscar (listas cortas) el campo de texto queda oculto: solo recibe el teclado (flechas, Enter, Escape y la
        // primera letra para saltar a una opción)
        input.type = 'search'; input.className = 'ins-sel-buscar' + (buscar ? '' : ' ins-sel-oculto');
        input.placeholder = buscar || ''; input.setAttribute('aria-label', buscar || 'Elige una opción'); input.autocomplete = 'off';
        if (!buscar) caja.classList.add('ins-sel-corto');
        lista.className = 'ins-sel-lista'; lista.setAttribute('role', 'listbox'); lista.id = sel.id + '-lista';
        input.setAttribute('aria-controls', lista.id);
        panel.appendChild(input); panel.appendChild(lista);
        sel.parentNode.insertBefore(caja, sel);
        caja.appendChild(sel); caja.appendChild(boton); caja.appendChild(panel);
        sel.hidden = true; sel.tabIndex = -1;
        var lbl = document.querySelector('label[for="' + sel.id + '"]');
        if (lbl) { lbl.htmlFor = boton.id; }

        function texto() {
            var o = sel.selectedOptions[0];
            var vacio = !o || !o.value;
            boton.innerHTML = '<span class="' + (vacio ? 'ins-sel-vacio' : '') + '">' + esc(o ? o.textContent : '') + '</span>' +
                '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
            boton.disabled = sel.disabled;
        }
        function pintar() {
            var q = sinTildes(input.value.trim()), html = '', grupo = null, n = 0;
            items = [];
            Array.prototype.forEach.call(sel.options, function (o) {
                if (!o.value) return;
                var g = o.parentNode.tagName === 'OPTGROUP' ? o.parentNode.label : null;
                if (q && sinTildes(o.textContent).indexOf(q) < 0 && !(g && sinTildes(g).indexOf(q) >= 0)) return;
                if (g && g !== grupo) { html += '<li class="ins-sel-grupo" role="presentation" data-g="' + esc(g) + '">' + esc(g) + '</li>'; grupo = g; }
                html += '<li class="ins-sel-op" role="option" id="' + sel.id + '-op-' + n + '" data-i="' + n + '" aria-selected="' + (o.value === sel.value) + '">' + esc(o.textContent) + '</li>';
                items.push(o); n++;
            });
            // Cuántas carreras de cada escuela quedan con la búsqueda
            var cuenta = {};
            items.forEach(function (o) { var g = o.parentNode.label; if (g) cuenta[g] = (cuenta[g] || 0) + 1; });
            html = html.replace(/(data-g="([^"]*)">)([^<]*)<\/li>/g, function (m, ab, g, txt) {
                var n = cuenta[g.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>')] || 0;
                return ab + txt + '<span>' + n + ' ' + (n === 1 ? sel.dataset.uno || 'carrera' : sel.dataset.varios || 'carreras') + '</span></li>';
            });
            lista.innerHTML = html || '<li class="ins-sel-nada" role="presentation">No hay resultados para «' + esc(input.value.trim()) + '»</li>';
            activo = -1;
            for (var i = 0; i < items.length; i++) if (items[i].value === sel.value) { marcar(i, 'centrar'); break; }
        }
        // modo: 'centrar' (al abrir, la elegida en el medio), 'nada' (el cursor: solo resalta, la lista no se mueve) o
        // sin modo (el teclado: la lista se corre lo justo para que se vea)
        function marcar(i, modo) {
            var antes = lista.querySelector('.is-activo'); if (antes) antes.classList.remove('is-activo');
            activo = i;
            var li = lista.querySelector('[data-i="' + i + '"]');
            if (!li) { input.removeAttribute('aria-activedescendant'); return; }
            li.classList.add('is-activo'); input.setAttribute('aria-activedescendant', li.id);
            // Solo se mueve la lista, nunca la página (scrollIntoView también movía la página y peleaba con Lenis)
            var arriba = li.offsetTop - lista.offsetTop, abajo = arriba + li.offsetHeight;
            if (modo === 'nada') return;
            if (modo === 'centrar') lista.scrollTop = Math.max(0, arriba - lista.clientHeight / 2);
            else if (arriba < lista.scrollTop + 36) lista.scrollTop = Math.max(0, arriba - 36);
            else if (abajo > lista.scrollTop + lista.clientHeight) lista.scrollTop = abajo - lista.clientHeight;
        }
        function abrir() {
            if (sel.disabled) return;
            cerrarOtros(caja);
            input.value = '';
            panel.hidden = false; caja.classList.add('is-abierto'); boton.setAttribute('aria-expanded', 'true');
            pintar(); ubicar(); input.focus({ preventScroll: true });
        }
        // Abre hacia abajo; hacia arriba solo si abajo no cabe y arriba hay más espacio. La lista se acorta a lo que quepa.
        function ubicar() {
            var r = boton.getBoundingClientRect(), cab = document.querySelector('.cabecera');
            var techo = cab ? Math.max(0, cab.getBoundingClientRect().bottom) : 0;
            var abajo = window.innerHeight - r.bottom - 16, arriba = r.top - techo - 16, extra = buscar ? 90 : 24;
            lista.style.maxHeight = '';
            var necesita = Math.min(lista.scrollHeight, 300) + extra;     // lo que de verdad ocupa (una lista corta, poco)
            var haciaArriba = abajo < necesita && arriba > abajo;
            caja.classList.toggle('is-arriba', haciaArriba);
            lista.style.maxHeight = Math.max(140, Math.min(300, (haciaArriba ? arriba : abajo) - extra)) + 'px';
        }
        function cerrar(foco) {
            if (panel.hidden) return;
            panel.hidden = true; caja.classList.remove('is-abierto'); boton.setAttribute('aria-expanded', 'false');
            if (foco) boton.focus({ preventScroll: true });
        }
        function elegir(i) {
            var o = items[i]; if (!o) return;
            sel.value = o.value; texto(); cerrar(true);
            boton.classList.remove('is-mal');
            sel.dispatchEvent(new Event('change', { bubbles: true }));
        }
        boton.addEventListener('click', function () { panel.hidden ? abrir() : cerrar(true); });
        boton.addEventListener('keydown', function (e) { if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); abrir(); } });
        input.addEventListener('input', function () {
            if (!buscar) {
                var letra = sinTildes(input.value.slice(-1)); input.value = '';
                for (var i = 0; i < items.length; i++) if (sinTildes(items[i].textContent).charAt(0) === letra) { marcar(i); break; }
                return;
            }
            pintar(); if (items.length) marcar(0);
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); marcar(Math.min(items.length - 1, activo + 1)); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); marcar(Math.max(0, activo - 1)); }
            else if (e.key === 'Enter') { e.preventDefault(); if (activo >= 0) elegir(activo); }
            else if (e.key === 'Escape') { e.preventDefault(); cerrar(true); }
            else if (e.key === 'Tab') { cerrar(false); }
        });
        lista.addEventListener('mousedown', function (e) { e.preventDefault(); });
        lista.addEventListener('click', function (e) { var li = e.target.closest('.ins-sel-op'); if (li) elegir(Number(li.dataset.i)); });
        lista.addEventListener('mousemove', function (e) { var li = e.target.closest('.ins-sel-op'); if (li && Number(li.dataset.i) !== activo) marcar(Number(li.dataset.i), 'nada'); });
        // Cuando el código cambia las opciones o el valor (llenar municipios, prellenar la carrera), el botón se pone al día
        new MutationObserver(texto).observe(sel, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled'] });
        sel.addEventListener('change', texto);
        sel._selector = { boton: boton };
        selectores.push({ caja: caja, cerrar: cerrar });
        texto();
    }
    var selectores = [];
    function cerrarOtros(menos) { selectores.forEach(function (x) { if (x.caja !== menos) x.cerrar(false); }); }
    document.addEventListener('mousedown', function (e) { if (!e.target.closest('.ins-sel')) cerrarOtros(null); });

    /* ---- Paso 1: carrera, sede y jornada ---- */
    var selCarrera = $('ins-carrera');
    // Las carreras con inscripción abierta, agrupadas por escuela
    var grupos = {};
    (D.carreras || []).forEach(function (c) { (grupos[c.escuela] = grupos[c.escuela] || []).push(c); });
    Object.keys(grupos).sort().forEach(function (esc) {
        var g = document.createElement('optgroup');
        g.label = esc;
        grupos[esc].forEach(function (c) { g.appendChild(new Option(c.corto, c.id)); });
        selCarrera.appendChild(g);
    });
    if (D.carrera) selCarrera.value = String(D.carrera);
    // Sin carreras con inscripción abierta: el formulario no sirve, se invita a escribir por WhatsApp
    if (!(D.carreras || []).length) {
        form.hidden = true; $('ins-pasos').hidden = true;
        $('ins-error').hidden = true;
        var aviso = document.createElement('p');
        aviso.className = 'ins-lead';
        aviso.textContent = 'Por ahora no hay inscripciones en línea abiertas. Escríbenos por WhatsApp y te contamos cuándo abren los próximos grupos.';
        form.parentNode.insertBefore(aviso, form);
    }

    function carrera() { return (D.carreras || []).filter(function (c) { return String(c.id) === selCarrera.value; })[0] || null; }
    function sedeElegida() { var c = carrera(); return c ? c.sedes.filter(function (s) { return String(s.id) === valor('sede'); })[0] || null : null; }
    function nombreCarrera() { var c = carrera(); return c ? c.corto : ''; }
    function valor(nombre) { var el = form.querySelector('[name="' + nombre + '"]:checked'); return el ? el.value : ''; }

    // Solo las sedes que ofrecen la carrera elegida
    function pintarSedes() {
        var c = carrera(), antes = valor('sede');
        $('ins-sedes').innerHTML = c ? c.sedes.map(function (s) {
            return '<label class="ins-op"><input type="radio" name="sede" value="' + s.id + '"' + (String(s.id) === antes || c.sedes.length === 1 ? ' checked' : '') + '>' +
                '<strong>' + esc(s.nombre) + '</strong><span>' + esc(s.direccion) + '</span></label>';
        }).join('') : '<p class="ins-ayuda">Elige primero la carrera: aquí salen las sedes que la ofrecen.</p>';
        pintarJornadas();
    }
    function pintarJornadas() {
        var s = sedeElegida(), antes = valor('jornada'), caja = $('ins-jornadas');
        if (!s) { caja.innerHTML = '<p class="ins-ayuda">Elige primero la carrera y la sede.</p>'; return; }
        caja.innerHTML = s.jornadas.map(function (o) {
            return '<label class="ins-op"><input type="radio" name="jornada" value="' + esc(o.jornada) + '"' + (antes === o.jornada || s.jornadas.length === 1 ? ' checked' : '') + '>' +
                '<strong>' + esc(o.jornada) + '</strong><span>' + (o.inicio ? 'Próximo grupo: ' + esc(fechaLarga(o.inicio)) : 'La sede te confirma la fecha de inicio') + '</span></label>';
        }).join('');
    }
    selCarrera.addEventListener('change', pintarSedes);
    $('ins-sedes').addEventListener('change', pintarJornadas);
    pintarSedes();

    /* ---- Paso 2: departamentos, municipios y países ---- */
    function llenar(sel, lista, texto) {
        sel.innerHTML = '<option value="">' + texto + '</option>' + lista.map(function (x) { return '<option>' + esc(x) + '</option>'; }).join('');
    }
    function conectar(depto, ciudad) {
        depto.addEventListener('change', function () {
            var d = deptos.filter(function (x) { return x.departamento === depto.value; })[0];
            ciudad.disabled = !d;
            llenar(ciudad, d ? d.ciudades : [], d ? 'Elige' : 'Elige el departamento');
        });
    }
    fetch(D.deptos).then(function (r) { return r.json(); }).then(function (j) {
        deptos = j;
        var nombres = j.map(function (x) { return x.departamento; });
        llenar($('ins-nac-depto'), nombres, 'Elige');
        llenar($('ins-res-depto'), nombres, 'Elige');
        // Lugar de expedición: cada departamento con sus municipios; el valor lleva los dos ("Cundinamarca|Sasaima")
        $('ins-exp').innerHTML = '<option value="">Elige el municipio</option>' + j.map(function (x) {
            return '<optgroup label="' + esc(x.departamento) + '">' + x.ciudades.map(function (c) {
                return '<option value="' + esc(x.departamento + '|' + c) + '">' + esc(c) + '</option>';
            }).join('') + '</optgroup>';
        }).join('');
    });
    fetch(D.paises).then(function (r) { return r.json(); }).then(function (j) { paises = j; llenar($('ins-pais'), j, 'Elige'); });
    conectar($('ins-nac-depto'), $('ins-nac-ciudad'));
    conectar($('ins-res-depto'), $('ins-res-ciudad'));

    /* Nacido en otro país: como en la administración, solo con cédula de extranjería o PPT se pregunta dónde nació; si
       fue fuera, el país y la ciudad escrita (sin departamento) */
    function puedeNacerFuera() { return (D.extranjero || []).indexOf($('ins-tipo').value) >= 0; }
    function nacioFuera() { return puedeNacerFuera() && valor('nacio') === 'fuera'; }
    function pintarNacimiento() {
        $('ins-nac-donde').hidden = !puedeNacerFuera();
        $('ins-nac-col').hidden = nacioFuera();
        $('ins-nac-ext').hidden = !nacioFuera();
    }
    $('ins-tipo').addEventListener('change', pintarNacimiento);
    $('ins-nac-donde').addEventListener('change', pintarNacimiento);
    llenar($('ins-c-parentesco'), D.parentescos, 'Elige');
    selector(selCarrera, 'Busca tu carrera');
    selector($('ins-nac-depto'), 'Busca el departamento');
    selector($('ins-nac-ciudad'), 'Busca el municipio');
    selector($('ins-res-depto'), 'Busca el departamento');
    selector($('ins-res-ciudad'), 'Busca el municipio');
    selector($('ins-pais'), 'Busca el país');
    selector($('ins-exp'), 'Busca el municipio o el departamento');
    selector($('ins-tipo'));
    selector($('ins-genero'));
    selector($('ins-c-parentesco'));

    function edad() {
        var v = $('ins-nacimiento').value; if (!v) return null;
        var n = new Date(v + 'T00:00:00'), h = new Date(), e = h.getFullYear() - n.getFullYear();
        if (h.getMonth() < n.getMonth() || (h.getMonth() === n.getMonth() && h.getDate() < n.getDate())) e--;
        return e;
    }
    function hoyISO() { var h = new Date(); return h.getFullYear() + '-' + ('0' + (h.getMonth() + 1)).slice(-2) + '-' + ('0' + h.getDate()).slice(-2); }
    // Edad en vivo desde la fecha de nacimiento, como en la administración
    $('ins-nacimiento').max = hoyISO();
    $('ins-nacimiento').addEventListener('input', function () {
        var e = edad();
        $('ins-edad').textContent = e === null || isNaN(e) || e < 0 ? '' : e + ' años' + (e < 18 ? ' · menor de edad' : '');
    });

    /* ---- Validación por paso (las mismas reglas que el registro de la administración) ---- */
    function mal(id, msg) {
        var el = $(id); if (!el) return msg;
        if (el._selector) el = el._selector.boton;
        el.classList.add('is-mal'); el.focus();
        return msg;
    }
    function validar(n) {
        form.querySelectorAll('.is-mal').forEach(function (el) { el.classList.remove('is-mal'); });
        var v = function (id) { return $(id).value.trim(); };
        if (n === 1) {
            if (!selCarrera.value) return mal('ins-carrera', 'Elige la carrera que quieres estudiar.');
            if (!valor('sede')) return 'Elige la sede donde quieres estudiar.';
            if (!valor('jornada')) return 'Elige la jornada.';
        }
        // Pasos 2 a 4: las reglas y el orden del asistente de la administración (admin/estudiantes.js, validarPaso)
        if (n === 2) {
            if (v('ins-nombres').length < 2) return mal('ins-nombres', 'Escribe tus nombres.');
            if (v('ins-apellidos').length < 2) return mal('ins-apellidos', 'Escribe tus apellidos.');
            var t = $('ins-tipo').value, doc = digitos(v('ins-documento'));
            if (!t) return mal('ins-tipo', 'Elige el tipo de documento.');
            if (doc.length < 6 || doc.length > 11) return mal('ins-documento', 'El número de documento debe tener entre 6 y 11 dígitos.');
            var nac = $('ins-nacimiento').value, e = edad();
            if (!nac) return mal('ins-nacimiento', 'Escribe tu fecha de nacimiento.');
            if (nac > hoyISO() || e < 0) return mal('ins-nacimiento', 'La fecha de nacimiento no puede ser futura.');
            if (e > 99) return mal('ins-nacimiento', 'Revisa el año de nacimiento.');
            if (!$('ins-genero').value) return mal('ins-genero', 'Elige tu género.');
            if (nacioFuera()) {
                if (!$('ins-pais').value) return mal('ins-pais', 'Elige el país donde naciste.');
                if (v('ins-nac-ext-ciudad').length < 2) return mal('ins-nac-ext-ciudad', 'Escribe la ciudad donde naciste.');
            } else {
                if (!$('ins-nac-depto').value) return mal('ins-nac-depto', 'Elige el departamento donde naciste.');
                if (!$('ins-nac-ciudad').value) return mal('ins-nac-ciudad', 'Elige la ciudad donde naciste.');
            }
            var exp = $('ins-expedicion').value;
            var anosAl = function (a, b) { var n = +b.slice(0, 4) - +a.slice(0, 4); return b.slice(5) < a.slice(5) ? n - 1 : n; };
            if (!exp) return mal('ins-expedicion', 'Escribe la fecha de expedición de tu documento.');
            if (exp > hoyISO()) return mal('ins-expedicion', 'La fecha de expedición no puede ser futura.');
            if (exp < nac) return mal('ins-expedicion', 'La fecha de expedición no puede ser anterior a tu nacimiento.');
            if (t === 'CC' && anosAl(nac, exp) < 18) return mal('ins-expedicion', 'La cédula de ciudadanía se expide desde los 18 años: revisa la fecha de expedición.');
            if (t === 'TI' && anosAl(nac, exp) < 7) return mal('ins-expedicion', 'La tarjeta de identidad se expide desde los 7 años: revisa la fecha de expedición.');
            if (!$('ins-exp').value) return mal('ins-exp', 'Elige el municipio donde se expidió tu documento.');
            if (t === 'TI' && e >= 18) return mal('ins-tipo', 'Con ' + e + ' años tu documento es la cédula de ciudadanía, no la tarjeta de identidad.');
            if (t === 'CC' && e < 18) return mal('ins-tipo', 'Un menor de edad se identifica con tarjeta de identidad.');
        }
        if (n === 3) {
            var correo = v('ins-correo');
            if (!correo) return mal('ins-correo', 'Escribe tu correo: será tu usuario para entrar a tu cuenta.');
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(correo)) return mal('ins-correo', 'El correo no es válido. Revisa que tenga @ y un dominio.');
            if (!/^3\d{9}$/.test(digitos(v('ins-celular')))) return mal('ins-celular', 'El celular debe tener 10 dígitos y empezar por 3.');
            if (v('ins-direccion').length < 5) return mal('ins-direccion', 'Escribe tu dirección de residencia.');
            if (!$('ins-res-depto').value) return mal('ins-res-depto', 'Elige el departamento donde vives.');
            if (!$('ins-res-ciudad').value) return mal('ins-res-ciudad', 'Elige la ciudad donde vives.');
        }
        if (n === 4) {
            if (v('ins-c-nombre').length < 3) return mal('ins-c-nombre', 'Escribe el nombre completo de tu contacto de emergencia.');
            var cel = digitos(v('ins-c-celular'));
            if (!/^3\d{9}$/.test(cel)) return mal('ins-c-celular', 'El celular de tu contacto debe tener 10 dígitos y empezar por 3.');
            if (cel === digitos(v('ins-celular'))) return mal('ins-c-celular', 'El celular de tu contacto debe ser distinto al tuyo.');
            if (!$('ins-c-parentesco').value) return mal('ins-c-parentesco', 'Elige el parentesco de tu contacto de emergencia.');
        }
        if (n === 5 && !$('ins-acepto').checked) return mal('ins-acepto', 'Para inscribirte debes autorizar el tratamiento de tus datos.');
        return null;
    }

    /* ---- Resumen ---- */
    function resumen() {
        var t = $('ins-tipo'), filas = [
            ['Carrera', nombreCarrera()], ['Sede y jornada', (sedeElegida() || {}).nombre + ' · ' + valor('jornada')],
            ['Nombre', $('ins-nombres').value.trim() + ' ' + $('ins-apellidos').value.trim()],
            ['Documento', t.selectedOptions[0].textContent + ' ' + $('ins-documento').value.trim()],
            ['Expedido en', $('ins-exp').value.split('|').reverse().join(', ') + ' · ' + $('ins-expedicion').value.split('-').reverse().join('/')],
            ['Celular', digitos($('ins-celular').value)], ['Correo', $('ins-correo').value.trim()],
            ['Vives en', $('ins-res-ciudad').value + ', ' + $('ins-res-depto').value],
            ['Contacto de emergencia', $('ins-c-nombre').value.trim() + ' (' + $('ins-c-parentesco').value + ') · ' + digitos($('ins-c-celular').value)]
        ];
        $('ins-resumen').innerHTML = filas.map(function (f) { return '<div><dt>' + esc(f[0]) + '</dt><dd>' + esc(f[1]) + '</dd></div>'; }).join('');
    }

    /* ---- Navegación ---- */
    // Lleva la pantalla a un elemento, justo debajo de la cabecera. El sitio usa Lenis (scroll suave): window.scrollTo
    // solo no sirve porque Lenis lo devuelve a donde estaba; por eso se le pide a Lenis.
    function llevarA(el) {
        var cab = document.querySelector('.cabecera'), alto = cab ? cab.getBoundingClientRect().height : 0;
        var y = Math.max(0, el.getBoundingClientRect().top + window.scrollY - alto - 24);
        var lenis = window.ESAT && window.ESAT.lenis;
        if (lenis) lenis.scrollTo(y, { duration: 0.7 });
        else window.scrollTo({ top: y });
    }

    function ir(n) {
        paso = n;
        form.querySelectorAll('.ins-paso').forEach(function (f) { f.hidden = Number(f.dataset.paso) !== n; });
        $('ins-pasos').querySelectorAll('li').forEach(function (li, i) {
            li.classList.toggle('is-actual', i + 1 === n);
            li.classList.toggle('is-hecho', i + 1 < n);
        });
        $('ins-atras').hidden = n === 1;
        $('ins-siguiente-txt').textContent = n === TOTAL ? 'Enviar inscripción' : 'Siguiente';
        if (n === 4) {
            var menor = (edad() || 99) < 18;
            $('ins-contacto-nota').textContent = menor
                ? 'A quién llamar si te pasa algo: como eres menor de edad, tu madre, tu padre o tu acudiente. También le llegan los avisos de cobros y comunicados por WhatsApp. Su celular debe ser distinto al tuyo.'
                : 'A quién llamar si te pasa algo. Su celular debe ser distinto al tuyo.';
        }
        if (n === TOTAL) resumen();
        $('ins-error').hidden = true;
        llevarA($('ins-pasos'));
        var primero = form.querySelector('.ins-paso[data-paso="' + n + '"]').querySelector('input:not([type=radio]):not([hidden]):not(.ins-sel-oculto), .ins-sel-boton');
        // Con mouse se deja el cursor en el primer campo; en el celular no (abriría el teclado solo)
        if (primero && n > 1 && window.matchMedia('(pointer: fine)').matches) primero.focus({ preventScroll: true });
    }
    $('ins-atras').addEventListener('click', function () { ir(paso - 1); });

    /* Antes de seguir, el servidor revisa que el documento y el correo no tengan ya una cuenta en ESAT (una persona, una
       cuenta: también si es docente, administrativo o Admin). */
    function mostrarError(msg) {
        $('ins-error').textContent = msg; $('ins-error').hidden = false;
        var malo = form.querySelector('.is-mal'), r = (malo || $('ins-error')).getBoundingClientRect();
        if (r.top < 100 || r.bottom > window.innerHeight) llevarA(malo || $('ins-error'));
    }
    // Al salir de Datos personales se revisa el documento y al salir de Contacto, el correo
    function revisarCuenta(cuerpo, siguiente) {
        var boton = $('ins-siguiente'); boton.disabled = true;
        fetch(D.revisar, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': D.csrf },
            body: JSON.stringify(cuerpo)
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (r.ok) { ir(siguiente); return; }
                if (r.status === 422 && j.errors) {
                    var campo = j.errors.numero_documento ? 'ins-documento' : 'ins-correo';
                    mostrarError(mal(campo, (j.errors.numero_documento || j.errors.email)[0]));
                    return;
                }
                if (r.status === 419) { mostrarError('La página estuvo abierta mucho tiempo. Recárgala para seguir.'); return; }
                if (r.status === 429) { mostrarError('Hiciste muchos intentos seguidos. Espera un minuto y vuelve a intentarlo.'); return; }
                mostrarError('No pudimos revisar tus datos. Intenta de nuevo en un momento.');
            });
        }).catch(function () { mostrarError('No hay conexión. Revisa tu internet y vuelve a intentarlo.'); })
          .then(function () { boton.disabled = false; });
    }
    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var err = validar(paso);
        if (err) {
            $('ins-error').textContent = err; $('ins-error').hidden = false;
            // Si el campo con el error quedó fuera de la pantalla, se lleva hasta él
            var malo = form.querySelector('.is-mal');
            var r = (malo || $('ins-error')).getBoundingClientRect();
            if (r.top < 100 || r.bottom > window.innerHeight) llevarA(malo || $('ins-error'));
            return;
        }
        if (paso === 2) { revisarCuenta({ numero_documento: digitos($('ins-documento').value) }, 3); return; }
        if (paso === 3) { revisarCuenta({ email: $('ins-correo').value.trim() }, 4); return; }
        if (paso < TOTAL) { ir(paso + 1); return; }
        enviarInscripcion();
    });

    /* ---- Enviar: crea la cuenta y la inscripción ---- */
    // Paso donde está cada campo, para volver a él si el servidor lo rechaza
    var PASO_DE = { programa_id: [1, 'ins-carrera'], sede_id: [1, null], jornada: [1, null],
        nombres: [2, 'ins-nombres'], apellidos: [2, 'ins-apellidos'], tipo_documento: [2, 'ins-tipo'], numero_documento: [2, 'ins-documento'],
        fecha_expedicion: [2, 'ins-expedicion'], departamento_expedicion: [2, 'ins-exp'], lugar_expedicion: [2, 'ins-exp'],
        fecha_nacimiento: [2, 'ins-nacimiento'], genero: [2, 'ins-genero'], departamento_nacimiento: [2, 'ins-nac-depto'],
        lugar_nacimiento: [2, 'ins-nac-ciudad'], pais_nacimiento: [2, 'ins-pais'], telefono: [3, 'ins-celular'], email: [3, 'ins-correo'],
        departamento_residencia: [3, 'ins-res-depto'], ciudad_residencia: [3, 'ins-res-ciudad'], direccion: [3, 'ins-direccion'],
        'contacto.nombre': [4, 'ins-c-nombre'], 'contacto.celular': [4, 'ins-c-celular'], 'contacto.parentesco': [4, 'ins-c-parentesco'], contacto: [4, 'ins-c-nombre'],
        acepto: [5, 'ins-acepto'] };
    function enviarInscripcion() {
        var exp = $('ins-exp').value.split('|'), fuera = nacioFuera();
        var cuerpo = {
            programa_id: +selCarrera.value, sede_id: +valor('sede'), jornada: valor('jornada'),
            nombres: $('ins-nombres').value.trim(), apellidos: $('ins-apellidos').value.trim(),
            tipo_documento: $('ins-tipo').value, numero_documento: digitos($('ins-documento').value),
            fecha_expedicion: $('ins-expedicion').value, departamento_expedicion: exp[0] || '', lugar_expedicion: exp[1] || '',
            fecha_nacimiento: $('ins-nacimiento').value, genero: $('ins-genero').value,
            departamento_nacimiento: fuera ? '' : $('ins-nac-depto').value,
            lugar_nacimiento: fuera ? $('ins-nac-ext-ciudad').value.trim() : $('ins-nac-ciudad').value,
            pais_nacimiento: fuera ? $('ins-pais').value : '',
            telefono: digitos($('ins-celular').value), email: $('ins-correo').value.trim(),
            departamento_residencia: $('ins-res-depto').value, ciudad_residencia: $('ins-res-ciudad').value, direccion: $('ins-direccion').value.trim(),
            contacto: { nombre: $('ins-c-nombre').value.trim(), celular: digitos($('ins-c-celular').value), parentesco: $('ins-c-parentesco').value },
            acepto: $('ins-acepto').checked
        };
        var boton = $('ins-siguiente'), txt = $('ins-siguiente-txt');
        boton.disabled = true; txt.textContent = 'Enviando…';
        fetch(D.guardar, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': D.csrf },
            body: JSON.stringify(cuerpo)
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (r.ok && j.ok) { listo(j); return; }
                if (r.status === 422 && j.errors) {
                    var k = Object.keys(j.errors).filter(function (x) { return PASO_DE[x]; })[0] || Object.keys(j.errors)[0];
                    var donde = PASO_DE[k] || [paso, null];
                    ir(donde[0]);
                    mostrarError(donde[1] ? mal(donde[1], j.errors[k][0]) : j.errors[k][0]);
                    return;
                }
                if (r.status === 419) { mostrarError('La página estuvo abierta mucho tiempo. Recárgala y vuelve a enviar tu inscripción.'); return; }
                if (r.status === 429) { mostrarError('Hiciste muchos intentos seguidos. Espera un minuto y vuelve a intentarlo.'); return; }
                mostrarError('No pudimos guardar tu inscripción. Intenta de nuevo en un momento.');
            });
        }).catch(function () { mostrarError('No hay conexión. Revisa tu internet y vuelve a intentarlo.'); })
          .then(function () { boton.disabled = false; txt.textContent = paso === TOTAL ? 'Enviar inscripción' : 'Siguiente'; });
    }
    function listo(j) {
        var s = sedeElegida() || {};
        $('ins-listo-titulo').textContent = '¡Listo, ' + j.nombre.split(/\s+/)[0] + '! Tu inscripción quedó recibida';
        $('ins-listo-texto').textContent = 'Te inscribiste en ' + nombreCarrera() + ', sede ' + s.nombre + ', jornada ' + valor('jornada').toLowerCase() +
            '. Ya tienes tu cuenta en ESAT y entraste con ella.';
        $('ins-listo-usuario').textContent = j.usuario;
        $('ins-listo-clave').textContent = 'Tu número de documento';
        $('ins-listo-ir').href = j.panel;
        form.hidden = true;
        $('ins-pasos').hidden = true;
        $('ins-listo').hidden = false;
        $('ins-listo').focus({ preventScroll: true });
        llevarA($('ins-listo'));
    }
}());
