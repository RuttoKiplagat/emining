import { defineStore } from 'pinia';

let toastId = 0;

export const useUiStore = defineStore('ui', {
    state: () => ({
        sidebarOpen: true,
        sidebarCollapsed: false,
        toasts: [],
        isPageLoading: false,
        breadcrumbs: [],
        pageTitle: '',
    }),

    actions: {
        toggleSidebar() {
            this.sidebarOpen = !this.sidebarOpen;
        },

        toggleSidebarCollapse() {
            this.sidebarCollapsed = !this.sidebarCollapsed;
        },

        setSidebarOpen(open) {
            this.sidebarOpen = open;
        },

        /**
         * Add a toast notification
         * @param {'success'|'error'|'warning'|'info'} type
         * @param {string} message
         * @param {number} duration - ms before auto-dismiss (0 = no auto-dismiss)
         */
        addToast(type, message, duration = 5000) {
            const id = ++toastId;
            this.toasts.push({ id, type, message, duration });

            if (duration > 0) {
                setTimeout(() => this.removeToast(id), duration);
            }

            return id;
        },

        removeToast(id) {
            const index = this.toasts.findIndex(t => t.id === id);
            if (index !== -1) {
                this.toasts.splice(index, 1);
            }
        },

        success(message, duration) {
            return this.addToast('success', message, duration);
        },

        error(message, duration = 8000) {
            return this.addToast('error', message, duration);
        },

        warning(message, duration) {
            return this.addToast('warning', message, duration);
        },

        info(message, duration) {
            return this.addToast('info', message, duration);
        },

        setBreadcrumbs(crumbs) {
            this.breadcrumbs = crumbs;
        },

        setPageTitle(title) {
            this.pageTitle = title;
            document.title = title ? `${title} — Emining AMS` : 'Emining AMS';
        },

        setPageLoading(loading) {
            this.isPageLoading = loading;
        },
    },
});
