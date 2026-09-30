import { defineStore } from 'pinia';
import * as api from '../api/units.js';

export const useUnitStore = defineStore('unit', {
    state: () => ({
        units: [],
        unit: null,
        loading: false,
        error: null,
    }),
    actions: {
        async fetchUnits(params) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getUnits(params);
                this.units = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch units';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async fetchUnit(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getUnit(id);
                this.unit = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch unit';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async createUnit(data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.createUnit(data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to create unit';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async updateUnit(id, data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.updateUnit(id, data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to update unit';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async deleteUnit(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.deleteUnit(id);
                this.units = this.units.filter(item => item.id !== id);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to delete unit';
                throw error;
            } finally {
                this.loading = false;
            }
        }
    }
});
