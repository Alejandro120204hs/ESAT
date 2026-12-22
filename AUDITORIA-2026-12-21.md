# ESAT · Auditoría de lógica y concurrencia del 21 de diciembre de 2026

## Seguimiento del 22 de diciembre

Los resultados del día 21 se conservan como evidencia previa a los cambios. La migración del 22 se aplicó en XAMPP.

| Área | Control incorporado |
|---|---|
| Caja | Identificador de operación por formulario, recuperación del recibo ante reintentos y control de referencia por medio de pago. Incluye las referencias del pago inicial. |
| Traslados | Bloqueo y nueva lectura de la matrícula, comparación del origen, validación del destino y confirmación de jornada. |
| Agenda | Las ediciones de cursos y horarios de la misma sede se serializan antes de consultar los cruces. La edición de grupo bloquea la fila antes de validar la carrera. |
| Inscripciones | Se conserva la solicitud. Si cambian carrera o jornada, la confirmación identifica el destino. Al cambiar un grupo de jornada se confirman los afectados y se audita el cambio. |
| Docente | Versiones separadas por grupo para notas y asistencia. Una pestaña desactualizada recibe 409. Una modificación en otra fecha o módulo también puede exigir recargar. |
| Admin | La comprobación y desactivación del último Admin se protegen con un bloqueo común. |
| Matrículas | Historial de 25 en 25 y evaluación de destinos bajo demanda. El listado base y los datos de pagos todavía se cargan por sede para conservar búsquedas, totales y exportaciones. |
| Planificador | Indicadores independientes para pagos y grupos. Ninguna simulación de grupos marca la tarea como ejecutada. |

### Pruebas repetibles

- Ejecutar `php vendor/bin/phpunit` con la configuración de pruebas del repositorio.
- Para `php tests/Concurrency/mariadb.php`, usar una instancia temporal exclusiva de MariaDB en 127.0.0.1,
  puerto 35467, sin configuración en caché. Definir APP_ENV=testing, DB_CONNECTION=mysql, DB_HOST=127.0.0.1,
  DB_PORT=35467, DB_DATABASE=esat_prueba_ seguido de un sufijo alfanumérico único en minúsculas, DB_USERNAME y
  DB_PASSWORD de la instancia desechable, SESSION_DRIVER=array, CACHE_STORE=array y LOG_CHANNEL=null.
  Se necesita permiso para crear una base nueva. El script falla si existe y nunca borra la base. Retirar la instancia temporal al terminar.
- Resultado en MariaDB local con usuarios ficticios. Abono y horario devolvieron 200 y 422, traslado 200 y 409,
  desactivación de Admin 200 y 422. Se verificó el estado persistido y seis lecturas simultáneas devolvieron 200.
  La prueba mide concurrencia funcional con pocos registros. No estima usuarios soportados en producción.
- Los seis conteos de `esat:consistencia` en XAMPP devolvieron cero alertas. Los cruces son candidatos semanales,
  y los conteos no sustituyen la conciliación individual con extractos ni la revisión de cambios de jornada autorizados.

### Límites operativos

El sistema aún no identifica cuentas bancarias receptoras. La coincidencia de referencia por medio se aplica a
todas las sedes, ignora mayúsculas y espacios extremos y excluye recibos anulados. Si el proveedor reutiliza un
número, verificarlo en caja antes de continuar. Dos pagos de efectivo de igual importe con operaciones diferentes
siguen siendo posibles. Los clientes antiguos que omiten el identificador o la versión no ofrecen las mismas garantías.
Queda pendiente medir carga sostenida con el volumen y hardware del hosting.

Se revisó la rama Alejandro sobre 76c1955, incluidos los cambios locales de confirmación de jornada. La suite PHPUnit pasó con 491 pruebas y 3.598 comprobaciones en SQLite. Para comprobar simultaneidad se creó una instancia separada de MariaDB 10.4.32 con migraciones desde cero, READ COMMITTED y datos ficticios. Se apagó y retiró al terminar.

