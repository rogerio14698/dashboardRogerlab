/**
 * Pide confirmación explícita antes de una operación destructiva. Por defecto describe el borrado de un registro
 * (base de datos, tabla y clave); con data-confirm-message se muestra ese texto en su lugar.
 * Es solo una ayuda de interfaz: el servidor vuelve a validar y autorizar la petición.
 * Los datos se leen de atributos data-* y se muestran con window.confirm (texto plano, sin HTML).
 */
export const initializeDeleteConfirmation = (): void => {
    document.querySelectorAll<HTMLFormElement>('form[data-confirm-delete]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const { database = '', table = '', key = '', value = '', confirmMessage = '' } = form.dataset;
            const message = confirmMessage !== '' ? confirmMessage :
                'Vas a eliminar DEFINITIVAMENTE un registro.\n\n' +
                `Base de datos: ${database}\nTabla: ${table}\nClave primaria: ${key} = ${value}\n\n` +
                'Esta acción no se puede deshacer. ¿Continuar?';

            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });
};
