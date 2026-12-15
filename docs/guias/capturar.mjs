// Toma las capturas de pantalla de las guías, con los números de los pasos encima.
//
// Uso:
//   node docs/guias/capturar.mjs [guía…] [--solo id,id]     toma las capturas (sin argumentos, las de todas las guías)
//   node docs/guias/capturar.mjs --explorar <cuenta> <ruta> [clic…]  lista botones, enlaces y campos de una pantalla
//            (después de los clics: un selector CSS o el nombre de un botón o enlace; cuenta «-» = sin sesión)
//
// Necesita la aplicación corriendo sobre una COPIA de la base (nunca sobre `esat`), en GUIAS_URL
// (por defecto http://127.0.0.1:8766), y las cuentas en capturas/cuentas.local.json: { "docente": { "correo", "clave" }, … }.
// Cómo preparar la copia: README.md, sección «Capturas».
//
// Cada guía tiene su lista en capturas/<guía>.mjs: [{ id, cuenta, ruta, antes, marcas, recorte }]
//   cuenta   clave de cuentas.local.json, o null para una página sin sesión;
//   ruta     dirección dentro de la aplicación;
//   antes    async ({ page, archivo }) => …  los clics y lo que se escribe antes de la foto (archivo(nombre) da un PDF de
//            prueba para elegir en un campo de archivo: la captura nunca envía el formulario);
//   marcas   [[número, (page) => locator, lugar?], …]  el número del paso junto a cada elemento ('arriba', 'esquina',
//            'izquierda' o 'derecha');
//   recorte  (page) => locator o [locator…]: la foto se recorta a eso (y a las marcas); sin recorte, la pantalla entera;
//   margen   px alrededor del recorte (por defecto 12; 0 para un cajón pegado al borde de la ventana);
//   alto     alto de la ventana para esa captura (por defecto 800; el ancho siempre es 1280).
// La imagen queda en capturas/<id>.png, a 2× para que se lea bien impresa.

import { existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const RAIZ = dirname(fileURLToPath(import.meta.url));
const CAPTURAS = join(RAIZ, 'capturas');
const BASE = (process.env.GUIAS_URL ?? 'http://127.0.0.1:8766').replace(/\/$/, '');
export const ANCHO = 1280, ALTO = 800, ESCALA = 2;
const NARANJA = '#B85A1E';

async function cargarPlaywright() {
    for (const nombre of ['playwright-core', 'playwright']) {
        try { return (await import(nombre)).chromium; } catch { /* sigue buscando */ }
    }
    // La copia que deja `npx @playwright/mcp` en la caché de npm.
    const npx = join(process.env.LOCALAPPDATA ?? '', 'npm-cache', '_npx');
    if (existsSync(npx)) {
        for (const d of readdirSync(npx)) {
            const p = join(npx, d, 'node_modules', 'playwright-core', 'index.mjs');
            if (existsSync(p)) return (await import(pathToFileURL(p).href)).chromium;
        }
    }
    throw new Error('No encontré Playwright. Instálalo fuera del proyecto o con «npm i -D playwright-core».');
}

function navegador() {
    const opciones = [process.env.NAVEGADOR,
        'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
        'C:/Program Files/Google/Chrome/Application/chrome.exe'];
    return opciones.find((r) => r && existsSync(r));
}

const cuentas = existsSync(join(CAPTURAS, 'cuentas.local.json'))
    ? JSON.parse(readFileSync(join(CAPTURAS, 'cuentas.local.json'), 'utf8')) : {};

/** Un PDF mínimo en la carpeta temporal, para elegirlo en un campo de archivo (la captura nunca lo envía). */
function archivo(nombre) {
    const dir = join(tmpdir(), 'esat-guias-archivos');
    mkdirSync(dir, { recursive: true });
    const ruta = join(dir, nombre);
    if (!existsSync(ruta)) writeFileSync(ruta, '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n');
    return ruta;
}

/* ── Sesiones: un contexto por cuenta, con su sesión abierta ───────────────────────────────────────────────────── */
const contextos = new Map();
async function contexto(browser, cuenta) {
    const clave = cuenta ?? '(sin sesión)';
    if (contextos.has(clave)) return contextos.get(clave);
    const ctx = await browser.newContext({
        viewport: { width: ANCHO, height: ALTO }, deviceScaleFactor: ESCALA, locale: 'es-CO',
        timezoneId: 'America/Bogota', reducedMotion: 'reduce', acceptDownloads: false,
    });
    if (cuenta) {
        const c = cuentas[cuenta];
        if (!c) throw new Error('Falta la cuenta «' + cuenta + '» en capturas/cuentas.local.json');
        const page = await ctx.newPage();
        await page.goto(BASE + '/login');
        await page.getByLabel('Correo electrónico').fill(c.correo);
        await page.getByLabel('Contraseña', { exact: true }).fill(c.clave);
        await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30000 }),
            page.getByRole('button', { name: 'Iniciar sesión' }).click()]);
        await page.close();
    }
    contextos.set(clave, ctx);
    return ctx;
}

