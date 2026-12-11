# Plan de implementación y seguimiento

Documento vivo. Estados: **Pendiente**, **En progreso**, **Implementado**, **Validado localmente**, **Validado en entorno real**, **Bloqueado por dependencia externa**.

"Implementado (probado solo con simulaciones)" significa que existe el código y pasan pruebas con `Http::fake`, `Process::fake`, clientes falsos y SQLite, pero **ninguna integración externa se ha ejercitado de verdad**. "Validado localmente" significa: ejecutado con PHP 8.2.12 y SQLite en memoria. **Nada está validado con PHP 8.3 ni con MariaDB real** y por eso ningún apartado figura como "Validado en entorno real".

Última actualización: 2026-12-11.

## Resumen de fases

| Fase | Estado | Notas |
| --- | --- | --- |
| 0 Saneamiento (webhook retirado, README, tests) | Validado localmente | `routes/api.php` eliminado; despliegue solo manual |
| 1A Autenticación y autorización | Validado localmente | Fortify + permisos (`Permission`, `config/permissions.php`); recuperación de contraseña probada con `Notification::fake()`; envío SMTP real **sin probar** |
| 1B Explorador de bases de datos D1–D5 | Validado localmente | Gestor de contenido retirado. Pruebas con SQLite y metadatos simulados; **pendiente MariaDB real** |
| 1D D1 Código muerto | Validado localmente | |
| 1D D2 Frontend (React/Tailwind/Sass duplicado) | Validado localmente | `sass` sigue en el lockfile como opcional de `sass-embedded` (ver `npm ci` más abajo) |
| 1D D3 Composer | Validado localmente | `laravel/sail` y huérfano `inertia-laravel` retirados |
| 1D D4 Configuración | Validado localmente | Etiqueta `noindex, nofollow` añadida al layout; `robots.txt` restrictivo; Nginx **no** tocado |
| 1D D5 Auditoría manual | Validado localmente | Primera pasada (ver abajo); no es una auditoría exhaustiva |
| 1D D6 Seguridad de dependencias | Validado localmente | Composer y npm sin avisos (ver abajo) |
| 2A Base común de integraciones y auditoría | Implementado (probado solo con simulaciones) | `IntegrationHttp` (timeouts, errores traducidos) y `AuditLogger` (redacta secretos) |
| 2B OVHcloud | Implementado (probado solo con simulaciones) | Firma y endpoints según la API oficial; `Http::fake`. Sin credenciales reales: **no probado contra OVH** |
| 2C Docker (acciones) | Implementado (probado solo con simulaciones) | start/stop/restart con validación de id, confirmación, auditoría, throttle y contenedores protegidos. **No probado contra un socket Docker real** |
| 2D Backups | Implementado (probado solo con simulaciones; sin restauración) | Volcado lógico, verificación ZIP+SHA-256, retención, permisos 0600/0700, auditoría. **Restauración automática NO implementada** (decisión: requiere diseño y aprobación; procedimiento manual en `docs/backups.md`). `mariadb-dump` no ejecutado realmente |
| 2E Cloudflare CRUD | Implementado (probado solo con simulaciones) | Zonas autorizadas, validación por tipo, confirmación de borrado, auditoría; `Http::fake`. **No probado contra Cloudflare** |
| 3 Monitorización | Implementado (probado solo con simulaciones) | CPU/discos reales (Linux), alertas RAM/disco/uptime cableadas, `monitor:prune` con retención configurable. SEO y n8n revisados sin cambios; red no recopilada |
| 4 Auditoría global, documentación y checklist | Implementado | `docs/integraciones.md`, `docs/backups.md`, `docs/validacion-final.md`. **El proyecto no está listo para producción** hasta completar las validaciones de `docs/validacion-final.md` |

## D4 — cierre
- `resources/views/layouts/app.blade.php`: `<meta name="robots" content="noindex, nofollow">`.
- `public/robots.txt`: `Disallow: /` (no es una medida de seguridad).
- Decisiones aceptadas: se conservan los valores por defecto de `SERVER_IP` y `ADMIN_EMAIL`, los nombres antiguos de Google Cloud y `N8N_API_URL`, la configuración de proveedores y la de Fortify (2FA/passkeys).
- Pruebas: `tests/Feature/NoIndexTest.php`.

