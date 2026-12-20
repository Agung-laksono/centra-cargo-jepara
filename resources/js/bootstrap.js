import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

let csrfRefreshPromise = null;

window.refreshCsrfToken = async () => {
    if (csrfRefreshPromise) return csrfRefreshPromise;

    csrfRefreshPromise = axios
        .get('/csrf-token', { _skipCsrfRetry: true })
        .then((res) => {
            const token = res.data?.token;
            if (token) {
                window.axios.defaults.headers.common['X-CSRF-TOKEN'] = token;
                const meta = document.querySelector('meta[name="csrf-token"]');
                if (meta) {
                    meta.setAttribute('content', token);
                }
            }
            return token;
        })
        .catch(() => null)
        .finally(() => {
            csrfRefreshPromise = null;
        });

    return csrfRefreshPromise;
};

// Auto-refresh CSRF dan ulangi request bila terkena 419 Page Expired setelah lama di background
window.axios.interceptors.response.use(
    (response) => response,
    async (error) => {
        const status = error?.response?.status;
        const originalRequest = error?.config;

        if (status === 419 && originalRequest && !originalRequest._csrfRetried && !originalRequest._skipCsrfRetry) {
            originalRequest._csrfRetried = true;
            const freshToken = await window.refreshCsrfToken();
            if (freshToken) {
                originalRequest.headers = originalRequest.headers || {};
                originalRequest.headers['X-CSRF-TOKEN'] = freshToken;
            }
            return window.axios(originalRequest);
        }

        return Promise.reject(error);
    }
);
