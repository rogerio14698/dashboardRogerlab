# Integraciones externas

Todas usan `App\Domain\Integrations\IntegrationHttp`: timeout 10 s (conexión 5 s), errores traducidos a mensajes seguros y logs sin secretos. Ninguna se ha probado todavía contra el servicio real.

## Cloudflare (`/domains`)

- Token de API con permiso mínimo `Zone · DNS · Edit` solo sobre las zonas necesarias. Nunca la clave global.
- `CLOUDFLARE_ZONE_ID` (y opcionalmente `CLOUDFLARE_ALLOWED_ZONES`, lista separada por comas) define las **únicas** zonas gestionables.
- Tipos: A, AAAA, CNAME, MX, TXT. TTL 1 (automático) o 60–86400. Proxy solo en A/AAAA/CNAME.
- El token necesita además **Zone · Read** para comprobar que el nombre del registro pertenece a la zona (se cachea una hora); sin él las altas y ediciones se rechazan.
- Edición con `PATCH` y solo los campos modificados. Solo se pueden editar A, AAAA, CNAME, MX y TXT; el tipo no se puede cambiar, y los demás tipos de la zona (CAA, NS, SRV…) se muestran en solo lectura. Con proxy activo el TTL debe ser 1.
- Escritura exige `cloudflare.manage`; el borrado, confirmación; todo se audita. Si Cloudflare no devuelve `success: true`, el panel informa del error y no simula éxito.

## OVHcloud (`/ovh`)

- API oficial: firma `$1$` + SHA-1 con desfase de hora (`/auth/time`). `OVH_ENDPOINT` solo admite `eu.api.ovh.com`, `ca.api.ovh.com` y `api.us.ovhcloud.com`.
- Operaciones: listar VPS y servicios (`ovh.view`) y reiniciar un VPS de la cuenta (`ovh.manage`, nombre escrito, límite 3 cada 10 min, bloqueo de 5 min por VPS contra el doble reinicio, auditoría previa obligatoria).
- Consumer Key con permisos mínimos: `GET /vps*`, `GET /services*`, `POST /vps/*/reboot`.

## Docker

- Acceso al socket (`DOCKER_SOCKET`) = privilegios elevados sobre el host. Solo `start`, `stop` y `restart` de contenedores existentes (id hexadecimal validado), con confirmación y auditoría.
- Protección **explícita y fiable**: nombres en `DOCKER_PROTECTED_CONTAINERS` (se comparan **todos** los nombres del contenedor, sin distinguir mayúsculas ni barra inicial) y la etiqueta `rogerlab.protected=true`. Lista siempre el panel, la base de datos y los servicios críticos. Mientras `DOCKER_PROTECTED_CONTAINERS` esté vacío, `/docker` y la página de confirmación muestran un aviso permanente; también se avisa de nombres que no coinciden con ningún contenedor (erratas).
- Detección automática del propio panel por hostname: **mejor esfuerzo, no fiable**. Solo actúa si el hostname es el id corto de 12 caracteres del contenedor (valor por defecto de Docker) y coincide con un contenedor real; no detecta `hostname:` personalizado, `network_mode: host`, un panel fuera de Docker ni un worker/FPM en otro contenedor. Nunca sustituye a la protección explícita.
- Las acciones solo se ofrecen para contenedores de la última captura (menos de 15 min); el servidor vuelve a comprobar contra Docker.
- `DOCKER_PROTECTED_CONTAINERS` lista nombres que nunca se detienen ni reinician desde el panel (incluye aquí el propio panel y la base de datos).

## n8n

Solo lectura de ejecuciones (`N8N_BASE_URL`, `N8N_API_KEY`).

## Correo

Las alertas y la recuperación de contraseña usan el `MAIL_*` configurado. Las alertas se envían de forma síncrona: `notified_at` solo se marca si se entrega, y un fallo no interrumpe la monitorización (reintento tras 10 minutos). Uptime alerta tras `UPTIME_FAILURE_THRESHOLD` fallos consecutivos.

## Auditoría

`activity_logs` es de solo alta desde la aplicación. Operaciones sensibles: `attempt` (obligatorio, si falla no se actúa) y después `success` o `failed` enlazado por `attempt_id`. El cierre lo garantiza `AuditLogger::perform()`: ante cualquier excepción registra `failed` (solo mensaje de `IntegrationException`; del resto, únicamente la clase) y relanza la original. Si la operación ya se ejecutó y no se pudo guardar el resultado, queda un log crítico y un intento sin resultado, listable con `php artisan audit:orphans`. No se purga por defecto (`RETENTION_AUDIT_DAYS=0`).
