// Capturas de la Guía del Admin (fuente/admin.md). Formato: ../capturar.mjs.
// Cuenta: el Admin de ESAT de la copia. Lo que se llena en los formularios es de ejemplo y no se guarda: solo
// «Entrar a la sede» envía algo (abre la sede en la sesión). Carreras usadas: Asesor de Negocios Institucional PYME
// (En aprobación, sin malla), Servicios Hoteleros y Turísticos (En aprobación y completa) y Electricista (activa).
const boton = (nombre, exacto = false) => (p) => p.getByRole('button', { name: nombre, exact: exacto });
const css = (selector) => (p) => p.locator(selector);
const contenido = css('main.app-content');
const cajon = (clase) => ({ recorte: css(clase), margen: 0 });
const dialogo = (clase) => ({ recorte: css(clase), margen: 0 });
/** El bloque más cercano que contiene a `id` y a `otro` (un título y su lista, por ejemplo). */
const bloque = (id, otro) => (p) => p.locator('#' + id).locator(`xpath=ancestor::*[.//*[@id='${otro}']][1]`);

/** Abre una lista propia (combobox) por el texto de su botón y elige la opción que contiene `opcion`. */
async function elegir(page, boton, opcion) {
    await page.locator('button:visible').filter({ hasText: boton }).first().click();
    await page.locator('li:visible').filter({ hasText: opcion }).first().click();
}

/** Abre la ficha de una carrera del catálogo (pestaña Carreras). */
async function fichaCarrera(page, nombre) {
    await page.getByRole('tab', { name: 'Carreras' }).click();
    await page.locator('tr:visible', { hasText: nombre }).first().click();
    await page.locator('#prg-dw-nombre').waitFor();
}

