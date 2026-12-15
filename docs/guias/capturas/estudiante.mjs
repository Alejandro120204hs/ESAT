// Capturas de la Guía del Estudiante (fuente/estudiante.md). Formato: ../capturar.mjs.
// Cuentas de la copia: «estudiante» = Juan Sebastián Pérez Ospina (Grupo A de Servicio Social y Comunitario, Marquetalia);
// «estudiante_sin_matricula» = Camilo Andrés Rojas Villamil (se inscribió en línea, documento de identidad por revisar);
// «estudiante_sin_plan» = Paula Andrea Mendoza Soto (no ha elegido su plan). Estados preparados en la copia: la evaluación
// «Quiz: cuidados en el hogar» (30 minutos) y la actividad «Plan de cuidados de un paciente» del Grupo A, y el diploma de
// Alejandra (matrícula 31) para la consulta pública. Nada se envía, salvo «Comenzar evaluación» (empieza su reloj: para
// repetir la captura hay que borrar ese comienzo en la copia) y abrir un comunicado (lo marca leído).
const boton = (nombre, exacto = false) => (p) => p.getByRole('button', { name: nombre, exact: exacto });
const css = (selector) => (p) => p.locator(selector);
const contenido = css('main.app-content');
const cajon = (clase) => ({ recorte: css(clase), margen: 0 });

