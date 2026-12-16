// Capturas de la Guía del Administrativo (fuente/administrativo.md). Formato: ../capturar.mjs.
// Cuenta: la administrativa de la sede Marquetalia de la copia. Estados preparados en la copia: Alejandro Ríos Mora tiene
// los antecedentes judiciales por revisar; Camilo Andrés Rojas Villamil se inscribió en línea y su documento de identidad
// está por revisar; Felipe Montoya Guerrero tiene sus documentos y se matricula en el Grupo B de Asistente de Preescolar;
// el Grupo C de Auxiliar Contable no tiene horario; Paula Andrea Mendoza Soto no ha elegido su plan.
const boton = (nombre, exacto = false) => (p) => p.getByRole('button', { name: nombre, exact: exacto });
const css = (selector) => (p) => p.locator(selector);
const visible = (selector) => (p) => p.locator(selector + ':visible');
const contenido = css('main.app-content');
// Un cajón ocupa el lado derecho de la ventana: se recorta sin margen para que no salga el fondo oscuro.
const cajon = (clase) => ({ recorte: css(clase), margen: 0 });
const dialogo = (clase) => ({ recorte: css(clase), margen: 0 });

/** Abre una lista propia (combobox) por el texto de su botón y elige la opción que contiene `opcion`. */
async function elegir(page, boton, opcion) {
    await page.locator('button:visible').filter({ hasText: boton }).first().click();
    await page.locator('li:visible').filter({ hasText: opcion }).first().click();
}