Se usaron dos procesos PHP, dos cuentas administrativas de la misma sede y peticiones al kernel HTTP de Laravel. Se sincronizaron después de validar y antes de escribir, retrasando el segundo proceso 250 ms para reproducir una ventana concreta. Se comprobaron las respuestas y las filas resultantes. Esto demuestra que el fallo es posible. No mide su frecuencia, el máximo de usuarios ni el estado de los datos reales.

## Resultados reproducidos

### 1. Alta · Una transferencia puede contarse dos veces

En una matrícula con un cobro de $200.000 se enviaron dos abonos de $50.000 por Transferencia con la misma fecha y referencia TEST-123. Ambas peticiones respondieron 200. Se emitieron RC-2026-00001 y RC-2026-00002 y el cobro quedó con $100.000 abonados. Es una duplicación del registro interno. No se ejecutó ningún movimiento bancario.

En `app/Services/Finanzas/PagoService.php:304` el bloqueo y la nueva lectura de la deuda impiden exceder el saldo, pero permiten repetir un abono si aún cabe. `app/Http/Requests/Admin/Matriculas/PagoRequest.php:33` exige referencia para medios distintos de efectivo sin detectar repeticiones.

**Corrección y prueba.** Asignar un identificador único de operación que se conserve en los reintentos y devolver el recibo original cuando coincidan identificador y datos. Dos cajeros generan identificadores distintos, de modo que también se necesita detectar referencias repetidas por medio y cuenta receptora, con revisión explícita si el proveedor reutiliza referencias. Probar reintento, dos cajeros, anulación y dos abonos legítimos del mismo importe. Revisar también el pago inicial dentro de la matrícula.

### 2. Alta · Una matrícula puede dejar al estudiante en dos listas

Dos administrativos abrieron la misma matrícula en el grupo con ID 1 y solicitaron moverla a los grupos con ID 2 y 3. Ambos obtuvieron 200. El campo matriculas.curso_id quedó en 3 y el historial tuvo un único tramo abierto en 3, pero curso_estudiante conservó filas para 2 y 3. El grupo intermedio quedó con un tramo que empieza y acaba el mismo día.

En `app/Services/Academico/MatriculaService.php:86` se bloquea el destino. En la línea 356 se retira al estudiante del grupo que indicaba el objeto original. La segunda solicitud intenta quitarlo otra vez de 1.

**Corrección y prueba.** Bloquear y releer la matrícula primero, comparar el origen y versión que veía el usuario, volver a validar estado, carrera, sede y cupo. Rechazar el cambio desactualizado con 409. Comprobar que coincidan matrícula, lista e historial después de dos traslados y de un traslado simultáneo con retiro. Conservar los vínculos justificados por matrículas anteriores.

### 3. Alta · Un docente puede quedar en dos clases a la misma hora

Los dos administrativos guardaron horarios para grupos distintos con el mismo inicio, docente 4 y lunes de 08:00 a 10:00. Ambas solicitudes devolvieron 200 y quedaron dos sesiones con el mismo docente. Eran grupos en planificación. La validación al activar puede frenarlos después, cuando ya se guardó el conflicto.

El cruce se consulta en `app/Http/Requests/Admin/Horarios/HorarioRequest.php` antes de guardar en `app/Http/Controllers/Admin/Horarios/HorarioController.php:54`. Dos solicitudes pueden leer la misma disponibilidad.

**Corrección y prueba.** Bloquear al docente en la transacción y repetir la consulta de cruces antes de grabar. Usar el mismo orden de bloqueo al editar grupos, reasignar docentes y reabrir. Probar también franjas contiguas y calendarios que no coinciden.

### 4. Media · La jornada puede cambiar después de matricular