/* ── Marcas: un recuadro naranja y el número del paso ──────────────────────────────────────────────────────────── */
async function marcar(page, marcas) {
    const cajas = [];
    // Primero se traen a la vista (en orden) y después se miden todas: medir mientras se desplaza las descuadra.
    for (const [, buscar] of marcas) await buscar(page).first().scrollIntoViewIfNeeded().catch(() => {});
    await page.waitForTimeout(150);
    for (const [n, buscar, lugar = 'arriba'] of marcas) {
        const caja = await buscar(page).first().boundingBox();
        if (!caja) throw new Error('No encontré el elemento de la marca ' + n);
        // `lugar`: 'arriba' (sobre la esquina de arriba a la derecha, por defecto: no tapa la etiqueta de un campo),
        // 'esquina' (arriba a la izquierda), 'izquierda' o 'derecha' (a media altura).
        const insignia = lugar === 'derecha' ? { x: Math.min(ANCHO - 28, caja.x + caja.width + 10), y: caja.y + caja.height / 2 - 13 }
            : lugar === 'izquierda' && caja.x >= 38 ? { x: caja.x - 36, y: caja.y + caja.height / 2 - 13 }
                : lugar === 'esquina' ? { x: Math.max(2, caja.x - 14), y: Math.max(2, caja.y - 14) }
                    : { x: Math.min(ANCHO - 28, caja.x + caja.width - 14), y: Math.max(2, caja.y - 14) };
        cajas.push({ n, ...caja, insignia });
    }
    await page.evaluate(({ cajas, color }) => {
        document.getElementById('guia-marcas')?.remove();
        const capa = document.createElement('div');
        capa.id = 'guia-marcas';
        capa.style.cssText = 'position:fixed;inset:0;pointer-events:none;z-index:2147483647';
        for (const c of cajas) {
            const r = document.createElement('div');
            r.style.cssText = `position:fixed;left:${c.x - 4}px;top:${c.y - 4}px;width:${c.width + 8}px;height:${c.height + 8}px;` +
                `border:2.5px solid ${color};border-radius:7px;box-sizing:border-box`;
            const b = document.createElement('div');
            const x = c.insignia.x, y = c.insignia.y;
            b.textContent = c.n;
            b.style.cssText = `position:fixed;left:${x}px;top:${y}px;width:26px;height:26px;border-radius:50%;background:${color};` +
                'color:#fff;font:700 14px/26px Arial,sans-serif;text-align:center;box-shadow:0 0 0 2px #fff';
            capa.append(r, b);
        }
        document.body.append(capa);
    }, { cajas, color: NARANJA });
    return cajas;
}

function unir(a, b) {
    const x = Math.min(a.x, b.x), y = Math.min(a.y, b.y);
    return { x, y, width: Math.max(a.x + a.width, b.x + b.width) - x, height: Math.max(a.y + a.height, b.y + b.height) - y };
}

