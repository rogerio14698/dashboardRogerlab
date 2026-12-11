import { initializeDeleteConfirmation } from './confirmDelete';
import { initializeNavigation } from './navigation';
import { initializeAutoSubmit } from './autoSubmit';

const initializePage = (): void => {
    // Este modulo se carga en todas las paginas.
    initializeNavigation();
    initializeDeleteConfirmation();
    initializeAutoSubmit();
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializePage, { once: true });
} else {
    initializePage();
}
