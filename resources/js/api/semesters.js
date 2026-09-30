import axios from './axios.js';

export function getSemesters(params) {
    return axios.get('/api/semesters', { params });
}

export function getSemester(id) {
    return axios.get(`/api/semesters/${id}`);
}

export function createSemester(data) {
    return axios.post('/api/semesters', data);
}

export function updateSemester(id, data) {
    return axios.put(`/api/semesters/${id}`, data);
}

export function deleteSemester(id) {
    return axios.delete(`/api/semesters/${id}`);
}
