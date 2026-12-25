<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import Sortable from 'sortablejs';
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import localforage from 'localforage';
import axios from 'axios';
import { useLocationTracking } from '@/Composables/useLocationTracking';
import { useBiometricAuth } from '@/Composables/useBiometricAuth';
import { Fullscreen } from '@boengli/capacitor-fullscreen';
import { StatusBar } from '@capacitor/status-bar';
import DriverProfileModal from '@/Components/DriverProfileModal.vue';
import DriverPartnershipModal from '@/Components/DriverPartnershipModal.vue';
import DriverStandbyActivityFeed from '@/Components/DriverStandbyActivityFeed.vue';
import DriverActivityLogModal from '@/Components/DriverActivityLogModal.vue';
import DriverHistoryModal from '@/Components/DriverHistoryModal.vue';
import DriverFinanceModal from '@/Components/DriverFinanceModal.vue';
import DriverRouteMapModal from '@/Components/DriverRouteMapModal.vue';
import ManifestReassignBlockedModal from '@/Components/ManifestReassignBlockedModal.vue';
import { useDriverTheme } from '@/Composables/useDriverTheme';
import { useDriverHardwareBack, useBackHandler } from '@/Composables/useDriverBackHandler';
import { usePullToRefresh } from '@/Composables/usePullToRefresh';
import { BarcodeScanner as NativeBarcodeScanner, BarcodeFormat } from '@capacitor-mlkit/barcode-scanning';
import { Capacitor } from '@capacitor/core';

const props = defineProps({
    manifest: Object,
    pickups: Array,
    activeManifests: {
        type: Array,
        default: () => [],
    },
    defaultScope: {
        type: [String, Number],
        default: 'ALL',
    },
});

const isProfileModalOpen = ref(false);
const isPartnershipModalOpen = ref(false);
const isHistoryModalOpen = ref(false);
const isFinanceModalOpen = ref(false);
const isActivityLogModalOpen = ref(false);
const isRouteMapOpen = ref(false);
const standbyLogs = ref([]);
const isLoadingStandbyLogs = ref(false);
const { mountDriverTheme, unmountDriverTheme, setStatusBarForceDark, syncStatusBar, isDark: isDriverDark } = useDriverTheme();
const { mountHardwareBack, unmountHardwareBack } = useDriverHardwareBack();
const nativeToast = ref(null);
let nativeToastTimer = null;

const showNativeToast = (text, type = 'info') => {
    clearTimeout(nativeToastTimer);
    nativeToast.value = { text, type };
    nativeToastTimer = setTimeout(() => {
        nativeToast.value = null;
    }, 3800);
};

const fetchStandbyLogs = async () => {
    try {
        isLoadingStandbyLogs.value = true;
        const res = await axios.get('/api/driver/activity-logs', { params: { limit: 5 } });
        standbyLogs.value = Array.isArray(res.data?.logs) ? res.data.logs : [];
    } catch (e) {
    } finally {
        isLoadingStandbyLogs.value = false;
    }
};

// Audio Beep Effect via Web Audio API
const playBeep = (type = 'success') => {
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain);
        gain.connect(audioCtx.destination);

        if (type === 'success') {
            osc.frequency.setValueAtTime(880, audioCtx.currentTime);
            osc.frequency.exponentialRampToValueAtTime(1320, audioCtx.currentTime + 0.12);
            gain.gain.setValueAtTime(0.2, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.15);
            osc.start();
            osc.stop(audioCtx.currentTime + 0.15);
        } else if (type === 'duplicate') {
            osc.frequency.setValueAtTime(440, audioCtx.currentTime);
            osc.frequency.setValueAtTime(330, audioCtx.currentTime + 0.1);
            gain.gain.setValueAtTime(0.25, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.25);
            osc.start();
            osc.stop(audioCtx.currentTime + 0.25);
        } else {
            osc.type = 'sawtooth';
            osc.frequency.setValueAtTime(220, audioCtx.currentTime);
            gain.gain.setValueAtTime(0.3, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.3);
            osc.start();
            osc.stop(audioCtx.currentTime + 0.3);
        }
    } catch (e) {
        // Fallback jika audio dicegah browser
    }
};

const manifestEntries = computed(() => {
    if (Array.isArray(props.activeManifests) && props.activeManifests.length > 0) {
        return props.activeManifests;
    }
    if (props.manifest?.id) {
        return [{
            manifest: props.manifest,
            pickups: props.pickups || [],
        }];
    }
    return [];
});

const operationalManifestEntries = computed(() => {
    return manifestEntries.value.filter(
        (entry) => entry?.manifest?.id && !['STANDBY', 'PREPARING', 'COMPLETED', 'SELESAI', 'CANCELLED'].includes(entry.manifest.status)
    );
});

const selectedManifestScope = ref(
    props.defaultScope !== undefined && props.defaultScope !== null && props.defaultScope !== ''
        ? (props.defaultScope === 'ALL' ? 'ALL' : Number(props.defaultScope))
        : (operationalManifestEntries.value.length > 1 ? 'ALL' : (operationalManifestEntries.value[0]?.manifest?.id ?? 'ALL'))
);

const selectManifestScope = (scope) => {
    isReordering.value = false;
    selectedManifestScope.value = scope === 'ALL' ? 'ALL' : Number(scope);
};

// Identifikasi status Standby (belum ada penugasan pickup aktif atau belum handshake)
const isStandby = computed(() => {
    if (operationalManifestEntries.value.length === 0) {
        return true;
    }
    return titikJemput.value.length === 0;
});

const mapPickupItem = (t, manifestObj = null) => ({
    ...t,
    uid: t.uid || `${t.manifest_id || manifestObj?.id || '0'}-${t.id}`,
    manifest_id: t.manifest_id || manifestObj?.id || null,
    manifest_token: t.manifest_token || manifestObj?.token || null,
    expedition_name: t.expedition_name || manifestObj?.expedition_name || 'Ekspedisi',
    expedition_color: t.expedition_color || manifestObj?.expedition_color || '#8B5A2B',
});

const initialPickups = computed(() => {
    if (operationalManifestEntries.value.length > 0) {
        const items = [];
        for (const entry of operationalManifestEntries.value) {
            for (const p of (entry.pickups || [])) {
                items.push(mapPickupItem(p, entry.manifest));
            }
        }
        return items;
    }
    if (props.pickups && props.pickups.length > 0) {
        return props.pickups.map(p => mapPickupItem(p, props.manifest));
    }
    return [];
});

const titikJemput = ref([...initialPickups.value]);
const isReordering = ref(false);
const pickupSortableContainer = ref(null);
let pickupSortableInstance = null;
const DB_STORE_KEY = 'pickup_deliveries';
const DB_ROUTE_ORDER_KEY = 'pickup_route_order';
const DB_QUEUE_KEY = 'pickup_sync_queue';

// Fitur Handshake Manifest & Supir
const isManifestScannerOpen = ref(false);
const showManualManifestInput = ref(false);
const manualManifestCode = ref('');
const isClaimingManifest = ref(false);
const claimManifestError = ref('');
const claimSuccessMessage = ref('');

const openManifestScanner = async () => {
    if (!onboardingState.value.canScanManifest) return;
    claimManifestError.value = '';

    // Khusus Android / iOS Native Capacitor: Gunakan QR Scanner Native langsung tanpa buka web modal
    if (Capacitor.isNativePlatform()) {
        try {
            const perm = await NativeBarcodeScanner.checkPermissions();
            if (perm.camera !== 'granted') {
                const req = await NativeBarcodeScanner.requestPermissions();
                if (req.camera !== 'granted' && req.camera !== 'limited') {
                    showNativeToast('Izin kamera ditolak. Harap izinkan akses kamera di pengaturan HP.', 'error');
                    return;
                }
            }

            try {
                const { available } = await NativeBarcodeScanner.isGoogleBarcodeScannerModuleAvailable();
                if (!available) {
                    await NativeBarcodeScanner.installGoogleBarcodeScannerModule();
                }
            } catch (e) {}

            const { barcodes } = await NativeBarcodeScanner.scan({
                formats: [BarcodeFormat.QrCode],
            });

            if (barcodes && barcodes.length > 0) {
                const scannedCode = barcodes[0].displayValue || barcodes[0].rawValue;
                if (scannedCode) {
                    onManifestQrScanned(scannedCode);
                }
            }
            return;
        } catch (err) {
            const errMsg = (err?.message || '').toLowerCase();
            if (errMsg.includes('cancel') || errMsg.includes('canceled') || errMsg.includes('cancelled') || errMsg.includes('dismissed') || errMsg.includes('abort')) {
                return;
            }
            console.warn('Native QR scanner error, fallback ke web scanner:', err);
        }
    }

    // Fallback jika dibuka di browser web desktop
    isManifestScannerOpen.value = true;
};

const reassignModal = ref({
    show: false,
    code: '',
    driverName: '',
    vehicleName: '',
    manifestId: '',
    manifestType: 'PICKUP',
    manifestToken: '',
    isInTransit: true,
    message: '',
    pendingRequest: null,
});

const handleClaimManifest = async (scannedCode) => {
    const code = (scannedCode || manualManifestCode.value || reassignModal.value.code).trim();
    if (!code) return;

    try {
        isClaimingManifest.value = true;
        claimManifestError.value = '';

        const res = await axios.post('/api/driver/claim-manifest', {
            token: code,
        });

        if (res.data.status === 'requires_admin_approval' || res.data.status === 'confirm_reassign') {
            reassignModal.value = {
                show: true,
                code: code,
                driverName: res.data.current_driver?.name || 'Supir Lain',
                vehicleName: res.data.current_driver?.vehicle_name || 'Armada Terdaftar',
                manifestId: res.data.manifest?.id || '',
                manifestType: res.data.manifest?.manifest_type || 'PICKUP',
                manifestToken: res.data.manifest?.token || code,
                isInTransit: Boolean(res.data.is_in_transit),
                message: res.data.message || '',
                pendingRequest: res.data.pending_request || null,
            };
            isManifestScannerOpen.value = false;
            showManualManifestInput.value = false;
            if (navigator.vibrate) navigator.vibrate([150, 80, 150]);
            return;
        }

        if (res.data.status === 'success') {
            if (navigator.vibrate) navigator.vibrate([100, 50, 100]);
            claimSuccessMessage.value = res.data.message || 'Surat Tugas berhasil diambil!';
            isManifestScannerOpen.value = false;
            showManualManifestInput.value = false;
            manualManifestCode.value = '';
            reassignModal.value.show = false;
            
            setTimeout(() => {
                if (res.data.redirect_url) {
                    window.location.href = res.data.redirect_url;
                } else {
                    window.location.reload();
                }
            }, 800);
        } else {
            claimManifestError.value = res.data.message || 'Gagal mengambil surat tugas.';
            if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
        }
    } catch (err) {
        claimManifestError.value = err.response?.data?.message || err.message || 'Kode Surat Tugas tidak valid atau tidak cocok.';
        if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
    } finally {
        isClaimingManifest.value = false;
    }
};

const onReassignRequestSubmitted = (data) => {
    if (data?.message) {
        showNativeToast(data.message, 'success');
    }
    fetchStandbyLogs();
};

const onManifestQrScanned = (scannedText) => {
    isManifestScannerOpen.value = false;
    handleClaimManifest(scannedText);
};

