// Capturas de la Guía del Docente (fuente/docente.md). Formato: ../capturar.mjs.
// Cuenta: la docente de los grupos 1 (Servicio Social y Comunitario) y 3 (Auxiliar de Psiquiatría) de la copia; tuvo el
// grupo 2 hasta junio (Anteriores). Juan (27) y Valentina (26) son los estudiantes del grupo 1.
const boton = (nombre, exacto = false) => (p) => p.getByRole('button', { name: nombre, exact: exacto });
const css = (selector) => (p) => p.locator(selector);
const contenido = css('main.app-content');
// Un cajón ocupa el lado derecho de la ventana: se recorta sin margen para que no salga el fondo oscuro.
const enCajon = { recorte: css('[role=dialog]:visible'), margen: 0 };

export default [
    {
        id: 'doc-ingreso', cuenta: null, ruta: '/login',
        marcas: [[2, (p) => p.getByLabel('Correo electrónico')], [3, (p) => p.getByLabel('Contraseña', { exact: true })],
            [4, boton('Iniciar sesión')]],
        recorte: (p) => p.locator('form').first(),
    },
    {
        id: 'doc-inicio', cuenta: 'docente', ruta: '/docente',
        marcas: [[1, (p) => p.getByRole('link', { name: 'Tomar asistencia de' })], [2, css('.ini-pend-item')]],
    },
    {
        // Le falta el antecedente de la Procuraduría (los demás están recibidos)
        id: 'doc-documentos', cuenta: 'docente', ruta: '/docente/documentos', alto: 900,
        antes: async ({ page }) => {
            await page.getByRole('heading', { name: 'Antecedentes' }).scrollIntoViewIfNeeded();
            await page.mouse.wheel(0, -90);
        },
        marcas: [[3, css('[id^=dmd-fecha-]:visible'), 'esquina'], [4, css('label[for^=dmd-arch-]:visible'), 'derecha']],
        recorte: (p) => [p.getByRole('heading', { name: 'Antecedentes' }), p.locator('li').filter({ hasText: 'Antecedentes disciplinarios' })],
    },
    {
        id: 'doc-grupos', cuenta: 'docente', ruta: '/docente/grupos?grupo=1',
        marcas: [[3, css('#grp-dtab-estudiantes')], [4, css('#grp-dw-imprimir')]],
        ...enCajon,
    },
    {
        id: 'doc-asistencia', cuenta: 'docente', ruta: '/docente/asistencia?grupo=1&fecha=2026-12-14', alto: 1400,
        antes: async ({ page }) => {
            await page.locator('#tas-todos').click();
            await page.locator('.tas-fila[data-est="26"] .tas-op-E').click({ force: true });
            await page.locator('#tas-m-26').fill('Cita médica');
        },
        marcas: [[3, (p) => p.getByRole('button', { name: /lunes 14 de diciembre/ })],
            [5, css('.tas-fila[data-est="26"] .tas-opciones')], [7, (p) => p.getByRole('button', { name: /^Guardar/ })]],
        recorte: css('#tas-planilla'),
    },
    {
        id: 'doc-sin-clase', cuenta: 'docente', ruta: '/docente/asistencia?grupo=1&fecha=2026-12-11',
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'No hubo clase', exact: true }).click();
            await page.locator('#tas-sc-m-2026-12-11').fill('Paro de transporte');
        },
        marcas: [[3, css('#tas-sc-m-2026-12-11')], [4, boton('Guardar: no hubo clase')]],
        recorte: (p) => [p.locator('#tas-pl-titulo'), p.locator('#tas-sc-2026-12-11').locator('xpath=..')],
    },
    {
        id: 'doc-notas', cuenta: 'docente', ruta: '/docente/notas?grupo=1&modulo=6', alto: 1100,
        antes: async ({ page }) => { await page.locator('#not-n-27').fill('4,2'); },
        marcas: [[3, css('#not-tab-mod-6')], [4, css('#not-peso')], [5, css('#not-n-27')], [7, css('#not-guardar-btn')]],
        recorte: contenido,
    },
    {
        id: 'doc-evaluacion', cuenta: 'docente', ruta: '/docente/aula?grupo=1', alto: 1000,
        antes: async ({ page }) => {
            await page.locator('#dau-nueva-ev').click();
            await page.locator('#dau-f-titulo').fill('Quiz: primeros auxilios básicos');
            await page.locator('#dau-f-duracion').selectOption({ label: '20 minutos' });
            await page.locator('#dau-p-0').fill('¿Qué es lo primero que se hace ante una persona inconsciente?');
            await page.getByLabel('Texto de la opción 1').fill('Darle agua');
            await page.getByLabel('Texto de la opción 2').fill('Revisar si respira y pedir ayuda');
            await page.getByLabel('Texto de la opción 3').fill('Sentarla de inmediato');
            await page.getByLabel('Opción 2 es la correcta').check();
            await page.locator('#dau-p-0').scrollIntoViewIfNeeded();
        },
        marcas: [[5, css('#dau-f-cierra')], [6, css('#dau-f-duracion')], [7, (p) => p.getByLabel('Opción 2 es la correcta')],
            [8, css('#dau-f-guardar')]],
        ...enCajon,
    },
    {
        id: 'doc-actividad', cuenta: 'docente', ruta: '/docente/aula?grupo=1', alto: 720,
        antes: async ({ page, archivo }) => {
            await page.locator('#dau-nueva-act').click();
            await page.locator('#dau-f-titulo').fill('Plan de atención para un adulto mayor');
            await page.locator('#dau-f-instr').fill('Elige un caso de la práctica y arma su plan de atención: datos del paciente, ' +
                'necesidades, actividades de cuidado y cómo vas a medir el avance. Entrega un PDF de máximo 4 páginas.');
            await page.locator('#dau-f-adjunto').setInputFiles(archivo('caso-practica.pdf'));
        },
        marcas: [[3, css('#dau-f-titulo')], [4, css('#dau-f-instr')],
            [5, (p) => p.locator('label[for=dau-f-adjunto]').filter({ hasText: 'Elegir archivo' })], [6, css('#dau-f-guardar')]],
        ...enCajon,
    },
    {
        id: 'doc-entregas', cuenta: 'docente', ruta: '/docente/aula?grupo=1', alto: 640,
        antes: async ({ page }) => {
            await page.getByRole('button', { name: /^Calificar/ }).first().click();
            await page.locator('#dau-n-2').fill('4,3');
        },
        marcas: [[2, (p) => p.getByRole('link', { name: 'registro-signos-vitales-juan.pdf' }), 'izquierda'], [3, css('#dau-n-2')],
            [5, boton('Guardar nota')]],
        ...enCajon,
    },
    {
        id: 'doc-material', cuenta: 'docente', ruta: '/docente/aula?grupo=1', alto: 720,
        antes: async ({ page }) => {
            await page.locator('#dau-nuevo-mat').click();
            await page.locator('#dau-f-titulo').fill('Guía de primeros auxilios');
            await page.locator('#dau-f-modulo').selectOption({ index: 7 });
            await page.locator('#dau-f-enlace').fill('https://www.youtube.com/watch?v=primeros-auxilios');
        },
        marcas: [[4, css('#dau-f-modulo')], [6, css('#dau-f-enlace')], [7, css('#dau-f-guardar')]],
        ...enCajon,
    },
    {
        id: 'doc-otro-intento', cuenta: 'docente', ruta: '/docente/aula?grupo=1',
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Ver resultados' }).first().click();
            await page.getByRole('button', { name: 'Dar otro intento' }).first().click();
            await page.locator('[id^=dau-op-m-]:visible').fill('Se le cayó el internet a mitad de la evaluación');
        },
        marcas: [[3, css('[id^=dau-op-m-]:visible')], [4, css('[id^=dau-op-h-]:visible')],
            [5, (p) => p.locator('[id^=dau-op-h-]:visible').locator('xpath=ancestor::*[.//button][1]').getByRole('button', { name: 'Dar otro intento' })]],
        ...enCajon,
    },
    {
        id: 'doc-comunicado', cuenta: 'docente', ruta: '/docente/comunicados', alto: 900,
        antes: async ({ page }) => {
            await page.locator('#com-nuevo').click();
            await page.getByLabel('Grupo A · Servicio Social y Comunitario').check();
            await page.locator('#com-f-titulo').fill('Simulacro de primeros auxilios el viernes');
            await page.locator('#com-f-categoria').selectOption({ label: 'Académico' });
            await page.locator('#com-f-mensaje').fill('El viernes 18 de diciembre la clase será en el patio: haremos un simulacro de ' +
                'primeros auxilios. Vengan con ropa cómoda.');
        },
        marcas: [[2, (p) => p.getByText('Grupo A · Servicio Social y Comunitario')], [3, css('#com-f-titulo')],
            [5, (p) => p.getByText('Publicar ahora', { exact: true })], [6, css('#com-f-guardar')]],
        ...enCajon,
    },
    {
        id: 'doc-comunicado-lectura', cuenta: 'docente', ruta: '/docente/comunicados?vista=mios', alto: 640,
        antes: async ({ page }) => {
            await page.getByRole('button', { name: /Práctica clínica en el hogar/ }).or(page.getByRole('link', { name: /Práctica clínica en el hogar/ })).first().click();
            await page.locator('button:has-text("No lo han leído")').click();
        },
        marcas: [[3, css('button:has-text("No lo han leído")')], [4, (p) => p.getByRole('link', { name: 'WhatsApp' })]],
        ...enCajon,
    },
    {
        id: 'doc-boletines', cuenta: 'docente', ruta: '/docente/grupos?grupo=1',
        marcas: [[2, boton('Boletín', true), 'izquierda'], [3, css('#grp-dw-boletines')]],
        ...enCajon,
    },
    {
        id: 'doc-planilla', cuenta: 'docente', ruta: '/docente/notas?grupo=1',
        antes: async ({ page }) => { await page.locator('#not-tab-completa').click(); },
        marcas: [[2, css('#not-tab-completa')], [3, boton('Imprimir planilla')]],
        recorte: (p) => [p.locator('#not-ctx-titulo'), p.locator('table:visible').first()],
    },
    {
        id: 'doc-foro', cuenta: 'docente', ruta: '/docente/foro',
        antes: async ({ page }) => {
            await page.locator('#for-nuevo').click();
            const d = page.locator('#for-dlg-form');
            await d.getByText('Dudas académicas').click();
            await page.locator('#for-nt-titulo').fill('Lecturas para preparar la práctica clínica');
            await d.locator('textarea').fill('Les comparto tres lecturas cortas para preparar la práctica del próximo mes. ' +
                'Si tienen otras, compártanlas aquí.');
        },
        marcas: [[2, (p) => p.locator('#for-dlg-form').getByText('Dudas académicas')], [3, css('#for-nt-titulo')],
            [5, (p) => p.locator('#for-dlg-form').getByRole('button', { name: 'Publicar' })]],
        recorte: css('#for-dlg-form'), margen: 0,
    },
    {
        id: 'doc-anteriores', cuenta: 'docente', ruta: '/docente/grupos',
        antes: async ({ page }) => { await page.locator('#grp-tab-finalizados').click(); },
        marcas: [[1, css('#grp-tab-finalizados')], [2, css('.grp-card:visible')]],
        recorte: (p) => [p.getByRole('heading', { name: 'Mis grupos' }), p.locator('.grp-card:visible')],
    },
];
