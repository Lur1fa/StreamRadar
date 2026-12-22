import axios from 'axios';
import { leaveIfSignedOut } from '@/utils/getJson';

window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
window.axios.defaults.headers.common['Accept'] = 'application/json';
window.axios.interceptors.response.use(undefined, (error) => {
    leaveIfSignedOut(error.response?.status);
    return Promise.reject(error);
});
