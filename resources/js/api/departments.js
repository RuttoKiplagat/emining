import axios from './axios.js';

export function getDepartments(params) {
    return axios.get('/api/departments', { params });
}

export function getDepartment(id) {
    return axios.get(`/api/departments/${id}`);
}

export function createDepartment(data) {
    return axios.post('/api/departments', data);
}

export function updateDepartment(id, data) {
    return axios.put(`/api/departments/${id}`, data);
}

export function deleteDepartment(id) {
    return axios.delete(`/api/departments/${id}`);
}
