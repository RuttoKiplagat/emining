import axios from 'axios';
import { useAuthStore } from '@/stores/auth';

const apiClient = axios.create({
    baseURL: '/api',
    timeout: 30000,
    headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    },
});

// Request interceptor — attach auth token
apiClient.interceptors.request.use(
    (config) => {
        const authStore = useAuthStore();
        if (authStore.token) {
            config.headers.Authorization = `Bearer ${authStore.token}`;
        }
        return config;
    },
    (error) => Promise.reject(error)
);

// Response interceptor — handle common errors
apiClient.interceptors.response.use(
    (response) => response,
    (error) => {
        const { response } = error;

        if (!response) {
            // Network error
            console.error('Network error:', error.message);
            return Promise.reject({
                success: false,
                message: 'Network error. Please check your connection.',
                status: 0,
            });
        }

        switch (response.status) {
            case 401: {
                // Unauthorized — clear auth and redirect to login
                const authStore = useAuthStore();
                authStore.clearAuth();
                if (window.location.pathname !== '/login') {
                    window.location.href = '/login';
                }
                break;
            }
            case 403:
                console.warn('Forbidden:', response.data?.message);
                break;
            case 419:
                // CSRF token mismatch — reload page
                window.location.reload();
                break;
            case 422:
                // Validation error — let caller handle
                break;
            case 429:
                console.warn('Rate limited:', response.data?.message);
                break;
            case 500:
                console.error('Server error:', response.data?.message);
                break;
        }

        return Promise.reject(response.data || {
            success: false,
            message: response.statusText || 'An error occurred',
        });
    }
);

export default apiClient;