const initializeOfflineDB = async () => {
    if (operationalManifestEntries.value.length === 0) {
        titikJemput.value = [];
        return;
    }

    const freshItems = initialPickups.value;
    const localData = (await localforage.getItem(DB_STORE_KEY)) || [];
    const savedOrder = (await localforage.getItem(DB_ROUTE_ORDER_KEY)) || [];
    const localMap = new Map(
        Array.isArray(localData)
            ? localData.map(item => [item.uid || `${item.manifest_id || '0'}-${item.id}`, item])
            : []
    );

    const merged = freshItems.map((fresh) => {
        const cached = localMap.get(fresh.uid);
        if (!cached) return fresh;

        const cachedDone = Array.isArray(cached.shipments)
            && cached.shipments.length > 0
            && cached.shipments.every(s => s.status === 'Diterima' || s.status === 'Selesai');

        if (!cachedDone) return fresh;

        return {
            ...fresh,
            shipments: (fresh.shipments || []).map(s => ({ ...s, status: 'Diterima' })),
        };
    });

    if (Array.isArray(savedOrder) && savedOrder.length > 0) {
        const orderIndex = new Map(savedOrder.map((uid, idx) => [String(uid), idx]));
        merged.sort((a, b) => {
            const ai = orderIndex.has(String(a.uid)) ? orderIndex.get(String(a.uid)) : Number.MAX_SAFE_INTEGER;
            const bi = orderIndex.has(String(b.uid)) ? orderIndex.get(String(b.uid)) : Number.MAX_SAFE_INTEGER;
            return ai - bi;
        });
    }

    titikJemput.value = merged;
    await localforage.setItem(DB_STORE_KEY, titikJemput.value);
    syncToServer();
};

let savePickupDebounce = null;
watch(titikJemput, () => {
    clearTimeout(savePickupDebounce);
    savePickupDebounce = setTimeout(() => {
        localforage.setItem(DB_STORE_KEY, titikJemput.value);
        localforage.setItem(DB_ROUTE_ORDER_KEY, titikJemput.value.map(t => t.uid));
    }, 1000);
}, { deep: true });

const queueSyncJob = async (action, data) => {
    let queue = await localforage.getItem(DB_QUEUE_KEY) || [];
    queue.push({ action, data, timestamp: new Date().getTime() });
    await localforage.setItem(DB_QUEUE_KEY, queue);
    syncToServer();
};

const syncToServer = async () => {
    if (!navigator.onLine) return;
    
    let queue = await localforage.getItem(DB_QUEUE_KEY) || [];
    if (queue.length === 0) return;
    
    let failedQueue = [];
    for (let job of queue) {
        try {
            await axios.post('/api/pickup/sync', job);
        } catch (error) {
            failedQueue.push(job);
        }
    }
    await localforage.setItem(DB_QUEUE_KEY, failedQueue);
};

const activeManifest = computed(() => {
    if (selectedManifestScope.value !== 'ALL') {
        const matched = operationalManifestEntries.value.find(
            (e) => Number(e.manifest?.id) === Number(selectedManifestScope.value)
        );
        if (matched?.manifest) {
            return matched.manifest;
        }
    }
    if (props.manifest?.id) return props.manifest;
    return operationalManifestEntries.value[0]?.manifest || {
        id: null,
        driver_name: page.props.auth?.user?.name || 'Supir Pickup',
        token: null,
        status: 'STANDBY'
    };
});

const isAllScopeMode = computed(() => selectedManifestScope.value === 'ALL' && operationalManifestEntries.value.length > 1);

// Tracking Lokasi Supir tetap berjalan di background hanya saat ada manifest aktif
const activeTrackingToken = computed(() => (isStandby.value ? null : (activeManifest.value?.token || null)));
const { isTracking, hasSynced, lastSyncTime, trackingError, stopTracking, currentLocation: driverCurrentLocation } = useLocationTracking(activeTrackingToken);

const isSticky = ref(false);

const handleScroll = () => {
    isSticky.value = window.scrollY > 100;
};

const page = usePage();
const {
    isSupported: isBiometricSupported,
    isRegistering: isBiometricRegistering,
    registeredUser: biometricRegisteredUser,
    checkSupport: checkBiometricSupport,
    loadRegisteredDevice: loadBiometricDevice,
    registerDevice: registerBiometricDevice,
} = useBiometricAuth();

const showBiometricPrompt = ref(false);
const biometricSuccessToast = ref(null);

const handleActivateBiometric = async () => {
    try {
        const user = page.props.auth?.user;
        if (!user) {
            showNativeToast('Sesi supir belum terhubung.', 'error');
            return;
        }
        await registerBiometricDevice(user);
        showBiometricPrompt.value = false;
        biometricSuccessToast.value = 'Kunci layar HP berhasil dihubungkan! Tugas berikutnya bisa dibuka instan.';
        setTimeout(() => {
            biometricSuccessToast.value = null;
        }, 4500);
    } catch (e) {
        if (e.message && !e.message.includes('dibatalkan')) {
            showNativeToast(e.message || 'Gagal mengaktifkan kunci layar.', 'error');
        }
    }
};

const dismissBiometricPrompt = () => {
    showBiometricPrompt.value = false;
    sessionStorage.setItem('driver_biometric_dismissed', 'true');
};

onMounted(() => {
    window.addEventListener('online', syncToServer);
    window.addEventListener('scroll', handleScroll, { passive: true });
    initializeOfflineDB();

    // Periksa dukungan kunci layar HP / Biometrik & tampilkan tawaran jika belum aktif
    checkBiometricSupport().then(async (supported) => {
        if (supported) {
            const registered = await loadBiometricDevice();
            const isDismissed = sessionStorage.getItem('driver_biometric_dismissed') === 'true';
            if (!registered && !isDismissed && page.props.auth?.user) {
                setTimeout(() => {
                    showBiometricPrompt.value = true;
                }, 1800);
            }
        }
    });

    if (typeof window !== 'undefined' && window.Capacitor?.isNativePlatform?.()) {
        StatusBar.setOverlaysWebView({ overlay: false }).catch(() => {}).finally(() => {
            syncStatusBar();
        });
        StatusBar.show().catch(() => {});
        window.Capacitor?.Plugins?.SystemBars?.hide?.({ bar: 'NavigationBar' }).catch(() => {});
    } else if (typeof window !== 'undefined' && !window.Capacitor?.isNativePlatform?.()) {
        const urlParams = new URLSearchParams(window.location.search);
        const token = urlParams.get('token');
        if (token && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
            window.location.href = `jeparacargo://${window.location.pathname.substring(1)}?token=${token}`;
        }
    }
});

onUnmounted(() => {
    window.removeEventListener('online', syncToServer);
    window.removeEventListener('scroll', handleScroll);
    
    if (typeof window !== 'undefined' && window.Capacitor?.isNativePlatform?.()) {
        StatusBar.show().catch(() => {});
        window.Capacitor?.Plugins?.SystemBars?.hide?.({ bar: 'NavigationBar' }).catch(() => {});
    }
});

// Status & Ringkasan Titik (mengikuti filter surat jalan aktif atau Semua Rute)
const visiblePickups = computed(() => {
    if (selectedManifestScope.value === 'ALL') {
        return titikJemput.value;
    }
    return titikJemput.value.filter(t => Number(t.manifest_id) === Number(selectedManifestScope.value));
});

const selesaiList = computed(() => {
    return visiblePickups.value.filter(t => t.shipments.every(s => s.status === 'Diterima' || s.status === 'Selesai'));
});
const antreanList = computed(() => {
    return visiblePickups.value.filter(t => !t.shipments.every(s => s.status === 'Diterima' || s.status === 'Selesai'));
});

const applyPickupAntreanReorder = (reorderedAntrean) => {
    const antreanUids = new Set(reorderedAntrean.map(t => t.uid));
    let cursor = 0;
    titikJemput.value = titikJemput.value.map((item) => {
        if (antreanUids.has(item.uid)) {
            const replacement = reorderedAntrean[cursor];
            cursor += 1;
            return replacement;
        }
        return item;
    });
};

const movePickupUp = (index) => {
    const list = [...antreanList.value];
    if (index > 0 && index < list.length) {
        const temp = list[index];
        list[index] = list[index - 1];
        list[index - 1] = temp;
        applyPickupAntreanReorder(list);
    }
};

const movePickupDown = (index) => {
    const list = [...antreanList.value];
    if (index >= 0 && index < list.length - 1) {
        const temp = list[index];
        list[index] = list[index + 1];
        list[index + 1] = temp;
        applyPickupAntreanReorder(list);
    }
};

const initPickupSortable = () => {
    if (pickupSortableInstance) {
        try {
            pickupSortableInstance.destroy();
        } catch (e) {}
        pickupSortableInstance = null;
    }
    const el = pickupSortableContainer.value?.$el || pickupSortableContainer.value;
    if (!el) return;

    pickupSortableInstance = new Sortable(el, {
        animation: 250,
        handle: '.drag-handle',
        disabled: !isReordering.value,
        forceFallback: true,
        fallbackClass: 'shadow-2xl ring-2 ring-primary opacity-95',
        ghostClass: 'opacity-30',
        onEnd: (evt) => {
            if (evt.oldIndex === evt.newIndex) return;
            const list = [...antreanList.value];
            const [item] = list.splice(evt.oldIndex, 1);
            if (!item) return;
            list.splice(evt.newIndex, 0, item);
            applyPickupAntreanReorder(list);
        }
    });
};

watch(pickupSortableContainer, () => {
    initPickupSortable();
});

watch(isReordering, (val) => {
    if (pickupSortableInstance) {
        pickupSortableInstance.option('disabled', !val);
    } else if (val) {
        initPickupSortable();
    }
});

const togglePickupReordering = async () => {
    isReordering.value = !isReordering.value;
    if (isReordering.value) {
        if (typeof window !== 'undefined' && window.scrollY > 20) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        return;
    }
    await localforage.setItem(DB_STORE_KEY, titikJemput.value);
    await localforage.setItem(DB_ROUTE_ORDER_KEY, titikJemput.value.map(t => t.uid));
};

const totalTitikSemua = computed(() => visiblePickups.value.length);
const totalKoliSemua = computed(() => visiblePickups.value.reduce((acc, t) => acc + (t.total_koli || 0), 0));
const totalKoliSelesai = computed(() => selesaiList.value.reduce((acc, t) => acc + (t.total_koli || 0), 0));

const pickupMapStops = computed(() => {
    return antreanList.value.map((titik, idx) => ({
        stopKey: `pickup-${titik.uid || titik.id}`,
        order: idx + 1,
        kind: 'pickup',
        entity_id: titik.id,
        title: titik.nama_pengirim,
        subtitle: titik.alamat,
        koliLabel: `${titik.total_koli} Koli`,
        maps_url: titik.maps_url || null,
        lat: titik.latitude ?? null,
        lng: titik.longitude ?? null,
        village: titik.village || null,
        district: titik.district || null,
        city: titik.city || null,
        province: titik.province || null,
        completed: false,
        actionLabel: 'Scan & Angkut',
        raw: titik,
    }));
});

const handlePickupMapAction = (stop) => {
    isRouteMapOpen.value = false;
    if (stop?.raw) {
        bukaModal(stop.raw);
    }
};

// Modal Scanner State
const isModalOpen = ref(false);
const selectedTitik = ref(null);
const isCameraOpen = ref(false);
const barcodeInput = ref('');
const scannedBarcodes = ref([]);
const isSubmitting = ref(false);
const scanMessage = ref(null);
const showForceConfirm = ref(false);
const forceReason = ref('');

const expectedBarcodes = computed(() => selectedTitik.value?.koli_barcodes ?? []);
const totalKoli = computed(() => selectedTitik.value?.total_koli ?? 0);
const scanCount = computed(() => scannedBarcodes.value.length);
const progressPct = computed(() => totalKoli.value > 0 ? Math.round((scanCount.value / totalKoli.value) * 100) : 0);
const allScanned = computed(() => totalKoli.value > 0 && scanCount.value >= totalKoli.value);

watch(allScanned, (done) => {
    if (done) {
        if (navigator.vibrate) navigator.vibrate([100, 50, 100]);
        setTimeout(() => selesaikanJemput(true), 1200); 
    }
});

