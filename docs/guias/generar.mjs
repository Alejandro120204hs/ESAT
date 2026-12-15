#!/usr/bin/env node
/* Genera las guías de uso en PDF (una por rol) a partir de docs/guias/fuente/*.md.

   Uso:   node docs/guias/generar.mjs                 (todas)
          node docs/guias/generar.mjs docente admin   (solo esas)
   Salida: docs/guias/pdf/guia-<rol>.pdf

   No necesita paquetes: arma el HTML con la plantilla (plantilla/guia.css) y lo imprime con Edge o Chrome
   en modo sin ventana. Si el navegador está en otra ruta, pásala en la variable NAVEGADOR.

   Formato de las fuentes (lo único que entiende el convertidor):
     front matter con titulo, rol y subtitulo;
     "# "  = una tarea (página nueva y entrada del índice); "## " = subtítulo;
     "1. " = pasos (el número naranja); "- " = viñetas; "> " = recuadro (primera línea "**Ten en cuenta**");
     "[captura: id | pantalla | 2: qué se marca; 4: qué se marca]" = la captura de los pasos que siguen.
       Si existe capturas/<id>.png se pone la imagen; si no, un recuadro que dice qué captura falta.
     "**negrita**" y "*cursiva*" dentro del texto.

   El número de página del índice sale de imprimir cada tarea por separado y contar sus páginas
   (cada tarea empieza en página nueva, así que la paginación es la misma que en el documento entero). */

import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const RAIZ = dirname(fileURLToPath(import.meta.url));
const PROYECTO = join(RAIZ, '..', '..');
const FUENTES = join(RAIZ, 'fuente');
const CAPTURAS = join(RAIZ, 'capturas');
const SALIDA = join(RAIZ, 'pdf');
const TEMPORAL = join(tmpdir(), 'esat-guias');
const CSS = pathToFileURL(join(RAIZ, 'plantilla', 'guia.css')).href;
const LOGO = pathToFileURL(join(PROYECTO, 'public', 'assets', 'img', 'logo-negativo.png')).href;
const FUENTES_WEB = 'https://fonts.googleapis.com/css2?family=Archivo:wght@700;800&family=Public+Sans:ital,wght@0,400;0,600;0,700;1,400&display=block';

// Datos legales reales (CLAUDE.md y Admin › Configuración por defecto)
const INSTITUCION = 'Escuela Nacional de Educación ESAT · NIT 900820764-1 · Licencia de funcionamiento 5850';
const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

/* ── Navegador ─────────────────────────────────────────────────────────── */
function navegador() {
    const opciones = [
        process.env.NAVEGADOR,
        'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
        'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
        'C:/Program Files/Google/Chrome/Application/chrome.exe',
        'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
        '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/microsoft-edge',
    ].filter(Boolean);
    const ruta = opciones.find((p) => existsSync(p));
    if (!ruta) throw new Error('No encontré Edge ni Chrome. Indica la ruta en la variable NAVEGADOR.');
    return ruta;
}
const NAVEGADOR = navegador();

