import { defineStore } from 'pinia';
import * as api from '../api/academic-years.js';

export const useAcademicYearStore = defineStore('academicYear', {
    state: () => ({
        academicYears: [],
        academicYear: null,
        loading: false,
        error: null,
    }),
    actions: {
        async fetchAcademicYears(params) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getAcademicYears(params);
                this.academicYears = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch academic years';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async fetchAcademicYear(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getAcademicYear(id);
                this.academicYear = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch academic year';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async createAcademicYear(data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.createAcademicYear(data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to create academic year';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async updateAcademicYear(id, data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.updateAcademicYear(id, data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to update academic year';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async deleteAcademicYear(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.deleteAcademicYear(id);
                this.academicYears = this.academicYears.filter(item => item.id !== id);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to delete academic year';
                throw error;
            } finally {
                this.loading = false;
            }
        }
    }
});
