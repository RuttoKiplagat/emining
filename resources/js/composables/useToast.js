import { useUiStore } from '../stores/ui';

export function useToast() {
    const uiStore = useUiStore();

    const addToast = (message, type) => {
        if (uiStore.addToast) {
            uiStore.addToast({ message, type });
        } else {
            console.warn('addToast not found in UI store', message, type);
        }
    };

    const success = (message) => addToast(message, 'success');
    const error = (message) => addToast(message, 'error');
    const warning = (message) => addToast(message, 'warning');
    const info = (message) => addToast(message, 'info');

    return {
        success,
        error,
        warning,
        info
    };
}
