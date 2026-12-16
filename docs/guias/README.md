# Guías de uso por rol (PDF)

Guías cortas, por tareas, para entregar a cada rol: Admin, Administrativo, Docente y Estudiante. No hay guía del
Superadmin: ese panel es del equipo que desarrolla la plataforma, no de ESAT.

La referencia completa, pantalla por pantalla, es `MANUAL-DE-USUARIO.md` en la raíz del proyecto; estas guías salen de
ahí y solo traen lo que cada persona hace en su trabajo.

## Generar los PDF

```
node docs/guias/generar.mjs                  # las cuatro
node docs/guias/generar.mjs docente          # solo una
```

Quedan en `docs/guias/pdf/guia-<rol>.pdf`. No hace falta instalar nada: el script usa Edge o Chrome sin ventana (si el
navegador está en otra ruta, se indica en la variable `NAVEGADOR`). Necesita internet para las fuentes Archivo y Public
Sans.

## Qué hay en la carpeta

- `fuente/<rol>.md`: el texto de cada guía. Es lo que se corrige cuando cambia una pantalla.
- `plantilla/guia.css`: el diseño (tamaño carta, marca de ESAT, cada tarea en página nueva).
- `capturas/<id>.png`: las capturas de pantalla. Mientras una no existe, el PDF muestra un recuadro que dice qué captura
  va ahí y qué pasos se marcan.
- `capturas/<rol>.mjs`: cómo se toma cada captura de esa guía (ver «Capturas» abajo).
- `capturar.mjs`: toma las capturas entrando a la plataforma con cada rol.
- `generar.mjs`: arma el HTML, calcula el número de página de cada tarea para el índice e imprime el PDF.

## Formato de las fuentes

```
---
titulo: Guía del Docente
rol: Docente
subtitulo: Una línea sobre lo que vas a poder hacer.
---

# Tomar la asistencia
Párrafo de entrada: para qué sirve o cuándo se hace.

[captura: doc-asistencia | Mis clases › Asistencia con la planilla abierta | 2: el día en el calendario; 6: Guardar]

1. Un paso, una acción.
2. Otro paso.

## Subtítulo dentro de la tarea

> **Ten en cuenta**
> - Lo que impide que algo se guarde o lo que ya no se puede cambiar.
```

- `#` es una tarea: empieza en página nueva y sale en el índice. Si la primera se llama «Antes de empezar», va sin número.
- En `[captura: …]`, los números son los de los pasos de la lista que sigue: en la imagen va ese mismo número, en naranja,
  sobre el botón o el campo del paso.
- Solo se admite eso: párrafos, `##`, listas `1.` y `-`, recuadros `>` y `**negrita**`.

## Capturas

Las toma `capturar.mjs` con Playwright y Edge sin ventana, entrando con cada rol a la plataforma y marcando encima los
números de los pasos (el mismo naranja de la guía). Cada guía tiene su lista en `capturas/<rol>.mjs`: la cuenta, la página,
lo que se hace antes de tomarla (abrir un cajón, llenar un campo, elegir un archivo **sin enviarlo**), las marcas y el
recorte. Se guarda como `capturas/<id>.png`, con el `id` de su marca en la fuente, a 1280 px de ancho y al doble de
resolución.

### Preparar

1. Una **copia** de la base, para no cambiar nada en `esat` (las capturas abren cosas, marcan comunicados como leídos y
   una evaluación empieza su reloj). Los datos de la base local son ficticios:
   ```
   mysqldump -uroot esat > ../esat-copia.sql      # fuera del proyecto: tiene datos personales
   mysql -uroot -e "CREATE DATABASE esat_guias CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   mysql -uroot esat_guias < ../esat-copia.sql
   DB_DATABASE=esat_guias php artisan migrate     # solo si la copia está atrasada
   ```
   Algunos estados se prepararon a mano en la copia (lo dice el comentario al inicio de cada `capturas/<rol>.mjs`): por
   ejemplo un docente con un antecedente por revisar, un estudiante inscrito en línea, una evaluación con tiempo límite o un
   diploma para la consulta pública.
2. Un servidor sobre la copia, en el puerto 8766 (desde `public/`):
   ```
   DB_DATABASE=esat_guias APP_URL=http://127.0.0.1:8766 php -S 127.0.0.1:8766 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
   ```
3. Las cuentas en `capturas/cuentas.local.json` (no va a Git): `{ "admin": { "correo": "…", "clave": "…" }, … }` con las
   claves `admin`, `administrativo`, `docente`, `estudiante`, `estudiante_sin_matricula` y `estudiante_sin_plan`.

### Tomarlas

```
node docs/guias/capturar.mjs                          # todas
node docs/guias/capturar.mjs docente                  # las de una guía
node docs/guias/capturar.mjs estudiante --solo est-plan,est-foro
node docs/guias/capturar.mjs --explorar docente /docente/notas "Planilla completa"
```

`--explorar` entra con una cuenta (`-` = sin sesión), abre la página, hace los clics que se le pasen (un selector CSS, `css=…`,
`texto=…` o el nombre de un botón) y lista los títulos, botones, enlaces y campos que se ven: sirve para escribir una
captura nueva. Si una captura falla, deja `capturas/_error-<id>.png` con lo que había en pantalla (bórralas al terminar).
En Git Bash, antepón `MSYS_NO_PATHCONV=1` para que no cambie las rutas que empiezan por `/`.

### En el PDF

Todas las capturas van a la misma escala (960 px de pantalla = el ancho útil de la hoja), sin pasar 165 mm de alto: una
ventana angosta no se agranda y su texto queda del tamaño del de una pantalla completa. Si una tarea se pasa de página por
poco, `generar.mjs` achica sus capturas (hasta el 78 %) solo si así ocupa una página menos. Después de cambiar capturas o
textos, revisa cada PDF página por página: lo que todavía quede solo en una página es texto que no cabe (acórtalo si
estorba).

Las capturas son de la versión de diciembre de 2026. Cuando se corrijan los hallazgos de HALLAZGOS §14 o cambie una
pantalla, se vuelven a tomar las de esa pantalla con `--solo`.
