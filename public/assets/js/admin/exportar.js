/* Exportar (Administrativo): el botón "Exportar" de cada pantalla abre un menú con Excel (.xlsx), Word (.docx) y PDF.
   Cada pantalla arma lo que se ve con sus filtros y llama a ADM_EXPORTAR.conectar(boton, armar, toast); armar() devuelve
   { base, titulo, sub?, filtros?, resumen?, filas | tablas: [{ titulo?, filas, pie?, dinero?, vacio? }], dinero?, notas?, firmas? }
   (la primera fila de cada tabla son los encabezados; dinero = índices de las columnas en pesos: en Excel quedan como número
   con formato de pesos y en Word y PDF como "$ 1.234.567"). El Word y el PDF llevan el encabezado de ESAT (Admin › Configuración) y la sede; los
   filtros, si la pantalla no los pasa, se leen de los controles visibles. Las librerías se piden al CDN solo al exportar,
   con versión exacta e integridad. Todo se arma en el navegador: nada pasa por HTML (no hay innerHTML con datos). */
(function () {
    'use strict';

    var CFG = window.ADM_EXPORTAR_CFG || {};
    var INST = CFG.institucion || {};
    var NAVY = [16, 40, 74];

    var LIBS = {
        excel: [{ src: 'https://cdnjs.cloudflare.com/ajax/libs/exceljs/4.4.0/exceljs.min.js', sri: 'sha384-Pqp51FUN2/qzfxZxBCtF0stpc9ONI6MYZpVqmo8m20SoaQCzf+arZvACkLkirlPz' }],
        pdf: [
            // jsPDF 4 (2.5.1 tenía avisos públicos de DoS en addImage) con AutoTable 5, que se engancha solo a window.jspdf
            { src: 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/4.2.0/jspdf.umd.min.js', sri: 'sha384-QgylrxI5Yl5GgBcwJUoY+eXWrJ8Hdd2yCLHPCD/q90kMXcaRulJnwQ0U94saGFR1' },
            { src: 'https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/5.0.9/jspdf.plugin.autotable.min.js', sri: 'sha384-A77YsHWitrPuAj8E0AuB033EXzymUxIajnWKPzrrzqFoYYSCEpFennDUjMG2R1L3' }
        ],
        word: [{ src: 'https://cdn.jsdelivr.net/npm/docx@9.5.1/dist/index.iife.js', sri: 'sha384-HWC8sFPgg/WYrr43jIR6e0YIKgPkS3VLdteGgh9MFlUet3xdAVEM8YS69xP4Puse' }]
    };
    var FORMATOS = [
        { id: 'excel', nombre: 'Excel', ext: 'xlsx', nota: 'Para filtrar y sumar',
          icono: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="m9 12 6 6"/><path d="m15 12-6 6"/>' },
        { id: 'word', nombre: 'Word', ext: 'docx', nota: 'Para editar el documento',
          icono: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="14" y2="17"/>' },
        { id: 'pdf', nombre: 'PDF', ext: 'pdf', nota: 'Para enviar o imprimir',
          icono: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M9 15h1.5a1.5 1.5 0 0 0 0-3H9v6"/><path d="M14 12v6h1a2 2 0 0 0 2-2v-2a2 2 0 0 0-2-2z"/>' }
    ];

    /* ── Librerías y logo (se piden una sola vez) ── */
    var pedidas = {};
    function cargar(lib) {
        if (!pedidas[lib.src]) {
            pedidas[lib.src] = new Promise(function (ok, mal) {
                var s = document.createElement('script');
                s.src = lib.src; s.integrity = lib.sri; s.crossOrigin = 'anonymous';
                s.onload = ok;
                s.onerror = function () { delete pedidas[lib.src]; s.remove(); mal(new Error('libreria')); };
                document.head.appendChild(s);
            });
        }
        return pedidas[lib.src];
    }
    function cargarLibs(formato) {
        return LIBS[formato].reduce(function (p, lib) { return p.then(function () { return cargar(lib); }); }, Promise.resolve());
    }
    var logo = null;
    function cargarLogo() {
        if (!logo) {
            logo = !CFG.logo ? Promise.resolve(null) : fetch(CFG.logo).then(function (r) { return r.ok ? r.arrayBuffer() : null; }).then(function (buf) {
                if (!buf) return null;
                var bytes = new Uint8Array(buf), bin = '';
                for (var i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
                return { buffer: buf, dataUrl: 'data:image/png;base64,' + btoa(bin) };
            }).catch(function () { return null; });
        }
        return logo;
    }

    /* ── Textos ── */
    var MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    function txt(v) { return v == null ? '' : String(v); }
    function generado() {
        var d = new Date(), h = d.getHours(), mi = d.getMinutes();
        var hora = ((h % 12) || 12) + ':' + (mi < 10 ? '0' : '') + mi + (h < 12 ? ' a. m.' : ' p. m.');
        return 'Generado el ' + d.getDate() + ' de ' + MESES[d.getMonth()] + ' de ' + d.getFullYear() + ' a las ' + hora + (CFG.usuario ? ' por ' + CFG.usuario : '') + '.';
    }
    function lineaInstitucion() {
        return [INST.nit ? 'NIT ' + INST.nit : '', INST.licencia ? 'Lic. Funcionamiento ' + INST.licencia : ''].filter(Boolean).join(' · ');
    }
    function lineaSede() {
        var s = CFG.sede;
        return s ? ['Sede ' + s.nombre, s.direccion, s.ciudad].filter(Boolean).join(' · ') : '';
    }
    function hoyIso() {
        var d = new Date(), dd = function (n) { return (n < 10 ? '0' : '') + n; };
        return d.getFullYear() + '-' + dd(d.getMonth() + 1) + '-' + dd(d.getDate());
    }

    /* Filtros que se ven en la pantalla (si la pantalla no los pasa): sede o pestaña en chips, comboboxes con algo elegido,
       búsquedas y selects. No cuenta los de un modal o un cajón, ni los de una pestaña oculta. */
    function visible(el) { return el.getClientRects().length > 0; }
    function enDialogo(el) { return !!el.closest('[role="dialog"], dialog, [aria-modal="true"], [class*="-modal"], [class*="-drawer"], form'); }
    function filtrosVisibles() {
        var raiz = document.querySelector('.app-content') || document.body, out = [];
        var sirve = function (el) { return visible(el) && !enDialogo(el); };
        raiz.querySelectorAll('[role="radiogroup"]').forEach(function (g) {
            var a = g.querySelector('[aria-checked="true"]');
            if (a && sirve(g)) out.push((g.getAttribute('aria-label') ? g.getAttribute('aria-label') + ': ' : '') + a.textContent.trim());
        });
        raiz.querySelectorAll('.app-combobox').forEach(function (c) {
            var h = c.querySelector('[data-combobox-value]'), l = c.querySelector('[data-combobox-label]');
            if (h && h.value && l && sirve(c)) out.push(l.textContent.trim());
        });
        raiz.querySelectorAll('select').forEach(function (s) {
            if (s.value && sirve(s) && s.selectedIndex >= 0) out.push(s.options[s.selectedIndex].textContent.trim());
        });
        raiz.querySelectorAll('input[type="search"]').forEach(function (i) {
            if (i.value.trim() && sirve(i)) out.push('Búsqueda: «' + i.value.trim() + '»');
        });
        return out;
    }

    /* Lo que arma la pantalla, en una sola forma */
    function normalizar(m) {
        var tablas = (m.tablas || [{ filas: m.filas || [[]] }]).map(function (t) {
            var filas = t.filas || [[]];
            return { titulo: txt(t.titulo), cabeza: (filas[0] || []).map(txt), cuerpo: filas.slice(1), pie: t.pie || null, dinero: t.dinero || m.dinero || [], vacio: txt(t.vacio || 'No hay filas con estos filtros.') };
        });
        var filtros = m.filtros === undefined ? filtrosVisibles() : m.filtros;
        return {
            base: txt(m.base || 'exportado').replace(/\.(csv|xlsx|docx|pdf)$/i, ''),
            titulo: txt(m.titulo), sub: txt(m.sub),
            filtros: filtros.length ? 'Filtros: ' + filtros.join(' · ') : (m.filtros === undefined ? 'Sin filtros: toda la lista.' : ''),
            resumen: m.resumen || [], tablas: tablas, notas: m.notas || [], firmas: m.firmas || [],
            columnas: Math.max.apply(null, tablas.map(function (t) { return t.cabeza.length; }).concat([2])),
            filas: tablas.reduce(function (n, t) { return n + t.cuerpo.length; }, 0)
        };
    }

    /* Dinero "$ 1.234.567" → número (Excel lo suma); lo demás queda como está. Un texto nunca se toma como fórmula en .xlsx. */
    var FMT_PESOS = '"$" #,##0;-"$" #,##0';
    function esNumero(v) { return typeof v === 'number' || (typeof v === 'string' && /^-?\d+(\.\d+)?$/.test(v.trim())); }
    function valorExcel(v, dinero) {
        if (dinero && esNumero(v)) return { v: Number(v), fmt: FMT_PESOS };
        if (typeof v === 'number') return { v: v };
        var t = txt(v), m = /^(-)?\s*\$\s?(-)?\s*([\d.]+)$/.exec(t.trim());
        if (m && /^\d{1,3}(\.\d{3})*$/.test(m[3])) return { v: (m[1] || m[2] ? -1 : 1) * Number(m[3].replace(/\./g, '')), fmt: FMT_PESOS };
        return { v: t };
    }

    /* Texto de una celda en Word y PDF: las columnas de dinero con pesos */
    function textoCelda(t, j, v) {
        if (t.dinero.indexOf(j) >= 0 && esNumero(v)) {
            var n = Math.round(Number(v));
            return (n < 0 ? '-$\u00a0' : '$\u00a0') + Math.abs(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        }
        return txt(v);
    }
    function textoFila(t, fila) { return t.cabeza.map(function (_, j) { return textoCelda(t, j, fila[j]); }); }

    /* ── Excel (.xlsx) ── */
    function excel(m) {
        var wb = new window.ExcelJS.Workbook();
        wb.creator = INST.nombre || 'ESAT'; wb.created = new Date();
        var ws = wb.addWorksheet((m.titulo || 'Hoja').replace(/[\\\/?*\[\]:]/g, ' ').slice(0, 31), {
            pageSetup: { paperSize: 1, orientation: m.columnas > 6 ? 'landscape' : 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0 }
        });
        var anchos = [];
        var medir = function (fila) { fila.forEach(function (v, i) { anchos[i] = Math.max(anchos[i] || 0, Math.min(60, txt(v).length + 2)); }); };
        var gris = { color: { argb: 'FF6B7280' } };

        ws.addRow([m.titulo]).font = { bold: true, size: 14, color: { argb: 'FF10284A' } };
        ws.addRow([[INST.nombre, lineaInstitucion()].filter(Boolean).join(' · ')]).font = gris;
        if (lineaSede()) ws.addRow([lineaSede()]).font = gris;
        if (m.sub) ws.addRow([m.sub]).font = gris;
        if (m.filtros) ws.addRow([m.filtros]).font = gris;
        ws.addRow([generado()]).font = gris;
        ws.addRow([]);

        if (m.resumen.length) {
            m.resumen.forEach(function (r) { var f = ws.addRow([txt(r[0]), valorExcel(r[1]).v]); f.getCell(1).font = { bold: true }; medir([r[0], r[1]]); });
            ws.addRow([]);
        }
        var unaTabla = m.tablas.length === 1, filaCabeza = 0;
        m.tablas.forEach(function (t) {
            if (t.titulo) ws.addRow([t.titulo]).font = { bold: true, size: 12, color: { argb: 'FF10284A' } };
            var cab = ws.addRow(t.cabeza);
            filaCabeza = cab.number;
            cab.eachCell(function (c) {
                c.font = { bold: true, color: { argb: 'FFFFFFFF' } };
                c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF10284A' } };
                c.alignment = { vertical: 'middle', wrapText: true };
            });
            medir(t.cabeza);
            t.cuerpo.forEach(function (fila) {
                var vals = fila.map(function (v, j) { return valorExcel(v, t.dinero.indexOf(j) >= 0); }), r = ws.addRow(vals.map(function (x) { return x.v; }));
                vals.forEach(function (x, i) { if (x.fmt) r.getCell(i + 1).numFmt = x.fmt; });
                medir(fila);
            });
            if (t.pie) {
                var pv = t.pie.map(function (v, j) { return valorExcel(v, t.dinero.indexOf(j) >= 0); }), p = ws.addRow(pv.map(function (x) { return x.v; }));
                pv.forEach(function (x, i) { if (x.fmt) p.getCell(i + 1).numFmt = x.fmt; });
                p.font = { bold: true }; medir(t.pie);
            }
            if (!unaTabla) ws.addRow([]);
        });
        if (m.notas.length) { ws.addRow([]); m.notas.forEach(function (n) { ws.addRow([txt(n)]).font = gris; }); }

        anchos.forEach(function (a, i) { ws.getColumn(i + 1).width = Math.max(8, a); });
        if (unaTabla && filaCabeza) {
            ws.views = [{ state: 'frozen', ySplit: filaCabeza }];
            ws.autoFilter = { from: { row: filaCabeza, column: 1 }, to: { row: filaCabeza, column: Math.max(1, m.tablas[0].cabeza.length) } };
        }
        return wb.xlsx.writeBuffer().then(function (buf) {
            return new Blob([buf], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        });
    }

    /* ── PDF ── las fuentes base del PDF solo traen el alfabeto latino (Windows-1252): lo demás se cambia o se quita */
    var CP1252 = '€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ';
    function pdfTxt(v) {
        return txt(v).replace(/\$ (?=\d)/g, '$\u00a0').replace(/[\u2212\u2010\u2011]/g, '-').replace(/[\u2009\u202f\u2007]/g, ' ').replace(/[^\x00-\xff]/g, function (c) {
            if (CP1252.indexOf(c) >= 0) return c;
            var base = c.normalize('NFKD').replace(/[^\x00-\xff]/g, '');
            return base;
        });
    }
    function pdf(m, img) {
        var J = window.jspdf.jsPDF;
        // Carta; con muchas columnas, oficio horizontal para que quepan sin partir palabras
        var doc = new J({ orientation: m.columnas > 6 ? 'landscape' : 'portrait', unit: 'pt', format: m.columnas > 12 ? 'legal' : 'letter', compress: true });
        var W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight(), M = 36, y = M;
        var letra = m.columnas > 16 ? 6 : m.columnas > 12 ? 7 : m.columnas > 8 ? 8 : 9;

        // Encabezado de ESAT
        var x = M;
        if (img) { doc.addImage(img.dataUrl, 'PNG', M, y, 78, 30, undefined, 'FAST'); x = M + 92; }
        doc.setFont('helvetica', 'bold').setFontSize(10.5).setTextColor(NAVY[0], NAVY[1], NAVY[2]).text(pdfTxt(INST.nombre || 'ESAT'), x, y + 10);
        doc.setFont('helvetica', 'normal').setFontSize(8).setTextColor(107, 114, 128);
        if (lineaInstitucion()) doc.text(pdfTxt(lineaInstitucion()), x, y + 21);
        if (lineaSede()) doc.text(pdfTxt(lineaSede()), x, y + 31);
        y += 40;
        doc.setDrawColor(NAVY[0], NAVY[1], NAVY[2]).setLineWidth(1).line(M, y, W - M, y);
        y += 20;

        doc.setFont('helvetica', 'bold').setFontSize(14).setTextColor(NAVY[0], NAVY[1], NAVY[2]);
        doc.splitTextToSize(pdfTxt(m.titulo), W - 2 * M).forEach(function (l) { doc.text(l, M, y); y += 17; });
        doc.setFont('helvetica', 'normal').setFontSize(8.5).setTextColor(75, 85, 99);
        [m.sub, m.filtros, generado()].filter(Boolean).forEach(function (t) {
            doc.splitTextToSize(pdfTxt(t), W - 2 * M).forEach(function (l) { doc.text(l, M, y); y += 11; });
        });
        y += 6;

        var base = {
            margin: { left: M, right: M, top: M, bottom: M + 10 },
            styles: { font: 'helvetica', fontSize: letra, cellPadding: 3, overflow: 'linebreak', textColor: [26, 26, 26], lineColor: [221, 227, 235], lineWidth: 0.5 },
            headStyles: { fillColor: NAVY, textColor: 255, fontStyle: 'bold' },
            footStyles: { fillColor: [238, 242, 247], textColor: NAVY, fontStyle: 'bold' },
            alternateRowStyles: { fillColor: [247, 249, 252] },
            showHead: 'everyPage', showFoot: 'lastPage', rowPageBreak: 'avoid'
        };
        var conTexto = function (filas) { return filas.map(function (f) { return f.map(pdfTxt); }); };
        // Ancho mínimo de cada columna: su palabra más larga (así una palabra no se parte por la mitad); si no caben, se reparten
        var anchosMinimos = function (t) {
            var maxi = [], util = W - 2 * M;
            var medir = function (fila, negrita) {
                doc.setFont('helvetica', negrita ? 'bold' : 'normal').setFontSize(letra);
                fila.forEach(function (v, j) {
                    pdfTxt(v).split(/[ \n]+/).forEach(function (w) { maxi[j] = Math.max(maxi[j] || 0, doc.getTextWidth(w) + 7); });
                });
            };
            medir(t.cabeza, true);
            t.cuerpo.slice(0, 400).forEach(function (f) { medir(textoFila(t, f), false); });
            var suma = maxi.reduce(function (a, b) { return a + (b || 0); }, 0), k = suma > util ? util / suma : 1, cols = {};
            maxi.forEach(function (w, j) { cols[j] = { minCellWidth: Math.min(w * k, util / 3) }; });
            return cols;
        };
        var siguiente = function (alto) { if (y + alto > H - M - 10) { doc.addPage(); y = M; } };

        if (m.resumen.length) {
            doc.autoTable(Object.assign({}, base, {
                startY: y, theme: 'plain', tableWidth: 'wrap', styles: Object.assign({}, base.styles, { fontSize: 9, lineWidth: 0 }),
                columnStyles: { 0: { fontStyle: 'bold', textColor: NAVY } }, body: conTexto(m.resumen.map(function (r) { return [r[0], r[1]]; }))
            }));
            y = doc.lastAutoTable.finalY + 14;
        }
        m.tablas.forEach(function (t) {
            if (t.titulo) {
                siguiente(40);
                doc.setFont('helvetica', 'bold').setFontSize(10.5).setTextColor(NAVY[0], NAVY[1], NAVY[2]).text(pdfTxt(t.titulo), M, y + 4);
                y += 12;
            }
            doc.autoTable(Object.assign({}, base, {
                startY: y, head: [t.cabeza.map(pdfTxt)], columnStyles: anchosMinimos(t),
                body: t.cuerpo.length ? conTexto(t.cuerpo.map(function (f) { return textoFila(t, f); })) : [[{ content: pdfTxt(t.vacio), colSpan: Math.max(1, t.cabeza.length), styles: { textColor: [107, 114, 128] } }]],
                foot: t.pie ? [textoFila(t, t.pie).map(pdfTxt)] : undefined
            }));
            y = doc.lastAutoTable.finalY + 18;
        });
        if (m.notas.length) {
            doc.setFont('helvetica', 'normal').setFontSize(8).setTextColor(75, 85, 99);
            m.notas.forEach(function (n) {
                doc.splitTextToSize(pdfTxt(n), W - 2 * M).forEach(function (l) { siguiente(12); doc.text(l, M, y); y += 11; });
            });
            y += 8;
        }
        if (m.firmas.length) {
            siguiente(70); y += 40;
            var ancho = Math.min(200, (W - 2 * M - 30 * (m.firmas.length - 1)) / m.firmas.length);
            m.firmas.forEach(function (f, i) {
                var fx = M + i * (ancho + 30);
                doc.setDrawColor(26, 26, 26).setLineWidth(0.6).line(fx, y, fx + ancho, y);
                doc.setFont('helvetica', 'bold').setFontSize(8.5).setTextColor(26, 26, 26).text(pdfTxt(f[0]), fx, y + 12);
                doc.setFont('helvetica', 'normal').setFontSize(8).setTextColor(107, 114, 128).text(pdfTxt(f[1]), fx, y + 23);
            });
        }

        // Pie de cada página
        var total = doc.getNumberOfPages();
        for (var p = 1; p <= total; p++) {
            doc.setPage(p);
            doc.setFont('helvetica', 'normal').setFontSize(7.5).setTextColor(107, 114, 128);
            doc.text(pdfTxt((INST.sigla || 'ESAT') + ' · ' + m.titulo), M, H - 20);
            doc.text('Página ' + p + ' de ' + total, W - M, H - 20, { align: 'right' });
        }
        return Promise.resolve(doc.output('blob'));
    }

    /* ── Word (.docx) ── */
    function word(m, img) {
        var d = window.docx, horizontal = m.columnas > 6;
        var letra = m.columnas > 16 ? 12 : m.columnas > 12 ? 14 : m.columnas > 8 ? 16 : 18; // medios puntos
        var NAVY_HEX = '10284A', GRIS = '6B7280';
        var parrafo = function (t, o) {
            o = o || {};
            return new d.Paragraph({ spacing: { after: o.after == null ? 60 : o.after, before: o.before || 0 }, alignment: o.align,
                children: [new d.TextRun({ text: txt(t), bold: !!o.bold, size: o.size || 20, color: o.color })] });
        };
        var borde = { style: d.BorderStyle.SINGLE, size: 4, color: 'DDE3EB' };
        var bordes = { top: borde, bottom: borde, left: borde, right: borde, insideHorizontal: borde, insideVertical: borde };
        var celda = function (v, o) {
            o = o || {};
            return new d.TableCell({
                shading: o.fondo ? { type: d.ShadingType.CLEAR, color: 'auto', fill: o.fondo } : undefined,
                columnSpan: o.span, margins: { top: 40, bottom: 40, left: 70, right: 70 },
                children: [new d.Paragraph({ children: [new d.TextRun({ text: txt(v), bold: !!o.bold, color: o.color, size: o.size || letra })] })]
            });
        };

        var hijos = [];
        // Encabezado de ESAT: logo a la izquierda, institución y sede a la derecha
        var datos = [parrafo(INST.nombre || 'ESAT', { bold: true, size: 22, color: NAVY_HEX, after: 20 })];
        if (lineaInstitucion()) datos.push(parrafo(lineaInstitucion(), { size: 16, color: GRIS, after: 20 }));
        if (lineaSede()) datos.push(parrafo(lineaSede(), { size: 16, color: GRIS, after: 0 }));
        var sinBorde = { style: d.BorderStyle.NONE, size: 0, color: 'FFFFFF' };
        var sinBordes = { top: sinBorde, bottom: { style: d.BorderStyle.SINGLE, size: 12, color: NAVY_HEX }, left: sinBorde, right: sinBorde, insideHorizontal: sinBorde, insideVertical: sinBorde };
        var celdasCab = [];
        if (img) {
            celdasCab.push(new d.TableCell({ width: { size: 1700, type: d.WidthType.DXA }, verticalAlign: d.VerticalAlign.CENTER, margins: { bottom: 100 },
                children: [new d.Paragraph({ children: [new d.ImageRun({ type: 'png', data: img.buffer, transformation: { width: 104, height: 40 } })] })] }));
        }
        celdasCab.push(new d.TableCell({ verticalAlign: d.VerticalAlign.CENTER, margins: { bottom: 100 }, children: datos }));
        hijos.push(new d.Table({ width: { size: 100, type: d.WidthType.PERCENTAGE }, borders: sinBordes, rows: [new d.TableRow({ children: celdasCab })] }));

        hijos.push(parrafo(m.titulo, { bold: true, size: 30, color: NAVY_HEX, before: 240, after: 80 }));
        [m.sub, m.filtros, generado()].filter(Boolean).forEach(function (t) { hijos.push(parrafo(t, { size: 17, color: '4B5563', after: 40 })); });
        hijos.push(parrafo('', { after: 80 }));

        if (m.resumen.length) {
            hijos.push(new d.Table({ borders: bordes, rows: m.resumen.map(function (r) {
                return new d.TableRow({ children: [celda(r[0], { bold: true, color: NAVY_HEX, size: 18 }), celda(r[1], { size: 18 })] });
            }) }));
            hijos.push(parrafo('', { after: 120 }));
        }
        m.tablas.forEach(function (t) {
            if (t.titulo) hijos.push(parrafo(t.titulo, { bold: true, size: 22, color: NAVY_HEX, before: 120, after: 80 }));
            var filas = [new d.TableRow({ tableHeader: true, cantSplit: true, children: t.cabeza.map(function (c) { return celda(c, { bold: true, color: 'FFFFFF', fondo: NAVY_HEX }); }) })];
            if (t.cuerpo.length) {
                t.cuerpo.forEach(function (f, i) {
                    filas.push(new d.TableRow({ cantSplit: true, children: t.cabeza.map(function (_, j) { return celda(textoCelda(t, j, f[j]), { fondo: i % 2 ? 'F7F9FC' : undefined }); }) }));
                });
            } else {
                filas.push(new d.TableRow({ children: [celda(t.vacio, { span: Math.max(1, t.cabeza.length), color: GRIS })] }));
            }
            if (t.pie) filas.push(new d.TableRow({ children: t.cabeza.map(function (_, j) { return celda(textoCelda(t, j, t.pie[j]), { bold: true, color: NAVY_HEX, fondo: 'EEF2F7' }); }) }));
            hijos.push(new d.Table({ width: { size: 100, type: d.WidthType.PERCENTAGE }, borders: bordes, rows: filas }));
            hijos.push(parrafo('', { after: 120 }));
        });
        m.notas.forEach(function (n) { hijos.push(parrafo(n, { size: 16, color: '4B5563', after: 40 })); });
        if (m.firmas.length) {
            hijos.push(parrafo('', { after: 600 }));
            hijos.push(new d.Table({ width: { size: 100, type: d.WidthType.PERCENTAGE },
                borders: { top: sinBorde, bottom: sinBorde, left: sinBorde, right: sinBorde, insideHorizontal: sinBorde, insideVertical: sinBorde },
                rows: [new d.TableRow({ children: m.firmas.map(function (f) {
                    return new d.TableCell({ margins: { right: 400 }, children: [
                        new d.Paragraph({ border: { top: { style: d.BorderStyle.SINGLE, size: 6, color: '1A1A1A', space: 4 } }, children: [new d.TextRun({ text: txt(f[0]), bold: true, size: 17 })] }),
                        parrafo(f[1], { size: 16, color: GRIS })
                    ] });
                }) })] }));
        }

        var documento = new d.Document({
            creator: INST.nombre || 'ESAT', title: m.titulo,
            styles: { default: { document: { run: { font: 'Calibri', size: 20 } } } },
            sections: [{
                properties: { page: {
                    size: { width: 12240, height: 15840, orientation: horizontal ? d.PageOrientation.LANDSCAPE : d.PageOrientation.PORTRAIT },
                    margin: { top: 720, bottom: 720, left: 720, right: 720 }
                } },
                footers: { default: new d.Footer({ children: [new d.Paragraph({ alignment: d.AlignmentType.RIGHT, children: [
                    new d.TextRun({ text: (INST.sigla || 'ESAT') + ' · ' + m.titulo + '   ·   Página ', size: 15, color: GRIS }),
                    new d.TextRun({ children: [d.PageNumber.CURRENT], size: 15, color: GRIS }),
                    new d.TextRun({ text: ' de ', size: 15, color: GRIS }),
                    new d.TextRun({ children: [d.PageNumber.TOTAL_PAGES], size: 15, color: GRIS })
                ] })] }) },
                children: hijos
            }]
        });
        return d.Packer.toBlob(documento);
    }

    var ARMAR = { excel: excel, pdf: pdf, word: word };
    var TIPO = { excel: 'el Excel', word: 'el Word', pdf: 'el PDF' };

    function guardar(blob, nombre) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url; a.download = nombre;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 1500);
    }

    /* Arma el archivo y lo descarga; devuelve una promesa con el nombre (o rechaza con un mensaje para el usuario) */
    function descargar(formato, datos) {
        var m = normalizar(datos);
        var fmt = FORMATOS.filter(function (f) { return f.id === formato; })[0];
        var nombre = m.base + '.' + fmt.ext;
        return Promise.all([cargarLibs(formato), formato === 'excel' ? null : cargarLogo()]).then(function (r) {
            return ARMAR[formato](m, r[1]);
        }, function () {
            throw new Error('No se pudo preparar ' + TIPO[formato] + ': revisa la conexión a internet e inténtalo de nuevo.');
        }).then(function (blob) {
            guardar(blob, nombre);
            return { nombre: nombre, filas: m.filas, tablas: m.tablas.length };
        });
    }

    /* ── Menú bajo el botón ── */
    var menu = null, actual = null;
    function crearMenu() {
        menu = document.createElement('div');
        menu.className = 'exp-menu';
        menu.setAttribute('role', 'menu');
        menu.hidden = true;
        FORMATOS.forEach(function (f) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'exp-item exp-item-' + f.id; b.setAttribute('role', 'menuitem'); b.tabIndex = -1;
            b.dataset.formato = f.id;
            b.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true">' + f.icono + '</svg><span class="exp-item-txt"><strong></strong><small></small></span><span class="exp-item-ext"></span>';
            b.querySelector('strong').textContent = f.nombre;
            b.querySelector('small').textContent = f.nota;
            b.querySelector('.exp-item-ext').textContent = '.' + f.ext;
            b.addEventListener('click', function () { elegir(f.id); });
            menu.appendChild(b);
        });
        menu.addEventListener('keydown', function (e) {
            var items = [].slice.call(menu.querySelectorAll('.exp-item')), i = items.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
            else if (e.key === 'Home') { e.preventDefault(); items[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); items[items.length - 1].focus(); }
            else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cerrar(true); }
            else if (e.key === 'Tab') cerrar(false);
        });
        document.body.appendChild(menu);
        document.addEventListener('mousedown', function (e) {
            if (actual && !menu.contains(e.target) && !actual.boton.contains(e.target)) cerrar(false);
        });
        document.addEventListener('keydown', function (e) {
            if (actual && e.key === 'Escape' && !menu.contains(document.activeElement)) { e.preventDefault(); e.stopPropagation(); cerrar(true); }
        }, true);
        window.addEventListener('resize', function () { if (actual) cerrar(false); });
        window.addEventListener('scroll', function (e) { if (actual && !menu.contains(e.target)) colocar(); }, true);
    }
    function colocar() {
        var r = actual.boton.getBoundingClientRect(), mw = menu.offsetWidth, mh = menu.offsetHeight;
        var abajo = window.innerHeight - r.bottom, arriba = r.top;
        var top = abajo >= mh + 8 || abajo >= arriba ? r.bottom + 6 : r.top - mh - 6;
        var left = Math.min(Math.max(8, r.right - mw), window.innerWidth - mw - 8);
        menu.style.top = Math.max(8, top) + 'px';
        menu.style.left = left + 'px';
    }
    function abrir(control, conTeclado) {
        if (!menu) crearMenu();
        actual = control;
        menu.hidden = false;
        control.boton.setAttribute('aria-expanded', 'true');
        colocar();
        if (conTeclado) menu.querySelector('.exp-item').focus({ preventScroll: true });
    }
    function cerrar(devolverFoco) {
        if (!actual) return;
        var b = actual.boton;
        menu.hidden = true;
        b.setAttribute('aria-expanded', 'false');
        actual = null;
        if (devolverFoco) b.focus();
    }
    function elegir(formato) {
        var c = actual;
        cerrar(true);
        if (!c || c.boton.getAttribute('aria-busy') === 'true') return;
        var datos;
        try { datos = c.armar(formato); } catch (err) { c.avisar('No se pudo armar la lista para exportar.'); throw err; }
        if (!datos) return;
        c.boton.setAttribute('aria-busy', 'true');
        c.boton.classList.add('exp-cargando');
        descargar(formato, datos).then(function (r) {
            c.avisar('Se descargó ' + r.nombre + (r.tablas === 1 ? ' con ' + r.filas + (r.filas === 1 ? ' fila.' : ' filas.') : '.'));
        }, function (err) {
            c.avisar(err && err.message && /^No se pudo/.test(err.message) ? err.message : 'No se pudo preparar el archivo. Inténtalo de nuevo.');
            if (window.console) console.error(err);
        }).then(function () {
            c.boton.removeAttribute('aria-busy');
            c.boton.classList.remove('exp-cargando');
        });
    }

    /* Convierte un botón "Exportar" en el que abre el menú. armar(formato) devuelve los datos (o null para no exportar). */
    function conectar(boton, armar, avisar) {
        if (!boton) return;
        var control = { boton: boton, armar: armar, avisar: avisar || function () {} };
        boton.setAttribute('aria-haspopup', 'menu');
        boton.setAttribute('aria-expanded', 'false');
        if (!boton.querySelector('.exp-chevron')) {
            boton.insertAdjacentHTML('beforeend', '<svg class="exp-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>');
        }
        boton.addEventListener('click', function (e) {
            e.preventDefault();
            if (actual && actual.boton === boton) { cerrar(false); return; }
            if (actual) cerrar(false);
            abrir(control, e.detail === 0);
        });
        boton.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowDown') return;
            e.preventDefault();
            if (!actual) abrir(control, true); else menu.querySelector('.exp-item').focus();
        });
    }

    window.ADM_EXPORTAR = { conectar: conectar, descargar: descargar, hoy: hoyIso };
})();
