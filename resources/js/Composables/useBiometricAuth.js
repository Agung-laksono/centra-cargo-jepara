import { ref } from 'vue';
import axios from 'axios';
import localforage from 'localforage';
import { Capacitor, registerPlugin } from '@capacitor/core';

const BIOMETRIC_STORAGE_KEY = 'cargo_biometric_device';
const ScreenLock = registerPlugin('ScreenLock');

function isNativeScreenLockAvailable() {
    try {
        return typeof window !== 'undefined'
            && Capacitor.isNativePlatform()
            && Capacitor.isPluginAvailable('ScreenLock');
    } catch (e) {
        return false;
    }
}

function stringToUint8Array(str) {
    const encoder = new TextEncoder();
    return encoder.encode(str);
}

function base64ToBuffer(base64) {
    try {
        let str = base64.replace(/-/g, '+').replace(/_/g, '/');
        while (str.length % 4 !== 0) {
            str += '=';
        }
        const binary = window.atob(str);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    } catch (e) {
        return stringToUint8Array(base64).buffer;
    }
}

function generateNativeCredentialId() {
    const bytes = new Uint8Array(16);
    if (typeof window !== 'undefined' && window.crypto?.getRandomValues) {
        window.crypto.getRandomValues(bytes);
    } else {
        for (let i = 0; i < bytes.length; i++) {
            bytes[i] = Math.floor(Math.random() * 256);
        }
    }
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    return `cap-lock-${hex}`;
}

function mapAuthError(err, fallbackMessage) {
    const serverMessage = err?.response?.data?.message;
    if (serverMessage) {
        return serverMessage;
    }

    const name = err?.name || '';
    const msg = (err?.message || '').toLowerCase();

    if (name === 'NotAllowedError' || msg.includes('cancel') || msg.includes('batal') || msg.includes('abort')) {
        return 'Verifikasi kunci layar dibatalkan.';
    }
    if (name === 'SecurityError') {
        return 'Kunci layar browser memerlukan koneksi aman (HTTPS) atau aplikasi mobile resmi.';
    }
    if (name === 'NotSupportedError') {
        return 'Perangkat atau browser ini belum mendukung kunci layar.';
    }

    return err?.message || fallbackMessage;
}