## D5 — hallazgos corregidos (primera pasada)
| Hallazgo | Corrección | Prueba |
| --- | --- | --- |
| `/domains` sin timeout ni tratamiento de errores: un fallo de Cloudflare daba 500 o una lista vacía que parecía válida | Timeout de 10 s, aviso si falta configuración, error HTTP o falta de conexión; sin llamada si no hay credenciales; log sin secretos | `AuditFixesTest` |
| Descarga de un backup inexistente → excepción 500 | 404 | `AuditFixesTest` |
| `/metrics` cargaba todo el historial de uptime para quedarse con el último dato de cada subdominio | Subconsulta `max(id)` por subdominio | `AuditFixesTest` |
| Enlaces `#` que aparentaban funcionar (inicio y métricas) | Inicio: acceso real a `/backup` con `backup.view`; métricas: eliminado | `AuditFixesTest` |
| Cliente Docker sin timeout | `timeout(10)` | Sin prueba específica (la opción no es observable con `Http::fake`) |

### D5 — pendiente / no abordado
- `AlertService` y `ServerAlertNotification` no los invoca ningún comando: la tarjeta de alertas activas siempre está vacía.
- `DockerClientInterface::action()` y `logs()` no se usan; `DockerSocketClient` interpola el identificador del contenedor en la URL sin validarlo (se resuelve en 2C).
- Las tablas históricas de monitorización no tienen retención.
- Clases CSS usadas en las vistas sin regla SCSS: `card`, `card-grid`, `data-list`, `data-list__row`, `muted`, `stat__label`, `stat__value`, `site-nav__link`, `cuerpo`, `marca`, `formularioAutenticacion`, `paginaAutenticacion`.
- `CheckUptime` y `CheckSeo` no aíslan errores por subdominio más allá del que ya capturan los verificadores.

## D6 — seguridad de dependencias
Estado inicial (re-comprobado): Composer 114 avisos en 15 paquetes (1 crítico, 8 altos); npm 2 altos (`vite` 7.3.6 y `source-map-js` 1.2.1).

Actualizaciones aplicadas (solo lo necesario, sin cambiar restricciones de `composer.json` ni `package.json`):
- Composer, actualización dirigida con `--with-dependencies` resuelta con la plataforma fijada a PHP 8.3.0 (el entorno local es 8.2.12): 69 paquetes actualizados y 3 instalados. `laravel/framework` 12.67.0 → 12.77.0, Symfony 7.4.x → 7.4.26, `guzzlehttp/guzzle` 7.15.3 → 7.18.0, `nesbot/carbon` 3.13.2 → 3.15.2, `league/commonmark` 2.10.0 → 2.10.12, `league/flysystem` 3.35.2 → 3.36.0, `web-auth/webauthn-lib` 5.3.5 → 5.3.18 y relacionadas. Ningún paquete exige PHP > 8.3. Resultado: `composer audit` sin avisos.
- npm: `vite` 7.3.6 → 7.3.8 y `source-map-js` 1.2.1 → 1.3.0 (solo `package-lock.json`; `package.json` no cambia). Resultado: `npm audit` sin vulnerabilidades.
- No quedan vulnerabilidades conocidas sin corregir **según las bases de datos consultadas en esta fecha**. Las actualizaciones son de versión menor/parche dentro de las mismas series mayores, pero **no se han probado con PHP 8.3** ni contra MariaDB.

## Validaciones ejecutadas (local, PHP 8.2.12)
Ver el informe de la última ejecución en la conversación; resumen en la sección siguiente.

## Validaciones pendientes
- **PHP 8.3:** ejecutar `composer install`, `php artisan test`, `route:list`, `view:cache`, `npm run build` y `npx tsc --noEmit` con PHP 8.3 (las dependencias se actualizaron resolviendo para 8.3 pero sin ejecutarlas en 8.3).
- **MariaDB real:** consultas del explorador (`ESCAPE '!'`, `SUBSTR`, `LENGTH` sobre binarios, `col + 0` para `BIT`, `FOR UPDATE`, UPDATE sin cambios con 0 filas afectadas, ordenación y `OFFSET` en tablas grandes) y migraciones (`add_role_to_users`, `drop_gestion_contenidos`).
- **SMTP real:** flujo de recuperación de contraseña (instrucciones en `docs/autenticacion.md`).
- **Cloudflare, n8n, Docker y OVHcloud:** sin probar contra servicios reales.

