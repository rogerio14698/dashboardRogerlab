# Despliegue manual de Rogerlab Dashboard

El despliegue es **exclusivamente manual**. Este documento describe el procedimiento para que lo ejecute una persona con acceso autorizado al servidor. Ninguna herramienta, ruta HTTP, webhook ni asistente automático debe ejecutarlo.

> Los comandos de este documento no se han ejecutado ni validado contra ningún servidor desde el repositorio. Revísalos y adáptalos antes de usarlos.

## Antes de desplegar

1. Comprueba en local, con el código que vas a publicar: `php artisan test`, `php artisan route:list`, `php artisan view:cache` y `npm run build`.
2. Revisa las migraciones nuevas (`database/migrations`) y decide si requieren copia previa de la base de datos.
3. Confirma que existe una copia reciente y verificada de la base de datos y del `.env`. Hoy la aplicación no tiene restauración automática: no la des por supuesta.
4. Comprueba que el worker de colas no está procesando un backup largo.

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

> `php artisan config:cache` hace que `env()` devuelva `null` fuera de `config/`. `GestionContenidoController` todavía usa `env()` directamente (ver README, limitaciones). Verifica el gestor de contenido tras cachear la configuración.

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