// Cada navegador abierto a la vez necesita su propio perfil: si dos comparten uno, el segundo le pasa el trabajo al
// primero y se cierra sin imprimir. Los perfiles llevan el número del proceso para no chocar con otra ejecución.
const PERFILES = Array.from({ length: 4 }, (_, i) => join(TEMPORAL, 'perfil-' + process.pid + '-' + i));
const libres = [...PERFILES];
const esperando = [];
async function imprimir(html, pdf) {
    const perfil = libres.shift() ?? await new Promise((tomar) => esperando.push(tomar));
    try {
        // A veces Edge sin ventana se queda abierto sin imprimir: imprimirCon lo cierra al minuto y se intenta otra vez.
        return await imprimirCon(perfil, html, pdf).catch(() => imprimirCon(perfil, html, pdf));
    } finally {
        const siguiente = esperando.shift();
        siguiente ? siguiente(perfil) : libres.push(perfil);
    }
}
function imprimirCon(perfil, html, pdf) {
    return new Promise((resolver, fallar) => {
        rmSync(pdf, { force: true });
        const p = spawn(NAVEGADOR, [
            '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--disable-extensions',
            '--user-data-dir=' + perfil, '--no-pdf-header-footer', '--virtual-time-budget=15000',
            '--print-to-pdf=' + pdf, pathToFileURL(html).href,
        ], { stdio: 'ignore' });
        const reloj = setTimeout(() => process.platform === 'win32'
            ? spawn('taskkill', ['/pid', String(p.pid), '/t', '/f'], { stdio: 'ignore' })
            : p.kill('SIGKILL'), 60000);
        p.on('error', fallar);
        p.on('exit', () => {
            clearTimeout(reloj);
            existsSync(pdf) ? resolver(pdf) : fallar(new Error('El navegador no generó ' + basename(pdf)));
        });
    });
}
function paginas(pdf) {
    const texto = readFileSync(pdf).toString('latin1');
    const cuentas = [...texto.matchAll(/\/Count\s+(\d+)/g)].map((m) => +m[1]);
    if (!cuentas.length) throw new Error('No pude contar las páginas de ' + basename(pdf));
    return Math.max(...cuentas);
}
async function enParalelo(trabajos, cuantos = 4) {
    const resultados = new Array(trabajos.length);
    let siguiente = 0;
    await Promise.all(Array.from({ length: cuantos }, async () => {
        while (siguiente < trabajos.length) {
            const i = siguiente++;
            resultados[i] = await trabajos[i]();
        }
    }));
    return resultados;
}

/* ── Markdown reducido ─────────────────────────────────────────────────── */
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const enLinea = (s) => esc(s)
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/(^|[^*])\*([^*\s][^*]*?)\*(?!\*)/g, '$1<em>$2</em>');

function leer(ruta) {
    const texto = readFileSync(ruta, 'utf8').replace(/\r\n/g, '\n');
    const fm = texto.match(/^---\n([\s\S]*?)\n---\n/);
    if (!fm) throw new Error(basename(ruta) + ': falta el encabezado con titulo, rol y subtitulo.');
    const meta = Object.fromEntries(fm[1].split('\n').filter((l) => l.includes(':'))
        .map((l) => [l.slice(0, l.indexOf(':')).trim(), l.slice(l.indexOf(':') + 1).trim()]));
    for (const k of ['titulo', 'rol', 'subtitulo']) if (!meta[k]) throw new Error(basename(ruta) + ': falta "' + k + '" en el encabezado.');
    return { meta, tareas: tareas(bloques(texto.slice(fm[0].length).split('\n'), basename(ruta))) };
}