## Integraciones que necesitan credenciales o decisiones
- Cloudflare: `CLOUDFLARE_API_TOKEN` (alcance mínimo) y `CLOUDFLARE_ZONE_ID` — para CRUD (2E).
- OVHcloud: credenciales de API y decisión de qué operaciones expone la API (2B); no se ha empezado.
- n8n: `N8N_API_KEY`.
- SMTP: variables `MAIL_*` del entorno.

## Intervención manual en el VPS (acumulada)
1. Migraciones pendientes (a mano, con copia previa): `2026_12_11_000001_add_role_to_users_table` (aborta si `ADMIN_EMAIL` no identifica al administrador) y `2026_12_11_000002_drop_gestion_contenidos_table` (destructiva).
2. Retirar del `.env` `GITHUB_DEPLOY_SECRET` y las variables `GESTOR_*`; retirar el webhook de GitHub y reglas asociadas.
3. Comprobar la versión de Node del servidor (≥ 20.19.0 o ≥ 22.12.0) si se compila allí.
4. `composer install --no-dev --optimize-autoloader` tras actualizar el lock (69 paquetes cambian), `npm ci && npm run build`, `optimize:clear` y recache.
5. (Opcional) Cabecera `X-Robots-Tag: noindex` en Nginx.

## Decisiones técnicas relevantes
- Autorización por permisos semánticos (Gates) con roles en `config/permissions.php`; sin paquetes externos.
- Explorador de bases de datos: lista de bloqueo (esquemas internos + base de la conexión activa), PK simple obligatoria para escribir, validación por tipo en `ColumnValue`, paginación sin `COUNT`.
- Backups, Docker y Cloudflare siguen siendo los de antes de este plan, salvo las correcciones de D5.

## Archivos modificados en esta ejecución
- Dependencias: `composer.lock`, `package-lock.json` (y `composer.json`/`package.json`/`tsconfig.json` de fases 1D previas).
- D4: `resources/views/layouts/app.blade.php`, `tests/Feature/NoIndexTest.php`.
- D5: `app/Http/Controllers/DomainController.php`, `app/Http/Controllers/DashboardController.php`, `app/Domain/Docker/DockerSocketClient.php`, `resources/views/dashboard/domains.blade.php`, `resources/views/dashboard/home.blade.php`, `resources/views/dashboard/metrics.blade.php`, `tests/Feature/AuditFixesTest.php`.
- Documentación: este archivo.

## Fases 2-4 — archivos nuevos o modificados
- 2A: `app/Domain/Integrations/*`, `app/Domain/Audit/AuditLogger.php`.
- 2B: `app/Domain/Ovh/*`, `OvhController`, `OvhRebootRequest`, `dashboard/ovh.blade.php`, `config/services.php`, permisos `ovh.*`.
- 2C: `app/Domain/Docker/DockerManager.php`, `DockerSocketClient`, `DockerController`, `docker-confirm.blade.php`, `modules/show.blade.php`.
- 2D: `DatabaseDumper`, `BackupService`, `PruneBackups`, `CreateBackup` (job), `DashboardController`, `config/backup.php`, `dashboard/backup.blade.php`.
- 2E: `app/Domain/Cloudflare/CloudflareClient.php`, `CloudflareRecordRequest`, `DomainController`, `dashboard/domains*.blade.php`, `dashboard/partials/dns-fields.blade.php`.
- 3: `SystemMetricsCollector`, `ThresholdEvaluator`, `AlertService`, `CheckUptime`, `CollectSystemMetrics`, `PruneMonitoringData`, `config/monitoring.php`, `routes/console.php`.
- Pruebas nuevas: `OvhTest`, `DockerActionsTest`, `CloudflareDnsTest`, `BackupTest`, `MonitoringTest`, `AuditLoggerTest`.
- Documentación: `README.md`, `.env.example`, `docs/*`.

