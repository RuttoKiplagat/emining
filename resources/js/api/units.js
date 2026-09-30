import axios from './axios.js';

export function getUnits(params) {
    return axios.get('/api/units', { params });
}

export function getUnit(id) {
    return axios.get(`/api/units/${id}`);
}

export function createUnit(data) {
    return axios.post('/api/units', data);
}

export function updateUnit(id, data) {
    return axios.put(`/api/units/${id}`, data);
}

export function deleteUnit(id) {
    return axios.delete(`/api/units/${id}`);
}