function bloques(lineas, archivo) {
    const out = [];
    let i = 0;
    const esInicio = (l) => /^(#{1,2}\s|\d+\.\s|[-*]\s|>|\[captura:)/.test(l);
    while (i < lineas.length) {
        const l = lineas[i];
        if (!l.trim()) { i++; continue; }
        let m;
        if ((m = l.match(/^(#{1,2})\s+(.*)$/))) { out.push({ tipo: m[1].length === 1 ? 'h1' : 'h2', texto: m[2].trim() }); i++; continue; }
        if ((m = l.match(/^\[captura:\s*(.*)\]\s*$/))) {
            const [id, pantalla, marcas = ''] = m[1].split('|').map((s) => s.trim());
            if (!id || !pantalla) throw new Error(archivo + ': captura sin id o sin pantalla: ' + l);
            out.push({
                tipo: 'captura', id, pantalla,
                marcas: marcas.split(';').map((s) => s.trim()).filter(Boolean).map((s) => {
                    const mm = s.match(/^(\d+)\s*:\s*(.+)$/);
                    if (!mm) throw new Error(archivo + ': marca sin número de paso en ' + id + ': ' + s);
                    return { paso: +mm[1], texto: mm[2] };
                }),
            });
            i++; continue;
        }
        if (/^>/.test(l)) {
            const dentro = [];
            while (i < lineas.length && /^>/.test(lineas[i])) dentro.push(lineas[i++].replace(/^>\s?/, ''));
            let titulo = null;
            if (/^\*\*(.+)\*\*\s*$/.test(dentro[0] || '')) titulo = dentro.shift().replace(/^\*\*|\*\*\s*$/g, '');
            out.push({ tipo: 'nota', titulo, hijos: bloques(dentro, archivo) });
            continue;
        }
        if (/^\d+\.\s/.test(l) || /^[-*]\s/.test(l)) {
            const numerada = /^\d+\.\s/.test(l);
            const patron = numerada ? /^(\d+)\.\s+(.*)$/ : /^[-*]\s+(.*)$/;
            const items = [];
            while (i < lineas.length) {
                const x = lineas[i];
                const mm = x.match(patron);
                if (mm) { items.push({ n: numerada ? +mm[1] : null, texto: numerada ? mm[2] : mm[1] }); i++; continue; }
                if (/^\s{2,}\S/.test(x) && items.length) { items[items.length - 1].texto += ' ' + x.trim(); i++; continue; }
                break;
            }
            out.push({ tipo: numerada ? 'ol' : 'ul', items });
            continue;
        }
        const parrafo = [];
        while (i < lineas.length && lineas[i].trim() && !esInicio(lineas[i])) parrafo.push(lineas[i++].trim());
        out.push({ tipo: 'p', texto: parrafo.join(' ') });
    }
    return out;
}

function tareas(bs) {
    const lista = [];
    for (const b of bs) {
        if (b.tipo === 'h1') { lista.push({ titulo: b.texto, bloques: [] }); continue; }
        if (!lista.length) throw new Error('Hay texto antes de la primera tarea (#).');
        lista[lista.length - 1].bloques.push(b);
    }
    return lista;
}

/* ── HTML ──────────────────────────────────────────────────────────────── */
/* Tamaño de cada captura en la hoja: todas a la misma escala (las capturas salen al doble de resolución, así que
   960 px de pantalla = el ancho útil de la hoja carta), sin pasar ese ancho ni ALTO_MAX_MM de alto. Así una ventana
   angosta no se agranda y su texto queda del mismo tamaño que el de una pantalla completa.
   ALTO_MAX_MM deja sitio arriba para el título y la entrada de la tarea, y abajo para el primer paso.
   `escalaCapturas` la cambia generar() solo mientras arma una tarea a la que achicar sus capturas le ahorra una página. */
const ANCHO_UTIL_MM = 175.9, PANTALLA_ANCHO_UTIL = 960, ALTO_MAX_MM = 165;
let escalaCapturas = 1;
function tamanoCaptura(png) {
    const cabecera = readFileSync(png).subarray(16, 24);
    const ancho = cabecera.readUInt32BE(0) / 2, alto = cabecera.readUInt32BE(4) / 2;
    let mm = Math.min(ANCHO_UTIL_MM, ancho * ANCHO_UTIL_MM / PANTALLA_ANCHO_UTIL);
    if (mm * alto / ancho > ALTO_MAX_MM) mm = ALTO_MAX_MM * ancho / alto;
    return (mm * escalaCapturas).toFixed(1) + 'mm';
}

function captura(b) {
    const png = join(CAPTURAS, b.id + '.png');
    if (existsSync(png)) {
        return '<figure class="captura"><img src="' + pathToFileURL(png).href + '" alt="' + esc(b.pantalla) + '" style="width:' + tamanoCaptura(png) + '">' +
            '<figcaption>' + enLinea(b.pantalla) + '</figcaption></figure>';
    }
    return '<figure class="captura captura-pendiente"><div class="captura-caja">' +
        '<p class="captura-aviso">Aquí va la captura de pantalla</p>' +
        '<p class="captura-pantalla">' + enLinea(b.pantalla) + '</p>' +
        (b.marcas.length ? '<ul class="captura-marcas">' + b.marcas.map((m) =>
            '<li><span class="paso">' + m.paso + '</span><span>' + enLinea(m.texto) + '</span></li>').join('') + '</ul>' : '') +
        '</div></figure>';
}

function cuerpo(bs) {
    let html = '', primero = true;
    for (const b of bs) {
        if (b.tipo === 'p') html += primero ? '<p class="entrada">' + enLinea(b.texto) + '</p>' : '<p>' + enLinea(b.texto) + '</p>';
        else if (b.tipo === 'h2') html += '<h2>' + enLinea(b.texto) + '</h2>';
        else if (b.tipo === 'ol') html += '<ol class="pasos">' + b.items.map((it) =>
            '<li><span class="paso">' + it.n + '</span><div>' + enLinea(it.texto) + '</div></li>').join('') + '</ol>';
        else if (b.tipo === 'ul') html += '<ul class="vinetas">' + b.items.map((it) => '<li>' + enLinea(it.texto) + '</li>').join('') + '</ul>';
        else if (b.tipo === 'nota') html += '<aside class="nota">' + (b.titulo ? '<p class="nota-titulo">' + enLinea(b.titulo) + '</p>' : '') +
            cuerpo(b.hijos).replace('<p class="entrada">', '<p>') + '</aside>';
        else if (b.tipo === 'captura') html += captura(b);
        primero = false;
    }
    return html;
}

const numeroDe = (tareas, i) => (tareas[0] && /^antes de empezar$/i.test(tareas[0].titulo) ? i : i + 1);

function tareaHtml(guia, i, escala = 1) {
    escalaCapturas = escala;
    try { return tareaHtmlCon(guia, i); } finally { escalaCapturas = 1; }
}
function tareaHtmlCon(guia, i) {
    const t = guia.tareas[i], n = numeroDe(guia.tareas, i);
    return '<section class="tarea" id="t' + i + '"><h1>' + (n ? '<span class="tarea-n">' + n + '</span>' : '') + enLinea(t.titulo) + '</h1>' +
        cuerpo(t.bloques) + '</section>';
}

function portadaHtml(guia, fecha) {
    return '<section class="portada"><div class="portada-banda">' +
        '<img class="portada-logo" src="' + LOGO + '" alt="ESAT">' +
        '<h1 class="portada-titulo">' + esc(guia.meta.titulo) + '</h1>' +
        '<p class="portada-sub">' + enLinea(guia.meta.subtitulo) + '</p></div>' +
        '<div class="portada-cuerpo"><h2 class="portada-uso-titulo">Cómo usar esta guía</h2><ul class="portada-uso">' +
        '<li><span class="paso">1</span><span>Busca en el <strong>Contenido</strong> lo que vas a hacer. Cada tarea empieza en una página nueva.</span></li>' +
        '<li><span class="paso">2</span><span>Sigue los pasos en orden. El número naranja de cada paso es el mismo que está sobre la captura de pantalla: así ves dónde está cada botón.</span></li>' +
        '<li><span class="paso">3</span><span>Lee el recuadro <strong>Ten en cuenta</strong> antes de terminar: ahí está lo que impide que algo se guarde o lo que ya no se puede cambiar después.</span></li>' +
        '</ul><div class="portada-pie"><p>' + esc(INSTITUCION) + '</p><p>Plataforma ESAT · Versión de ' + fecha + '</p></div></div></section>';
}

function indiceHtml(guia, paginasDe) {
    return '<section class="indice"><h2 class="indice-titulo">Contenido</h2><ol class="indice-lista">' +
        guia.tareas.map((t, i) => {
            const n = numeroDe(guia.tareas, i);
            return '<li><a href="#t' + i + '"><span class="indice-n">' + (n || '') + '</span><span class="indice-t">' + enLinea(t.titulo) +
                '</span><span class="indice-p">' + (paginasDe ? paginasDe[i] : '00') + '</span></a></li>';
        }).join('') + '</ol></section>';
}

function documento(guia, partes) {
    const pie = esc(guia.meta.titulo + ' · ESAT').replace(/"/g, '\\"');
    return '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>' + esc(guia.meta.titulo) + '</title>' +
        '<link rel="stylesheet" href="' + FUENTES_WEB + '"><link rel="stylesheet" href="' + CSS + '">' +
        '<style>@page { @bottom-left { content: "' + pie + '"; } }</style></head><body>' + partes.join('') + '</body></html>';
}

/* ── Una guía ──────────────────────────────────────────────────────────── */
async function generar(ruta) {
    const guia = leer(ruta);
    const clave = basename(ruta, '.md');
    const hoy = new Date();
    const fecha = MESES[hoy.getMonth()] + ' de ' + hoy.getFullYear();
    const dir = join(TEMPORAL, clave);
    mkdirSync(dir, { recursive: true });

    // 1. Cuántas páginas ocupa cada parte (el índice con números de relleno del mismo ancho). Cada tarea empieza en una
    //    página nueva: si se pasa de página por poco (un «Ten en cuenta» solo, el último paso), sus capturas se achican
    //    hasta ESCALAS.at(-1), pero solo si así ocupa una página menos.
    const medir = async (nombre, parte) => {
        const html = join(dir, nombre + '.html'), pdf = join(dir, nombre + '.pdf');
        writeFileSync(html, documento(guia, [parte]));
        await imprimir(html, pdf);
        return paginas(pdf);
    };
    const ESCALAS = [1, 0.88, 0.78];
    const [indice, ...tareas] = await enParalelo([
        () => medir('indice', indiceHtml(guia, null)).then((n) => ({ n })),
        ...guia.tareas.map((t, i) => async () => {
            const primera = { e: 1, n: await medir('t' + i, tareaHtml(guia, i)) };
            if (primera.n === 1 || !t.bloques.some((b) => b.tipo === 'captura')) return primera;
            for (const e of ESCALAS.slice(1)) {
                const n = await medir('t' + i + '-' + Math.round(e * 100), tareaHtml(guia, i, e));
                if (n < primera.n) return { e, n };
            }
            return primera;
        }),
    ]);
    let pagina = 1 + indice.n + 1;       // portada + índice
    const inicio = tareas.map((t) => { const p = pagina; pagina += t.n; return p; });
    const achicadas = tareas.filter((t) => t.e < 1).length;

    // 2. El documento entero, con los números del índice
    const html = join(dir, 'guia.html');
    writeFileSync(html, documento(guia, [portadaHtml(guia, fecha), indiceHtml(guia, inicio), ...guia.tareas.map((_, i) => tareaHtml(guia, i, tareas[i].e))]));
    mkdirSync(SALIDA, { recursive: true });
    const salida = join(SALIDA, 'guia-' + clave + '.pdf');
    await imprimir(html, salida);
    const total = paginas(salida);
    if (total !== pagina - 1) console.warn('  Aviso: ' + clave + ' tiene ' + total + ' páginas y el índice contó ' + (pagina - 1) + '. Revisa el índice.');
    const faltan = guia.tareas.flatMap((t) => t.bloques).filter((b) => b.tipo === 'captura' && !existsSync(join(CAPTURAS, b.id + '.png'))).length;
    console.log('  ' + basename(salida) + ': ' + total + ' páginas, ' + guia.tareas.length + ' tareas' +
        (achicadas ? ' (' + achicadas + ' con las capturas un poco más pequeñas para ahorrar una página)' : '') + (faltan ? ', ' + faltan + ' capturas pendientes' : ''));
}

const pedidas = process.argv.slice(2);
const rutas = pedidas.length
    ? pedidas.map((p) => (existsSync(p) ? p : join(FUENTES, p.replace(/\.md$/, '') + '.md')))
    : readdirSync(FUENTES).filter((f) => f.endsWith('.md')).map((f) => join(FUENTES, f));
mkdirSync(TEMPORAL, { recursive: true });
console.log('Navegador: ' + NAVEGADOR);
for (const r of rutas) {
    if (!existsSync(r)) { console.error('No existe ' + r); process.exitCode = 1; continue; }
    try { await generar(r); } catch (e) { console.error('  ' + basename(r) + ': ' + e.message); process.exitCode = 1; }
}
for (const p of PERFILES) {
    try { rmSync(p, { recursive: true, force: true }); } catch { /* el navegador todavía lo tiene abierto: queda en temporales */ }
}