async function tomar(browser, guia, cap) {
    const ctx = await contexto(browser, cap.cuenta);
    const page = await ctx.newPage();
    page.setDefaultTimeout(8000);
    const alto = cap.alto ?? ALTO;
    try {
        await page.setViewportSize({ width: ANCHO, height: alto });
        await page.goto(BASE + cap.ruta, { waitUntil: 'networkidle', timeout: 30000 });
        await page.evaluate(() => document.fonts.ready);
        if (cap.antes) await cap.antes({ page, archivo });
        await page.waitForTimeout(300);
        const cajas = await marcar(page, cap.marcas ?? []);
        let clip = { x: 0, y: 0, width: ANCHO, height: alto };
        if (cap.recorte) {
            // El recorte puede ser un elemento o varios (se toma el rectángulo que los contiene)
            // Solo cuenta lo que se ve en la ventana: un cajón cerrado queda fuera de ella y no debe agrandar la foto.
            let r = null;
            for (const loc of [cap.recorte(page)].flat()) {
                const c = await loc.first().boundingBox();
                if (!c) throw new Error('No encontré el recorte');
                const x = Math.max(0, c.x), y = Math.max(0, c.y);
                const v = { x, y, width: Math.min(ANCHO, c.x + c.width) - x, height: Math.min(alto, c.y + c.height) - y };
                if (v.width > 0 && v.height > 0) r = r ? unir(r, v) : v;
            }
            if (!r) throw new Error('El recorte no se ve en la ventana');
            clip = cajas.reduce((a, c) => unir(unir(a, { x: c.x - 6, y: c.y - 6, width: c.width + 12, height: c.height + 12 }),
                { x: c.insignia.x - 4, y: c.insignia.y - 4, width: 34, height: 34 }), r);
            const m = cap.margen ?? 12;
            const x = Math.max(0, clip.x - m), y = Math.max(0, clip.y - m);
            clip = { x, y, width: Math.min(ANCHO, clip.x + clip.width + m) - x, height: Math.min(alto, clip.y + clip.height + m) - y };
        }
        await page.screenshot({ path: join(CAPTURAS, cap.id + '.png'), clip, animations: 'disabled', caret: 'hide' });
        console.log('  ' + cap.id + '  ' + Math.round(clip.width) + '×' + Math.round(clip.height));
    } catch (e) {
        console.error('  ' + cap.id + ': ' + e.message.split('\n')[0]);
        await page.screenshot({ path: join(CAPTURAS, '_error-' + cap.id + '.png') }).catch(() => {});
        process.exitCode = 1;
    } finally {
        await page.close();
    }
}

/* ── Explorar: qué hay en una pantalla, para escribir las marcas ───────────────────────────────────────────────── */
async function explorar(browser, cuenta, ruta, clics) {
    const ctx = await contexto(browser, cuenta === '-' ? null : cuenta);
    const page = await ctx.newPage();
    page.setDefaultTimeout(8000);
    await page.goto(BASE + ruta, { waitUntil: 'networkidle' });
    // Cada clic: un selector CSS (#id, .clase, [atributo] o «css=…»), «texto=…» o el nombre de un botón o enlace.
    for (const c of clics) {
        const loc = /^[#.[]/.test(c) ? page.locator(c) : c.startsWith('css=') ? page.locator(c.slice(4))
            : c.startsWith('texto=') ? page.getByText(c.slice(6))
                : page.getByRole('button', { name: c }).or(page.getByRole('link', { name: c }));
        await loc.first().click();
        await page.waitForTimeout(400);
    }
    const items = await page.evaluate(() => {
        const visible = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden'; };
        const texto = (el) => (el.getAttribute('aria-label') || el.innerText || el.value || el.placeholder || '').trim().replace(/\s+/g, ' ').slice(0, 70);
        return [...document.querySelectorAll('h1,h2,h3,button,a,[role=tab],[role=option],label,input,select,textarea')].filter(visible)
            .map((el) => el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + '  ' + texto(el)).filter((s) => s.trim());
    });
    console.log(items.join('\n'));
    await page.close();
}

/* ── Principal ─────────────────────────────────────────────────────────────────────────────────────────────────── */
const args = process.argv.slice(2);
const chromium = await cargarPlaywright();
const browser = await chromium.launch({ executablePath: navegador(), headless: true });
try {
    if (args[0] === '--explorar') {
        await explorar(browser, args[1], args[2] ?? '/', args.slice(3));
    } else {
        const i = args.indexOf('--solo');
        const solo = i >= 0 ? args.splice(i, 2)[1].split(',') : null;
        const guias = args.length ? args : readdirSync(CAPTURAS).filter((f) => f.endsWith('.mjs')).map((f) => f.slice(0, -4));
        for (const g of guias) {
            const lista = (await import(pathToFileURL(join(CAPTURAS, g + '.mjs')).href)).default;
            console.log(g + ':');
            for (const cap of lista) if (!solo || solo.includes(cap.id)) await tomar(browser, g, cap);
        }
    }
} finally {
    await browser.close();
}
