/**
 * Envía el formulario al cambiar un selector marcado con data-auto-submit (p. ej. el cambio de zona DNS).
 * Sin JavaScript sigue disponible el botón de envío del formulario.
 */
export const initializeAutoSubmit = (): void => {
    document.querySelectorAll<HTMLSelectElement>('select[data-auto-submit]').forEach((select) => {
        select.addEventListener('change', () => select.form?.submit());
    });
};