export default [
    {
        id: 'adm-perfil', cuenta: 'administrativo', ruta: '/profile', alto: 1000,
        antes: async ({ page }) => { await page.locator('#current_password').scrollIntoViewIfNeeded(); },
        marcas: [[4, boton('Menú de usuario')], [6, css('#current_password')], [8, boton('Actualizar contraseña')]],
        recorte: (p) => [p.locator('#current_password').locator('xpath=ancestor::form[1]'), p.getByRole('button', { name: 'Menú de usuario' })],
    },
    {
        id: 'adm-inicio', cuenta: 'administrativo', ruta: '/admin', alto: 900,
        antes: async ({ page }) => { await page.getByRole('link', { name: /inscripción en línea por atender/ }).scrollIntoViewIfNeeded(); },
        marcas: [[1, (p) => p.locator('.dash-card').filter({ has: p.locator('.dash-card-title', { hasText: 'Pendientes' }) })],
            [2, (p) => p.getByRole('link', { name: /inscripción en línea por atender/ })]],
    },
    {
        id: 'adm-catalogo', cuenta: 'administrativo', ruta: '/admin/programas',
        antes: async ({ page }) => { await page.getByRole('button', { name: 'Carreras', exact: true }).click(); },
        marcas: [[2, boton('Carreras', true)], [3, (p) => p.getByRole('button', { name: /Agregar del catálogo/ })]],
        recorte: contenido,
    },
    {
        id: 'adm-docente-nuevo', cuenta: 'administrativo', ruta: '/admin/docentes', alto: 900,
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Nuevo docente' }).click();
            await page.locator('#doc-inp-nombres').fill('Sandra Milena');
            await page.locator('#doc-inp-apellidos').fill('Herrera Cano');
            await page.locator('#doc-inp-cedula').fill('30412587');
            await page.locator('#doc-inp-email').fill('sandra.herrera@correo.com');
            await page.locator('#doc-inp-telefono').fill('3114582290');
        },
        marcas: [[2, css('#doc-inp-email')]],
        ...dialogo('.doc-modal-panel'),
    },
    {
        id: 'adm-docente-documentos', cuenta: 'administrativo', ruta: '/admin/docentes', alto: 900,
        antes: async ({ page }) => {
            await page.locator('tr:has-text("Alejandro Ríos Mora")').first().click();
            await page.locator('[role=dialog] button:visible', { hasText: 'Documentos' }).click();
            await page.getByRole('link', { name: 'Ver archivo' }).scrollIntoViewIfNeeded();
        },
        marcas: [[2, (p) => p.locator('[role=dialog] button:visible', { hasText: 'Documentos' })],
            [3, (p) => p.getByRole('link', { name: 'Ver archivo' })], [4, boton('Aprobar', true)], [5, boton('Rechazar', true)]],
        ...cajon('.doc-drawer-panel'),
    },
    {
        id: 'adm-grupo-nuevo', cuenta: 'administrativo', ruta: '/admin/cursos',
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Nuevo grupo' }).click();
            await elegir(page, 'Seleccionar escuela', 'Administrativa y Financiera');
            await elegir(page, 'Seleccionar carrera', 'Auxiliar Contable');
            await page.locator('#cur-btn-next').click();
            await elegir(page, 'Seleccionar docente', 'Patricia');
            await elegir(page, 'Elige la carrera primero', 'Tarde').catch(() => {});
            await page.locator('#cur-inp-inicio').fill('2027-02-01');
        },
        marcas: [[3, (p) => p.locator('button:visible', { hasText: 'Patricia' }).first()], [4, css('#cur-inp-inicio')], [6, css('#cur-btn-next')]],
        ...dialogo('#cur-modal'),
    },
    {
        id: 'adm-horario-nuevo', cuenta: 'administrativo', ruta: '/admin/horarios', alto: 900,
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Nuevo horario' }).click();
            await elegir(page, 'Seleccionar grupo', 'CUR-ADM-002-C');
            for (const d of ['L', 'Mi', 'V']) await page.locator('label:visible').filter({ hasText: new RegExp('^' + d + '$') }).click();
            await elegir(page, '12:00', '14:00');
            await elegir(page, 'Seleccionar docente', 'Patricia');
        },
        marcas: [[2, (p) => p.locator('button:visible', { hasText: 'CUR-ADM-002-C' }).first()],
            [3, (p) => p.locator('label:visible').filter({ hasText: /^L$/ }).locator('..')],
            [4, (p) => p.locator('button:visible', { hasText: '14:00' }).first()], [5, css('#hor-modal-save')]],
        ...dialogo('[role=dialog]:visible'),
    },
    {
        // Pasos 1 y 2 llenos: se muestra el paso 3 como lo pinta el asistente (pintarPaso de estudiantes.js)
        id: 'adm-estudiante-nuevo', cuenta: 'administrativo', ruta: '/admin/estudiantes',
        antes: async ({ page }) => {
            await page.locator('#est-btn-registrar').click();
            await page.evaluate(() => {
                const modal = document.querySelector('#est-modal-ttl').closest('[aria-hidden]') ?? document.querySelector('#est-modal-ttl').closest('div');
                document.querySelectorAll('.est-mstep').forEach((s) => s.classList.toggle('is-active', +s.dataset.step === 3));
                document.querySelectorAll('.est-wstep').forEach((s) => {
                    const n = +s.dataset.step;
                    s.classList.toggle('is-active', n === 3); s.classList.toggle('is-done', n < 3);
                });
                document.getElementById('est-modal-paso').textContent = 'Paso 3 de 3';
                document.getElementById('est-btn-atras').style.visibility = 'visible';
                document.getElementById('est-btn-siguiente').textContent = 'Registrar estudiante';
                void modal;
            });
            await page.locator('#ins-con-nombre').fill('Martha Lucía Suárez Ríos');
            await page.locator('#ins-con-celular').fill('3157728841');
            await page.locator('#ins-parentesco label, #ins-parentesco button').filter({ hasText: 'Madre' }).first().click();
        },
        marcas: [[5, css('#ins-con-nombre')], [6, css('#est-btn-siguiente')]],
        ...dialogo('.est-modal-box'),
    },
    {
        id: 'adm-estudiante-documentos', cuenta: 'administrativo', ruta: '/admin/estudiantes', alto: 900,
        antes: async ({ page }) => {
            await page.locator('#est-search').fill('Camilo');
            await page.locator('tr:has-text("Camilo Andrés Rojas Villamil")').first().click();
            await page.getByText('cedula-camilo-rojas.pdf').scrollIntoViewIfNeeded();
        },
        marcas: [[3, (p) => p.getByText('cedula-camilo-rojas.pdf'), 'derecha'], [4, boton('Aprobar', true)], [5, boton('Rechazar', true)]],
        ...cajon('.est-drawer-panel'),
    },
    {
        id: 'adm-por-matricular', cuenta: 'administrativo', ruta: '/admin/matriculas?vista=pendientes',
        marcas: [[2, (p) => p.getByText('Se inscribió en línea')], [3, (p) => p.locator('#mat-pend-body tr').first().getByText(/pendiente/)],
            [4, css('[data-matricular="55"]')]],
        recorte: contenido,
    },
    {
        id: 'adm-matricula-nueva', cuenta: 'administrativo', ruta: '/admin/matriculas?vista=pendientes', alto: 900,
        antes: async ({ page }) => {
            await page.locator('[data-matricular="55"]').click();
            await page.locator('#nm-siguiente').click();
            await elegir(page, 'Selecciona una carrera', 'Asistente de Preescolar');
            await page.locator('label:visible', { hasText: 'CUR-EDU-001-B' }).click();
            await page.locator('#nm-siguiente').click();
            await page.locator('#nm-pagar').check();
        },
        marcas: [[5, css('#nm-pagar-wrap')], [7, css('#nm-siguiente')]],
        ...dialogo('.mat-modal-box:visible'),
    },
    {
        id: 'adm-elegir-plan', cuenta: 'administrativo', ruta: '/admin/matriculas',
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Ver matrícula de Paula' }).click();
            await page.locator('[role=dialog] button:visible', { hasText: /^Pagos/ }).click();
        },
        marcas: [[1, (p) => p.locator('[role=dialog] button:visible', { hasText: /^Pagos/ })], [2, boton(/Elegir el plan por/)]],
        ...cajon('.mat-drawer-panel'),
    },
    {
        id: 'adm-registrar-pago', cuenta: 'administrativo', ruta: '/admin/pagos', alto: 900,
        antes: async ({ page }) => {
            await page.locator('#pag-btn-nuevo').click();
            await page.locator('button:visible', { hasText: 'Juan Sebastián Pérez Ospina' }).click();
            await page.locator('label:visible', { hasText: 'Nequi' }).click();
            await page.locator('#pag-f-ref').fill('M8841275');
        },
        marcas: [[3, css('#pag-f-valor')], [4, (p) => p.locator('label:visible', { hasText: 'Nequi' })], [5, css('#pag-f-ref')], [6, css('#pag-md-ok')]],
        ...dialogo('.pag-modal-panel'),
    },
    {
        id: 'adm-cambiar-estado', cuenta: 'administrativo', ruta: '/admin/matriculas', alto: 1000,
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Ver matrícula de Paula' }).click();
            await page.locator('#mat-btn-estado').click();
            await page.locator('label:visible', { hasText: /^Aplazar/ }).click();
            await page.locator('#acc-motivo-estado').fill('Viaja por trabajo hasta febrero');
        },
        marcas: [[3, (p) => p.locator('label:visible', { hasText: /^Aplazar/ })], [4, css('#acc-fecha-estado')], [6, css('#mat-accion-confirmar')]],
        ...cajon('.mat-drawer-panel'),
    },
    {
        id: 'adm-diploma', cuenta: 'administrativo', ruta: '/admin/matriculas',
        antes: async ({ page }) => {
            await page.locator('button:visible', { hasText: 'Finalizadas' }).first().click();
            await page.getByRole('button', { name: /Ver matrícula de Wilson/ }).filter({ visible: true }).first().click();
            await page.getByRole('button', { name: 'Subir diploma' }).filter({ visible: true }).first().scrollIntoViewIfNeeded();
        },
        marcas: [[2, (p) => p.getByRole('button', { name: 'Subir diploma' }).filter({ visible: true })]],
        ...cajon('.mat-drawer-panel'),
    },
    {
        id: 'adm-documentos-matricula', cuenta: 'administrativo', ruta: '/admin/matriculas',
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Ver matrícula de Santiago' }).click();
            await page.getByRole('link', { name: 'Constancia de matrícula' }).scrollIntoViewIfNeeded();
        },
        marcas: [[2, (p) => p.getByRole('link', { name: 'Constancia de matrícula' }).locator('xpath=ancestor::*[.//h4 or .//h3][1]')],
            [3, (p) => p.getByRole('link', { name: 'Constancia de matrícula' })]],
        ...cajon('.mat-drawer-panel'),
    },
    {
        id: 'adm-por-cobrar', cuenta: 'administrativo', ruta: '/admin/pagos',
        antes: async ({ page }) => { await page.getByRole('button', { name: 'Ver pagos de Luisa' }).click(); },
        marcas: [[4, (p) => p.getByRole('link', { name: 'Recordarle' })], [6, css('#pag-dw-pagar')]],
        ...cajon('.pag-drawer-panel'),
    },
    {
        id: 'adm-egreso-nuevo', cuenta: 'administrativo', ruta: '/admin/contabilidad', alto: 1000,
        antes: async ({ page }) => {
            await page.getByRole('button', { name: 'Registrar egreso' }).first().click();
            await page.locator('label:visible', { hasText: /^Nómina/ }).click();
            await elegir(page, 'Elige el docente', 'María González Ruiz');
            await page.locator('#con-f-valor').fill('1850000');
            await page.locator('label:visible', { hasText: 'Transferencia' }).click();
            await page.locator('#con-f-ref').fill('TR-55821');
        },
        marcas: [[2, (p) => p.locator('label:visible', { hasText: /^Nómina/ })],
            [3, (p) => p.locator('.con-modal-panel button:visible', { hasText: 'María González Ruiz' }).first()], [7, css('#con-md-ok')]],
        ...dialogo('.con-modal-panel'),
    },
    {
        id: 'adm-comunicado-nuevo', cuenta: 'administrativo', ruta: '/admin/comunicados', alto: 900,
        antes: async ({ page }) => {
            await page.locator('#com-btn-nuevo').click();
            await page.locator('label:visible', { hasText: /^Estudiantes/ }).click();
            await page.locator('#com-md-ok').click();
            await page.locator('input:visible[id*=titulo]').first().fill('Horario de la sede en vacaciones');
            await page.locator('textarea:visible').first().fill('Del 21 de diciembre al 8 de enero la sede atiende de lunes a viernes de 8:00 a. m. ' +
                'a 12:00 m. Los pagos se reciben en ese horario.');
            await page.locator('#com-md-ok').click();
        },
        marcas: [[5, (p) => p.locator('label:visible', { hasText: /ahora/i }).first().locator('..')], [6, css('#com-md-ok')]],
        ...dialogo('.com-modal-panel'),
    },
    {
        id: 'adm-foro-reporte', cuenta: 'administrativo', ruta: '/admin/foro',
        antes: async ({ page }) => {
            await page.locator('button:visible', { hasText: /^Reportes/ }).click();
            await page.getByRole('button', { name: /^Ver/ }).filter({ visible: true }).first().click();
        },
        marcas: [[3, (p) => p.getByRole('button', { name: /^Ocultar/ }).filter({ visible: true }).first()],
            [6, (p) => p.getByRole('button', { name: /Descartar reporte/ }).filter({ visible: true }).first()]],
        ...cajon('.for-drawer-panel'),
    },
    {
        id: 'adm-reportes', cuenta: 'administrativo', ruta: '/admin/reportes', alto: 1000,
        antes: async ({ page }) => { await page.getByRole('button', { name: /^Matriculados del mes/ }).click(); },
        marcas: [[2, boton('Mes de los reportes')], [6, boton(/^Imprimir/)], [7, boton(/Todos los documentos/)]],
        recorte: contenido,
    },
];
