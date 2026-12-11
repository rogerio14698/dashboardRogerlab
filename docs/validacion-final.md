# Validación final antes de producción

Estado: **pendiente**. Todo lo ejecutado hasta ahora se hizo con PHP 8.2.12 y SQLite en memoria; ninguna validación es equivalente a PHP 8.3 ni a MariaDB real.

## En un entorno de pruebas con PHP 8.3 y MariaDB
- [ ] `composer install`, `php artisan test`, `php artisan route:list`, `php artisan view:cache`, `npm ci && npm run build`, `npx tsc --noEmit`.
- [ ] Migraciones pendientes sobre una copia de la base (`add_role_to_users`, `drop_gestion_contenidos`).
- [ ] Explorador de bases de datos con MariaDB real (`ESCAPE`, `BIT`, `FOR UPDATE`, binarios, paginación).
- [ ] `mariadb-dump` con el usuario `BACKUP_DB_*` y restauración del volcado en una base nueva.
- [ ] Backup completo y verificación de integridad; `backup:prune` en un directorio de pruebas.

## Con credenciales reales (revisando el resultado a mano)
- [ ] Cloudflare: listar, crear, editar y borrar un registro de prueba.
- [ ] OVHcloud: consulta de VPS/servicios; **no** probar el reinicio en producción sin ventana de mantenimiento.
- [ ] Docker: acciones sobre un contenedor de pruebas.
- [ ] n8n y SMTP (recuperación de contraseña y alertas por correo).
- [ ] `schedule:list` y el scheduler/worker en el servidor (el entorno local no tiene la tabla `cache_locks`).

## Añadidos tras la auditoría de la Fase 5 (pendientes de validar en real)
- [ ] `Cache::lock` con el almacén de caché de producción (tabla `cache_locks` si es `database`).
- [ ] Cloudflare: PATCH real, TTL con proxy, nombre de zona (token con Zone · Read) y registros de tipos no soportados.
- [ ] OVH: POST de reinicio sin cuerpo, `/auth/time` y el bloqueo de 5 minutos.
- [ ] Docker: detección del contenedor propio por hostname, etiquetas y códigos 304/409 del Engine.
- [ ] Permisos del usuario de BD sobre `activity_logs` (solo INSERT/SELECT) y política de archivado.
- [ ] Correo de alertas por SMTP real con `UPTIME_FAILURE_THRESHOLD`.
- [ ] Backup con ficheros ilegibles y enlaces simbólicos en Linux (2 pruebas se omiten en Windows).

## Bloqueos y colas (Fase 6C)
- [ ] `php artisan ops:check-locks` con el almacén de producción (tablas `cache` y `cache_locks` en MariaDB).
- [ ] Dos peticiones de reinicio/verificación simultáneas reales y un backup largo (> 90 s) con worker real: no debe reentregarse.
- [ ] `DB_QUEUE_RETRY_AFTER` en el `.env` del servidor, si existe, mayor que 3600.

## Manual en el VPS
Ver «Intervención manual en el VPS» en [plan-implementacion.md](plan-implementacion.md) y [despliegue-manual.md](despliegue-manual.md). Añadir: usuario de BD para backups, `BACKUP_DB_*`, `OVH_*`, `CLOUDFLARE_ALLOWED_ZONES`, `DOCKER_PROTECTED_CONTAINERS` y un worker de colas persistente.
