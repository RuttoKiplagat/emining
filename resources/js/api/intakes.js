import axios from './axios.js';

export function getIntakes(params) {
    return axios.get('/api/intakes', { params });
}

export function getIntake(id) {
    return axios.get(`/api/intakes/${id}`);
}

export function createIntake(data) {
    return axios.post('/api/intakes', data);
}

export function updateIntake(id, data) {
    return axios.put(`/api/intakes/${id}`, data);
}

export function deleteIntake(id) {
    return axios.delete(`/api/intakes/${id}`);
}
