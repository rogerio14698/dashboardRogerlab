# Rogerlab Dashboard

Panel privado de administración y monitorización de un servidor Linux. Está construido con Laravel 12, Blade, SCSS, TypeScript (Vite) y MariaDB/MySQL.

> Este README describe únicamente lo que existe hoy en el repositorio. Lo previsto pero no implementado figura en [Estado de los módulos](#estado-de-los-módulos) y en [Limitaciones conocidas](#limitaciones-conocidas).

## Requisitos

- PHP 8.3 o superior (`composer.json` lo exige).
- Composer.
- Node.js 20.19.0 o posterior de la serie 20, o 22.12.0 o posterior (exigido por Vite 7 y `sass-embedded`), y npm.
- MariaDB/MySQL.
- Extensiones PHP `zip`, `pdo_mysql` y `openssl`.
- Acceso de lectura al socket Docker solo en el servidor que monitoriza contenedores.

## Instalación local

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install
npm run build
```

En Windows, usa `Copy-Item .env.example .env` en lugar de `cp`.

`php artisan migrate` de este bloque es solo para tu entorno **local**. En producción las migraciones se ejecutan siempre **a mano**, tras revisar las pendientes y con copia previa: ningún script de Composer, webhook ni tarea las lanza (ver [docs/despliegue-manual.md](docs/despliegue-manual.md)). `composer setup` tampoco migra.

Para crear el usuario administrador inicial en un entorno **local**, define `ADMIN_EMAIL` y `ADMIN_PASSWORD` (mínimo 12 caracteres) en `.env` y ejecuta `php artisan db:seed`. El seeder busca el usuario por ese correo, le asigna el rol `admin` y **si ya existe, le restablece la contraseña**. No lo ejecutes en producción salvo que quieras ese efecto, y registra también los subdominios de `MONITORED_SUBDOMAINS`.

Nunca subas `.env` al repositorio ni copies sus secretos en documentación, logs, capturas o respuestas HTTP.

## Ejecución local

```bash
php artisan serve
npm run dev
php artisan queue:work
php artisan schedule:work
```

- `queue:work` es necesario para generar backups: sin worker, el panel encola el trabajo pero no se crea ningún ZIP.
- `schedule:work` ejecuta las recolecciones periódicas de `routes/console.php`.
- `composer dev` arranca servidor, cola, logs y Vite a la vez (usa `npx concurrently`, que se descarga al ejecutarlo; no es una dependencia del proyecto).

## Dependencias

- **Composer (producción):** `laravel/framework` 12, `laravel/fortify` (con sus dependencias de passkeys y WebAuthn, hoy desactivadas) y `laravel/tinker`.
- **Composer (desarrollo):** `phpunit/phpunit`, `fakerphp/faker`, `mockery/mockery`, `nunomaduro/collision`, `laravel/pail` y `laravel/pint`.
- **npm (todas de desarrollo):** `vite`, `laravel-vite-plugin`, `sass-embedded` y `typescript`.

## Variables de entorno

Solo se listan los nombres; los valores van en `.env` y nunca en el repositorio. [.env.example](.env.example) contiene el punto de partida.

| Área | Variables |
| --- | --- |
| Aplicación y base de datos | `APP_*`, `DB_*`, `SESSION_*`, `QUEUE_CONNECTION`, `CACHE_STORE` |
| Administrador inicial | `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` |
| Monitorización | `SERVER_IP`, `MONITORED_SUBDOMAINS`, `ALERT_RAM_THRESHOLD`, `ALERT_DISK_THRESHOLD`, `ALERT_COOLDOWN_MINUTES` |
| Docker | `DOCKER_SOCKET`, `DOCKER_PROTECTED_CONTAINERS` |
| n8n | `N8N_BASE_URL`, `N8N_API_KEY` |
| Cloudflare | `CLOUDFLARE_API_TOKEN`, `CLOUDFLARE_ZONE_ID`, `CLOUDFLARE_ALLOWED_ZONES` |
| OVHcloud | `OVH_ENDPOINT`, `OVH_APPLICATION_KEY`, `OVH_APPLICATION_SECRET`, `OVH_CONSUMER_KEY` |
| Backup | `BACKUP_DB_*` (volcado lógico), `BACKUP_RETENTION_DAYS`, `BACKUP_KEEP_LAST`, `BACKUP_WEB_PATH`, `BACKUP_DOCKER_VOLUMES_PATH`, `BACKUP_SSL_PATH`, `BACKUP_CRON_PATH`, `BACKUP_CRONTAB_PATH`, `BACKUP_USER_CRONTABS_PATH`, `BACKUP_PASSWD_PATH`, `BACKUP_SSH_PATH`, `BACKUP_MAX_SIZE_MB` |
| Alertas y retención | `UPTIME_FAILURE_THRESHOLD`, `MONITOR_DISK_PATHS`, `RETENTION_*_DAYS` (ver [.env.example](.env.example)) |
| Google Drive (solo estado, ver Backup) | `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_FOLDER_ID`, `GOOGLE_DRIVE_REFRESH_TOKEN` |

`GITHUB_DEPLOY_SECRET` ya no se usa. Si existe en algún `.env`, debe retirarse (ver [docs/despliegue-manual.md](docs/despliegue-manual.md)). Las variables `GESTOR_DB_*` y `GESTOR_UPLOAD_BASE_PATH` del antiguo Gestor de contenido tampoco se usan y pueden retirarse del `.env` del servidor.

## Arquitectura

- **Rutas web** (`routes/web.php`): todo el panel está bajo el middleware `auth`; solo `/login` es público. No existe `routes/api.php`: la aplicación no expone API HTTP.
- **Lógica de negocio** en `app/Domain`, con contratos intercambiables registrados en `AppServiceProvider`:
  - `SystemMetrics`: lectura local de procfs y carga del host.
  - `Docker`: cliente sobre `DOCKER_SOCKET`.
  - `Uptime`: comprobación HTTP de los subdominios monitorizados.
  - `Seo`: robots, sitemap y metadatos básicos.
  - `N8n`: cliente REST autenticado con `N8N_API_KEY`.
  - `Alerts`: fingerprint, cooldown y notificación por correo.
  - `Backup`: fuentes, ZIP, nombres, subidas y descargas.
- **Tareas periódicas** (`routes/console.php`): `monitor:system` (1 min), `monitor:uptime` (5 min), `monitor:seo` (15 min), `monitor:docker` (5 min) y `monitor:n8n` (10 min), más `monitor:prune` (04:00, retención del histórico) y `backup:prune` (04:30, retención de backups). Los comandos `monitor:system` y `monitor:uptime` generan alertas por correo (RAM, disco, subdominio caído). Guardan instantáneas en base de datos que el panel lee después.
- **Colas**: `app/Jobs/CreateBackup.php` genera los backups fuera de la petición HTTP.
- **Frontend**: Blade + SCSS (`resources/scss`) + TypeScript (`resources/ts`) compilados con Vite. No se usa Inertia, React ni Tailwind.
- **Autenticación**: Laravel Fortify gestiona login, logout y recuperación de contraseña (`config/fortify.php`; vistas en `resources/views/auth`). Solo está habilitada la recuperación de contraseña; perfil, 2FA y passkeys están desactivados.
- **Autorización**: permisos semánticos (`app/Domain/Authorization/Permission.php`) asignados a roles en `config/permissions.php`. Cada permiso es un Gate con su mismo nombre (`database.manage`, `backup.view`…) y se exige en el servidor mediante `can:<permiso>` en `routes/web.php`, en los controladores (`MonitoringModuleController`) o en Form Requests. Un usuario sin rol no tiene ningún permiso. Detalle en [docs/autenticacion.md](docs/autenticacion.md).

## Estado de los módulos

| Módulo | Ruta | Estado |
| --- | --- | --- |
| Inicio | `/dashboard` | Accesos a los módulos; la actividad reciente está vacía. |
| Métricas | `/metrics` | Resumen de las últimas instantáneas guardadas por los comandos `monitor:*`. |
| Sistema, Docker, Uptime, SEO, n8n | `/system-metrics`, `/docker`, `/uptime`, `/seo`, `/n8n` | Lectura de las últimas instantáneas. Docker permite iniciar, detener y reiniciar contenedores (`docker.manage`, confirmación en dos pasos, auditoría previa obligatoria; protección por etiqueta `rogerlab.protected=true` y `DOCKER_PROTECTED_CONTAINERS` —todos los nombres, sin distinguir mayúsculas—; la detección por hostname del propio panel no es fiable; solo sobre la última captura). |
| Domains | `/domains` | Gestión de registros DNS A, AAAA, CNAME, MX y TXT en las zonas autorizadas (edición con `PATCH`, tipo inmutable, otros tipos en solo lectura), con paginación, validación, borrado con página de confirmación y nombre escrito, y auditoría. El token necesita Zone · Read. Requiere `cloudflare.manage` para escribir. |
| OVHcloud | `/ovh` | Estado del VPS y servicios; reinicio con `ovh.manage`, confirmación escrita y límite de frecuencia. |
| Database | `/data-base` | Explorador de MariaDB con alta, edición y borrado de filas con clave primaria. |
| Backup | `/backup` | Generación en cola con volcado lógico de la base de datos, verificación de integridad (ZIP + SHA-256), descarga, subida y retención. **No hay restauración automática**: ver [docs/backups.md](docs/backups.md). |
| Auditoría | tabla `activity_logs` | Solo alta desde la aplicación; intento previo obligatorio y resultado enlazado en Docker, Cloudflare, OVH y backups (sin secretos). No hay pantalla de consulta ni purga por defecto. |
| Usuarios y roles | — | No implementado: un único rol `admin`. |

## Backup

La pantalla `/backup` permite:

1. Seleccionar fuentes del servidor definidas en `config/backup.php`.
2. Indicar un nombre opcional (letras, números, espacios, `_` y `-`).
3. Encolar la generación de un ZIP; el POST responde de inmediato.
4. Descargar el último ZIP cuando el worker termine.
5. Subir un ZIP como punto de retorno. Se valida pero **no se extrae ni se restaura**.
6. Elegir el `.env` de cada proyecto de primer nivel bajo `BACKUP_WEB_PATH`.

Sin nombre, el archivo se llama `rogerlab-YYYYMMDD-HHmmss-pesoMB.zip` y se guarda en `storage/app/private/backups`.

También puede ejecutarse desde la consola con `php artisan backup:run <fuente...>` o `--all`. Los backups pueden contener `.env`, claves SSH y bases de datos: trátalos como material sensible y no los ejecutes contra producción como parte de pruebas.

Se excluyen `/var/log`, `/var/cache`, `/var/tmp`, `/var/lib/docker/overlay2` y `/var/lib/docker/containers`.

### Permisos

El usuario del worker debe poder leer las fuentes seleccionadas y escribir en `storage/app/private/backups`. No uses `chmod 777`: concede el mínimo necesario mediante usuario/grupo del servicio o ACL.

### Google Drive

Hoy el panel solo **muestra** si hay credenciales de Drive configuradas. **No existe subida a Drive**. Una futura implementación necesitará OAuth con `GOOGLE_DRIVE_REFRESH_TOKEN`; el ID de carpeta y el Client ID/Secret no bastan.

### Diagnóstico de un 502 al generar backups

Comprueba que hay un worker persistente y revisa, en el servidor, `storage/logs/laravel.log`, el log de PHP-FPM, el log de errores de Nginx y la memoria/disco disponibles. La generación pesada nunca debe ejecutarse dentro de la petición HTTP.

## Pruebas y validación local

```bash
php artisan test
php artisan route:list
php artisan view:cache
npm run build
npx tsc --noEmit
```

`npx tsc --noEmit` comprueba los tipos de `resources/ts`; `npm run build` no los comprueba.

`phpunit.xml` fuerza SQLite en memoria; las pruebas no deben tocar la base de datos del `.env`.

## Despliegue

El despliegue es **exclusivamente manual**. No existen webhooks, rutas HTTP ni tareas que hagan `git pull`, migraciones o comandos del sistema como respuesta a un push o a una petición. El procedimiento y la lista de configuración externa que debe retirarse están en [docs/despliegue-manual.md](docs/despliegue-manual.md).

## Limitaciones conocidas

- La auditoría solo se guarda en base de datos (sin pantalla de consulta). Solo existe el rol `admin`; un usuario sin rol o con un rol no definido no tiene ningún permiso. No hay interfaz para gestionar usuarios ni roles.
- No hay restauración de backups.
- CPU y discos se leen del host Linux; sin `/proc` (p. ej. Windows) se muestran como «Sin datos». La red no se recopila todavía.
- Los bloqueos (reinicio OVH, verificación y creación de backups, `withoutOverlapping` del scheduler) usan la caché: con `CACHE_STORE=database` hacen falta las tablas `cache` y `cache_locks` (migración `0001_01_01_000001_create_cache_table`). Si no hay bloqueo, esas operaciones **no se ejecutan**. Comprobar con `php artisan ops:check-locks`.
- Las integraciones OVH y Cloudflare, el volcado con `mariadb-dump` y el correo SMTP no se han probado contra servicios reales (ver [docs/validacion-final.md](docs/validacion-final.md)).
- Fortify mantiene registradas las rutas `user/confirm-password` y `user/confirmed-password-status` (requieren sesión) sin pantalla propia. 2FA, passkeys, cambio de contraseña y edición de perfil están desactivados hasta que tengan interfaz.
- Los mensajes de error de autenticación (credenciales, bloqueo, token) son los de Laravel en inglés; la interfaz está en español.
- El módulo Database excluye los esquemas internos de MariaDB y la base de datos del propio dashboard (la de la conexión activa de Laravel, `App\Domain\Database\DatabaseAccess`), pero puede explorar y editar el resto de bases visibles para el usuario de MariaDB, que no tiene lista de tablas permitidas. Editar y eliminar filas exige una clave primaria de una sola columna (las tablas con clave compuesta o sin clave son de solo lectura), y cada operación se ejecuta en una transacción que garantiza una única fila. Los valores se validan en el servidor según el tipo real de cada columna (enteros con rango y UNSIGNED, DECIMAL, fechas, ENUM/SET, longitudes, JSON), se excluyen las columnas generadas y las binarias no son editables. La búsqueda actúa solo sobre columnas de texto (máx. 100 caracteres, `LIKE` escapado), la paginación se hace en base de datos sin `COUNT` (25 por página; también 50 o 100 con `per_page`) con orden fijo por clave primaria, los valores largos y binarios se recortan en la consulta y la eliminación pide confirmación indicando base, tabla y clave. Sin una clave primaria simple la tabla es de solo lectura y se ordena por sus columnas ordenables.
- Algunas acciones de la interfaz (`Hacer Snapshot completo del servidor` en `/metrics` y un acceso de la pantalla de inicio) son enlaces `#` sin funcionalidad.
