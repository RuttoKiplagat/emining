import axios from './axios.js';

export function getAcademicYears(params) {
    return axios.get('/api/academic-years', { params });
}

export function getAcademicYear(id) {
    return axios.get(`/api/academic-years/${id}`);
}

export function createAcademicYear(data) {
    return axios.post('/api/academic-years', data);
}

export function updateAcademicYear(id, data) {
    return axios.put(`/api/academic-years/${id}`, data);
}

export function deleteAcademicYear(id) {
    return axios.delete(`/api/academic-years/${id}`);
}
