# Rogerlab Dashboard

Panel privado de administración y monitorización de un servidor Linux. Está construido con Laravel 12, Blade, SCSS, TypeScript (Vite) y MariaDB/MySQL.

> Este README describe únicamente lo que existe hoy en el repositorio. Lo previsto pero no implementado figura en [Estado de los módulos](#estado-de-los-módulos) y en [Limitaciones conocidas](#limitaciones-conocidas).

## Requisitos

- PHP 8.3 o superior (`composer.json` lo exige).
- Composer.
- Node.js 20 o superior y npm.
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
- `composer dev` arranca servidor, cola, logs y Vite a la vez.

## Variables de entorno

Solo se listan los nombres; los valores van en `.env` y nunca en el repositorio. [.env.example](.env.example) contiene el punto de partida.

| Área | Variables |
| --- | --- |
| Aplicación y base de datos | `APP_*`, `DB_*`, `SESSION_*`, `QUEUE_CONNECTION`, `CACHE_STORE` |
| Administrador inicial | `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` |
| Monitorización | `SERVER_IP`, `MONITORED_SUBDOMAINS`, `ALERT_RAM_THRESHOLD`, `ALERT_DISK_THRESHOLD`, `ALERT_COOLDOWN_MINUTES` |
| Docker | `DOCKER_SOCKET` |
| n8n | `N8N_BASE_URL`, `N8N_API_KEY` |
| Cloudflare | `CLOUDFLARE_API_TOKEN`, `CLOUDFLARE_ZONE_ID` |
| Gestor de contenido | `GESTOR_DB_DRIVER`, `GESTOR_DB_HOST`, `GESTOR_DB_PORT`, `GESTOR_DB_USERNAME`, `GESTOR_DB_PASSWORD`, `GESTOR_UPLOAD_BASE_PATH` |
| Backup | `BACKUP_WEB_PATH`, `BACKUP_MYSQL_PATH`, `BACKUP_DOCKER_VOLUMES_PATH`, `BACKUP_SSL_PATH`, `BACKUP_CRON_PATH`, `BACKUP_CRONTAB_PATH`, `BACKUP_USER_CRONTABS_PATH`, `BACKUP_PASSWD_PATH`, `BACKUP_SSH_PATH`, `BACKUP_MAX_SIZE_MB` |
| Google Drive (solo estado, ver Backup) | `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_FOLDER_ID`, `GOOGLE_DRIVE_REFRESH_TOKEN` |

`GITHUB_DEPLOY_SECRET` ya no se usa. Si existe en algún `.env`, debe retirarse (ver [docs/despliegue-manual.md](docs/despliegue-manual.md)).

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
- **Tareas periódicas** (`routes/console.php`): `monitor:system` (1 min), `monitor:uptime` (5 min), `monitor:seo` (15 min), `monitor:docker` (5 min) y `monitor:n8n` (10 min). Guardan instantáneas en base de datos que el panel lee después.
- **Colas**: `app/Jobs/CreateBackup.php` genera los backups fuera de la petición HTTP.
- **Frontend**: Blade + SCSS (`resources/scss`) + TypeScript (`resources/ts`) compilados con Vite. TinyMCE se carga desde `resources/ts/contentEditor.ts`. No se usa Inertia, React ni Tailwind.
- **Autenticación**: Laravel Fortify gestiona login, logout y recuperación de contraseña (`config/fortify.php`; vistas en `resources/views/auth`). Solo está habilitada la recuperación de contraseña; perfil, 2FA y passkeys están desactivados.
- **Autorización**: permisos semánticos (`app/Domain/Authorization/Permission.php`) asignados a roles en `config/permissions.php`. Cada permiso es un Gate con su mismo nombre (`database.manage`, `backup.view`…) y se exige en el servidor mediante `can:<permiso>` en `routes/web.php`, en los controladores (`GestionContenidoPolicy`, `MonitoringModuleController`) o en Form Requests. Un usuario sin rol no tiene ningún permiso. Detalle en [docs/autenticacion.md](docs/autenticacion.md).

## Estado de los módulos

| Módulo | Ruta | Estado |
| --- | --- | --- |
| Inicio | `/dashboard` | Accesos a los módulos; la actividad reciente está vacía. |
| Métricas | `/metrics` | Resumen de las últimas instantáneas guardadas por los comandos `monitor:*`. |
| Sistema, Docker, Uptime, SEO, n8n | `/system-metrics`, `/docker`, `/uptime`, `/seo`, `/n8n` | Solo lectura de las últimas instantáneas. Docker no ofrece acciones desde la interfaz. |
| Domains | `/domains` | Solo consulta de los registros `A` y `CNAME` de **una** zona (`CLOUDFLARE_ZONE_ID`). La gestión CRUD está pendiente. |
| Database | `/data-base` | Explorador de MariaDB con alta, edición y borrado de filas con clave primaria. |
| Gestor de contenido | `/gestor-contenido` | Registro de webs y edición de sus tablas (ver más abajo). |
| Backup | `/backup` | Generación en cola, descarga y subida de ZIP. No hay restauración. |
| Usuarios, permisos, auditoría | — | No implementado. |

## Gestor de contenido

Cada web se registra desde el formulario del módulo y se guarda en la tabla `gestion_contenidos` (nombre, base de datos, ruta de subida, driver, host, puerto, usuario y contraseña). Las credenciales de conexión para las webs nuevas se toman de las variables `GESTOR_DB_*` en el momento del registro; al conectar, la aplicación configura la conexión `gestor_web` con los datos guardados y lista las tablas de esa base. Desde ahí se pueden insertar filas, subir archivos (bajo `GESTOR_UPLOAD_BASE_PATH`) y desactivar la web.

Las variables `WEB_DB_<NOMBRE>_*` de versiones anteriores de esta documentación **no se utilizan**.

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
```

`phpunit.xml` fuerza SQLite en memoria; las pruebas no deben tocar la base de datos del `.env`.

## Despliegue

El despliegue es **exclusivamente manual**. No existen webhooks, rutas HTTP ni tareas que hagan `git pull`, migraciones o comandos del sistema como respuesta a un push o a una petición. El procedimiento y la lista de configuración externa que debe retirarse están en [docs/despliegue-manual.md](docs/despliegue-manual.md).

## Limitaciones conocidas

- Sin Cloudflare CRUD y sin auditoría de actividad. Existe un único rol (`admin`); no hay interfaz para gestionar usuarios ni roles.
- Los backups copian directamente `BACKUP_MYSQL_PATH` si se selecciona esa fuente: no es una copia consistente de MariaDB en caliente. Falta un volcado lógico.
- No hay restauración de backups.
- Los comandos `monitor:*` no tienen política de retención: las tablas históricas crecen sin límite.
- Fortify mantiene registradas las rutas `user/confirm-password` y `user/confirmed-password-status` (requieren sesión) sin pantalla propia. 2FA, passkeys, cambio de contraseña y edición de perfil están desactivados hasta que tengan interfaz.
- Los mensajes de error de autenticación (credenciales, bloqueo, token) son los de Laravel en inglés; la interfaz está en español.
- El módulo Database permite explorar y editar cualquier base visible para el usuario de MariaDB, incluida la propia del dashboard (usuarios, sesiones). Falta una lista de bases/tablas permitidas.
- `GestionContenidoController` usa `env()` fuera de `config/`, lo que no funciona con `php artisan config:cache`.
- La contraseña de las conexiones del gestor de contenido se guarda en claro en `gestion_contenidos`.
- Algunas acciones de la interfaz (`Hacer Snapshot completo del servidor` en `/metrics` y un acceso de la pantalla de inicio) son enlaces `#` sin funcionalidad.