export function useBiometricAuth() {
    const isSupported = ref(false);
    const isAuthenticating = ref(false);
    const isRegistering = ref(false);
    const registeredUser = ref(null);
    const errorMessage = ref(null);

    const saveStoredDevice = async (deviceData) => {
        await localforage.setItem(BIOMETRIC_STORAGE_KEY, deviceData);
        if (isNativeScreenLockAvailable()) {
            try {
                await ScreenLock.saveCredential({ payload: JSON.stringify(deviceData) });
            } catch (e) {}
        }
        registeredUser.value = deviceData.user || null;
    };

    const clearStoredDevice = async () => {
        await localforage.removeItem(BIOMETRIC_STORAGE_KEY);
        if (isNativeScreenLockAvailable()) {
            try {
                await ScreenLock.clearCredential();
            } catch (e) {}
        }
        registeredUser.value = null;
    };

    // Periksa apakah perangkat mendukung kunci layar HP (Native Capacitor atau WebAuthn)
    const checkSupport = async () => {
        if (isNativeScreenLockAvailable()) {
            try {
                const res = await ScreenLock.isAvailable();
                isSupported.value = Boolean(res?.available);
                return isSupported.value;
            } catch (e) {
                isSupported.value = false;
                return false;
            }
        }

        if (typeof window === 'undefined' || !window.PublicKeyCredential) {
            isSupported.value = false;
            return false;
        }

        try {
            const available = await window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
            isSupported.value = Boolean(available);
            return isSupported.value;
        } catch (e) {
            isSupported.value = false;
            return false;
        }
    };

    // Muat data kunci layar yang sudah terdaftar di HP ini
    const loadRegisteredDevice = async () => {
        try {
            let data = await localforage.getItem(BIOMETRIC_STORAGE_KEY);

            if ((!data || !data.credentialId || !data.authToken) && isNativeScreenLockAvailable()) {
                const nativeRes = await ScreenLock.getCredential();
                if (nativeRes?.payload) {
                    const parsed = JSON.parse(nativeRes.payload);
                    if (parsed?.credentialId && parsed?.authToken) {
                        data = parsed;
                        await localforage.setItem(BIOMETRIC_STORAGE_KEY, data);
                    }
                }
            }

            if (data && data.credentialId && data.authToken) {
                registeredUser.value = data.user || null;
                return data;
            }
        } catch (e) {
            console.warn('Gagal memuat biometric local storage:', e);
        }
        registeredUser.value = null;
        return null;
    };

    // Daftarkan kunci layar perangkat saat ini untuk user yang sedang aktif
    const registerDevice = async (user) => {
        errorMessage.value = null;
        isRegistering.value = true;

        const supported = await checkSupport();
        if (!supported) {
            isRegistering.value = false;
            const msg = isNativeScreenLockAvailable()
                ? 'HP belum mengaktifkan kunci layar (PIN, Pola, atau Sidik Jari). Aktifkan di Pengaturan Keamanan HP terlebih dahulu.'
                : 'Perangkat ini belum mengaktifkan kunci layar (PIN/Pola/Sidik Jari) atau browser belum mendukung.';
            errorMessage.value = msg;
            throw new Error(msg);
        }

        try {
            let credentialId = '';
            let mode = 'webauthn';

            if (isNativeScreenLockAvailable()) {
                await ScreenLock.authenticate({
                    title: 'Aktifkan Kunci Layar HP',
                    subtitle: 'Verifikasi sidik jari, wajah, PIN, atau pola HP Anda',
                });
                credentialId = generateNativeCredentialId();
                mode = 'native';
            } else {
                const challenge = window.crypto.getRandomValues(new Uint8Array(32));
                const userIdBytes = stringToUint8Array(String(user.id || '1'));

                const publicKeyOptions = {
                    challenge: challenge,
                    rp: {
                        name: 'Jepara Cargo Mobile',
                        id: window.location.hostname,
                    },
                    user: {
                        id: userIdBytes,
                        name: user.email || 'user@jeparacargo.com',
                        displayName: user.name || 'Supir / Staf Jepara Cargo',
                    },
                    pubKeyCredParams: [
                        { type: 'public-key', alg: -7 },
                        { type: 'public-key', alg: -257 },
                    ],
                    authenticatorSelection: {
                        authenticatorAttachment: 'platform',
                        userVerification: 'required',
                        requireResidentKey: false,
                    },
                    timeout: 60000,
                };

                const credential = await navigator.credentials.create({
                    publicKey: publicKeyOptions,
                });

                if (!credential || !credential.id) {
                    throw new Error('Verifikasi kunci layar dibatalkan.');
                }

                credentialId = credential.id;
            }

            const response = await axios.post('/biometric/register', {
                credential_id: credentialId,
                device_name: navigator.userAgent.substring(0, 100),
            });

            if (response.data.status === 'success') {
                const deviceData = {
                    credentialId,
                    authToken: response.data.auth_token,
                    user: response.data.user || user,
                    mode,
                    registeredAt: new Date().toISOString(),
                };

                await saveStoredDevice(deviceData);
                return response.data;
            }

            throw new Error(response.data.message || 'Gagal mendaftarkan kunci layar.');
        } catch (err) {
            const friendly = mapAuthError(err, 'Verifikasi kunci layar gagal.');
            errorMessage.value = friendly;
            throw new Error(friendly);
        } finally {
            isRegistering.value = false;
        }
    };

    // Masuk dengan Kunci Layar HP (Sidik Jari, Wajah, PIN, atau Pola)
    const loginWithBiometric = async () => {
        errorMessage.value = null;
        isAuthenticating.value = true;

        const deviceData = await loadRegisteredDevice();
        if (!deviceData) {
            isAuthenticating.value = false;
            const msg = 'Belum ada akun yang dihubungkan dengan kunci layar di perangkat ini.';
            errorMessage.value = msg;
            throw new Error(msg);
        }

        try {
            if (deviceData.mode === 'native' || isNativeScreenLockAvailable()) {
                if (!isNativeScreenLockAvailable()) {
                    throw new Error('Kunci layar perangkat ini hanya dapat dibuka melalui aplikasi mobile.');
                }

                await ScreenLock.authenticate({
                    title: 'Masuk dengan Kunci Layar',
                    subtitle: `Verifikasi untuk masuk sebagai ${deviceData.user?.name || 'Pengguna'}`,
                });
            } else {
                const challenge = window.crypto.getRandomValues(new Uint8Array(32));
                const rawIdBuffer = base64ToBuffer(deviceData.credentialId);

                const assertion = await navigator.credentials.get({
                    publicKey: {
                        challenge: challenge,
                        allowCredentials: [
                            {
                                type: 'public-key',
                                id: rawIdBuffer,
                                transports: ['internal'],
                            },
                        ],
                        userVerification: 'required',
                        timeout: 60000,
                    },
                });

                if (!assertion) {
                    throw new Error('Verifikasi kunci layar dibatalkan.');
                }
            }

            const res = await axios.post('/biometric/login', {
                credential_id: deviceData.credentialId,
                auth_token: deviceData.authToken,
            });

            if (res.data.status === 'success') {
                window.location.href = res.data.redirect_url || '/dashboard';
                return res.data;
            }

            throw new Error(res.data.message || 'Autentikasi gagal.');
        } catch (err) {
            if (err?.response?.status === 401) {
                await clearStoredDevice();
            }
            const friendly = mapAuthError(err, 'Verifikasi kunci layar gagal atau dibatalkan.');
            errorMessage.value = friendly;
            throw new Error(friendly);
        } finally {
            isAuthenticating.value = false;
        }
    };

    // Hapus tautan kunci layar
    const removeBiometric = async () => {
        try {
            await axios.post('/biometric/disable');
        } catch (e) {}
        await clearStoredDevice();
    };

    return {
        isSupported,
        isAuthenticating,
        isRegistering,
        registeredUser,
        errorMessage,
        checkSupport,
        loadRegisteredDevice,
        registerDevice,
        loginWithBiometric,
        removeBiometric,
    };
}
