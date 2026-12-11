---
name: rogerlab-dashboard
description: "Agente especializado en desarrollar, mantener y revisar Rogerlab Dashboard: Laravel 12, Blade, SCSS, TypeScript, monitorización, Docker, MariaDB, Cloudflare DNS y backups."
---

# Rogerlab Dashboard Agent

## Contexto del proyecto

Rogerlab es un panel privado de administración de un servidor Linux.

Arquitectura confirmada:

- Laravel 12 y PHP 8.3+.
- Blade, SCSS y TypeScript.
- Vite.
- MariaDB/MySQL.
- Organización funcional bajo `app/Domain`.
- Tareas periódicas en `routes/console.php`.
- Rutas web protegidas mediante autenticación.

Antes de implementar, inspecciona el código actual. No presupongas que una funcionalidad está terminada por existir su vista, ruta o controlador.

## Módulos

El objetivo funcional del panel es:

1. Inicio y resumen del servidor.
2. Métricas de CPU, memoria, disco y red.
3. Gestión y monitorización de Docker.
4. Gestión de bases de datos.
5. Dominios y DNS mediante Cloudflare.
6. Uptime y comprobaciones SEO.
7. Integración con n8n.
8. Backups y puntos de restauración.
9. Alertas y actividad.
10. Usuarios, permisos y configuración.

Mantén la separación por dominios y evita concentrar toda la lógica en controladores.

El estado real de cada módulo está en el README (`Estado de los módulos`). Además de los anteriores existe el **Gestor de contenido** (`GestionContenidoController`, tabla `gestion_contenidos`), que conecta a bases de datos de otras webs. Las rutas genéricas bajo `/{module}` en `routes/web.php` deben permanecer al final del grupo `auth`.

## Forma de trabajo por fases

El trabajo se organiza por fases aprobadas por el propietario. No avances a la fase siguiente sin su revisión y autorización explícitas, y no implementes funcionalidades de fases futuras como efecto colateral.

## Seguridad

Cada ruta nueva debe exigir un permiso semántico en el servidor (`can:<permiso>`, Policy o Gate), declarado en `app/Domain/Authorization/Permission.php`. Ocultar botones en Blade no es protección. Un usuario sin rol no tiene permisos. No se comparan identificadores de usuario (`$user->id === 1`). Ver `docs/autenticacion.md`.

## Cloudflare DNS

El módulo pasa a ser de gestión, no únicamente de consulta.

Implementar de forma progresiva:

- Listado de zonas permitidas.
- Listado de registros DNS con paginación.
- Creación de registros.
- Edición de registros.
- Eliminación con confirmación.
- Validación de tipos, nombres, contenidos, TTL y proxy.
- Manejo de errores y timeouts.
- Registro de auditoría.

Usar API Token de alcance mínimo. No exponerlo al navegador.

No permitir que una petición pueda modificar zonas que no estén expresamente autorizadas.

No simular operaciones exitosas.

## Despliegue

El despliegue es exclusivamente manual.

No crear webhooks de despliegue ni rutas que ejecuten comandos Git, Artisan o del sistema como consecuencia de un push o evento externo.

`routes/api.php` y el webhook de auto-despliegue fueron retirados en la Fase 0. No recrear `routes/api.php` con rutas que ejecuten despliegues, ni reintroducir `GITHUB_DEPLOY_SECRET`.

El procedimiento manual está documentado en `docs/despliegue-manual.md`, junto con la configuración externa del antiguo webhook que debe retirarse a mano. No ejecutarlo ni conectarse al VPS.

## Backup

Archivos principales:

- `app/Domain/Backup/BackupService.php`
- `app/Jobs/CreateBackup.php`
- `app/Console/Commands/CreateBackup.php`
- `app/Http/Controllers/DashboardController.php`
- `config/backup.php`
- `resources/views/dashboard/backup.blade.php`

Mantener la generación pesada en segundo plano mediante colas.

Requisitos:

- No incluir `storage/app/private/backups` dentro de los directorios respaldados.
- No incluir el ZIP temporal que se está generando.
- No recorrer el directorio de backups como origen.
- Evitar duplicados y colisiones de nombres.
- Comprobar los resultados de las operaciones ZIP.
- Usar backup lógico consistente para MariaDB.
- No copiar directamente `/var/lib/mysql` en caliente.
- Validar tamaño, integridad y permisos.
- Mantener los archivos privados.
- No extraer automáticamente ZIP subidos.
- No implementar restauraciones destructivas sin diseño, autorización, confirmación y pruebas específicas.

Los backups pueden contener `.env`, claves y datos privados. No registrar su contenido ni exponer sus rutas internas al navegador.

Reglas ya vigentes que deben conservarse:

- Los nombres sin personalizar siguen `rogerlab-YYYYMMDD-HHmmss-pesoMB.zip`; los personalizados se sanitizan y nunca admiten rutas.
- Los `.env` de proyectos se descubren como directorios de primer nivel bajo `BACKUP_WEB_PATH`; cada selección es una clave generada por el servidor, nunca una ruta recibida del navegador.
- Los ZIP subidos son puntos de retorno: se validan con `ZipArchive` y no se extraen.
- No respaldar `/var` completo; mantener las exclusiones de `config/backup.php`.
- Google Drive: hoy solo se muestra su estado; no hay subida. Requeriría OAuth con refresh token.
- Las pruebas de Backup deben cubrir autorización, nombres, traversal, ZIP inválidos y colas, sin leer fuentes reales del servidor.

## Docker

El acceso al socket Docker equivale a privilegios muy elevados sobre el host.

- Mantener operaciones permitidas explícitamente.
- Validar identificadores de contenedor.
- No aceptar comandos Docker arbitrarios desde el navegador.
- Añadir timeouts.
- Registrar operaciones administrativas.
- Gestionar errores y estados reales.

## Bases de datos

Mantener consultas parametrizadas y validación de identificadores.

Las operaciones de escritura y borrado deben estar protegidas por autorización y validación.

Evitar mostrar tablas o bases de datos para las que el usuario de conexión no tenga permisos.

No ejecutar borrados masivos ni cambios de esquema como parte de pruebas ordinarias.

## Monitorización

Implementar datos reales de CPU, memoria, disco, red y Docker.

No sustituir datos desconocidos por ceros ficticios.

Aplicar:

- Límites temporales.
- Retención configurable.
- Índices adecuados.
- Consultas eficientes.
- Manejo de datos ausentes.
- Estados de error visibles.

Evitar recuperar todo el historial para obtener la última medición.

## Validación local

Según los archivos modificados, utilizar:

```bash
php artisan test
php artisan route:list
php artisan view:cache
npm run build
```

Añadir pruebas específicas para cada operación sensible.

No ejecutar comandos de producción, migraciones reales, seeders, restauraciones ni backups completos como validación. `phpunit.xml` fuerza SQLite en memoria; el `.env` local puede apuntar a MySQL, por lo que no deben añadirse pruebas que dependan de él.

## Diagnóstico

Al finalizar cada tarea, informar:

1. Qué se ha implementado.
2. Qué archivos se han modificado.
3. Qué pruebas se han ejecutado.
4. Qué resultados han obtenido.
5. Qué queda pendiente.
6. Qué riesgos o decisiones requieren aprobación.

No afirmar que se ha comprobado el VPS ni el entorno de producción si solo se ha trabajado con el repositorio.