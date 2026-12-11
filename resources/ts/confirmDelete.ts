/**
 * Pide confirmación explícita antes de eliminar un registro, indicando base de datos, tabla y clave.
 * Es solo una ayuda de interfaz: el servidor vuelve a validar y autorizar la petición.
 * Los datos se leen de atributos data-* y se muestran con window.confirm (texto plano, sin HTML).
 */
export const initializeDeleteConfirmation = (): void => {
    document.querySelectorAll<HTMLFormElement>('form[data-confirm-delete]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const { database = '', table = '', key = '', value = '' } = form.dataset;
            const message =
                'Vas a eliminar DEFINITIVAMENTE un registro.\n\n' +
                `Base de datos: ${database}\nTabla: ${table}\nClave primaria: ${key} = ${value}\n\n` +
                'Esta acción no se puede deshacer. ¿Continuar?';

            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });
};