Al editar el grupo 3 con matrícula activa y sin sesiones se aceptó pasar de Mañana a Tarde con HTTP 200. La matrícula pasó a mostrar Tarde por su relación con el grupo. El control de inscripción solo se ejecuta al crear la matrícula. Cambiar toda la jornada puede ser una decisión legítima de la sede, pero hoy no se exige confirmar su efecto sobre los matriculados.

Revisar `app/Http/Requests/Admin/Grupos/GrupoRequest.php:64` y `app/Http/Controllers/Admin/Grupos/GrupoController.php:108`. Mostrar cuántas personas se verán afectadas, pedir confirmación, registrar jornada anterior, nueva y fecha efectiva. Verificar también los traslados individuales. Para reconstruir el pasado se necesita conservar la jornada histórica.

## Riesgos por lectura de código, pendientes de reproducción

| Prioridad | Escenario y evidencia | Prueba o control recomendado |
|---|---|---|
| Alta | La asistencia envía la lista completa en `public/assets/js/docente/asistencia.js:610-633`. En `PanelDocenteService.php:281` se bloquea el grupo y se escriben los valores recibidos. Una pestaña antigua puede revertir una corrección de otro estudiante. | Editar alumnos distintos desde dos pestañas. Guardar solo cambios y comparar versiones por registro. En notas ya se envían solo filas modificadas, pero dos ediciones de la misma nota necesitan detectar el conflicto. |
| Alta | `Superadmin/Administradores/AdministradorController.php:56` consulta si queda otro Admin activo antes de desactivar. Dos peticiones dirigidas a los dos últimos podrían dejar cero. | Serializar la comprobación sobre un recurso común dentro de la transacción y probar dos desactivaciones. La cuenta técnica de Superadmin es independiente. |
| Alta | `GrupoRequest.php:68` permite cambiar de carrera si aún no hay estudiantes. Una matrícula puede entrar entre esa consulta y la escritura del grupo. | Simular edición contra matrícula. Revalidar bajo bloqueo del grupo tanto la ausencia de estudiantes como la carrera que se mostró al matricular. |
| Media | `MatriculaService.php:46-69` busca la inscripción pendiente por estudiante y la marca matriculada aunque el grupo pertenezca a otra carrera. El formulario propone la solicitada, pero se puede cambiar. | Probar inscripción en A y matrícula en B con la misma jornada. Registrar el cambio acordado y distinguir solicitud original, destino y motivo. |
| Media | `Admin/Matriculas/MatriculaController.php:52-102` carga matrículas, historial y grupos de la sede y calcula opciones por matrícula y grupo. El trabajo crece con el historial aunque se vean pocas filas. | Medir tiempo, consultas y memoria con varias sedes y años de datos. Paginar en servidor y calcular destinos al abrir la ficha si la medición lo justifica. |
| Media | `routes/console.php:22-39` programa vencimientos y estados de grupos. `DESPLIEGUE.md:162` explica el primer proceso. El cron genérico cubre ambos si está instalado. | Verificar en hosting la última ejecución satisfactoria de ambos procesos y avisar si faltan. No se comprobó el hosting. |

## Comprobaciones antes de corregir datos existentes

1. Conciliar transferencias coincidentes con extractos y recibos anulados. Un importe repetido por sí solo no demuestra duplicación.
2. Comparar curso actual, tramo abierto y lista por estudiante. Separar matrículas anteriores válidas antes de retirar vínculos.
3. Cruzar docente, fechas efectivas, día y franja, incluyendo cambios de horario, grupos por abrir y sedes.
4. Comparar solicitudes originales con carrera y jornada actuales. Distinguir traslados autorizados de diferencias sin explicación.

No se modificaron datos reales ni se aplicaron correcciones. Esta revisión cubre los flujos identificados y la suite existente. Quedan fuera una conciliación de producción, una prueba de carga sostenida, una revisión exhaustiva de permisos y una verificación manual de cada pantalla, exportación, archivo del Aula y reporte contable.
