# Despliegue manual de Rogerlab Dashboard

El despliegue es **exclusivamente manual**. Este documento describe el procedimiento para que lo ejecute una persona con acceso autorizado al servidor. Ninguna herramienta, ruta HTTP, webhook ni asistente automático debe ejecutarlo.

> Los comandos de este documento no se han ejecutado ni validado contra ningún servidor desde el repositorio. Revísalos y adáptalos antes de usarlos.

## Antes de desplegar

1. Comprueba en local, con el código que vas a publicar: `php artisan test`, `php artisan route:list`, `php artisan view:cache`, `npm run build` y `npx tsc --noEmit`.
2. Comprueba que el servidor tiene Node.js 20.19.0 o posterior (serie 20) o 22.12.0 o posterior si vas a compilar allí con `npm ci && npm run build`; con una versión anterior el build falla.
3. Revisa las migraciones nuevas (`database/migrations`) y decide si requieren copia previa de la base de datos. Las migraciones de producción se ejecutan siempre a mano; nada las lanza automáticamente.
4. Confirma que existe una copia reciente y verificada de la base de datos y del `.env`. Hoy la aplicación no tiene restauración automática: no la des por supuesta.
5. Comprueba que el worker de colas no está procesando un backup largo.

## Procedimiento

Ejecuta cada paso a mano y comprueba el resultado antes del siguiente. Ajusta la versión de PHP y las rutas a tu servidor.

```bash
cd <ruta-del-proyecto>
git fetch origin
git status
git pull --ff-only origin <rama>
composer install --no-dev --optimize-autoloader
npm ci && npm run build          # o sube `public/build` compilado en local
php artisan migrate --force      # solo si has revisado las migraciones pendientes
php artisan optimize:clear
php artisan config:cache
php artisan view:cache
php artisan queue:restart
```

`git pull --ff-only` evita fusiones inesperadas. No lo ejecutes si `git status` muestra cambios locales sin entender.

Después:

- Reinicia el worker (`queue:restart` lo hace reiniciar si lo gestiona Supervisor o systemd) y comprueba que sigue activo.
- Comprueba que el scheduler (`php artisan schedule:run` por cron cada minuto, o `schedule:work` bajo un gestor de procesos) sigue funcionando.
- Abre el panel, inicia sesión y revisa `storage/logs/laravel.log`.

> `php artisan config:cache` hace que `env()` devuelva `null` fuera de `config/`. Evita `env()` en el código de la aplicación y usa siempre `config()`.

## Migración destructiva: retirada del Gestor de contenido

La migración `2026_12_11_000002_drop_gestion_contenidos_table.php` **elimina definitivamente la tabla `gestion_contenidos`** y todos sus registros, incluidas las credenciales de conexión que pudieran estar guardadas en claro. Su `down()` solo recrea la estructura vacía; los datos no se recuperan.

Antes de ejecutar `php artisan migrate --force`:

1. Haz una copia de la base de datos y verifica que se puede leer. Si necesitas conservar la tabla, expórtala aparte.
2. Considera comprometidas las contraseñas que contuviera la tabla y rótalas en MariaDB si siguen en uso.
3. Retira del `.env` del servidor las variables `GESTOR_DB_DRIVER`, `GESTOR_DB_HOST`, `GESTOR_DB_PORT`, `GESTOR_DB_USERNAME`, `GESTOR_DB_PASSWORD` y `GESTOR_UPLOAD_BASE_PATH`, que ya no usa nada.
4. Despliega el código antes que la migración o en el mismo paso: el código nuevo ya no lee esa tabla. `gestorcontenido.rogerlab.es` puede seguir en `MONITORED_SUBDOMAINS` si quieres monitorizar esa web con Uptime.
5. Ejecuta `npm ci` (la dependencia `tinymce` ya no existe) y `npm run build`.

## Retirada del antiguo webhook de auto-despliegue

Hasta la Fase 0, `routes/api.php` exponía `POST /api/deploy`, que validaba una firma HMAC de GitHub y ejecutaba `git pull`, `artisan migrate --force` y comandos de caché. Esa ruta ha sido eliminada del código. El código ya no la sirve, pero la configuración externa sigue existiendo hasta que se retire a mano:

| Dónde | Qué retirar o comprobar |
| --- | --- |
| GitHub → repositorio → *Settings → Webhooks* | Eliminar el webhook cuyo *Payload URL* apunta a `/api/deploy` del dominio del dashboard. Revisar también *Recent Deliveries* por si hubo intentos. |
| `.env` del servidor y de cada entorno | Eliminar `GITHUB_DEPLOY_SECRET`. Ya no lo lee ninguna parte de la aplicación. |
| Valor del secreto | Considerarlo comprometido si se compartió o se usó en otro sitio; no reutilizarlo. |
| Servidor web / proxy (Nginx, Cloudflare WAF, reglas de firewall) | Quitar excepciones, reglas de allowlist o reglas de rate limit específicas de `/api/deploy` o de las IP de GitHub. |
| Sistema operativo del servidor | Revisar que el usuario de PHP-FPM no conserve permisos que solo servían al despliegue automático: credenciales o *deploy key* de Git, entradas `sudoers`, escritura sobre `.git`, y la propiedad del repositorio. |
| Caché del servidor | Tras desplegar este cambio, ejecutar `php artisan optimize:clear` y volver a cachear para que desaparezca la ruta cacheada y `services.github`. |
| Historial de Git | `.env` está en `.gitignore`; el historial solo contiene el nombre de la variable. Aun así, busca el valor real si alguna vez se pegó en un commit o incidencia. |

## Backup y restauración

La aplicación puede generar y descargar ZIP, pero **no incluye restauración**. Mientras no exista un procedimiento diseñado y probado, la restauración debe hacerse manualmente y fuera de la aplicación. Ver Limitaciones conocidas en el [README](../README.md).