const bukaModal = (titik) => {
    selectedTitik.value = titik;
    isModalOpen.value = true;
    isCameraOpen.value = false; // Scanner kamera tidak langsung aktif, supir bisa membuka kamera saat sudah siap
    barcodeInput.value = '';
    scannedBarcodes.value = [];
    scanMessage.value = null;
    showForceConfirm.value = false;
    forceReason.value = '';
};

const tutupModal = () => {
    isModalOpen.value = false;
    isCameraOpen.value = false;
    scanMessage.value = null;
    showForceConfirm.value = false;
    forceReason.value = '';
};

const toggleManualKoli = (bc) => {
    if (scannedBarcodes.value.includes(bc)) {
        scannedBarcodes.value = scannedBarcodes.value.filter(k => k !== bc);
        scanMessage.value = { type: 'duplicate', text: `Dibatalkan: ${bc}` };
    } else {
        scannedBarcodes.value.push(bc);
        playBeep('success');
        if (navigator.vibrate) navigator.vibrate(60);
        scanMessage.value = { type: 'ok', text: `Dicatat: ${bc}` };
    }
};

const prosesBarcode = (kode) => {
    const val = (kode || barcodeInput.value).trim();
    if (!val) return;
    barcodeInput.value = '';

    // 1. Cek apakah barcode koli ini sudah di-scan
    if (scannedBarcodes.value.includes(val)) {
        playBeep('duplicate');
        scanMessage.value = { type: 'duplicate', text: `⚠️ Barcode koli "${val}" sudah dicatat.` };
        return;
    }

    // 2. Cek apakah kode cocok dengan salah satu barcode koli yang diharapkan
    if (expectedBarcodes.value.includes(val)) {
        scannedBarcodes.value.push(val);
        playBeep('success');
        scanMessage.value = { type: 'ok', text: `✅ Berhasil discan: ${val}` };
        if (navigator.vibrate) navigator.vibrate(60);
        return;
    }

    // 2b. Cerdas: Cek apakah kode cocok dengan akhiran 3 huruf barcode koli (e.g. "KW9")
    const matchingSuffixBarcode = expectedBarcodes.value.find(bc => {
        const parts = bc.split('-');
        const suffix = parts[parts.length - 1];
        return suffix && suffix.toUpperCase() === val.toUpperCase();
    });

    if (matchingSuffixBarcode) {
        if (scannedBarcodes.value.includes(matchingSuffixBarcode)) {
            playBeep('duplicate');
            scanMessage.value = { type: 'duplicate', text: `⚠️ Barcode koli "${matchingSuffixBarcode}" sudah dicatat.` };
            return;
        }
        scannedBarcodes.value.push(matchingSuffixBarcode);
        playBeep('success');
        scanMessage.value = { type: 'ok', text: `✅ Berhasil discan (${val}): ${matchingSuffixBarcode}` };
        if (navigator.vibrate) navigator.vibrate(60);
        return;
    }

    // 3. Jika kode yang ter-scan adalah NOMOR RESI (Bukan Koli)
    const matchingShipment = selectedTitik.value?.shipments?.find(s => 
        s.resi.toUpperCase() === val.toUpperCase() ||
        val === s.resi.toUpperCase()
    );

    if (matchingShipment) {
        playBeep('error');
        scanMessage.value = { type: 'error', text: `⚠️ Ini Nomor Resi (${matchingShipment.resi})! Wajib scan Barcode Garis Koli fisik per paket.` };
        if (navigator.vibrate) navigator.vibrate([150, 80, 150]);
        return;
    }

    // 4. Jika bukan koli dan bukan resi pengirim ini
    playBeep('error');
    scanMessage.value = { type: 'error', text: `❌ Kode "${val}" tidak cocok dengan koli maupun resi pengirim ini.` };
    if (navigator.vibrate) navigator.vibrate([150, 80, 150]);
};

const handleScan = (decodedText) => {
    prosesBarcode(decodedText);
};

const getWaLink = (titik) => {
    if (!titik.telepon) return null;
    let cleanPhone = titik.telepon.replace(/\D/g, '');
    if (cleanPhone.startsWith('0')) cleanPhone = '62' + cleanPhone.substring(1);
    const text = encodeURIComponent(`Halo ${titik.nama_pengirim}, saya supir ekspedisi yang bertugas menjemput barang mebel hari ini. Apakah barang sudah siap dimuat?`);
    return `https://wa.me/${cleanPhone}?text=${text}`;
};