export default [
    {
        id: 'gen-inicio', cuenta: 'admin', ruta: '/general', alto: 1600,
        marcas: [[1, css('#gen-filtro')], [2, bloque('gen-al-titulo', 'gen-alerts')]],
        recorte: (p) => [p.locator('main.app-content h1'), bloque('gen-al-titulo', 'gen-alerts')(p)],
    },
    {
        id: 'gen-sede-nueva', cuenta: 'admin', ruta: '/general/sedes', alto: 800,
        antes: async ({ page }) => {
            await page.locator('#sed-nueva').click();
            await page.locator('#sed-f-nombre').fill('Villeta');
            await elegir(page, 'Selecciona un departamento', 'Cundinamarca');
            await elegir(page, 'Selecciona una ciudad', 'Villeta');
            await page.locator('#sed-f-direccion').fill('Calle 5 # 4-20, barrio Centro');
        },
        marcas: [[2, css('#sed-f-nombre')], [3, css('#sed-cb-depto')], [4, css('#sed-cb-ciudad')], [6, css('#sed-guardar')]],
        ...dialogo('#sed-form'),
    },
    {
        id: 'gen-administrativo-nuevo', cuenta: 'admin', ruta: '/general/secretarias', alto: 800,
        antes: async ({ page }) => {
            await page.locator('#sec-nueva').click();
            await page.locator('#sec-f-nombres').fill('Andrea');
            await page.locator('#sec-f-apellidos').fill('Ramírez Soto');
            await page.locator('#sec-f-genero').selectOption({ label: 'Femenino' });
            await page.locator('#sec-f-nacimiento').fill('1990-05-14');
            await page.locator('#sec-siguiente').click();
            await page.locator('#sec-f-tipo').selectOption('CC');
            await page.locator('#sec-f-documento').fill('1070456789');
            await page.locator('#sec-f-expedicion').fill('2008-06-20');
            await page.locator('#sec-f-depto-exp').selectOption({ label: 'Cundinamarca' });
            await page.locator('#sec-f-ciudad-exp').selectOption({ label: 'Guaduas' });
            await page.locator('#sec-f-telefono').fill('3104567890');
            await page.locator('#sec-f-correo').fill('andrea.ramirez@esat.test');
            await page.locator('#sec-siguiente').click();
            await elegir(page, 'Selecciona una sede', 'Guaduas');
        },
        marcas: [[4, css('#sec-cb-form-sede')], [5, css('#sec-siguiente')]],
        ...dialogo('#sec-form'),
    },
    {
        id: 'gen-administrativos-estado', cuenta: 'admin', ruta: '/general/secretarias',
        marcas: [[1, (p) => p.locator('.sec-switch:visible').first(), 'izquierda']],
        recorte: (p) => [p.locator('main.app-content h1'), p.locator('.sec-switch:visible').first().locator('xpath=ancestor::table[1]')],
    },
    {
        id: 'gen-carrera-malla', cuenta: 'admin', ruta: '/general/programas', alto: 900,
        antes: async ({ page }) => {
            await fichaCarrera(page, 'Asesor de Negocios');
            await page.locator('#prg-dw-editar').click();
            const llenar = async (id, valor) => { const c = page.locator(id); if (!(await c.inputValue())) await c.fill(valor); };
            await llenar('#prg-f-resolucion', 'En trámite');
            for (const j of ['Mañana', 'Tarde']) await page.locator('#prg-f-jornadas label', { hasText: j }).locator('input').check();
            await llenar('#prg-f-cupo', '25');
            await page.locator('#prg-siguiente').click();
            await llenar('#prg-f-meses', '16');
            await llenar('#prg-f-precio', '4800000');
            await llenar('#prg-f-matricula', '290000');
            await page.locator('#prg-siguiente').click();
            if (!(await page.locator('.prg-mod-nombre').count())) await page.locator('#prg-mod-agregar').click();
            await page.locator('.prg-mod-nombre').nth(0).fill('Fundamentos de administración');
            await page.locator('.prg-mod-horas').nth(0).fill('120');
            await page.locator('#prg-mod-agregar').click();
            await page.locator('.prg-mod-nombre').nth(1).fill('Contabilidad para pymes');
            await page.locator('.prg-mod-horas').nth(1).fill('160');
            await page.locator('.prg-mod-horas').nth(1).blur();
        },
        marcas: [[4, (p) => p.locator('#prg-malla-edit li').first()], [5, css('#prg-mod-agregar')]],
        ...dialogo('#prg-form'),
    },
    {
        id: 'gen-carrera-activar', cuenta: 'admin', ruta: '/general/programas', alto: 680,
        antes: async ({ page }) => { await fichaCarrera(page, 'Servicios Hoteleros'); },
        marcas: [[2, css('#prg-dw-estado')]],
        ...cajon('.prg-drawer-panel'),
    },
    {
        id: 'gen-carrera-sedes', cuenta: 'admin', ruta: '/general/programas', alto: 600,
        antes: async ({ page }) => {
            await fichaCarrera(page, 'Electricista');
            await page.locator('#prg-drawer [role=tab]', { hasText: 'Sedes' }).click();
        },
        marcas: [[3, (p) => p.locator('#prg-drawer [role=tab]', { hasText: 'Sedes' })],
            [4, (p) => p.locator('#prg-dw-sedes li', { hasText: 'Guaduas' }).locator('.prg-switch')]],
        ...cajon('.prg-drawer-panel'),
    },
    {
        id: 'gen-entrar-sede', cuenta: 'admin', ruta: '/general', alto: 800,
        antes: async ({ page }) => {
            await page.locator('#gen-comp-body tr', { hasText: 'Marquetalia' }).getByRole('button', { name: 'Entrar' }).click();
            await page.locator('#gen-entrar-ok').waitFor();
        },
        marcas: [[2, css('#gen-entrar-ok')]],
        ...dialogo('#gen-entrar-modal [role=dialog], #gen-entrar-modal > div'),
    },
    {
        id: 'gen-franja-sede', cuenta: 'admin', ruta: '/general', alto: 700,
        antes: async ({ page }) => {
            await page.locator('#gen-comp-body tr', { hasText: 'Marquetalia' }).getByRole('button', { name: 'Entrar' }).click();
            await page.locator('#gen-entrar-ok').click();
            await page.waitForURL(/\/admin/);
            await page.waitForLoadState('networkidle');
        },
        marcas: [[1, css('.app-franja-sede-btn')]],
        recorte: (p) => [p.locator('.app-franja-sede'), p.locator('.dash-welcome-strip')],
    },
    {
        id: 'gen-estudiante-nuevo', cuenta: 'admin', ruta: '/general/estudiantes', alto: 900,
        antes: async ({ page }) => {
            await page.locator('#est-nuevo').click();
            await page.locator('#est-f-sede').selectOption({ label: 'Guaduas' }).catch(async () => {
                const v = await page.locator('#est-f-sede option', { hasText: 'Guaduas' }).first().getAttribute('value');
                await page.locator('#est-f-sede').selectOption(v);
            });
            await page.locator('#est-f-nombres').fill('Laura Valentina');
            await page.locator('#est-f-apellidos').fill('Gómez Prieto');
            await page.locator('#est-f-tipo').selectOption('CC');
            await page.locator('#est-f-documento').fill('1070998877');
            await page.locator('#est-f-nacimiento').fill('2003-03-08');
            await page.locator('#est-f-expedicion').fill('2021-03-15');
            await page.locator('#est-f-depto-exp').selectOption({ label: 'Cundinamarca' });
            await page.locator('#est-f-ciudad-exp').selectOption({ label: 'Guaduas' });
            await page.locator('#est-f-genero').selectOption({ label: 'Femenino' });
            await page.locator('#est-f-depto-nac').selectOption({ label: 'Cundinamarca' });
            await page.locator('#est-f-ciudad-nac').selectOption({ label: 'Guaduas' });
            await page.locator('#est-siguiente').click();
            await page.locator('#est-f-telefono').fill('3127654321');
            await page.locator('#est-f-correo').fill('laura.gomez@correo.com');
            await page.locator('#est-f-direccion').fill('Carrera 4 # 6-21');
            await page.locator('#est-f-depto').selectOption({ label: 'Cundinamarca' });
            await page.locator('#est-f-ciudad').selectOption({ label: 'Guaduas' });
            await page.locator('#est-f-con-nombre').fill('Martha Lucía Prieto Ríos');
            await page.locator('#est-f-con-celular').fill('3157728841');
            await page.locator('#est-f-parentesco').selectOption({ label: 'Madre' });
        },
        marcas: [[3, css('#est-f-correo')], [4, (p) => p.locator('.est-paso[data-paso="2"] .est-fields').nth(1)], [5, css('#est-siguiente')]],
        ...dialogo('#est-form'),
    },
    {
        id: 'gen-academico', cuenta: 'admin', ruta: '/general/academico', alto: 900,
        antes: async ({ page }) => {
            await page.locator('button[data-ptab=asistencia]').click();
            await page.locator('#aca-cb-filtro button').first().click();
            await page.locator('li:visible', { hasText: 'Con clases sin registrar' }).click();
        },
        marcas: [[1, css('#aca-chips')], [2, (p) => p.locator('[role=tablist]').filter({ has: p.locator('[data-ptab=asistencia]') })],
            [3, css('#aca-cb-filtro')]],
        recorte: contenido,
    },
    {
        id: 'gen-finanzas', cuenta: 'admin', ruta: '/general/finanzas', alto: 1100,
        antes: async ({ page }) => { await elegir(page, 'Diciembre de 2026', 'Octubre de 2026'); },
        marcas: [[1, css('#fin-chips')], [2, css('#fin-cb-mes')],
            [3, (p) => p.locator('[role=tablist]').filter({ has: p.locator('[data-ptab=recaudo]') })]],
        recorte: contenido,
    },
    {
        id: 'gen-comunicado-nuevo', cuenta: 'admin', ruta: '/general/comunicados', alto: 1000,
        antes: async ({ page }) => {
            await page.locator('#com-nuevo').click();
            await page.locator('#com-f-alcance label', { hasText: 'Algunas sedes' }).click();
            for (const s of ['Guaduas', 'Marquetalia']) await page.locator('#com-f-sedes label', { hasText: s }).click();
            await page.locator('#com-f-destino label', { hasText: 'Estudiantes' }).click();
            await page.locator('#com-f-titulo').fill('Vacaciones de fin de año');
            await page.locator('#com-f-mensaje').fill('Las clases terminan el viernes 18 de diciembre y vuelven el lunes 12 de enero. Las sedes atienden en horario reducido.');
        },
        marcas: [[2, css('#com-f-alcance')], [3, css('#com-f-destino')], [5, css('#com-f-cuando')]],
        ...dialogo('#com-form'),
    },
    {
        id: 'gen-foro-reporte', cuenta: 'admin', ruta: '/general/foro', alto: 580,
        antes: async ({ page }) => {
            await page.locator('tr:visible', { hasText: 'Vendo almuerzos' }).first().click();
            await page.locator('#for-dw-titulo').waitFor();
        },
        marcas: [[3, (p) => p.getByRole('button', { name: /^Ocultar/ }).filter({ visible: true }).first()],
            [5, (p) => p.getByRole('button', { name: /Descartar reporte/ }).filter({ visible: true }).first()]],
        ...cajon('#for-drawer [role=dialog]'),
    },
    {
        id: 'gen-reportes', cuenta: 'admin', ruta: '/general/reportes', alto: 1000,
        antes: async ({ page }) => { await page.locator('#rep-lista button', { hasText: 'Estudiantes matriculados' }).click(); },
        marcas: [[1, boton('Mes', true)], [2, boton('Todas las sedes', true)], [3, css('#rep-lista')], [4, css('#rep-imprimir')]],
        recorte: contenido,
    },
    {
        id: 'gen-configuracion', cuenta: 'admin', ruta: '/general/configuracion', alto: 1150,
        antes: async ({ page }) => {
            // El teléfono de la sede Marquetalia (config/sitio.php): un dato real, para que Guardar cambios se active.
            await page.locator('#cfg-tel2').fill('3234883430');
            await page.locator('#cfg-tel2').blur();
        },
        marcas: [[1, (p) => p.locator('[data-ptab=institucion]')], [2, css('#cfg-f-institucion')],
            [3, (p) => p.locator('#cfg-f-institucion button[type=submit]')]],
        recorte: contenido,
    },
];
