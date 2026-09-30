import axios from './axios.js';

export function getPrograms(params) {
    return axios.get('/api/programs', { params });
}

export function getProgram(id) {
    return axios.get(`/api/programs/${id}`);
}

export function createProgram(data) {
    return axios.post('/api/programs', data);
}

export function updateProgram(id, data) {
    return axios.put(`/api/programs/${id}`, data);
}

export function deleteProgram(id) {
    return axios.delete(`/api/programs/${id}`);
}
