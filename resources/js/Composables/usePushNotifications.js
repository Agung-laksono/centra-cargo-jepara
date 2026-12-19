import { ref } from 'vue';
import axios from 'axios';
import { Capacitor } from '@capacitor/core';
import { PushNotifications } from '@capacitor/push-notifications';
import { router } from '@inertiajs/vue3';

const FIREBASE_COMPAT_VERSION = '10.14.1';
const registeredTokenRef = ref(null);
const pushPermission = ref(typeof Notification !== 'undefined' ? Notification.permission : 'default');
const isRegisteringPush = ref(false);
const pushStatusMessage = ref('');

let nativeListenersBound = false;
let webListenersBound = false;
let firebaseLoadPromise = null;

const loadFirebaseCompat = () => {
    if (typeof window === 'undefined') return Promise.reject(new Error('No window'));
    if (window.firebase?.messaging) return Promise.resolve(window.firebase);
    if (firebaseLoadPromise) return firebaseLoadPromise;

    const loadScript = (src) =>
        new Promise((resolve, reject) => {
            const existing = document.querySelector(`script[src="${src}"]`);
            if (existing) {
                existing.addEventListener('load', () => resolve(), { once: true });
                if (existing.dataset.loaded === '1') resolve();
                return;
            }
            const s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.onload = () => {
                s.dataset.loaded = '1';
                resolve();
            };
            s.onerror = () => reject(new Error(`Gagal memuat script ${src}`));
            document.head.appendChild(s);
        });

    firebaseLoadPromise = loadScript(`https://www.gstatic.com/firebasejs/${FIREBASE_COMPAT_VERSION}/firebase-app-compat.js`)
        .then(() => loadScript(`https://www.gstatic.com/firebasejs/${FIREBASE_COMPAT_VERSION}/firebase-messaging-compat.js`))
        .then(() => window.firebase);

    return firebaseLoadPromise;
};

const saveTokenToServer = async (token, platform) => {
    if (!token) return;
    registeredTokenRef.value = token;
    try {
        await axios.post('/api/push-tokens', {
            token,
            platform,
            device_name: navigator.userAgent?.slice(0, 120) || platform,
        });
    } catch (e) {
        console.warn('Gagal menyimpan push token:', e);
    }
};

export function usePushNotifications() {
    const setupNativePush = async ({ askPermission = false, onForegroundMessage, onNavigate } = {}) => {
        if (!Capacitor.isNativePlatform()) return false;

        if (!nativeListenersBound) {
            nativeListenersBound = true;

            await PushNotifications.addListener('registration', (token) => {
                saveTokenToServer(token.value, 'android');
                pushPermission.value = 'granted';
            });

            await PushNotifications.addListener('registrationError', (err) => {
                console.warn('FCM Android registration error:', err);
            });

            await PushNotifications.addListener('pushNotificationReceived', (notification) => {
                onForegroundMessage?.({
                    title: notification.title || 'Notifikasi Baru',
                    body: notification.body || '',
                    data: notification.data || {},
                });
            });

            await PushNotifications.addListener('pushNotificationActionPerformed', (action) => {
                const targetUrl = action.notification?.data?.url;
                if (targetUrl) {
                    if (onNavigate) onNavigate(targetUrl);
                    else router.visit(targetUrl);
                }
            });
        }

        let perm = await PushNotifications.checkPermissions();
        if (perm.receive === 'prompt' || perm.receive === 'prompt-with-rationale') {
            if (!askPermission) {
                pushPermission.value = 'default';
                return false;
            }
            perm = await PushNotifications.requestPermissions();
        }

        if (perm.receive === 'granted') {
            pushPermission.value = 'granted';
            await PushNotifications.register();
            return true;
        }

        pushPermission.value = perm.receive === 'denied' ? 'denied' : 'default';
        return false;
    };

    const setupWebPush = async ({ fcmWeb, askPermission = false, onForegroundMessage } = {}) => {
        if (typeof window === 'undefined' || Capacitor.isNativePlatform()) return false;
        if (!('Notification' in window) || !('serviceWorker' in navigator) || !fcmWeb?.enabled) {
            if (!('Notification' in window) || !('serviceWorker' in navigator)) {
                pushPermission.value = 'unsupported';
            }
            return false;
        }

        let permission = Notification.permission;
        if (permission === 'default') {
            if (!askPermission) {
                pushPermission.value = 'default';
                return false;
            }
            permission = await Notification.requestPermission();
        }

        pushPermission.value = permission;
        if (permission !== 'granted') return false;

        const firebase = await loadFirebaseCompat();
        if (!firebase.apps?.length) {
            firebase.initializeApp({
                apiKey: fcmWeb.api_key,
                authDomain: fcmWeb.auth_domain,
                projectId: fcmWeb.project_id,
                storageBucket: fcmWeb.storage_bucket,
                messagingSenderId: fcmWeb.messaging_sender_id,
                appId: fcmWeb.app_id,
            });
        }

        const swRegistration = await navigator.serviceWorker.ready;
        const messaging = firebase.messaging();

        if (!webListenersBound) {
            webListenersBound = true;
            messaging.onMessage((payload) => {
                const title = payload.notification?.title || payload.data?.title || 'Notifikasi Baru';
                const body = payload.notification?.body || payload.data?.body || '';
                onForegroundMessage?.({ title, body, data: payload.data || {} });
            });
        }

        const token = await messaging.getToken({
            vapidKey: fcmWeb.vapid_key,
            serviceWorkerRegistration: swRegistration,
        });

        if (token) {
            await saveTokenToServer(token, 'web');
            return true;
        }

        return false;
    };

    const initPushIfGranted = async (options = {}) => {
        try {
            if (Capacitor.isNativePlatform()) {
                return await setupNativePush({ ...options, askPermission: false });
            }
            return await setupWebPush({ ...options, askPermission: false });
        } catch (e) {
            console.warn('Init push notification skipped:', e);
            return false;
        }
    };

    const requestAndEnablePush = async (options = {}) => {
        isRegisteringPush.value = true;
        pushStatusMessage.value = '';
        try {
            const ok = Capacitor.isNativePlatform()
                ? await setupNativePush({ ...options, askPermission: true })
                : await setupWebPush({ ...options, askPermission: true });

            pushStatusMessage.value = ok
                ? 'Notifikasi push berhasil diaktifkan untuk perangkat ini!'
                : 'Izin notifikasi belum diberikan atau diblokir browser.';
            return ok;
        } catch (e) {
            pushStatusMessage.value = e.message || 'Gagal mengaktifkan notifikasi push.';
            return false;
        } finally {
            isRegisteringPush.value = false;
        }
    };

    return {
        pushPermission,
        isRegisteringPush,
        pushStatusMessage,
        registeredToken: registeredTokenRef,
        initPushIfGranted,
        requestAndEnablePush,
    };
}
