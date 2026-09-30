import { defineStore } from 'pinia';
import authApi from '@/api/auth';

export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        token: localStorage.getItem('ams_token') || null,
        roles: [],
        permissions: [],
        isLoading: false,
        isInitialized: false,
    }),

    getters: {
        isAuthenticated: (state) => !!state.token && !!state.user,
        userName: (state) => state.user?.name || state.user?.username || 'User',
        userRoles: (state) => state.roles.map(r => r.slug),
        primaryRole: (state) => {
            const priority = ['super_admin', 'admin', 'registrar', 'admissions_officer', 'finance_officer', 'teacher', 'student'];
            const slugs = state.roles.map(r => r.slug);
            return priority.find(p => slugs.includes(p)) || slugs[0] || null;
        },
    },

    actions: {
        /**
         * Login with credentials and store auth state
         */
        async login(credentials) {
            this.isLoading = true;
            try {
                const { data } = await authApi.login(credentials);
                this.token = data.data.token;
                this.user = data.data.user;
                this.roles = data.data.roles || [];
                this.permissions = data.data.permissions || [];
                localStorage.setItem('ams_token', this.token);
                this.isInitialized = true;
                return data;
            } finally {
                this.isLoading = false;
            }
        },

        /**
         * Logout and clear all auth state
         */
        async logout() {
            try {
                await authApi.logout();
            } catch (e) {
                // Ignore errors during logout
            } finally {
                this.clearAuth();
            }
        },

        /**
         * Fetch the current user's profile (used on app init)
         */
        async fetchUser() {
            if (!this.token) {
                this.isInitialized = true;
                return;
            }
            this.isLoading = true;
            try {
                const { data } = await authApi.me();
                this.user = data.data.user;
                this.roles = data.data.roles || [];
                this.permissions = data.data.permissions || [];
                this.isInitialized = true;
            } catch (e) {
                this.clearAuth();
            } finally {
                this.isLoading = false;
            }
        },

        /**
         * Clear all auth state
         */
        clearAuth() {
            this.user = null;
            this.token = null;
            this.roles = [];
            this.permissions = [];
            this.isInitialized = true;
            localStorage.removeItem('ams_token');
        },

        /**
         * Check if the user has a specific role
         */
        hasRole(slug) {
            return this.roles.some(r => r.slug === slug);
        },

        /**
         * Check if the user has any of the given roles
         */
        hasAnyRole(slugs) {
            return slugs.some(s => this.hasRole(s));
        },

        /**
         * Check if the user has a specific permission
         */
        hasPermission(slug) {
            // Super admin bypasses all permission checks
            if (this.hasRole('super_admin')) return true;
            return this.permissions.includes(slug);
        },

        /**
         * Check if the user has any of the given permissions
         */
        hasAnyPermission(slugs) {
            if (this.hasRole('super_admin')) return true;
            return slugs.some(s => this.permissions.includes(s));
        },
    },
});
