import { defineStore } from 'pinia';
import * as api from '../api/intakes.js';

export const useIntakeStore = defineStore('intake', {
    state: () => ({
        intakes: [],
        intake: null,
        loading: false,
        error: null,
    }),
    actions: {
        async fetchIntakes(params) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getIntakes(params);
                this.intakes = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch intakes';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async fetchIntake(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getIntake(id);
                this.intake = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch intake';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async createIntake(data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.createIntake(data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to create intake';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async updateIntake(id, data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.updateIntake(id, data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to update intake';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async deleteIntake(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.deleteIntake(id);
                this.intakes = this.intakes.filter(item => item.id !== id);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to delete intake';
                throw error;
            } finally {
                this.loading = false;
            }
        }
    }
});
