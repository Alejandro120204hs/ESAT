# Guía para publicar la plataforma de ESAT

Paso a paso para subir la plataforma a un hosting (pensada para Hostinger; en otro hosting con cPanel los pasos son los
mismos con otros nombres). La lista técnica corta está en el README, sección "Puesta en producción".

---

## 0. Lo que hay que tener antes de empezar

| Qué | Para qué | Notas |
|---|---|---|
| **Un dominio** (por ejemplo `plataforma.esat.edu.co`) | La dirección donde entran todos | Con certificado HTTPS (Hostinger lo da gratis). |
| **Un hosting con PHP 8.2 o más y MySQL** | Donde corre la plataforma | Que permita entrar por **SSH** (en Hostinger: planes Premium/Business en adelante). |
| **Una cuenta de correo para enviar** (por ejemplo `notificaciones@esat.edu.co`) | El correo de "¿Olvidaste tu contraseña?" | Sirve la de Hostinger o una de Gmail con *contraseña de aplicación* (ver paso 4). |
| **Los datos de las dos cuentas iniciales** | El Superadmin (quien administra el sistema) y el Admin de ESAT | Nombre, correo y número de documento de cada uno. Su clave inicial es su documento. |

**Decisión importante: empezar en blanco.** La base de datos del computador (`esat` en XAMPP) tiene datos de prueba
(estudiantes, pagos y notas inventados). En el servidor se empieza con una base **vacía**: la instalación crea solo las 4
sedes reales y las dos cuentas, y todo lo demás (administrativos, escuelas, carreras, docentes, estudiantes) se crea desde
los paneles. **Nunca subir** `database/esat.sql` ni el archivo `.env` del computador.

---

## 1. Preparar los archivos en el computador

En la carpeta del proyecto:

```bash
composer install --no-dev --optimize-autoloader
npm install
npm run build
```

`npm run build` deja lista la carpeta `public/build` (los estilos de la pantalla de ingreso). Muchos hostings no tienen
Node, por eso se compila aquí y se sube ya hecha.

Comprimir la carpeta del proyecto **sin**: `node_modules`, `.env`, `database/esat.sql`, `storage/logs/*`,
`storage/framework/sessions/*` y `tests` (opcional).

> Si el hosting tiene Git, también se puede clonar el repositorio desde allá y correr `composer install --no-dev` en el
> servidor; `public/build` igual se sube compilado.

---

## 2. Subir y apuntar el dominio a `public/`

**Con el Git de Hostinger** (hPanel → Avanzado → GIT; así se publicó esatfrank.com, 09-12-2026): Hostinger descarga el
repositorio (rama `main`) **dentro de `public_html`**. El `.htaccess` de la raíz del proyecto hace que el dominio solo
muestre `public/` y niega los archivos ocultos: **no borrarlo**. `public_html` tiene que estar vacía antes de conectar el
repositorio. Después se sigue en el paso 3 (por SSH, dentro de `public_html`). Para actualizar: "Implementar" en hPanel →
GIT, o `git pull` por SSH.

Al desplegar, Hostinger corre `composer install`; si falla con *"The Process class relies on proc_open"*, quitar `proc_open`
de **disableFunctions** (hPanel → Avanzado → Configuración de PHP → Opciones de PHP), guardar y "Redistribuir". Por SSH la
carpeta es `~/domains/el-dominio/public_html`. `storage:link` no hace falta (todo va al disco privado; además `symlink`
está desactivado en Hostinger).

**Subiendo un archivo comprimido:**

1. En el panel del hosting, subir el archivo comprimido **fuera** de `public_html` (por ejemplo a `/home/usuario/esat`) y
   descomprimirlo.
2. Hacer que el dominio abra la carpeta **`esat/public`**, no la raíz del proyecto:
   - Si el hosting deja elegir la carpeta del dominio ("Document root"), elegir `esat/public`.
   - Si no, borrar `public_html` y crear un enlace: `ln -s /home/usuario/esat/public /home/usuario/public_html`.

   **Por qué:** si el dominio abre la raíz, cualquiera podría descargar el `.env` con las claves.
3. Activar **HTTPS** para el dominio (en Hostinger: SSL → instalar) y forzar la redirección a `https://`.

---

## 3. Crear la base de datos

En el panel del hosting → Bases de datos MySQL: crear una base, un usuario **con contraseña** y darle todos los permisos
sobre esa base. Anotar los tres datos (base, usuario, contraseña).

---

## 4. El archivo `.env` del servidor

En `esat/`, copiar `.env.example` como `.env` y cambiar:

```dotenv
APP_NAME="ESAT"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://plataforma.esat.edu.co

DB_CONNECTION=mysql
DB_HOST=localhost
DB_DATABASE=nombre_de_la_base
DB_USERNAME=usuario_de_la_base
DB_PASSWORD=contraseña_de_la_base

SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
LOG_STACK=daily
LOG_LEVEL=warning

SUPERADMIN_NOMBRES=...
SUPERADMIN_APELLIDOS=...
SUPERADMIN_EMAIL=...
SUPERADMIN_DOCUMENTO=...
ADMIN_GENERAL_NOMBRES=...
ADMIN_GENERAL_APELLIDOS=...
ADMIN_GENERAL_EMAIL=...
ADMIN_GENERAL_DOCUMENTO=...
```

