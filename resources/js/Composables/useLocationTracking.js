import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import axios from 'axios';
import { Capacitor, registerPlugin } from '@capacitor/core';
const BackgroundGeolocation = registerPlugin('BackgroundGeolocation');

export function useLocationTracking(tokenSource) {
    let watcherId = null;
    let browserWatchId = null;
    let isMounted = false;

    const isTracking = ref(false);
    const hasSynced = ref(false);
    const lastSyncTime = ref(null);
    const trackingError = ref(null);
    const currentLocation = ref(null);

    const resolvedToken = computed(() => {
        if (typeof tokenSource === 'function') {
            return tokenSource() || null;
        }
        if (tokenSource && typeof tokenSource === 'object' && 'value' in tokenSource) {
            return tokenSource.value || null;
        }
        return tokenSource || null;
    });

    const sendLocation = (lat, lng) => {
        if (typeof lat === 'number' && typeof lng === 'number') {
            currentLocation.value = { lat, lng };
        }
        const activeToken = resolvedToken.value;
        if (!activeToken) return;

        axios.post('/api/driver/location', {
            token: activeToken,
            lat: lat,
            lng: lng,
        }).then(() => {
            lastSyncTime.value = new Date();
            trackingError.value = null;
            hasSynced.value = true;
        }).catch(e => {
            console.error('Failed to sync location', e);
            trackingError.value = 'Gagal kirim: ' + (e?.response?.status || e?.message || 'unknown');
        });
    };

    const startBrowserGeolocation = (enableWatch = true) => {
        if (typeof navigator !== 'undefined' && 'geolocation' in navigator) {
            // Ambil posisi awal segera
            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    trackingError.value = null;
                    sendLocation(pos.coords.latitude, pos.coords.longitude);
                },
                (err) => {
                    console.warn('Geolocation initial error:', err.message);
                    if (err.code === 1 && !enableWatch) {
                        trackingError.value = 'Izin lokasi GPS belum diaktifkan';
                    }
                },
                { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
            );

            if (!enableWatch || browserWatchId !== null) {
                return;
            }

            // Pantau pergerakan secara real-time di browser / PWA
            browserWatchId = navigator.geolocation.watchPosition(
                (pos) => {
                    trackingError.value = null;
                    sendLocation(pos.coords.latitude, pos.coords.longitude);
                },
                (err) => {
                    console.warn('Geolocation watch error:', err.message);
                    if (err.code === 1) {
                        trackingError.value = 'Izin lokasi GPS belum diaktifkan';
                    }
                },
                { enableHighAccuracy: true, maximumAge: 10000 }
            );
        }
    };

    const stopTracking = () => {
        if (watcherId !== null) {
            try {
                BackgroundGeolocation.removeWatcher({ id: watcherId });
            } catch (e) {}
            watcherId = null;
        }

        if (browserWatchId !== null && typeof navigator !== 'undefined' && navigator.geolocation) {
            navigator.geolocation.clearWatch(browserWatchId);
            browserWatchId = null;
        }

        isTracking.value = false;
        hasSynced.value = false;
    };

    const startTracking = async () => {
        const activeToken = resolvedToken.value;
        if (!activeToken) {
            stopTracking();
            trackingError.value = null;
            return;
        }

        stopTracking();
        trackingError.value = null;
        isTracking.value = true;

        // 1. Gunakan BackgroundGeolocation Capacitor saat berjalan di Native Android/iOS App
        let nativeStarted = false;
        if (Capacitor.isNativePlatform()) {
            try {
                let dynamicDistance = 10;
                try {
                    const res = await axios.get('/api/settings/tracking-distance');
                    if (res.data && res.data.distance) {
                        dynamicDistance = parseInt(res.data.distance, 10);
                    }
                } catch (err) {}

                if (!resolvedToken.value) {
                    stopTracking();
                    return;
                }

                watcherId = await BackgroundGeolocation.addWatcher(
                    {
                        backgroundMessage: "Aplikasi sedang melacak lokasi armada Anda.",
                        backgroundTitle: "Melacak Lokasi Supir",
                        requestPermissions: true,
                        stale: false,
                        distanceFilter: dynamicDistance
                    },
                    function (location, error) {
                        if (error) {
                            if (error.code === "NOT_AUTHORIZED") {
                                trackingError.value = "Izin lokasi ditolak";
                            }
                            return;
                        }

                        if (location) {
                            trackingError.value = null;
                            sendLocation(location.latitude, location.longitude);
                        }
                    }
                );
                nativeStarted = true;
            } catch (e) {
                nativeStarted = false;
            }
        }

        // 2. Ambil posisi awal segera, dan aktifkan watchPosition browser jika bukan native
        startBrowserGeolocation(!nativeStarted);
    };

    watch(resolvedToken, (newToken, oldToken) => {
        if (!isMounted) return;
        if (!newToken) {
            stopTracking();
            trackingError.value = null;
            return;
        }
        if (newToken !== oldToken || !isTracking.value) {
            startTracking();
        }
    });

    onMounted(() => {
        isMounted = true;
        if (resolvedToken.value) {
            startTracking();
        }
    });

    onUnmounted(() => {
        isMounted = false;
        stopTracking();
    });

    return {
        startTracking,
        stopTracking,
        isTracking,
        hasSynced,
        lastSyncTime,
        trackingError,
        currentLocation
    };
}
