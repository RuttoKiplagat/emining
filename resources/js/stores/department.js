import { defineStore } from 'pinia';
import * as api from '../api/departments.js';

export const useDepartmentStore = defineStore('department', {
    state: () => ({
        departments: [],
        department: null,
        loading: false,
        error: null,
    }),
    actions: {
        async fetchDepartments(params) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getDepartments(params);
                this.departments = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch departments';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async fetchDepartment(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.getDepartment(id);
                this.department = response.data.data || response.data;
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to fetch department';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async createDepartment(data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.createDepartment(data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to create department';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async updateDepartment(id, data) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.updateDepartment(id, data);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to update department';
                throw error;
            } finally {
                this.loading = false;
            }
        },
        async deleteDepartment(id) {
            this.loading = true;
            this.error = null;
            try {
                const response = await api.deleteDepartment(id);
                this.departments = this.departments.filter(item => item.id !== id);
                return response;
            } catch (error) {
                this.error = error.response?.data?.message || 'Failed to delete department';
                throw error;
            } finally {
                this.loading = false;
            }
        }
    }
});