**El correo** (para recuperar la contraseña). Con un correo de Hostinger:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=notificaciones@esat.edu.co
MAIL_PASSWORD=la_clave_de_ese_correo
MAIL_FROM_ADDRESS=notificaciones@esat.edu.co
MAIL_FROM_NAME="ESAT"
```

Con Gmail: `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`, `MAIL_SCHEME=null`, y en `MAIL_PASSWORD` una **contraseña de
aplicación** (Cuenta de Google → Seguridad → Verificación en dos pasos → Contraseñas de aplicaciones), no la clave normal.

---

## 5. Instalar (por SSH, dentro de `esat/`)

```bash
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

- `key:generate` crea la llave propia del servidor (nunca usar la del computador).
- `db:seed` crea las 4 sedes reales y las cuentas del Superadmin y del Admin. Se puede repetir sin duplicar nada.
- Las tres `cache` hacen que cargue más rápido. **Después de cambiar el `.env`** hay que volver a correr
  `php artisan config:cache`.

Permisos: las carpetas `storage/` y `bootstrap/cache/` deben poder escribirse (`chmod -R 775 storage bootstrap/cache`).

---

## 6. Ajustes de PHP

En el panel del hosting (Configuración de PHP), confirmar:

| Ajuste | Valor | Por qué |
|---|---|---|
| Versión | 8.2 o más | Lo pide Laravel 12. |
| `upload_max_filesize` | 12M | El Aula acepta archivos de hasta 10 MB. |
| `post_max_size` | 16M | Un archivo de 10 MB más el resto del formulario. |
| Extensiones | `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `bcmath`, `ctype`, `tokenizer`, `xml` | Suelen venir activas. |

---

## 7. Tareas diarias

El mismo planificador ejecuta `grupos:estados` a las 00:15. Comprobar en Superadmin › Estado del sistema las dos
horas de última ejecución después de la primera noche. Si alguna supera 26 horas, revisar el cron y los registros.
La simulación `php artisan grupos:estados --simular` no actualiza el indicador. Ejecutar el comando real a mano
sí lo actualiza, por lo que conviene volver a comprobarlo después del siguiente ciclo automático.

Al actualizar desde el 22 de diciembre, incluir la migración `2026_12_22_000001_control_concurrencia` y actualizar
Blade y JavaScript juntos. Recargar las pestañas abiertas antes de seguir registrando pagos, asistencia o notas.
Para revisar diferencias sin modificar registros usar `php artisan esat:consistencia`. Devuelve 1 cuando hay alertas.
Revisar las coincidencias antes de decidir sobre datos históricos.

Cada noche la plataforma marca como vencidas las cuotas que pasaron su fecha (`pagos:vencer`, a las 00:10). Las pantallas
igual lo calculan solas, pero conviene que corra. En el panel del hosting → **Cron jobs**, agregar uno **cada minuto**:

```
* * * * * cd /home/usuario/esat && php artisan schedule:run >> /dev/null 2>&1
```

(Cambiar `/home/usuario/esat` por la ruta real. En Hostinger la ruta de PHP puede ser `/usr/bin/php` en vez de `php`.)

---

## 8. Comprobar que quedó bien

1. Abrir `https://el-dominio` → debe salir el sitio público de ESAT.
2. Abrir `https://el-dominio/login` → entrar con el correo del Admin y su documento como clave.
3. Cerrar sesión, pulsar **"¿Olvidaste tu contraseña?"** con ese correo y revisar que llegue el mensaje (también en spam).
4. Abrir `https://el-dominio/.env` → debe dar **error 404 o 403 (Forbidden)**. Si se descarga algo, el paso 2 quedó mal: arreglarlo antes de
   seguir.
5. Por SSH, `php artisan about` → en "Environment" debe decir **production** y en "Debug Mode" **OFF**. Si dice ENABLED,
   un error le mostraría el código y las claves a cualquiera: poner `APP_DEBUG=false` y correr `php artisan config:cache`.

Luego, con la cuenta del Admin: crear los administrativos de cada sede, las escuelas y carreras con su malla, y los
docentes. Los administrativos registran y matriculan a los estudiantes.

---

## 9. Respaldos

- Programar en el hosting un **respaldo diario de la base de datos** (Hostinger lo hace automático en algunos planes;
  si no, un cron con `mysqldump`).
- Respaldar también `storage/app/private/` (ahí quedan los archivos que suben docentes y estudiantes: tareas, guías,
  adjuntos de comunicados y del foro).
- **Nunca** deshacer migraciones en el servidor: la plataforma lo impide. Para volver atrás se restaura un respaldo.

---

## 10. Para actualizar más adelante

```bash
php artisan down
# subir los archivos nuevos (o git pull) y public/build compilado
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
```

Antes de actualizar, sacar un respaldo de la base de datos.

**Con el Git de Hostinger** ("Redistribuir"): `composer install` borra solo las copias guardadas de configuración, rutas,
vistas y eventos (`post-install-cmd` de `composer.json`, 09-12-2026). Antes, una ruta nueva con las rutas guardadas de la
versión anterior tumbaba todo el sitio con un error 500, porque el encabezado de todas las páginas la pedía. Así que después
de redistribuir solo hace falta, **si el cambio trae migraciones**, `php artisan migrate --force` por SSH. Sin esas copias, un cambio
en el `.env` se aplica de una vez (no hace falta `config:cache`).
