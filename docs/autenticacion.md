# Autenticación, autorización y recuperación de contraseña

## Autenticación

- Laravel Fortify gestiona `/login`, `/logout`, `/forgot-password` y `/reset-password`. No hay registro público.
- Inicio de sesión limitado: 5 intentos por minuto por correo+IP y 20 por minuto por IP (`App\Providers\FortifyServiceProvider`), además del bloqueo propio de Fortify tras 5 fallos. Superado el límite responde `429`, incluso con la contraseña correcta. Todas las rutas de Fortify añaden `throttle:30,1`.
- El error de credenciales es el mismo para una contraseña incorrecta y para un correo inexistente.
- La sesión se regenera al iniciar sesión y se invalida al cerrarla. Al restablecer la contraseña se cierran las demás sesiones de esa cuenta si `SESSION_DRIVER=database`.
- Las rutas privadas usan el middleware `auth`; un invitado es redirigido a `/login`.

## Permisos y roles

Los permisos están en [Permission.php](../app/Domain/Authorization/Permission.php) y los roles en [config/permissions.php](../config/permissions.php). Hoy solo existe el rol `admin`, con todos los permisos. `users.role` es una columna que **no es asignable en masa**; un usuario con rol `NULL` o desconocido no tiene permisos y recibe `403`.

| Permiso | Operaciones que protege |
| --- | --- |
| `dashboard.view` | `/dashboard` |
| `monitoring.view` | `/metrics`, `/system-metrics`, `/uptime` |
| `docker.view` | `/docker` (solo lectura) |
| `docker.manage` | Iniciar, detener y reiniciar contenedores |
| `ovh.view` | `/ovh` (consulta) |
| `ovh.manage` | Reiniciar el VPS en OVHcloud |

Rol definido en `config/permissions.php`: solo `admin` (todos los permisos). El rol `viewer` se retiró: incluía `database.view`, que permite leer otras bases de datos del servidor, y no hay gestión de usuarios que lo justifique. Un usuario sin rol o con un rol no definido (incluido `viewer`) no tiene ningún permiso. Un rol de solo lectura requiere un diseño expreso (qué se puede ver y qué no) junto con la gestión de usuarios.

| `n8n.view` | `/n8n` |
| `seo.view` | `/seo` |
| `database.view` | `/data-base` (explorar) |
| `database.manage` | Insertar, editar y borrar filas |
| `backup.view` | `/backup` (ver estado) |
| `backup.manage` | Crear, subir, verificar y **descargar** copias (pueden contener secretos) |
| `cloudflare.view` | `/domains` (listado) |
| `cloudflare.manage` | Crear, editar y eliminar registros DNS |
| `system.manage`, `seo.manage`, `users.manage` | **Reservados**: aún no existe ninguna operación que los use |

Para añadir un rol, agrega una entrada en `config/permissions.php`. Todo permiso nuevo debe declararse en `Permission`; toda ruta nueva debe exigir su permiso en el servidor, no solo ocultar el enlace en Blade.

## Recuperación de contraseña

Usa el broker nativo de Laravel (`auth.passwords.users`): token hasheado en `password_reset_tokens`, de un solo uso, caducidad de 60 minutos y una solicitud por minuto y usuario. La respuesta a la solicitud es idéntica exista o no el correo. La nueva contraseña exige 12 caracteres como mínimo.

El correo sale por la configuración `MAIL_*` del entorno; este repositorio no contiene credenciales SMTP.

### Comprobación manual del envío real (en el servidor)

1. Verifica que `.env` tiene `MAIL_MAILER=smtp`, el host, el puerto, el usuario y la contraseña correctos, un `MAIL_FROM_ADDRESS` autorizado por el proveedor y `APP_URL` con el dominio público con HTTPS: el enlace del correo se construye con `APP_URL`.
2. Tras cambiar `.env`, vuelve a generar la caché de configuración.
3. Abre `/forgot-password`, introduce el correo del administrador y comprueba que llega el mensaje, que el enlace abre `/reset-password/...` y que la nueva contraseña permite entrar.
4. Si no llega, revisa `storage/logs/laravel.log` y el registro del proveedor SMTP. Ningún log debe contener contraseñas.

Las pruebas automáticas usan `Notification::fake()` y no envían correo real.

## Pasos manuales al desplegar esta fase

1. Revisar y ejecutar a mano la migración `2026_12_11_000001_add_role_to_users_table.php`:
   - Si exactamente un usuario coincide con `ADMIN_EMAIL` (sin distinguir mayúsculas), ese usuario recibe `admin`.
   - Si no hay usuarios, se añade la columna sin asignar ningún administrador.
   - Si hay usuarios pero no hay exactamente una coincidencia (ninguna, varias o `ADMIN_EMAIL` vacío), la migración **aborta antes de modificar la tabla** con un mensaje que pide definir `ADMIN_EMAIL`.
   - El rol nunca se concede automáticamente por ser el único usuario, ni por defecto.

   Si la migración no se ejecuta o no asigna el rol, nadie podrá usar el panel (todo devuelve `403`).
2. Comprobar `SELECT email, role FROM users` y, si hace falta, asignar el rol manualmente.
3. Fijar `SESSION_SECURE_COOKIE=true` y `SESSION_DRIVER=database` si el sitio se sirve solo por HTTPS.
4. Ejecutar `php artisan optimize:clear` y volver a cachear configuración tras el despliegue.
5. Quitar de `.env` cualquier `GITHUB_DEPLOY_SECRET` pendiente (ver [despliegue manual](despliegue-manual.md)).

## Mejoras futuras (no habilitadas)

- Autenticación en dos pasos y passkeys: están desactivadas porque no hay interfaz ni migraciones.
- Cambio de contraseña y edición de perfil autenticados.
- Verificación de correo, gestión de usuarios y roles, auditoría de actividad, mensajes en español.