No se han ejecutado migraciones: las pruebas usan SQLite en memoria. Fases 2-4 **no añaden migraciones**.

## Fase 6 — correcciones de la auditoría de la Fase 5
Estado: **implementadas y probadas localmente (PHP 8.2.12, SQLite, simulaciones)**. Nada de lo siguiente está validado en entorno real.

| Id | Corrección | Prueba |
| --- | --- | --- |
| A-01 | Docker protege por defecto los contenedores con la etiqueta `rogerlab.protected=true` y el propio contenedor del panel (si es detectable); `/docker` avisa cuando `DOCKER_PROTECTED_CONTAINERS` está vacío; protegidos sin botones de parada/reinicio | `DockerActionsTest` |
| A-02 | Cloudflare: Editar solo para A/AAAA/CNAME/MX/TXT; el tipo es inmutable (se compara con el tipo real de Cloudflare antes de escribir) | `CloudflareDnsTest` |
| M-01 | Actualización con `PATCH` solo con los campos modificados; sin cambios no hay llamada | `CloudflareDnsTest` |
| M-02 | Proxy exige TTL 1; el nombre debe pertenecer a la zona (requiere `Zone · Read` en el token) | `CloudflareDnsTest` |
| M-03 | `building-*` y `dump-*` excluidos de listado, descarga y retención; los restos de más de 24 h se eliminan en `backup:prune` | `BackupTest` |
| M-04 | Verificación con bloqueo (una a la vez) y sin límite de tiempo de PHP | `BackupTest` |
| M-05 / B-07 | Ficheros ilegibles omitidos y contados en el manifiesto; enlaces simbólicos no seguidos; manifiesto sin rutas del servidor; nombres reservados; subidas con 0600 | `BackupTest` (2 pruebas se omiten en Windows) |
| M-06 / B-06 | Auditoría previa estricta (`attempt`) y resultado enlazado (`attempt_id`); si no se puede auditar, la operación no se ejecuta (OVH, Docker, Cloudflare, encolar y descargar backups); `user_id` propagado al job; modelo de solo alta; IP en el contexto; retención de auditoría desactivada por defecto; vocabulario `attempt`/`success`/`failed` | `AuditLoggerTest`, `OvhTest`, `DockerActionsTest`, `CloudflareDnsTest`, `BackupTest` |
| M-07 | Bloqueo por VPS (5 min) frente al doble reinicio, liberado si OVH rechaza; `/auth/time` fallido no se cachea | `OvhTest` |
| M-08 | `triggered_at` se conserva mientras la alerta siga abierta; uptime exige `UPTIME_FAILURE_THRESHOLD` (3) fallos consecutivos; envío síncrono y `notified_at` solo si se entrega; reintento aplazado 10 min tras un fallo | `MonitoringTest` |
| M-09 | Acciones Docker solo sobre contenedores presentes en la última captura y con captura de menos de 15 min | `DockerActionsTest` |
| M-10 | Documentación y estados rebajados a "probado solo con simulaciones" | — |
| B-01..B-05, B-08 | Id inválido no se audita tal cual; validación de reboot con mensaje en la vista; `logs()` de Docker eliminado; `backup:run` audita; `onchange` inline sustituido por `data-auto-submit` (TypeScript); fin de línea normalizado | varios |

### Limitaciones que permanecen
- La protección de la tabla `activity_logs` frente a SQL directo exige permisos del usuario de BD (solo `INSERT`/`SELECT` para la aplicación): **no comprobado**.
- `Cache::lock` necesita un almacén de caché con bloqueos (en `database`, la tabla `cache_locks`). El entorno local no la tiene: **comprobar en el servidor**.
- Con `RETENTION_AUDIT_DAYS=0` la tabla de auditoría crece sin límite hasta que se defina una política de archivado.
- Los avisos de alertas dependen del correo SMTP, que no se ha probado.

## Fase 6C — hallazgos altos N-01, N-02 y N-03 (Fase 6B)
Estado: **implementado y probado localmente** (PHP 8.2.12, SQLite en memoria). Nada validado en PHP 8.3, MariaDB ni Linux reales.

