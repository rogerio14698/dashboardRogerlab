# Copilot Instructions — Rogerlab Dashboard

## 1. Objetivo del proyecto

Rogerlab Dashboard es una aplicación privada de administración y monitorización de un servidor Linux.

El objetivo es disponer de un panel completo para gestionar y supervisar:

- Estado y recursos del servidor.
- Contenedores y servicios Docker.
- Bases de datos.
- Dominios, subdominios y registros DNS de Cloudflare.
- Disponibilidad de servicios y comprobaciones SEO.
- n8n e integraciones externas.
- Copias de seguridad y puntos de restauración.
- Alertas, eventos y registros de actividad.
- Usuarios, autenticación y permisos.

El panel debe ser mantenible, seguro, modular y adecuado para producción.

## 2. Arquitectura y tecnologías

Antes de modificar código, inspecciona la estructura y los patrones existentes.

Tecnologías confirmadas:

- Laravel 12.
- PHP 8.3 o superior.
- Blade.
- SCSS.
- TypeScript.
- Vite.
- MariaDB/MySQL.
- Docker en el servidor.

La lógica de negocio se organiza principalmente en `app/Domain`. El panel incluye además el módulo Gestor de contenido, que conecta a bases de datos de otras webs.

No introduzcas Inertia, React, Tailwind, Vue u otros frameworks frontend sin una decisión explícita y una justificación técnica.

No migres la arquitectura existente por preferencias personales.

Respeta las convenciones de Laravel y reutiliza los servicios, contratos, modelos, controladores, componentes y vistas existentes cuando sea razonable.

## 3. Forma de trabajar

Antes de implementar una tarea:

1. Inspecciona los archivos afectados y sus dependencias.
2. Identifica el comportamiento actual.
3. Comprueba las rutas, controladores, servicios, modelos, migraciones y vistas relacionadas.
4. Identifica riesgos de seguridad, compatibilidad y pérdida de datos.
5. Presenta un plan breve si la tarea afecta a varios módulos.
6. Implementa cambios pequeños y coherentes.
7. Añade o actualiza pruebas.
8. Ejecuta las validaciones locales que correspondan.
9. Resume archivos modificados, resultados y limitaciones.

No reescribas archivos completos si basta con un cambio localizado.

No elimines funcionalidades existentes sin justificarlo y señalar su impacto.

No ocultes errores con excepciones genéricas, silencios o valores ficticios.

## 4. Límites de producción y despliegue

El despliegue de Rogerlab es exclusivamente MANUAL.

Queda prohibido implementar o reactivar:

- Webhooks que ejecuten despliegues.
- Despliegues automáticos al hacer push.
- `git pull` ejecutado desde una petición HTTP.
- Migraciones automáticas disparadas por eventos externos.
- Comandos del sistema ejecutados desde el navegador sin una operación administrativa explícita y controlada.

No ejecutar comandos contra el VPS ni intentar conectarse al servidor.

No modificar configuración real de producción, servicios systemd, Supervisor, Nginx, firewall, Docker ni MariaDB.

No ejecutar migraciones, seeders, restauraciones, borrados masivos ni cambios de credenciales de producción.

Puedes preparar documentación y procedimientos manuales de despliegue, pero no ejecutarlos.

Los cambios de código deben poder probarse localmente y revisarse antes de llevarlos al servidor.

La ruta `POST /api/deploy` y `routes/api.php` se retiraron en la Fase 0. No los recrees. El procedimiento manual y la configuración externa del antiguo webhook están en `docs/despliegue-manual.md`.

## 5. Seguridad obligatoria

- Todas las operaciones administrativas deben exigir autenticación.
- Aplica autorización por acción, no solo por acceso a una página.
- Valida las entradas mediante Form Requests o mecanismos equivalentes.
- Usa consultas parametrizadas y Eloquent/Query Builder cuando corresponda.
- Escapa correctamente los identificadores SQL dinámicos.
- No construyas comandos shell concatenando datos del usuario.
- No aceptes rutas arbitrarias del filesystem desde peticiones HTTP.
- No expongas secretos, tokens, contraseñas ni contenido de `.env`.
- No escribas secretos en logs, mensajes de error, vistas o respuestas API.
- Usa timeouts, manejo de errores y validación de respuestas en integraciones HTTP.
- Registra las operaciones administrativas relevantes en un registro de auditoría.
- Las operaciones destructivas deben exigir confirmación explícita.
- Aplica rate limiting a autenticación y operaciones sensibles.
- Utiliza permisos mínimos para conexiones de base de datos e integraciones.

Trata el socket Docker como un recurso de privilegios elevados: cualquier acceso a él debe estar aislado y estrictamente limitado.

