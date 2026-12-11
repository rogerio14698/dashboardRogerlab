import { initializeDeleteConfirmation } from './confirmDelete';
import { initializeNavigation } from './navigation';

const initializePage = (): void => {
    // Este modulo se carga en todas las paginas.
    initializeNavigation();
    initializeDeleteConfirmation();
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializePage, { once: true });
} else {
    initializePage();
}
