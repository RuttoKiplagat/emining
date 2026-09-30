import { defineStore } from 'pinia';
import * as api from '../api/semesters.js';

export const useSemesterStore = defineStore('semester', {
    state: () => ({
        semesters: [],
        semester: null,
        loading: false,
        error: null,
    }),
    actions: {
        async fetchSemesters(params) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getSemesters(params);
                this.semesters = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch semesters';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async fetchSemester(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getSemester(id);
                this.semester = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch semester';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async createSemester(data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.createSemester(data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to create semester';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async updateSemester(id, data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.updateSemester(id, data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to update semester';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async deleteSemester(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.deleteSemester(id);
                this.semesters = this.semesters.filter(item => item.id !== id);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to delete semester';
                throw error;
            } finally {
                this.loading = false;
            }
        }
    }
});