## 6. Cloudflare — gestión DNS

El módulo Cloudflare debe permitir consultar y gestionar registros DNS.

Operaciones previstas:

- Listar zonas autorizadas.
- Consultar registros DNS.
- Crear registros.
- Editar registros.
- Eliminar registros.
- Consultar el resultado de cada operación.

Requisitos:

- Utilizar API Token, nunca credenciales globales de la cuenta.
- Solicitar únicamente los permisos necesarios.
- Restringir la gestión a las zonas configuradas como autorizadas.
- Validar tipo, nombre, contenido, TTL y estado de proxy.
- Comprobar respuestas y errores de Cloudflare.
- Implementar paginación y timeouts.
- Proteger las operaciones con autorización.
- Exigir confirmación antes de eliminar registros.
- Registrar altas, modificaciones y eliminaciones.
- No mostrar ni devolver el token al frontend.

No inventes respuestas ni simules operaciones exitosas cuando Cloudflare no haya confirmado el cambio.

## 7. Backups y restauración

Los backups pueden contener secretos y datos sensibles.

Requisitos:

- Almacenar los archivos en una ubicación privada.
- Excluir el propio directorio de backups del recorrido de origen.
- Evitar que un ZIP se incluya a sí mismo o incluya backups anteriores accidentalmente.
- No copiar directamente archivos activos de MariaDB como si fueran un backup consistente.
- Preferir backups lógicos mediante herramientas adecuadas, como `mariadb-dump`, cuando corresponda.
- Validar archivos ZIP y nombres.
- Evitar path traversal y extracción automática de archivos.
- No permitir restauraciones sin autenticación, autorización, validación y confirmación explícita.
- No sobrescribir archivos de producción automáticamente.
- Diseñar y probar un procedimiento de restauración antes de considerarlo terminado.
- Proteger los backups mediante permisos restrictivos y valorar cifrado.

No ejecutar backups completos de producción como parte de pruebas automáticas.

## 8. Monitorización y rendimiento

Las métricas deben representar datos reales.

No devolver valores ficticios para CPU, disco, red, Docker o servicios.

Si una métrica no está disponible, mostrar claramente que no está disponible.

Evita consultas que carguen todo el historial para obtener el último registro.

Utiliza índices, paginación, límites y consultas eficientes.

Diseña políticas de retención configurables para tablas históricas.

Las tareas periódicas deben ser idempotentes cuando sea posible y controlar errores y duplicados.

## 9. Frontend y experiencia de usuario

Mantén la interfaz coherente con el diseño existente.

- Reutiliza componentes Blade y estilos.
- Mantén la separación entre estructura, estilos y lógica.
- Usa TypeScript para las interacciones del frontend.
- Proporciona estados de carga, éxito, error y ausencia de datos.
- Muestra confirmaciones para operaciones destructivas.
- No utilices enlaces `#` para acciones que aparenten funcionar.
- No muestres acciones que todavía no estén implementadas como si fueran funcionales.
- Diseña interfaces adaptables a escritorio y móvil.

## 10. Pruebas y calidad

Cada funcionalidad nueva debe incorporar pruebas proporcionadas al riesgo.

Prioridades:

- Autenticación y autorización.
- Validación de entradas.
- Operaciones CRUD.
- Integraciones externas.
- Manejo de errores y timeouts.
- Backups, archivos y permisos.
- Operaciones destructivas.
- Retención y consultas históricas.

Antes de finalizar, ejecutar cuando proceda:

```bash
php artisan test
php artisan route:list
php artisan view:cache
npm run build
```

No afirmes que una prueba ha pasado si no se ha ejecutado.

Si una prueba falla, identifica si el fallo procede del cambio o de una expectativa/configuración previa. No modifiques pruebas para ocultar regresiones.

## 11. Documentación

Mantén el README alineado con la arquitectura real: describe solo lo que existe y marca expresamente lo pendiente.

Documenta:

- Requisitos.
- Instalación local.
- Variables de entorno sin valores secretos.
- Módulos disponibles.
- Integraciones.
- Pruebas.
- Procedimiento de despliegue manual.
- Procedimiento de backup y restauración.
- Limitaciones conocidas.

No incluyas IP, credenciales, tokens ni detalles innecesarios de infraestructura real.

## 12. Criterio de finalización

Una tarea no está terminada solo porque el código compile.

Debe cumplir:

- Implementación funcional.
- Validación de entradas.
- Autorización adecuada.
- Manejo de errores.
- Pruebas relevantes.
- Interfaz coherente.
- Documentación actualizada cuando proceda.

Si falta una decisión funcional o existe un riesgo de pérdida de datos, detente y solicita confirmación antes de implementar.