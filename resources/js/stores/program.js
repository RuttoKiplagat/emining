import { defineStore } from 'pinia';
import * as api from '../api/programs.js';

export const useProgramStore = defineStore('program', {
    state: () => ({
        programs: [],
        program: null,
        loading: false,
        error: null,
    }),
    actions: {
        async fetchPrograms(params) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getPrograms(params);
                this.programs = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch programs';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async fetchProgram(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getProgram(id);
                this.program = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch program';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async createProgram(data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.createProgram(data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to create program';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async updateProgram(id, data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.updateProgram(id, data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to update program';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async deleteProgram(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.deleteProgram(id);
                this.programs = this.programs.filter(item => item.id !== id);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to delete program';
                throw error;
            } finally {
                this.loading = false;
            }
        }
    }
});