const getMapsLink = (titik) => {
    if (titik.maps_url && titik.maps_url.startsWith('http')) return titik.maps_url;
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(titik.alamat + ', Jepara')}`;
};

const selesaikanJemput = (auto = false, force = false) => {
    if (!selectedTitik.value || isSubmitting.value) return;
    
    if (!auto && !force && !allScanned.value) {
        showForceConfirm.value = true;
        return;
    }

    isSubmitting.value = true;
    showForceConfirm.value = false;

    if (!props.manifest) {
        setTimeout(() => {
            selectedTitik.value.shipments.forEach(s => s.status = 'Diterima');
            tutupModal();
            isSubmitting.value = false;
        }, 800);
        return;
    }

    selectedTitik.value.shipments.forEach(s => s.status = 'Diterima');

    queueSyncJob('selesaikan_pickup', {
        token: selectedTitik.value.manifest_token || activeManifest.value.token,
        sender_id: selectedTitik.value.id,
        scanned_barcodes: scannedBarcodes.value,
        force: force || (!auto && !allScanned.value),
        force_reason: forceReason.value || null,
    }).then(() => {
        tutupModal();
        isSubmitting.value = false;
    });
};

// ==========================================
// REAL-TIME PARTNERSHIP & MANIFEST LISTENER FOR DRIVER
// ==========================================
import { useEcho } from '@/Composables/useEcho';
import { useDriverPartnershipSync, getPartnershipStatusMeta, getDriverOnboardingState, formatShortDriverName } from '@/Composables/useDriverPartnershipSync';
import DriverVerificationWaitingCard from '@/Components/DriverVerificationWaitingCard.vue';
import DriverAvatar from '@/Components/DriverAvatar.vue';
import DriverBlockedScreen from '@/Components/DriverBlockedScreen.vue';
const { getEcho } = useEcho();
const { startSync, stopSync, reloadDriverPageProps, partnerships, driverProfile, latestStatusEvent } = useDriverPartnershipSync();
const activePartnerships = computed(() => partnerships.value.filter(p => p.status === 'ACTIVE' || !p.status));
const pendingPartnerships = computed(() => partnerships.value.filter(p => p.status === 'PENDING'));
const onboardingState = computed(() => getDriverOnboardingState({
    driverProfile: driverProfile.value,
    partnerships: partnerships.value,
    user: page.props.auth?.user,
}));
const driverAvatarUrl = computed(() => {
    return driverProfile.value?.avatar_url
        || driverProfile.value?.selfie_photo_url
        || page.props.auth?.driver_photo_url
        || activeManifest.value?.driver_photo_url
        || '';
});
const driverBlockState = computed(() => {
    if (driverProfile.value && typeof driverProfile.value.is_blocked === 'boolean') {
        return {
            is_blocked: driverProfile.value.is_blocked,
            reason: driverProfile.value.blocked_reason || '',
            blocked_at: driverProfile.value.blocked_at || '',
        };
    }

    return page.props.auth?.driver_block
        || activeManifest.value?.driver_block
        || { is_blocked: false, reason: '', blocked_at: '' };
});
const isDriverBlocked = computed(() => Boolean(driverBlockState.value?.is_blocked));

watch(() => onboardingState.value.canScanManifest, (canScan) => {
    if (!canScan) {
        isManifestScannerOpen.value = false;
        showManualManifestInput.value = false;
    }
});

watch(isDriverBlocked, (blocked) => {
    if (blocked) {
        isProfileModalOpen.value = false;
        isPartnershipModalOpen.value = false;
        isManifestScannerOpen.value = false;
        showManualManifestInput.value = false;
        stopTracking();
    }
}, { immediate: true });
const partnershipNotification = ref(null);
const registrationFlashSuccess = ref(page.props.flash?.success || '');

const handlePartnershipStatus = (e) => {
    if (navigator.vibrate) navigator.vibrate([200, 100, 200, 100, 300]);
    playBeep(e.status === 'ACTIVE' ? 'success' : 'duplicate');

    const meta = getPartnershipStatusMeta(e.status);
    partnershipNotification.value = {
        status: e.status,
        title: e.title || meta.title,
        message: e.message || meta.buildMessage(e.expeditionName || 'Ekspedisi'),
    };

    // Reload props auth/manifest ringan di latar belakang agar data user ikut sinkron
    setTimeout(() => {
        reloadDriverPageProps();
    }, 300);
};

const setupDriverPageEcho = () => {
    const echo = getEcho();
    const user = usePage().props.auth?.user;
    if (!echo || !user) return;

    // Channel Manifest Realtime untuk semua tugas penjemputan aktif
    for (const entry of manifestEntries.value) {
        const mId = entry?.manifest?.id;
        if (!mId) continue;

        echo.channel(`manifest.${mId}`)
            .listen('.manifest.updated', () => {
                if (navigator.vibrate) navigator.vibrate([100, 50, 100]);
                router.reload({
                    preserveScroll: true,
                    onSuccess: () => initializeOfflineDB()
                });
            })
            .listen('.pickup.completed', () => {
                router.reload({
                    preserveScroll: true,
                    onSuccess: () => initializeOfflineDB()
                });
            });
    }

    // Global Manifest Handshake (Untuk supir standby saat di-claim / di-assign)
    echo.channel('manifests')
        .listen('.manifest.handshaked', (e) => {
            if (e.driverId === user.driver?.id || e.driverId === user.id) {
                if (navigator.vibrate) navigator.vibrate([150, 80, 150]);
                playBeep('success');
                router.reload({
                    preserveScroll: true,
                    onSuccess: () => initializeOfflineDB(),
                });
            }
        })
        .listen('.manifest.reassign_updated', (e) => {
            const myDriverId = driverProfile.value?.id || user.driver?.id;
            if (!myDriverId) return;

            if (Number(e.toDriverId) === Number(myDriverId) || Number(e.toUserId) === Number(user.id)) {
                if (e.status === 'APPROVED') {
                    reassignModal.value.show = false;
                    claimSuccessMessage.value = e.message || 'Admin menyetujui pengalihan surat tugas!';
                    playBeep('success');
                    setTimeout(() => {
                        if (e.redirectUrl) {
                            window.location.href = e.redirectUrl;
                        } else {
                            window.location.reload();
                        }
                    }, 600);
                } else if (e.status === 'REJECTED') {
                    reassignModal.value.show = false;
                    showNativeToast(e.message || 'Permintaan pengalihan ditolak oleh admin.', 'error');
                }
            } else if (Number(e.fromDriverId) === Number(myDriverId) && e.status === 'APPROVED') {
                showNativeToast(e.message || 'Surat tugas telah dialihkan admin ke supir lain.', 'info');
                router.reload({
                    preserveScroll: true,
                    onSuccess: () => initializeOfflineDB(),
                });
            }
        });
};

watch(latestStatusEvent, () => {
    fetchStandbyLogs();
});

watch(isPartnershipModalOpen, (isOpen, wasOpen) => {
    if (!isOpen && wasOpen) {
        fetchStandbyLogs();
    }
});

useBackHandler(isManifestScannerOpen, () => {
    isManifestScannerOpen.value = false;
});
useBackHandler(showManualManifestInput, () => {
    showManualManifestInput.value = false;
});
useBackHandler(isModalOpen, () => {
    tutupModal();
});
useBackHandler(() => reassignModal.value.show, () => {
    reassignModal.value.show = false;
});
useBackHandler(isReordering, () => {
    togglePickupReordering();
});

const statusBarAppearance = computed(() => {
    if (isDriverBlocked.value) {
        return { forceDark: true, bgColor: '#121417' };
    }
    if (isManifestScannerOpen.value) {
        return { forceDark: true, bgColor: '#111827' };
    }
    const hasAdaptiveHeaderModal =
        isProfileModalOpen.value ||
        isPartnershipModalOpen.value ||
        isHistoryModalOpen.value ||
        isFinanceModalOpen.value ||
        isActivityLogModalOpen.value ||
        isRouteMapOpen.value;
    if (hasAdaptiveHeaderModal || isReordering.value) {
        return { forceDark: false, bgColor: null };
    }
    if (!isStandby.value && titikJemput.value.length > 0) {
        if (isSticky.value) {
            return {
                forceDark: isDriverDark.value,
                bgColor: isDriverDark.value ? '#242933' : '#FFFFFF',
            };
        }
        return { forceDark: true, bgColor: isDriverDark.value ? '#1C2026' : '#121417' };
    }
    return { forceDark: false, bgColor: null };
});

const topStatusBarClass = computed(() => {
    if (isDriverBlocked.value) {
        return 'bg-[#121417]';
    }
    if (isStandby.value || titikJemput.value.length === 0) {
        return 'bg-[#F5F6F8]/95 dark:bg-[#121417]/95 backdrop-blur-md';
    }
    if (isReordering.value) {
        return 'bg-[#f8f9fc]/95 dark:bg-[#121417]/95 backdrop-blur-xl';
    }
    if (isSticky.value) {
        return 'bg-white/95 dark:bg-[#242933] backdrop-blur-xl';
    }
    return 'bg-[#121417] dark:bg-[#1C2026]';
});

watch(statusBarAppearance, ({ forceDark, bgColor }) => {
    setStatusBarForceDark(forceDark, bgColor);
}, { immediate: true });

const {
    pullDistance: ptrPullDistance,
    isRefreshing: ptrIsRefreshing,
    hasReachedThreshold: ptrReady,
    indicatorStyle: ptrIndicatorStyle,
    iconRotation: ptrIconRotation,
} = usePullToRefresh({
    isDisabled: () =>
        isReordering.value ||
        isProfileModalOpen.value ||
        isPartnershipModalOpen.value ||
        isHistoryModalOpen.value ||
        isFinanceModalOpen.value ||
        isActivityLogModalOpen.value ||
        isRouteMapOpen.value ||
        isModalOpen.value ||
        isManifestScannerOpen.value ||
        showManualManifestInput.value,
    onRefresh: () => new Promise((resolve) => {
        router.reload({
            preserveScroll: true,
            onSuccess: async () => {
                await initializeOfflineDB();
                fetchStandbyLogs();
                showNativeToast('Data berhasil dimuat ulang', 'success');
            },
            onError: () => {
                showNativeToast('Gagal memuat ulang. Periksa koneksi internet.', 'error');
            },
            onFinish: () => {
                resolve();
            },
        });
    }),
});

onMounted(() => {
    mountDriverTheme();
    mountHardwareBack();
    setupDriverPageEcho();
    startSync({ onStatusChanged: handlePartnershipStatus });
    fetchStandbyLogs();
});

onUnmounted(() => {
    clearTimeout(nativeToastTimer);
    unmountDriverTheme();
    unmountHardwareBack();
    stopSync();
    if (pickupSortableInstance) {
        try {
            pickupSortableInstance.destroy();
        } catch (e) {}
        pickupSortableInstance = null;
    }
    try {
        const echo = getEcho();
        if (echo) {
            for (const entry of manifestEntries.value) {
                if (entry?.manifest?.id) {
                    echo.leave(`manifest.${entry.manifest.id}`);
                }
            }
            echo.leave('manifests');
        }
    } catch (e) {}
});
</script>

<template>
    <Head title="Tugas Penjemputan Supir" />

    <!-- Latar Belakang Status Bar Android / iOS (Top Notch) Sesuai Warna Theme -->
    <div class="fixed top-0 left-0 right-0 max-w-md mx-auto h-[35px] transition-colors duration-200 z-[100]" :class="topStatusBarClass"></div>

    <!-- Indikator Pull-to-Refresh (Seperti Chrome Mobile) -->
    <div
        v-show="ptrPullDistance > 2 || ptrIsRefreshing"
        class="fixed top-0 left-1/2 z-[130] pointer-events-none"
        :style="ptrIndicatorStyle"
    >
        <div
            class="w-10 h-10 rounded-full bg-white dark:bg-[#242933] border shadow-lg flex items-center justify-center transition-colors"
            :class="(ptrReady || ptrIsRefreshing) ? 'border-primary/40 text-primary' : 'border-gray-200 dark:border-[#343B46] text-gray-500 dark:text-gray-300'"
        >
            <i
                class="ri-refresh-line text-lg leading-none"
                :class="{ 'animate-spin': ptrIsRefreshing }"
                :style="!ptrIsRefreshing ? { transform: `rotate(${ptrIconRotation}deg)` } : undefined"
            ></i>
        </div>
    </div>

    <div
        class="min-h-[100dvh] font-sans antialiased text-gray-800 dark:text-gray-100 max-w-md mx-auto shadow-2xl relative selection:bg-primary/20 flex flex-col"
        :class="(isStandby || titikJemput.length === 0) ? 'bg-[#F5F6F8] dark:bg-[#121417]' : 'bg-[#f8f9fc] dark:bg-[#121417] pb-[95px]'"
    >

        <!-- TAMPILAN BLOKIR PENUH (Jika akun supir diblokir Super Admin) -->
        <DriverBlockedScreen
            v-if="isDriverBlocked"
            :driver-name="formatShortDriverName(page.props.auth?.user?.name || activeManifest.driver_name)"
            :avatar-url="driverAvatarUrl"
            :reason="driverBlockState.reason"
            :blocked-at="driverBlockState.blocked_at"
            :support-phone="page.props.app?.contact || ''"
        />

        <!-- TAMPILAN 1: BERANDA SUPIR (Saat belum ada surat tugas aktif) -->
        <template v-else-if="isStandby || titikJemput.length === 0">
            <section
                class="bg-[#F5F6F8] dark:bg-[#121417] text-gray-900 dark:text-white px-4 pb-8 flex-1 flex flex-col gap-4 relative"
                style="padding-top: calc(35px + 0.9rem);"
            >
                <!-- Top Bar: Profil di Kiri & Kemitraan di Kanan -->
                <header class="flex justify-between items-center gap-3">
                    <button
                        type="button"
                        @click="isProfileModalOpen = true"
                        class="flex items-center gap-2 bg-white dark:bg-[#1B1E24] hover:bg-gray-50 dark:hover:bg-[#23272F] px-3 py-1.5 rounded-xl border border-gray-200 dark:border-white/10 text-gray-900 dark:text-white text-xs font-bold active:scale-95 transition whitespace-nowrap shrink-0 shadow-sm"
                        title="Profil Supir, Armada & Pengaturan"
                    >
                        <DriverAvatar
                            :src="driverAvatarUrl"
                            :name="page.props.auth?.user?.name || activeManifest.driver_name"
                            variant="header"
                        />
                        <span class="max-w-[175px] truncate">{{ formatShortDriverName(page.props.auth?.user?.name || activeManifest.driver_name) }}</span>
                        <i v-if="biometricRegisteredUser" class="ri-fingerprint-line text-emerald-500 dark:text-emerald-400 text-xs shrink-0" title="Kunci Layar HP Aktif"></i>
                    </button>

                    <button
                        type="button"
                        @click="isPartnershipModalOpen = true"
                        class="flex items-center gap-1.5 bg-white dark:bg-[#1B1E24] hover:bg-gray-50 dark:hover:bg-[#23272F] px-3 py-1.5 rounded-xl border border-gray-200 dark:border-white/10 text-gray-900 dark:text-white text-xs font-bold active:scale-95 transition whitespace-nowrap shrink-0 shadow-sm"
                        title="Kelola Ekspedisi Mitra"
                    >
                        <i class="ri-building-2-line text-gray-500 dark:text-gray-300 text-sm"></i>
                        <span>Mitra</span>
                        <span
                            v-if="partnerships.length > 0"
                            class="px-1.5 py-0.5 rounded-full bg-gray-100 dark:bg-white/10 text-[10px] font-bold text-gray-700 dark:text-gray-200 leading-none"
                        >
                            {{ partnerships.length }}
                        </span>
                    </button>
                </header>

                <div
                    v-if="registrationFlashSuccess && onboardingState.tone !== 'pending'"
                    class="p-3 rounded-xl bg-emerald-50 dark:bg-emerald-950/60 border border-emerald-200 dark:border-emerald-700/60 text-emerald-800 dark:text-emerald-100 text-xs flex items-start gap-2"
                >
                    <i class="ri-checkbox-circle-fill text-emerald-500 dark:text-emerald-400 text-base shrink-0 mt-0.5"></i>
                    <span class="flex-1 leading-snug">{{ registrationFlashSuccess }}</span>
                    <button type="button" @click="registrationFlashSuccess = ''" class="text-emerald-600 dark:text-emerald-300 hover:opacity-80 shrink-0">
                        <i class="ri-close-line"></i>
                    </button>
                </div>

                <!-- Card Aksi Utama -->
                <div
                    v-if="onboardingState.canScanManifest"
                    class="w-full rounded-2xl bg-white dark:bg-[#1B1E24] border border-gray-200 dark:border-white/10 p-5 space-y-4 shadow-sm"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="inline-flex items-center gap-1.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-400">
                            <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                            Siap bertugas
                        </span>
                        <span class="text-[11px] text-gray-400 dark:text-gray-500 font-medium">Supir Jemput</span>
                    </div>

                    <div class="space-y-1">
                        <h2 class="text-base font-bold text-gray-900 dark:text-white leading-snug">
                            Ambil Surat Tugas
                        </h2>
                        <p class="text-xs text-gray-500 dark:text-gray-400 leading-relaxed">
                            Scan QR dari gudang atau masukkan kode surat tugas secara manual.
                        </p>
                    </div>

                    <div class="space-y-2 pt-0.5">
                        <button
                            type="button"
                            @click="openManifestScanner"
                            :disabled="isClaimingManifest"
                            class="w-full py-3 px-4 rounded-xl bg-primary hover:bg-primaryDark text-white text-xs font-bold flex items-center justify-center gap-2 active:scale-[0.99] transition disabled:opacity-50"
                        >
                            <i v-if="isClaimingManifest" class="ri-loader-4-line animate-spin text-base"></i>
                            <i v-else class="ri-qr-scan-2-line text-base"></i>
                            <span>{{ isClaimingManifest ? 'Memeriksa...' : 'Scan QR Surat Tugas' }}</span>
                        </button>

                        <button
                            type="button"
                            @click="showManualManifestInput = true"
                            class="w-full py-2.5 px-4 rounded-xl bg-gray-100 dark:bg-[#23272F] hover:bg-gray-200 dark:hover:bg-[#2B303A] text-gray-700 dark:text-gray-200 text-xs font-semibold flex items-center justify-center gap-2 active:scale-[0.99] transition"
                        >
                            <i class="ri-keyboard-line text-sm text-gray-500 dark:text-gray-400"></i>
                            <span>Ketik Kode Manual</span>
                        </button>
                    </div>
                </div>

                <!-- Card Belum Ada Mitra Aktif (Netral) -->
                <DriverVerificationWaitingCard
                    v-else
                    :onboarding-state="onboardingState"
                    @open-profile="isPartnershipModalOpen = true"
                />

                <!-- Tugas Siap Diambil / Error / Sukses -->
                <div v-if="onboardingState.canScanManifest && manifest?.id && manifest?.status === 'PREPARING'" class="p-4 rounded-2xl bg-white dark:bg-[#1B1E24] border border-amber-300 dark:border-amber-500/40 text-amber-900 dark:text-amber-100 space-y-3 shadow-sm">
                    <div class="flex items-start gap-2.5">
                        <i class="ri-file-list-3-fill text-amber-500 dark:text-amber-400 text-lg shrink-0 mt-0.5"></i>
                        <div class="min-w-0">
                            <h4 class="font-bold text-xs text-gray-900 dark:text-white">Surat Tugas #{{ manifest.id }} Siap Diambil</h4>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 leading-snug">Daftar jemput sudah disiapkan gudang.</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        @click="handleClaimManifest(manifest.token || String(manifest.id))"
                        :disabled="isClaimingManifest"
                        class="w-full py-2.5 px-3 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-bold text-xs flex items-center justify-center gap-1.5 active:scale-[0.99] transition disabled:opacity-50"
                    >
                        <i v-if="isClaimingManifest" class="ri-loader-4-line animate-spin"></i>
                        <i v-else class="ri-checkbox-circle-line"></i>
                        <span>{{ isClaimingManifest ? 'Memproses...' : 'Terima Tugas Sekarang' }}</span>
                    </button>
                </div>

                <div v-if="claimManifestError" class="p-3 rounded-xl bg-red-50 dark:bg-red-950/60 text-red-700 dark:text-red-200 border border-red-200 dark:border-red-800/70 text-xs font-medium flex items-center gap-2">
                    <i class="ri-error-warning-fill text-base shrink-0 text-red-500 dark:text-red-400"></i>
                    <span>{{ claimManifestError }}</span>
                </div>

                <div v-if="claimSuccessMessage" class="p-3 rounded-xl bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-200 border border-emerald-200 dark:border-emerald-800/70 text-xs font-medium flex items-center gap-2">
                    <i class="ri-checkbox-circle-fill text-base shrink-0 text-emerald-500 dark:text-emerald-400"></i>
                    <span>{{ claimSuccessMessage }}</span>
                </div>

                <!-- Log Aktivitas Supir (3-5 Terakhir) -->
                <DriverStandbyActivityFeed
                    :logs="standbyLogs"
                    :is-loading="isLoadingStandbyLogs"
                    @open-all="isActivityLogModalOpen = true"
                />
            </section>
        </template>

        <!-- TAMPILAN 2: DAFTAR TITIK PENJEMPUTAN AKTIF -->
        <template v-else>
            <!-- Header Ringkas Tugas Aktif (Collapse halus saat Atur Rute) -->
            <div
                class="grid transition-[grid-template-rows,opacity] duration-300 ease-out"
                :class="isReordering ? 'grid-rows-[0fr] opacity-0 pointer-events-none' : 'grid-rows-[1fr] opacity-100'"
            >
            <div class="overflow-hidden">
            <header
                class="bg-[#121417] dark:bg-[#1C2026] dark:border-b dark:border-[#2D333D] text-white px-4 pb-5 rounded-b-2xl relative z-10"
                style="padding-top: calc(35px + 0.9rem);"
            >
                <div class="flex justify-between items-center gap-3 mb-3">
                    <button
                        type="button"
                        @click="isProfileModalOpen = true"
                        class="flex items-center gap-2 bg-[#1D2127] dark:bg-[#252A33] hover:bg-[#252A31] dark:hover:bg-[#2E3440] px-3 py-1.5 rounded-xl border border-[#2E343D] dark:border-[#363D4A] text-white text-xs font-bold active:scale-95 transition whitespace-nowrap"
                        title="Profil Supir, Armada & Kunci Layar HP"
                    >
                        <DriverAvatar
                            :src="driverAvatarUrl"
                            :name="page.props.auth?.user?.name || activeManifest.driver_name"
                            variant="header"
                        />
                        <span class="max-w-[160px] truncate">{{ formatShortDriverName(page.props.auth?.user?.name || activeManifest.driver_name) }}</span>
                        <i v-if="biometricRegisteredUser" class="ri-fingerprint-line text-emerald-400 text-xs shrink-0"></i>
                    </button>

                    <button
                        v-if="onboardingState.canScanManifest"
                        type="button"
                        @click="openManifestScanner"
                        class="px-3 py-1.5 flex items-center gap-1.5 bg-[#1D2127] dark:bg-[#252A33] hover:bg-[#252A31] dark:hover:bg-[#2E3440] rounded-xl border border-[#2E343D] dark:border-[#363D4A] text-white text-xs font-semibold active:scale-95 transition shrink-0"
                        title="Scan Surat Tugas Lain"
                        aria-label="Scan Surat Tugas Lain"
                    >
                        <i class="ri-qr-scan-2-line text-sm text-gray-300"></i>
                        <span>Scan QR</span>
                    </button>
                </div>

                <div class="flex flex-col items-start gap-2.5">
                    <div class="flex items-center gap-2 w-full">
                        <span
                            v-if="isAllScopeMode"
                            class="text-[11px] font-mono font-bold text-emerald-300 bg-[#1D2127] dark:bg-[#252A33] px-2 py-0.5 rounded border border-emerald-500/30 shrink-0"
                        >
                            {{ operationalManifestEntries.length }} ST
                        </span>
                        <span
                            v-else-if="activeManifest.id"
                            class="text-[11px] font-mono font-bold text-gray-200 bg-[#1D2127] dark:bg-[#252A33] px-2 py-0.5 rounded border border-[#2E343D] dark:border-[#363D4A] shrink-0"
                        >
                            #{{ activeManifest.id }}
                        </span>
                        <h2 class="text-lg font-extrabold tracking-tight text-white leading-tight truncate">
                            <template v-if="antreanList.length === 0">
                                Semua Toko Selesai Dimuat
                            </template>
                            <template v-else-if="selesaiList.length === 0">
                                {{ totalTitikSemua }} Toko Siap Dijemput
                            </template>
                            <template v-else>
                                Sisa {{ antreanList.length }} dari {{ totalTitikSemua }} Toko
                            </template>
                        </h2>
                    </div>

                    <!-- Switcher Multi-Surat Tugas + Mode Rute Gabungan -->
                    <div v-if="operationalManifestEntries.length > 1" class="w-full flex items-center gap-1.5 overflow-x-auto pb-0.5 no-scrollbar">
                        <button
                            type="button"
                            @click="selectManifestScope('ALL')"
                            class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold whitespace-nowrap flex items-center gap-1.5 transition border shrink-0"
                            :class="selectedManifestScope === 'ALL'
                                ? 'bg-primary text-white border-primary shadow-sm'
                                : 'bg-[#1D2127] dark:bg-[#252A33] text-gray-300 border-[#2E343D] dark:border-[#363D4A] hover:bg-[#252A31] dark:hover:bg-[#2E3440]'"
                        >
                            <i class="ri-route-line text-xs"></i>
                            <span>Semua Rute</span>
                            <span class="px-1.5 py-0.2 rounded-full text-[10px] bg-black/20 font-mono">{{ operationalManifestEntries.length }}</span>
                        </button>

                        <button
                            v-for="entry in operationalManifestEntries"
                            :key="entry.manifest.id"
                            type="button"
                            @click="selectManifestScope(entry.manifest.id)"
                            class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold whitespace-nowrap flex items-center gap-1.5 transition border shrink-0"
                            :class="Number(selectedManifestScope) === Number(entry.manifest.id)
                                ? 'bg-white text-gray-900 border-white shadow-sm dark:bg-primary dark:text-white dark:border-primary'
                                : 'bg-[#1D2127] dark:bg-[#252A33] text-gray-300 border-[#2E343D] dark:border-[#363D4A] hover:bg-[#252A31] dark:hover:bg-[#2E3440]'"
                        >
                            <span
                                class="w-2 h-2 rounded-full shrink-0"
                                :style="{ backgroundColor: entry.manifest.expedition_color || '#8B5A2B' }"
                            ></span>
                            <span class="font-mono">#{{ entry.manifest.id }}</span>
                            <span class="max-w-[105px] truncate opacity-85">{{ entry.manifest.expedition_name }}</span>
                        </button>
                    </div>

                    <div v-if="trackingError" class="w-full flex items-center gap-1.5 bg-amber-500/15 text-amber-200 border border-amber-400/30 px-2.5 py-1 rounded-lg text-[11px] font-semibold">
                        <i class="ri-map-pin-time-line text-amber-300 shrink-0"></i>
                        <span class="truncate">{{ trackingError }}</span>
                    </div>
                </div>
            </header>
            </div>
            </div>

            <!-- Progress Summary Sticky (Sembunyikan halus saat Atur Rute) -->
            <Transition
                enter-active-class="transition duration-250 ease-out"
                enter-from-class="opacity-0 -translate-y-3 scale-[0.98]"
                enter-to-class="opacity-100 translate-y-0 scale-100"
                leave-active-class="transition duration-200 ease-in"
                leave-from-class="opacity-100 translate-y-0 scale-100"
                leave-to-class="opacity-0 -translate-y-3 scale-[0.98]"
            >
            <div v-if="!isReordering" class="relative z-40 transition-all duration-300 sticky top-[35px]" :class="isSticky ? 'px-0 pt-0' : 'px-4 -mt-4'">
                <div class="bg-white/95 dark:bg-[#242933] shadow-lg flex justify-between items-center border border-gray-100 dark:border-[#343B46] backdrop-blur-xl transition-all duration-300 text-gray-800 dark:text-gray-100" :class="isSticky ? 'rounded-none border-t-0 py-2 px-3 shadow-sm' : 'rounded-2xl py-3 px-3'">
                    <div class="flex-1 border-r border-gray-100 dark:border-[#343B46] transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 dark:text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Titik</p>
                        <p class="font-black text-gray-800 dark:text-white transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ totalTitikSemua }}</p>
                    </div>
                    <div class="flex-1 border-r border-gray-100 dark:border-[#343B46] transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 dark:text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Koli</p>
                        <p class="font-black text-gray-800 dark:text-white transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ totalKoliSemua }}</p>
                    </div>
                    <div class="flex-1 transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 dark:text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Selesai</p>
                        <p class="font-black text-emerald-600 dark:text-emerald-400 transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ selesaiList.length }} <span class="text-gray-300 dark:text-gray-500 transition-all duration-300 text-xs">/ {{ totalTitikSemua }}</span></p>
                    </div>
                </div>
            </div>
            </Transition>

        <!-- MAIN CONTENT / LIST TITIK JEMPUT -->
        <main class="px-4 pb-4 space-y-3.5 transition-all duration-300" :class="isReordering ? 'pt-0' : 'pt-4'">

            <!-- SECTION: ANTREAN JEMPUT -->
            <div class="space-y-3">
                <div
                    class="flex items-center justify-between gap-2 text-xs font-extrabold text-gray-500 dark:text-gray-400 transition-all duration-300 z-30"
                    :class="isReordering
                        ? 'sticky top-0 bg-[#f8f9fc]/95 dark:bg-[#121417]/95 backdrop-blur-xl pb-3 px-4 -mx-4 shadow-sm border-b border-gray-200/70 dark:border-[#2A3039]'
                        : 'px-0.5'"
                    :style="isReordering ? 'padding-top: calc(35px + 0.75rem);' : ''"
                >
                    <div class="min-w-0">
                        <span class="uppercase tracking-wider block" :class="isReordering ? 'text-gray-900 dark:text-white' : ''">
                            {{ isReordering ? 'Atur Urutan Rute' : (isAllScopeMode ? `Rute Jemput Gabungan (${antreanList.length})` : `Antrean Jemput (${antreanList.length})`) }}
                        </span>
                        <Transition
                            enter-active-class="transition duration-200 ease-out"
                            enter-from-class="opacity-0 -translate-y-1"
                            enter-to-class="opacity-100 translate-y-0"
                            leave-active-class="transition duration-150 ease-in"
                            leave-from-class="opacity-100 translate-y-0"
                            leave-to-class="opacity-0 -translate-y-1"
                        >
                            <span v-if="isReordering" class="block text-[11px] font-medium text-gray-500 dark:text-gray-400 mt-0.5 truncate">
                                Seret kartu atau pakai panah untuk ubah urutan
                            </span>
                        </Transition>
                    </div>
                    <div class="flex items-center gap-1.5 shrink-0">
                        <button
                            v-if="antreanList.length > 0 && !isReordering"
                            type="button"
                            @click="isRouteMapOpen = true"
                            class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-bold bg-white dark:bg-[#1B1E24] text-gray-700 dark:text-gray-200 border border-gray-200 dark:border-[#2A3039] hover:bg-gray-50 dark:hover:bg-[#23272F] transition-all active:scale-95"
                            title="Lihat Visualisasi Peta Rute"
                        >
                            <i class="ri-map-2-line text-primary"></i>
                            <span>Peta</span>
                        </button>
                        <button
                            v-if="antreanList.length > 1"
                            type="button"
                            @click="togglePickupReordering"
                            class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-bold transition-all shrink-0 active:scale-95"
                            :class="isReordering ? 'bg-primary text-white shadow-sm' : 'bg-white dark:bg-[#1B1E24] text-gray-700 dark:text-gray-200 border border-gray-200 dark:border-[#2A3039] hover:bg-gray-50 dark:hover:bg-[#23272F]'"
                        >
                            <i :class="isReordering ? 'ri-check-line' : 'ri-list-settings-line'"></i>
                            <span>{{ isReordering ? 'Selesai Atur' : 'Atur Rute' }}</span>
                        </button>
                        <span v-else-if="antreanList.length <= 1" class="text-[11px] font-bold text-primary pl-1">Hari Ini</span>
                    </div>
                </div>

                <transition-group name="list" tag="div" ref="pickupSortableContainer" class="flex flex-col gap-3">
                <div
                    v-for="(titik, index) in antreanList"
                    :key="'a' + (titik.uid || `${titik.manifest_id}-${titik.id}`)"
                    class="bg-white dark:bg-[#1B1E24] rounded-2xl shadow-sm border border-gray-100 dark:border-[#2A3039] transition-all"
                    :class="isReordering ? 'p-3' : 'p-4 space-y-3'"
                >
                    <!-- Compact Mode saat Atur Rute -->
                    <div v-if="isReordering" class="flex justify-between items-center gap-2">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="w-6 h-6 rounded-lg flex items-center justify-center text-[10px] font-black bg-gray-100 dark:bg-white/10 text-gray-600 dark:text-gray-300 shrink-0">
                                {{ index + 1 }}
                            </span>
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <h4 class="font-extrabold text-gray-800 dark:text-white text-xs leading-tight truncate">{{ titik.nama_pengirim }}</h4>
                                    <span v-if="isAllScopeMode" class="text-[9px] font-mono font-bold px-1.5 py-0.2 rounded bg-gray-100 dark:bg-white/10 text-gray-500 dark:text-gray-300 shrink-0">#{{ titik.manifest_id }}</span>
                                </div>
                                <p class="text-[11px] text-gray-400 dark:text-gray-400 mt-0.5 truncate">{{ titik.alamat }}</p>
                            </div>
                        </div>

                        <div class="flex items-center gap-1 shrink-0">
                            <div class="drag-handle touch-none p-1.5 text-gray-400 hover:text-primary cursor-grab active:cursor-grabbing bg-gray-50 dark:bg-[#23272F] rounded-lg">
                                <i class="ri-draggable text-lg"></i>
                            </div>
                            <button type="button" @click="movePickupUp(index)" :disabled="index === 0" class="w-8 h-8 flex items-center justify-center bg-gray-50 dark:bg-[#23272F] text-gray-500 dark:text-gray-300 rounded-lg disabled:opacity-30 active:scale-95 transition-all">
                                <i class="ri-arrow-up-s-line text-lg"></i>
                            </button>
                            <button type="button" @click="movePickupDown(index)" :disabled="index === antreanList.length - 1" class="w-8 h-8 flex items-center justify-center bg-gray-50 dark:bg-[#23272F] text-gray-500 dark:text-gray-300 rounded-lg disabled:opacity-30 active:scale-95 transition-all">
                                <i class="ri-arrow-down-s-line text-lg"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Normal Mode Content -->
                    <template v-else>
                    <!-- Header Card -->
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-start gap-2.5 min-w-0">
                            <span class="w-7 h-7 rounded-xl flex items-center justify-center text-xs font-black bg-primary/10 text-primary shrink-0 mt-0.5">
                                {{ index + 1 }}
                            </span>
                            <div class="min-w-0">
                                <div v-if="isAllScopeMode" class="flex items-center gap-1.5 mb-1">
                                    <span class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded-md bg-gray-100 dark:bg-[#23272F] text-gray-700 dark:text-gray-200 border border-transparent dark:border-[#2E343D]">
                                        <span class="w-1.5 h-1.5 rounded-full" :style="{ backgroundColor: titik.expedition_color || '#8B5A2B' }"></span>
                                        <span>#{{ titik.manifest_id }} · {{ titik.expedition_name }}</span>
                                    </span>
                                </div>
                                <h2 class="text-sm font-extrabold text-gray-900 dark:text-white leading-snug">
                                    {{ titik.nama_pengirim }}
                                </h2>
                                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 flex items-start gap-1.5 leading-relaxed">
                                    <i class="ri-map-pin-2-fill text-primary text-sm shrink-0 mt-0.5"></i>
                                    <span>{{ titik.alamat }}</span>
                                </p>
                            </div>
                        </div>
                        <span class="text-xs font-extrabold text-primary bg-primary/10 px-2.5 py-1 rounded-full shrink-0">
                            {{ titik.total_koli }} Koli
                        </span>
                    </div>

                    <!-- Detail Resi & Barang -->
                    <div class="space-y-1.5">
                        <div
                            v-for="(shipment, sIdx) in titik.shipments"
                            :key="sIdx"
                            class="bg-gray-50/80 dark:bg-[#23272F] dark:border dark:border-[#2E343D] rounded-xl px-3 py-2 flex items-center justify-between gap-2 text-xs"
                        >
                            <div class="min-w-0">
                                <div class="font-mono font-bold text-gray-800 dark:text-gray-100 text-xs">{{ shipment.resi }}</div>
                                <div class="text-[11px] text-gray-400 dark:text-gray-400 truncate mt-0.5">{{ shipment.items || 'Barang Mebel Jepara' }}</div>
                            </div>
                            <span class="font-bold text-gray-700 dark:text-gray-200 text-[11px] bg-white dark:bg-[#1B1E24] px-2 py-0.5 rounded-lg border border-gray-100 dark:border-[#2E343D] shrink-0">
                                {{ shipment.total_koli }} koli
                            </span>
                        </div>
                    </div>

                    <!-- Tombol Aksi Cepat -->
                    <div class="flex items-center gap-2 pt-0.5">
                        <a
                            :href="getMapsLink(titik)"
                            target="_blank"
                            class="w-10 h-10 rounded-xl bg-gray-50 dark:bg-[#23272F] hover:bg-gray-100 dark:hover:bg-[#2C313B] text-primary border border-gray-200 dark:border-[#323844] flex items-center justify-center shrink-0 transition active:scale-95"
                            title="Buka Rute Maps"
                        >
                            <i class="ri-navigation-fill text-base"></i>
                        </a>

                        <a
                            v-if="getWaLink(titik)"
                            :href="getWaLink(titik)"
                            target="_blank"
                            class="w-10 h-10 rounded-xl bg-emerald-50 dark:bg-emerald-500/15 hover:bg-emerald-100 dark:hover:bg-emerald-500/25 text-emerald-600 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-500/30 flex items-center justify-center shrink-0 transition active:scale-95"
                            title="Hubungi WhatsApp"
                        >
                            <i class="ri-whatsapp-line text-base"></i>
                        </a>

                        <button
                            @click="bukaModal(titik)"
                            class="flex-1 h-10 rounded-xl bg-primary hover:bg-primaryDark text-white font-bold text-xs flex items-center justify-center gap-2 shadow-sm shadow-primary/20 transition-all active:scale-[0.98]"
                        >
                            <i class="ri-qr-scan-2-line text-sm"></i>
                            <span>Scan & Angkut</span>
                        </button>
                    </div>
                    </template>
                </div>
                </transition-group>
            </div>

            <!-- SECTION: SELESAI DIJEMPUT -->
            <div v-if="selesaiList.length > 0 && !isReordering" class="pt-2 space-y-2.5">
                <div class="flex items-center gap-1.5 text-xs font-extrabold text-emerald-600 dark:text-emerald-400 px-0.5">
                    <i class="ri-checkbox-circle-fill"></i>
                    <span class="uppercase tracking-wider">Selesai Diangkut ({{ selesaiList.length }})</span>
                </div>

                <div
                    v-for="titik in selesaiList"
                    :key="'s' + (titik.uid || `${titik.manifest_id}-${titik.id}`)"
                    class="bg-white dark:bg-[#1B1E24] rounded-2xl border border-gray-100 dark:border-[#2A3039] p-3.5 opacity-80 flex items-center justify-between gap-3"
                >
                    <div class="flex items-center gap-2.5 min-w-0">
                        <div class="w-7 h-7 rounded-xl bg-emerald-50 dark:bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                            <i class="ri-check-line text-sm font-bold"></i>
                        </div>
                        <div class="min-w-0">
                            <h3 class="text-xs font-bold text-gray-600 dark:text-gray-300 line-through decoration-gray-400 truncate">
                                {{ titik.nama_pengirim }}
                            </h3>
                            <p class="text-[11px] text-gray-400 dark:text-gray-400 mt-0.5 truncate">{{ titik.alamat }}</p>
                        </div>
                    </div>
                    <span class="text-xs font-bold text-emerald-600 dark:text-emerald-400 shrink-0">{{ titik.total_koli }} koli</span>
                </div>
            </div>

            <!-- Empty State jika semua selesai -->
            <div v-if="antreanList.length === 0 && selesaiList.length > 0" class="text-center py-8 bg-emerald-50 dark:bg-emerald-500/10 rounded-2xl border border-emerald-200/80 dark:border-emerald-500/25 p-6 space-y-2">
                <div class="w-12 h-12 bg-emerald-100 dark:bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 rounded-2xl flex items-center justify-center mx-auto text-xl">
                    <i class="ri-check-double-line"></i>
                </div>
                <h3 class="text-sm font-extrabold text-gray-900 dark:text-white">Semua Barang Telah Diangkut!</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 max-w-xs mx-auto">Tugas selesai. Armada siap kembali ke gudang.</p>
            </div>

        </main>
        </template>

        <!-- MODAL SCANNER & VERIFIKASI KOLI -->
        <Transition name="fade">
            <div v-if="isModalOpen" class="fixed inset-0 z-[150] flex items-end justify-center sm:items-center pb-[40px] sm:pb-0">
                <!-- Overlay Backdrop -->
                <div class="fixed inset-0 bg-black/60 backdrop-blur-sm" @click="tutupModal"></div>

                <!-- Modal Panel -->
                <div class="bg-white dark:bg-[#1B1E24] w-full max-w-md rounded-t-[1.5rem] sm:rounded-2xl overflow-hidden shadow-2xl relative z-10 flex flex-col max-h-[85vh] animate-slide-up-fast">
                    
                    <!-- Modal Header -->
                    <div class="p-4 bg-gray-900 text-white flex items-center justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="text-[10px] font-black uppercase px-2 py-0.5 rounded bg-primary/20 text-primary border border-primary/30">Scan Koli</span>
                                <span class="text-xs text-gray-300 truncate">{{ selectedTitik?.nama_pengirim }}</span>
                            </div>
                            <h3 class="text-sm font-bold text-white mt-0.5">
                                Ter-scan: <span class="text-green-400 font-black">{{ scanCount }}</span> / {{ totalKoli }} Koli
                            </h3>
                        </div>
                        <button @click="tutupModal" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition-colors">
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>

                    <!-- Progress Bar Koli -->
                    <div class="w-full bg-gray-200 h-2 relative overflow-hidden">
                        <div 
                            class="h-full transition-all duration-300"
                            :class="allScanned ? 'bg-green-500' : 'bg-primary'"
                            :style="{ width: progressPct + '%' }"
                        ></div>
                    </div>

                    <!-- Modal Scrollable Body -->
                    <div class="p-4 space-y-3 overflow-y-auto flex-1 bg-gray-50/60 dark:bg-[#121417]">
                        
                        <!-- Banner Flash Message Scan -->
                        <Transition name="slide-down">
                            <div 
                                v-if="scanMessage" 
                                :class="[
                                    'px-3 py-2 rounded-lg text-xs font-bold flex items-center justify-between gap-2 border',
                                    scanMessage.type === 'ok' ? 'bg-green-50 text-green-700 border-green-200' :
                                    scanMessage.type === 'duplicate' ? 'bg-yellow-50 text-yellow-700 border-yellow-200' :
                                    'bg-red-50 text-red-700 border-red-200'
                                ]"
                            >
                                <span>{{ scanMessage.text }}</span>
                                <button @click="scanMessage = null" class="text-sm opacity-70 hover:opacity-100"><i class="ri-close-line"></i></button>
                            </div>
                        </Transition>

                        <!-- Kamera Scanner Component -->
                        <div v-if="isCameraOpen" class="w-full h-52 rounded-xl overflow-hidden relative border border-gray-200 bg-black shadow-inner">
                            <BarcodeScanner 
                                :showClose="false"
                                initialMode="koli"
                                :allowModeSwitch="false"
                                :clean-view="true"
                                @scan="handleScan" 
                                @close="isCameraOpen = false" 
                            />
                            <button 
                                @click="isCameraOpen = false" 
                                class="absolute top-2 right-2 z-40 bg-black/60 hover:bg-black/90 text-white text-xs px-2.5 py-1 rounded-lg backdrop-blur flex items-center gap-1"
                            >
                                <i class="ri-camera-off-line"></i> Tutup Kamera
                            </button>
                        </div>

                        <button 
                            v-else
                            @click="isCameraOpen = true"
                            class="w-full py-3 px-4 rounded-xl bg-gradient-to-r from-gray-900 to-slate-800 hover:from-black hover:to-gray-900 text-white text-xs font-bold flex items-center justify-center gap-2 transition-all shadow-md active:scale-[0.99] border border-white/10"
                        >
                            <div class="w-6 h-6 rounded-lg bg-primary/20 text-primary flex items-center justify-center text-sm">
                                <i class="ri-qr-scan-2-line"></i>
                            </div>
                            <span>Buka Kamera Scanner Barcode</span>
                        </button>

                        <!-- Manual Input Barcode -->
                        <form @submit.prevent="prosesBarcode()" class="relative">
                            <input
                                type="text"
                                v-model="barcodeInput"
                                placeholder="Ketik barcode jika stiker rusak..."
                                class="w-full pl-9 pr-20 py-2 bg-white dark:bg-[#1B1E24] border border-gray-300 dark:border-white/15 rounded-lg text-xs font-mono text-gray-800 dark:text-white placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                            >
                            <i class="ri-barcode-line absolute left-3 top-2.5 text-gray-400 text-sm"></i>
                            <button
                                type="submit"
                                class="absolute right-1 top-1 bottom-1 px-3 bg-primary hover:bg-primaryDark text-white rounded-md text-xs font-bold flex items-center gap-1 transition-colors"
                            >
                                Input
                            </button>
                        </form>

                        <!-- Checklist Koli Interaktif -->
                        <div class="space-y-1.5 pt-1">
                            <div class="flex items-center justify-between text-[11px] font-bold text-gray-500 px-1">
                                <span>DAFTAR KOLI (Ketuk untuk centang manual)</span>
                                <span class="text-green-600">{{ scanCount }} / {{ totalKoli }}</span>
                            </div>

                            <div v-if="expectedBarcodes.length > 0" class="space-y-1.5 max-h-40 overflow-y-auto pr-1">
                                <div 
                                    v-for="bc in expectedBarcodes" 
                                    :key="bc"
                                    @click="toggleManualKoli(bc)"
                                    :class="[
                                        'px-3 py-2 rounded-lg border text-xs font-mono flex items-center justify-between cursor-pointer transition-all select-none',
                                        scannedBarcodes.includes(bc)
                                            ? 'bg-green-50 dark:bg-emerald-500/15 border-green-300 dark:border-emerald-500/30 text-green-700 dark:text-emerald-300 font-bold'
                                            : 'bg-white dark:bg-[#1B1E24] border-gray-200 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:border-gray-300'
                                    ]"
                                >
                                    <div class="flex items-center gap-2">
                                        <i 
                                            :class="scannedBarcodes.includes(bc) ? 'ri-checkbox-circle-fill text-green-600' : 'ri-checkbox-blank-circle-line text-gray-400'" 
                                            class="text-base"
                                        ></i>
                                        <span>{{ bc }}</span>
                                    </div>
                                    <span class="text-[10px] uppercase font-bold" :class="scannedBarcodes.includes(bc) ? 'text-green-600' : 'text-gray-400'">
                                        {{ scannedBarcodes.includes(bc) ? 'Ter-scan' : 'Belum' }}
                                    </span>
                                </div>
                            </div>

                            <div v-else class="text-center py-6 bg-white rounded-lg border border-dashed border-gray-300 text-gray-400 text-xs">
                                <i class="ri-inbox-line text-lg mb-1 block"></i>
                                Tidak ada daftar barcode individual. Anda dapat langsung menyelesaikan penjemputan.
                            </div>
                        </div>

                        <!-- Dialog Konfirmasi Paksa Selesai -->
                        <div v-if="showForceConfirm" class="bg-red-50 border border-red-200 p-3 rounded-xl space-y-2">
                            <div class="flex items-start gap-2">
                                <i class="ri-alert-fill text-red-500 text-base shrink-0 mt-0.5"></i>
                                <div>
                                    <div class="text-xs font-bold text-red-700">Belum Semua Koli Ter-scan!</div>
                                    <div class="text-[11px] text-red-600 leading-relaxed">
                                        Baru ter-scan {{ scanCount }} dari {{ totalKoli }} koli. Yakin ingin memuat sebagian / tanpa barcode?
                                    </div>
                                </div>
                            </div>
                            <input 
                                v-model="forceReason"
                                type="text"
                                placeholder="Alasan (misal: 1 koli menyusul / stiker hilang)"
                                class="w-full px-3 py-1.5 bg-white border border-red-300 rounded-lg text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:border-red-500"
                            >
                            <div class="flex gap-2">
                                <button 
                                    @click="showForceConfirm = false" 
                                    class="flex-1 py-1.5 bg-white hover:bg-gray-50 border border-gray-300 text-gray-700 rounded-lg text-xs font-bold"
                                >
                                    Batal
                                </button>
                                <button 
                                    @click="selesaikanJemput(false, true)"
                                    :disabled="isSubmitting"
                                    class="flex-1 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-bold flex items-center justify-center gap-1"
                                >
                                    <i v-if="isSubmitting" class="ri-loader-4-line animate-spin"></i>
                                    <span>Paksa Selesai</span>
                                </button>
                            </div>
                        </div>

                    </div>

                    <!-- Modal Footer Action -->
                    <div class="p-3.5 pb-4 bg-white border-t border-gray-100 shrink-0">
                        <button 
                            v-if="!showForceConfirm"
                            @click="selesaikanJemput(false)"
                            :disabled="isSubmitting"
                            :class="[
                                'w-full py-3.5 rounded-xl text-white font-bold text-sm flex items-center justify-center gap-2 shadow transition-all active:scale-[0.98]',
                                allScanned 
                                    ? 'bg-green-600 hover:bg-green-700' 
                                    : 'bg-primary hover:bg-primaryDark'
                            ]"
                        >
                            <i v-if="isSubmitting" class="ri-loader-4-line animate-spin text-sm"></i>
                            <template v-else>
                                <i :class="allScanned ? 'ri-checkbox-circle-fill' : 'ri-truck-fill'" class="text-base"></i>
                                <span>{{ allScanned ? 'Selesai & Angkut ke Mobil' : scanCount > 0 ? `Selesaikan (${scanCount}/${totalKoli} Koli)` : 'Selesaikan Tanpa Scan' }}</span>
                            </template>
                        </button>
                    </div>

                </div>
            </div>
        </Transition>

    </div>

    <!-- Modal Profil & Akun Supir -->
    <DriverProfileModal
        v-if="!isDriverBlocked"
        :show="isProfileModalOpen"
        :manifest="activeManifest"
        driver-role="DRIVER_PICKUP"
        @close="isProfileModalOpen = false"
        @open-partnership="isPartnershipModalOpen = true"
        @open-history="isHistoryModalOpen = true"
        @open-finance="isFinanceModalOpen = true"
        @open-logs="isActivityLogModalOpen = true"
    />

    <!-- Modal Kemitraan Ekspedisi Supir -->
    <DriverPartnershipModal
        v-if="!isDriverBlocked"
        :show="isPartnershipModalOpen"
        @close="isPartnershipModalOpen = false"
    />

    <!-- Sub-menu Profil: History Pengiriman, Keuangan COD, & Log Aktivitas -->
    <DriverHistoryModal
        v-if="!isDriverBlocked"
        :show="isHistoryModalOpen"
        @close="isHistoryModalOpen = false"
    />
    <DriverFinanceModal
        v-if="!isDriverBlocked"
        :show="isFinanceModalOpen"
        @close="isFinanceModalOpen = false"
    />
    <DriverActivityLogModal
        v-if="!isDriverBlocked"
        :show="isActivityLogModalOpen"
        @close="isActivityLogModalOpen = false"
    />
    <DriverRouteMapModal
        v-if="!isDriverBlocked"
        :show="isRouteMapOpen"
        :stops="pickupMapStops"
        :driver-location="driverCurrentLocation"
        :manifest-token="activeManifest?.token || ''"
        title="Peta Rute Penjemputan"
        @close="isRouteMapOpen = false"
        @select-action="handlePickupMapAction"
    />

    <!-- Floating Banner Tawaran Kunci Layar HP / Biometrik Supir -->
    <Transition
        enter-active-class="transition-all duration-300 ease-out"
        enter-from-class="translate-y-12 opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition-all duration-200 ease-in"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-12 opacity-0"
    >
        <div 
            v-if="showBiometricPrompt && isBiometricSupported && !biometricRegisteredUser" 
            class="fixed bottom-12 left-3 right-3 max-w-md mx-auto z-[95] bg-[#1A1D22] text-white p-4 rounded-xl shadow-lg border border-[#2E343D]"
        >
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-lg bg-[#252A31] flex items-center justify-center shrink-0 text-gray-200">
                    <i class="ri-fingerprint-line text-xl"></i>
                </div>
                <div class="flex-1 min-w-0">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-bold text-primary">
                            Masuk Lebih Cepat
                        </span>
                        <button @click="dismissBiometricPrompt" class="text-gray-400 hover:text-white p-1">
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>
                    <h4 class="font-bold text-sm text-white mt-0.5">Aktifkan Sidik Jari / Kunci HP?</h4>
                    <p class="text-xs text-gray-400 mt-0.5 leading-snug">
                        Buka tugas berikutnya cukup pakai sidik jari atau PIN HP tanpa ketik sandi.
                    </p>
                    <div class="mt-3 flex items-center gap-2">
                        <button
                            @click="handleActivateBiometric"
                            :disabled="isBiometricRegistering"
                            class="flex-1 bg-primary hover:bg-primaryDark text-white text-xs font-bold py-2.5 px-3 rounded-lg flex items-center justify-center gap-1.5 transition active:scale-[0.98] disabled:opacity-50"
                        >
                            <i v-if="isBiometricRegistering" class="ri-loader-4-line animate-spin"></i>
                            <i v-else class="ri-shield-keyhole-line text-sm"></i>
                            <span>{{ isBiometricRegistering ? 'Memproses...' : 'Aktifkan di HP Ini' }}</span>
                        </button>
                        <button
                            @click="dismissBiometricPrompt"
                            class="text-xs text-gray-400 hover:text-white py-2.5 px-3 rounded-xl hover:bg-white/5 transition"
                        >
                            Nanti
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </Transition>

    <!-- Toast Sukses Aktivasi Biometrik -->
    <Transition
        enter-active-class="transition duration-300 ease-out"
        enter-from-class="opacity-0 -translate-y-4"
        enter-to-class="opacity-100 translate-y-0"
        leave-active-class="transition duration-200 ease-in"
        leave-from-class="opacity-100 translate-y-0"
        leave-to-class="opacity-0 -translate-y-4"
    >
        <div 
            v-if="biometricSuccessToast" 
            class="fixed top-14 left-4 right-4 max-w-md mx-auto z-[150] bg-emerald-600 text-white p-3.5 rounded-2xl shadow-xl flex items-center gap-3 border border-emerald-400"
        >
            <i class="ri-checkbox-circle-fill text-xl text-emerald-200 shrink-0"></i>
            <p class="text-xs font-bold leading-snug">{{ biometricSuccessToast }}</p>
        </div>
    </Transition>

    <!-- Modal Scanner QR Surat Tugas (Handshake Manifest) -->
    <Teleport to="body">
        <div v-if="isManifestScannerOpen" class="fixed inset-0 z-[250] bg-black flex flex-col">
            <div class="p-4 bg-gray-900/95 text-white flex items-center justify-between z-10 border-b border-gray-800">
                <div class="flex items-center gap-2.5">
                    <div class="w-8 h-8 rounded-lg bg-primary/20 text-primary border border-primary/40 flex items-center justify-center font-bold">
                        <i class="ri-qr-scan-2-line"></i>
                    </div>
                    <div>
                        <h4 class="font-extrabold text-sm text-white">Scan Surat Tugas Pickup</h4>
                        <p class="text-[10px] text-gray-400">Arahkan kamera ke QR code surat tugas dari gudang</p>
                    </div>
                </div>
                <button @click="isManifestScannerOpen = false" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-gray-300 hover:text-white flex items-center justify-center">
                    <i class="ri-close-line text-xl"></i>
                </button>
            </div>
            <div class="flex-1 relative bg-black flex flex-col justify-center">
                <BarcodeScanner
                    initial-mode="resi"
                    :allow-mode-switch="false"
                    :clean-view="true"
                    :show-close="false"
                    @scan="onManifestQrScanned"
                    @close="isManifestScannerOpen = false"
                />
            </div>
        </div>
    </Teleport>

    <!-- Modal Input Kode Surat Tugas Manual -->
    <Teleport to="body">
        <div v-if="showManualManifestInput" class="fixed inset-0 z-[240] bg-black/60 backdrop-blur-sm flex items-center justify-center p-4" @click.self="showManualManifestInput = false">
            <div class="bg-white dark:bg-[#1B1E24] w-full max-w-sm rounded-3xl p-5 shadow-2xl border border-gray-100 dark:border-white/10">
                <div class="flex items-center justify-between mb-3">
                    <div class="flex items-center gap-2">
                        <div class="w-8 h-8 rounded-xl bg-primary/10 text-primary flex items-center justify-center font-bold">
                            <i class="ri-keyboard-line"></i>
                        </div>
                        <div>
                            <h4 class="font-extrabold text-sm text-gray-900 dark:text-white">Masukkan Kode Surat Tugas</h4>
                            <p class="text-[10px] text-gray-500 dark:text-gray-400">Contoh: PICKUP-001 atau 12</p>
                        </div>
                    </div>
                    <button @click="showManualManifestInput = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 p-1">
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>

                <div class="mt-3">
                    <input
                        v-model="manualManifestCode"
                        type="text"
                        placeholder="Ketik kode surat tugas..."
                        class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 dark:border-white/15 bg-white dark:bg-[#121417] text-gray-900 dark:text-white text-sm font-mono focus:border-primary focus:ring-1 focus:ring-primary uppercase"
                        @keyup.enter="handleClaimManifest()"
                    />
                </div>

                <div v-if="claimManifestError" class="mt-2.5 p-2 rounded-lg bg-red-50 dark:bg-red-500/15 text-red-700 dark:text-red-300 text-xs font-semibold flex items-center gap-1.5">
                    <i class="ri-error-warning-fill"></i>
                    <span>{{ claimManifestError }}</span>
                </div>

                <div class="mt-4 flex gap-2">
                    <button
                        type="button"
                        @click="showManualManifestInput = false"
                        class="flex-1 py-2.5 rounded-xl border border-gray-200 dark:border-white/15 text-xs font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        @click="handleClaimManifest()"
                        :disabled="isClaimingManifest || !manualManifestCode.trim()"
                        class="flex-1 py-2.5 rounded-xl bg-primary hover:bg-primaryDark text-white text-xs font-bold shadow-md shadow-primary/20 disabled:opacity-50 flex items-center justify-center gap-1.5"
                    >
                        <i v-if="isClaimingManifest" class="ri-loader-4-line animate-spin"></i>
                        <span>{{ isClaimingManifest ? 'Memeriksa...' : 'Ambil Tugas' }}</span>
                    </button>
                </div>
            </div>
        </div>
    </Teleport>

    <!-- Modal Blokir Ambil Alih Sepihak & Ajukan Pengalihan ke Admin -->
    <ManifestReassignBlockedModal
        :show="reassignModal.show"
        :manifest-id="reassignModal.manifestId"
        :manifest-type="reassignModal.manifestType"
        :manifest-token="reassignModal.manifestToken"
        :is-in-transit="reassignModal.isInTransit"
        :driver-name="reassignModal.driverName"
        :vehicle-name="reassignModal.vehicleName"
        :message="reassignModal.message"
        :pending-request="reassignModal.pendingRequest"
        @close="reassignModal.show = false"
        @submitted="onReassignRequestSubmitted"
    />

    <!-- Toast Sukses Ambil Manifest -->
    <Transition
        enter-active-class="transition duration-300 ease-out"
        enter-from-class="opacity-0 -translate-y-4"
        enter-to-class="opacity-100 translate-y-0"
        leave-active-class="transition duration-200 ease-in"
        leave-from-class="opacity-100 translate-y-0"
        leave-to-class="opacity-0 -translate-y-4"
    >
        <div 
            v-if="claimSuccessMessage" 
            class="fixed top-14 left-4 right-4 max-w-md mx-auto z-[260] bg-emerald-600 text-white p-3.5 rounded-2xl shadow-xl flex items-center gap-3 border border-emerald-400"
        >
            <i class="ri-checkbox-circle-fill text-xl text-emerald-200 shrink-0"></i>
            <p class="text-xs font-bold leading-snug">{{ claimSuccessMessage }}</p>
        </div>
    </Transition>

    <!-- Real-time Partnership Status Alert Modal for Driver -->
    <Transition
        enter-active-class="transition duration-300 ease-out"
        enter-from-class="opacity-0 scale-95"
        enter-to-class="opacity-100 scale-100"
        leave-active-class="transition duration-200 ease-in"
        leave-from-class="opacity-100 scale-100"
        leave-to-class="opacity-0 scale-95"
    >
        <div v-if="partnershipNotification" class="fixed inset-0 z-[9999] flex items-center justify-center p-5 bg-black/70 backdrop-blur-sm">
            <div class="bg-white dark:bg-[#1B1E24] rounded-3xl p-6 max-w-sm w-full text-center shadow-2xl border border-gray-100 dark:border-white/10">
                <div 
                    class="w-16 h-16 rounded-2xl mx-auto flex items-center justify-center text-3xl mb-4 shadow-lg"
                    :class="partnershipNotification.status === 'ACTIVE' ? 'bg-emerald-500 text-white shadow-emerald-500/30' : (partnershipNotification.status === 'REJECTED' ? 'bg-rose-500 text-white shadow-rose-500/30' : 'bg-amber-500 text-white shadow-amber-500/30')"
                >
                    <i :class="partnershipNotification.status === 'ACTIVE' ? 'ri-checkbox-circle-fill' : (partnershipNotification.status === 'REJECTED' ? 'ri-close-circle-fill' : 'ri-pause-circle-fill')"></i>
                </div>
                <h3 class="text-lg font-black text-gray-900 dark:text-white mb-1.5">{{ partnershipNotification.title }}</h3>
                <p class="text-xs text-gray-600 dark:text-gray-300 leading-relaxed mb-6">{{ partnershipNotification.message }}</p>
                <button 
                    @click="partnershipNotification = null" 
                    type="button" 
                    class="w-full py-3 rounded-xl font-bold text-xs text-white transition-all shadow-md active:scale-95"
                    :class="partnershipNotification.status === 'ACTIVE' ? 'bg-emerald-600 hover:bg-emerald-700 shadow-emerald-600/30' : 'bg-gray-800 hover:bg-gray-900'"
                >
                    {{ partnershipNotification.status === 'ACTIVE' ? 'Siap Bekerja' : 'Tutup' }}
                </button>
            </div>
        </div>
    </Transition>

    <!-- Native Toast Notification -->
    <Transition
        enter-active-class="transition duration-250 ease-out"
        enter-from-class="opacity-0 -translate-y-4"
        enter-to-class="opacity-100 translate-y-0"
        leave-active-class="transition duration-200 ease-in"
        leave-from-class="opacity-100 translate-y-0"
        leave-to-class="opacity-0 -translate-y-4"
    >
        <div
            v-if="nativeToast"
            class="fixed top-12 left-4 right-4 max-w-md mx-auto z-[9999] p-3.5 rounded-2xl shadow-xl flex items-center gap-2.5 border text-xs font-bold text-white"
            :class="nativeToast.type === 'error'
                ? 'bg-red-600 border-red-400'
                : (nativeToast.type === 'success' ? 'bg-emerald-600 border-emerald-400' : 'bg-gray-900 border-white/15')"
        >
            <i :class="nativeToast.type === 'error' ? 'ri-error-warning-fill text-lg shrink-0' : (nativeToast.type === 'success' ? 'ri-checkbox-circle-fill text-lg shrink-0' : 'ri-information-fill text-lg shrink-0')"></i>
            <span class="flex-1 leading-snug">{{ nativeToast.text }}</span>
        </div>
    </Transition>
</template>

<style scoped>
.animate-slide-up-fast {
    animation: slideUp 0.25s cubic-bezier(0.16, 1, 0.3, 1);
}
@keyframes slideUp {
    from {
        transform: translateY(100%);
        opacity: 0;
    }
    to {
        transform: translateY(0);
        opacity: 1;
    }
}
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
.list-move {
    transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}
.slide-down-enter-active, .slide-down-leave-active { transition: all 0.2s ease; }
.slide-down-enter-from, .slide-down-leave-to { opacity: 0; transform: translateY(-8px); }
.animate-scan-line {
    animation: scanLine 2.4s ease-in-out infinite;
}
@keyframes scanLine {
    0%, 100% { top: 18%; opacity: 0.25; }
    50% { top: 78%; opacity: 0.9; }
}
</style>