| Id | Corrección | Prueba |
| --- | --- | --- |
| N-01 | `App\Domain\Locking\OperationLock`: falla cerrado (`LockBusyException`, `LockUnavailableException`) si el almacén no admite bloqueos (`null`, `array` fuera de pruebas), falta `cache_locks` o hay error de conexión. Usado en reinicio OVH, verificación y creación de backups. El reinicio OVH cierra el intento de auditoría como `failed` ante cualquier excepción (incluidas inesperadas). `withoutOverlapping` del scheduler con caducidad en minutos. Comando `ops:check-locks` | `LockingTest` |
| N-02 | El bloqueo `backup.create` (3700 s) está en `BackupService::create`, así que cubre job, consola y reentregas. `CreateBackup`: `tries=1`, `failOnTimeout`, `timeout=3600`; `retry_after` por defecto 3720 s (database, redis, beanstalkd) | `LockingTest` |
| N-03 | Rol `viewer` retirado; solo `admin`. Roles desconocidos sin permisos | `RolePermissionsTest` (config real) |

Decisión N-01: se mantiene `CACHE_STORE=database`. La migración histórica `0001_01_01_000001_create_cache_table` ya crea `cache` y `cache_locks`; no hay migración nueva. En un VPS único con varios procesos (FPM, worker, scheduler) el bloqueo en BD es atómico (clave primaria). Redis sería la alternativa si hubiera contención alta.

Pasos manuales en producción: comprobar `php artisan ops:check-locks`; si falla por tablas ausentes, revisar y aplicar la migración pendiente (`php artisan migrate --pretend` antes, y con copia previa), y confirmar que `DB_QUEUE_RETRY_AFTER`, si está definida en `.env`, es mayor que 3600. Reiniciar los workers tras desplegar (`queue:restart`).

Limitaciones: la concurrencia real entre procesos no se ha probado (las pruebas simulan el segundo proceso reteniendo el bloqueo); las pruebas con mocks son `test_simulated_connection_failure_while_acquiring_is_translated`; el bloqueo de `database` sobre MariaDB real no está validado.

## Fase 6D — hallazgos N-04 a N-08 (Fase 6B)
Estado: **implementado y probado localmente** (PHP 8.2.12, SQLite en memoria, `Http::fake` y clientes falsos). Nada validado con Docker ni Cloudflare reales.

| Id | Corrección | Prueba |
| --- | --- | --- |
| N-04 | La protección fiable es explícita (nombres y etiqueta). El hostname queda como mejora de mejor esfuerzo y documentada como no fiable; aviso permanente mientras `DOCKER_PROTECTED_CONTAINERS` esté vacío (en `/docker` y en la confirmación) y aviso de nombres sin coincidencia | `DockerActionsTest` |
| N-05 | Se normalizan y comprueban todos los nombres (`Names[]`), sin mayúsculas ni barra inicial; misma lógica en backend e interfaz | `DockerActionsTest` |
| N-06 | Borrado DNS: página de confirmación y nombre escrito comparado en servidor con el nombre real; sin campo oculto `confirm` | `CloudflareDnsTest` |
| N-07 | `RecordComparator`: comparación semántica (nombres, IP por forma binaria, CNAME/MX, TXT con comillas devueltas por la API); lo enviado es lo escrito | `CloudflareDnsTest` |
| N-08 | `AuditLogger::perform()`: intento estricto, cierre `failed`/`success` único, excepción original intacta, sin filtrar mensajes internos; log crítico si no se puede guardar el resultado; `audit:orphans` | `AuditClosureTest` |

Flujos migrados a `perform()`: reinicio OVH, acciones Docker, altas/ediciones/borrados DNS, encolado y descarga de backups, job `CreateBackup` y `backup:run`. Siguen registrando solo el resultado (sin intento previo): subida y verificación de backups y `backup:prune`.

Pendiente de comprobar con servicios reales: representación de TXT/IPv6 en Cloudflare (la comparación es tolerante pero no verificada), `Names`/`Labels` reales del Engine API de Docker, y el comportamiento de `audit:orphans` sobre MariaDB (JSON de `context`).
