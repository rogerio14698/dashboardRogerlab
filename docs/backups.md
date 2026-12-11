# Copias de seguridad y restauración

Los backups pueden contener `.env`, claves y datos privados. Se guardan en `storage/app/private/backups` (directorio 0700, archivos 0600) y nunca se incluyen a sí mismos ni a copias anteriores.

## Qué hace el panel

- **Generación** (`/backup`, `php artisan backup:run`): en cola; ZIP con las fuentes elegidas. La base de datos se incluye como **volcado lógico** (`mariadb-dump --single-transaction --routines --triggers --events`) con un usuario dedicado `BACKUP_DB_USERNAME`. Ya no se copian los ficheros activos del motor (`/var/lib/mysql`).
- **Integridad**: junto a cada ZIP se guarda `<nombre>.zip.sha256`. La acción «Verificar integridad» comprueba que el ZIP es consistente, que tiene manifiesto y contenido y que coincide con el SHA-256. **Verificar no es restaurar**: no demuestra que el contenido arranque.
- **Ficheros de trabajo**: `building-*.zip` y `dump-*.sql` nunca se listan, descargan, verifican ni cuentan para la retención; `backup:prune` elimina los de más de 24 h (restos de un backup interrumpido).
- **Ficheros ilegibles**: se omiten y se cuentan en `backup-manifest.json` (`skipped_unreadable`) y en la auditoría; el backup no falla por ellos, pero **no los contiene**. Los enlaces simbólicos no se siguen y el manifiesto no incluye rutas del servidor.
- **Concurrencia**: solo un backup a la vez (bloqueo `backup.create` de 3700 s, también en consola); el job no se reintenta solo (`tries=1`) y `retry_after` (3720 s) supera su timeout. Sin bloqueo disponible, el backup no se inicia.
- **Verificación**: una sola a la vez (bloqueo); el SHA-256 guardado junto al ZIP detecta corrupción, **no manipulación** por quien pueda escribir en el directorio.
- **Retención**: `backup:prune` (diario, 04:30) elimina los backups generados con más de `BACKUP_RETENTION_DAYS` días, conservando siempre los `BACKUP_KEEP_LAST` más recientes. Los puntos de retorno subidos (`restore-point-*`) no se tocan.
- **Auditoría**: encolar y descargar exigen poder escribir antes la auditoría (si no, se cancelan); el job audita con el usuario que lo encoló. Subida, verificación y limpieza también quedan en `activity_logs`.
- **Sin probar**: `mariadb-dump` real (privilegios, motores MyISAM, binario ausente), backups de varios GB y los permisos del worker en el servidor.

## Usuario de base de datos para backups (manual, en el servidor)

Crea un usuario con permisos mínimos de lectura (por ejemplo `SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES` sobre la base a respaldar) y configúralo en `BACKUP_DB_*`. No reutilices el usuario de la aplicación.

## Restauración: NO implementada en el panel

El panel no restaura backups. Es una decisión consciente: una restauración automática puede sobrescribir producción y requiere un diseño específico (entorno de ensayo, confirmación, ventana de mantenimiento). Procedimiento **manual** recomendado, a ensayar primero en una máquina de pruebas:

1. Descarga el ZIP y comprueba el SHA-256 contra el `.sha256`.
2. Extrae en un directorio temporal **fuera** de producción (`unzip -d /tmp/restore backup.zip`); revisa `backup-manifest.json`.
3. Base de datos: restaura primero en una base nueva (`mariadb nueva_bd < sources/database/<bd>.sql`), valida y solo entonces planifica el cambio.
4. Ficheros: copia selectivamente lo necesario; no sobrescribas `.env` ni certificados sin revisar.
5. Realiza antes un backup del estado actual.

Pendiente: ensayar este procedimiento con un backup real y, si se desea, diseñar una restauración asistida.