export default [
    {
        id: 'est-ingreso', cuenta: null, ruta: '/login',
        marcas: [[2, (p) => p.getByLabel('Correo electrónico')], [3, (p) => p.getByLabel('Contraseña', { exact: true })],
            [5, boton('Iniciar sesión')]],
        recorte: (p) => p.locator('form').first(),
    },
    {
        id: 'est-clave', cuenta: 'estudiante', ruta: '/profile', alto: 1000,
        antes: async ({ page }) => {
            await page.locator('#current_password').fill('Ejemplo-2026');
            await page.locator('#password').fill('MiClaveNueva-2026');
            await page.locator('#password_confirmation').fill('MiClaveNueva-2026');
        },
        marcas: [[1, boton('Menú de usuario')], [3, css('#current_password')], [6, boton('Actualizar contraseña')]],
        recorte: (p) => [p.locator('#current_password').locator('xpath=ancestor::form[1]'), p.getByRole('button', { name: 'Menú de usuario' })],
    },
    {
        id: 'est-recuperar', cuenta: null, ruta: '/forgot-password',
        antes: async ({ page }) => { await page.locator('#email').fill('juan.perez321@gmail.com'); },
        marcas: [[2, css('#email')], [3, boton('Enviar enlace de recuperación')]],
        recorte: (p) => p.locator('form').first(),
    },
    {
        id: 'est-inscripcion', cuenta: null, ruta: '/inscripcion', alto: 900,
        antes: async ({ page }) => {
            await page.locator('#ins-carrera-boton').click();
            await page.locator('[role=option]', { hasText: 'Servicio Social' }).click();
            await page.locator('#ins-sedes label', { hasText: 'Marquetalia' }).click();
            await page.locator('#ins-jornadas label').first().click();
        },
        marcas: [[2, css('#ins-carrera-boton')], [3, (p) => p.locator('.ins-campo').filter({ has: p.locator('#ins-sedes') })],
            [3, (p) => p.locator('.ins-campo').filter({ has: p.locator('#ins-jornadas') })]],
        recorte: (p) => p.locator('#ins-carrera-boton').locator('xpath=ancestor::*[.//*[@id="ins-siguiente"]][1]'),
    },
    {
        id: 'est-documentos', cuenta: 'estudiante_sin_matricula', ruta: '/estudiante/documentos', alto: 700,
        marcas: [[2, (p) => p.locator('.mdo-acciones label[role="button"]').filter({ hasText: 'Subir archivo' }).filter({ hasNotText: 'otro' }).first(), 'derecha']],
        recorte: contenido,
    },
    {
        id: 'est-plan', cuenta: 'estudiante_sin_plan', ruta: '/estudiante/pagos', alto: 900,
        antes: async ({ page }) => { await page.locator('#pag-opciones input[value=mensual]').check(); },
        marcas: [[2, css('#pag-opciones')], [3, css('#pag-plan-aviso')], [4, css('#pag-elegir')]],
        recorte: (p) => p.locator('#pag-plan-titulo').locator('xpath=ancestor::*[.//*[@id="pag-elegir"]][1]'),
    },
    {
        id: 'est-notas', cuenta: 'estudiante', ruta: '/estudiante/programa', alto: 1150,
        antes: async ({ page }) => { await page.locator('details.mpr-aula summary').last().click(); },
        marcas: [[2, (p) => p.locator('details.mpr-aula').last()], [3, css('#mpr-tab-asistencia')], [5, css('#mpr-imprimir')]],
        recorte: contenido,
    },
    {
        id: 'est-evaluacion', cuenta: 'estudiante', ruta: '/estudiante/aula', alto: 900,
        antes: async ({ page }) => {
            await page.locator('h3', { hasText: 'Quiz: cuidados en el hogar' }).locator('xpath=ancestor::*[.//button][1]').getByRole('button', { name: 'Responder' }).click();
            const comenzar = page.locator('#aul-comenzar');
            if (await comenzar.isVisible()) {
                await comenzar.click();
                await page.getByRole('button', { name: 'Comenzar', exact: true }).click();
            }
            await page.locator('#aul-preguntas').waitFor();
            const preguntas = page.locator('.aul-preg');
            await preguntas.nth(0).locator('.aul-op').nth(0).click();
            await preguntas.nth(1).locator('.aul-op').nth(0).click();
            // El aviso «Comenzaste…» tapa el botón Enviar: se espera a que se vaya.
            await page.getByText(/^Comenzaste\./).waitFor({ state: 'hidden', timeout: 15000 }).catch(() => {});
            await page.waitForTimeout(800);
        },
        marcas: [[4, css('#aul-reloj')], [5, (p) => p.locator('.aul-preg').nth(1).locator('.aul-ops')], [6, css('#aul-enviar')]],
        ...cajon('.aul-drawer-panel'),
    },
    {
        id: 'est-actividad', cuenta: 'estudiante', ruta: '/estudiante/aula', alto: 640,
        antes: async ({ page, archivo }) => {
            await page.locator('h3', { hasText: 'Plan de cuidados de un paciente' }).locator('xpath=ancestor::*[.//button][1]').getByRole('button', { name: 'Entregar' }).click();
            await page.locator('#aul-archivo').setInputFiles(archivo('plan-de-cuidados-juan.pdf'));
        },
        marcas: [[2, (p) => p.locator('.aul-seccion-titulo', { hasText: 'Instrucciones' }).locator('xpath=..')],
            [2, (p) => p.locator('.aul-seccion-titulo', { hasText: 'Archivo de tu docente' }).locator('xpath=..')],
            [3, css('#aul-elegir')], [4, css('#aul-entregar')]],
        ...cajon('.aul-drawer-panel'),
    },
    {
        id: 'est-comunicados', cuenta: 'estudiante', ruta: '/estudiante/comunicados', alto: 560,
        antes: async ({ page }) => {
            await page.locator('#com-tab-sinleer').click();
            await page.locator('button', { hasText: 'Requisitos para la ceremonia' }).first().click();
            await page.locator('a.com-adjunto').waitFor();
        },
        marcas: [[2, css('#com-tab-sinleer')], [3, (p) => p.locator('button', { hasText: 'Requisitos para la ceremonia' }).first()],
            [4, css('a.com-adjunto')]],
        recorte: contenido,
    },
    {
        id: 'est-foro', cuenta: 'estudiante', ruta: '/estudiante/foro', alto: 800,
        antes: async ({ page }) => {
            await page.locator('button', { hasText: '¿Qué llevamos a la práctica' }).first().click();
            await page.locator('#for-resp-texto').fill('Yo llevo el tensiómetro del grupo. ¿Alguien tiene el formato de registro impreso?');
        },
        marcas: [[2, (p) => p.locator('button', { hasText: '¿Qué llevamos a la práctica' }).first(), 'izquierda'],
            [3, css('#for-resp-texto')], [4, css('#for-resp-enviar')]],
        recorte: (p) => [p.locator('main.app-content h2').first(), p.locator('.for-drawer-panel')],
        margen: 0,
    },
    {
        id: 'est-consulta', cuenta: null, ruta: '/certificados', alto: 900,
        antes: async ({ page }) => {
            await page.locator('#cer-documento').fill('1069778844');
            await page.getByRole('button', { name: 'Consultar' }).click();
            await page.waitForLoadState('networkidle');
        },
        marcas: [[2, css('#cer-documento')], [3, boton('Consultar')], [4, (p) => p.getByRole('link', { name: /Descargar diploma/ }).first()]],
        recorte: (p) => p.locator('#cer-documento').locator('xpath=ancestor::*[.//a[contains(., "Descargar diploma")]][1]'),
    },
    {
        id: 'est-perfil', cuenta: 'estudiante', ruta: '/profile', alto: 1000,
        antes: async ({ page }) => {
            await page.locator('#email').fill('juan.perez.ospina@gmail.com');
            await page.locator('#clave_actual').waitFor();
            await page.locator('#email').locator('xpath=ancestor::form[1]').evaluate((e) => e.scrollIntoView({ block: 'center' }));
        },
        marcas: [[3, (p) => p.locator('.prf-field').filter({ has: p.locator('#email') })],
            [3, (p) => p.locator('.prf-row').filter({ has: p.locator('#direccion') })], [4, css('#clave_actual')],
            [5, (p) => p.locator('#email').locator('xpath=ancestor::form[1]').getByRole('button', { name: 'Guardar cambios' })]],
        recorte: (p) => p.locator('.prf-card').filter({ has: p.locator('#email') }),
    },
];
