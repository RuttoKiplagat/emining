import apiClient from './axios';

export default {
    /**
     * Login with username and password
     */
    login(credentials) {
        return apiClient.post('/auth/login', credentials);
    },

    /**
     * Logout the current user
     */
    logout() {
        return apiClient.post('/auth/logout');
    },

    /**
     * Get the authenticated user's profile
     */
    me() {
        return apiClient.get('/auth/me');
    },

    /**
     * Change the authenticated user's password
     */
    changePassword(data) {
        return apiClient.put('/auth/change-password', data);
    },

    /**
     * Send a password reset link
     */
    forgotPassword(data) {
        return apiClient.post('/auth/forgot-password', data);
    },

    /**
     * Reset password using token
     */
    resetPassword(data) {
        return apiClient.post('/auth/reset-password', data);
    },
};
