<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import Sortable from 'sortablejs';
import { ref, computed, onMounted, onUnmounted, watch } from 'vue';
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
    deliveries: Array,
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
const podValidationError = ref('');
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

const manifestEntries = computed(() => {
    if (Array.isArray(props.activeManifests) && props.activeManifests.length > 0) {
        return props.activeManifests;
    }
    if (props.manifest?.id) {
        return [{
            manifest: props.manifest,
            deliveries: props.deliveries || [],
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

// Identifikasi status Standby (belum ada manifest aktif / sudah selesai serah terima gudang)
const isStandby = computed(() => {
    if (operationalManifestEntries.value.length === 0) {
        return true;
    }
    return pengantaranData.value.length === 0;
});

const mapDeliveryItem = (d, manifestObj = null) => ({
    id: d.id,
    manifest_id: d.manifest_id || manifestObj?.id || null,
    manifest_token: d.manifest_token || manifestObj?.token || null,
    expedition_name: d.expedition_name || manifestObj?.expedition_name || 'Ekspedisi',
    expedition_color: d.expedition_color || manifestObj?.expedition_color || '#8B5A2B',
    is_warehouse_drop: d.is_warehouse_drop ?? Boolean(manifestObj?.destination_warehouse),
    route_order: d.route_order ?? null,
    titik: d.tujuan,
    resi: d.resi,
    penerima: d.penerima,
    telepon: d.telepon || null,
    alamat: d.tujuan,
    alamatLengkap: d.alamat_lengkap || d.tujuan,
    maps_url: d.maps_url || null,
    latitude: d.latitude ?? null,
    longitude: d.longitude ?? null,
    village: d.village || null,
    district: d.district || null,
    city: d.city || null,
    province: d.province || null,
    koli: d.kolis ? d.kolis.length : 1,
    kolis: d.kolis ? d.kolis.map(k => ({ ...k, scanned: false })) : [],
    deskripsi: d.deskripsi || (d.kolis ? d.kolis[0]?.deskripsi : ''),
    isCod: d.isCod !== undefined ? d.isCod : false,
    tagihanCod: d.tagihanCod || 0,
    paymentStatus: d.payment_status || 'UNPAID',
    paymentMethod: d.payment_method || (d.isCod ? 'CASH_DRIVER' : ''),
    paymentNote: '',
    paymentProofBase64: null,
    selesai: d.status === 'Selesai',
});

// Gunakan props jika ada, atau kembalikan array kosong jika standby
const getInitialPengantaran = () => {
    if (operationalManifestEntries.value.length > 0) {
        const items = [];
        for (const entry of operationalManifestEntries.value) {
            for (const d of (entry.deliveries || [])) {
                items.push(mapDeliveryItem(d, entry.manifest));
            }
        }
        return items.sort((a, b) => {
            const ao = a.route_order ?? Number.MAX_SAFE_INTEGER;
            const bo = b.route_order ?? Number.MAX_SAFE_INTEGER;
            if (ao !== bo) return ao - bo;
            return a.id - b.id;
        });
    }
    if (props.deliveries && props.deliveries.length > 0) {
        return props.deliveries.map(d => mapDeliveryItem(d, props.manifest));
    }
    return [];
};

const pengantaranData = ref(getInitialPengantaran());
const isReordering = ref(false);
const sortableContainer = ref(null);
let sortableInstance = null;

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
    manifestType: 'DELIVERY',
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
                manifestType: res.data.manifest?.manifest_type || 'DELIVERY',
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
            claimSuccessMessage.value = res.data.message || 'Surat Jalan berhasil diambil!';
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
            claimManifestError.value = res.data.message || 'Gagal mengambil surat jalan.';
            if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
        }
    } catch (err) {
        claimManifestError.value = err.response?.data?.message || err.message || 'Kode Surat Jalan tidak valid atau tidak cocok.';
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

const visibleDeliveries = computed(() => {
    if (selectedManifestScope.value === 'ALL') {
        return pengantaranData.value.filter(d => !d.is_warehouse_drop);
    }
    return pengantaranData.value.filter(d => Number(d.manifest_id) === Number(selectedManifestScope.value));
});

const warehouseDropEntries = computed(() => {
    return operationalManifestEntries.value.filter(e => Boolean(e.manifest?.destination_warehouse));
});

const warehouseDropStops = computed(() => {
    return warehouseDropEntries.value.map((entry) => {
        const deliveries = entry.deliveries || [];
        const totalKolis = deliveries.reduce((acc, item) => acc + (item.kolis?.length || item.koli || 0), 0);
        const scannedKolis = deliveries.reduce((acc, item) => {
            return acc + (item.kolis || []).filter(k => k.physical_status === 'DI_GUDANG').length;
        }, 0);
        const wh = entry.manifest?.destination_warehouse || {};
        return {
            id: `wh-${entry.manifest.id}`,
            stopKey: `wh-${entry.manifest.id}`,
            isWarehouseDropCard: true,
            manifest_id: entry.manifest.id,
            manifest: entry.manifest,
            deliveries,
            expedition_name: entry.manifest?.expedition_name || 'Ekspedisi',
            expedition_color: entry.manifest?.expedition_color || '#8B5A2B',
            penerima: wh.name || 'Gudang Tujuan',
            alamat: [wh.address, wh.city].filter(Boolean).join(', ') || wh.city || 'Gudang Ekspedisi',
            koli: totalKolis,
            scannedKolis,
            selesai: totalKolis > 0 && scannedKolis >= totalKolis,
        };
    });
});

const routeDisplayStops = computed(() => {
    const deliveryStops = visibleDeliveries.value.map((d) => ({
        ...d,
        stopKey: `del-${d.id}`,
        isWarehouseDropCard: false,
    }));

    if (!isAllScopeMode.value) {
        return deliveryStops;
    }

    const allStops = [...deliveryStops, ...warehouseDropStops.value];
    if (!Array.isArray(combinedRouteOrder.value) || combinedRouteOrder.value.length === 0) {
        return allStops;
    }

    const orderIndex = new Map(combinedRouteOrder.value.map((key, idx) => [String(key), idx]));
    return [...allStops].sort((a, b) => {
        const ai = orderIndex.has(a.stopKey) ? orderIndex.get(a.stopKey) : Number.MAX_SAFE_INTEGER;
        const bi = orderIndex.has(b.stopKey) ? orderIndex.get(b.stopKey) : Number.MAX_SAFE_INTEGER;
        if (ai !== bi) return ai - bi;
        return 0;
    });
});

const applyVisibleReorder = (reorderedStops) => {
    if (isAllScopeMode.value) {
        combinedRouteOrder.value = reorderedStops.map(item => item.stopKey || `del-${item.id}`);
    }

    const reorderedDeliveries = reorderedStops.filter(item => !item.isWarehouseDropCard);
    const visibleIds = new Set(reorderedDeliveries.map(item => item.id));
    let cursor = 0;
    pengantaranData.value = pengantaranData.value.map((item) => {
        if (visibleIds.has(item.id)) {
            const replacement = reorderedDeliveries[cursor];
            cursor += 1;
            return replacement;
        }
        return item;
    });
};

const moveUp = (index) => {
    const list = [...routeDisplayStops.value];
    if (index > 0 && index < list.length) {
        const temp = list[index];
        list[index] = list[index - 1];
        list[index - 1] = temp;
        applyVisibleReorder(list);
    }
};

const moveDown = (index) => {
    const list = [...routeDisplayStops.value];
    if (index >= 0 && index < list.length - 1) {
        const temp = list[index];
        list[index] = list[index + 1];
        list[index + 1] = temp;
        applyVisibleReorder(list);
    }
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
    if (props.manifest?.id) {
        return props.manifest;
    }
    return operationalManifestEntries.value[0]?.manifest || {
        id: null,
        status: 'STANDBY',
        driver_name: page.props.auth?.user?.name || 'Supir Pengantaran',
        destination_warehouse: null,
        origin_warehouse: null,
    };
});

const isAllScopeMode = computed(() => selectedManifestScope.value === 'ALL' && operationalManifestEntries.value.length > 1);
const destinationWarehouse = computed(() => {
    if (isAllScopeMode.value) return null;
    return activeManifest.value?.destination_warehouse || null;
});
const isWarehouseDrop = computed(() => !isAllScopeMode.value && Boolean(destinationWarehouse.value));
const isQrZoomOpen = ref(false);

const warehouseDropQrUrl = computed(() => {
    const token = activeManifest.value?.token;
    if (!token) return '';
    return `https://api.qrserver.com/v1/create-qr-code/?size=320x320&margin=10&data=${encodeURIComponent(token)}`;
});

const warehouseTotalKolis = computed(() => {
    return visibleDeliveries.value.reduce((acc, item) => acc + (item.kolis?.length || item.koli || 0), 0);
});

const warehouseScannedKolis = computed(() => {
    return visibleDeliveries.value.reduce((acc, item) => {
        const count = (item.kolis || []).filter(k => k.physical_status === 'DI_GUDANG').length;
        return acc + count;
    }, 0);
});

const getWarehouseMapsLink = (wh) => {
    if (!wh) return '#';
    const q = encodeURIComponent([wh.name, wh.address, wh.city, 'Indonesia'].filter(Boolean).join(', '));
    return `https://www.google.com/maps/search/?api=1&query=${q}`;
};

const getWarehouseWaLink = (wh, manifestId = activeManifest.value?.id) => {
    if (!wh?.phone) return null;
    let cleanPhone = wh.phone.replace(/\D/g, '');
    if (cleanPhone.startsWith('0')) cleanPhone = '62' + cleanPhone.substring(1);
    const text = encodeURIComponent(`Halo tim ${wh.name}, saya supir pengantaran membawa muatan Surat Jalan #${manifestId} menuju gudang.`);
    return `https://wa.me/${cleanPhone}?text=${text}`;
};

const getWaLink = (item) => {
    if (!item?.telepon) return null;
    let cleanPhone = item.telepon.replace(/\D/g, '');
    if (cleanPhone.startsWith('0')) cleanPhone = '62' + cleanPhone.substring(1);
    const text = encodeURIComponent(`Halo Bpk/Ibu ${item.penerima}, saya supir ekspedisi yang sedang mengantar paket kargo Anda (Resi: ${item.resi}). Apakah saat ini ada di lokasi?`);
    return `https://wa.me/${cleanPhone}?text=${text}`;
};

const getMapsLink = (item) => {
    if (item?.maps_url && String(item.maps_url).startsWith('http')) return item.maps_url;
    if (item?.latitude !== null && item?.latitude !== undefined && item?.longitude !== null && item?.longitude !== undefined) {
        return `https://www.google.com/maps/search/?api=1&query=${item.latitude},${item.longitude}`;
    }
    const query = encodeURIComponent((item?.alamatLengkap || item?.alamat || '') + ' Indonesia');
    return `https://www.google.com/maps/search/?api=1&query=${query}`;
};

// Mulai lacak lokasi supir otomatis hanya saat ada manifest aktif
const activeTrackingToken = computed(() => (isStandby.value ? null : (activeManifest.value?.token || null)));
const { isTracking, hasSynced, lastSyncTime, trackingError, stopTracking, currentLocation: driverCurrentLocation } = useLocationTracking(activeTrackingToken);

const routeMapStops = computed(() => {
    if (isWarehouseDrop.value && destinationWarehouse.value) {
        const wh = destinationWarehouse.value;
        return [{
            stopKey: `wh-${activeManifest.value.id}`,
            order: 1,
            kind: 'warehouse_drop',
            entity_id: wh.id,
            title: wh.name,
            subtitle: [wh.address, wh.city].filter(Boolean).join(', ') || wh.city || 'Gudang Tujuan',
            koliLabel: `${warehouseScannedKolis.value}/${warehouseTotalKolis.value} Koli`,
            maps_url: wh.maps_url || null,
            lat: wh.latitude ?? null,
            lng: wh.longitude ?? null,
            city: wh.city || null,
            completed: warehouseTotalKolis.value > 0 && warehouseScannedKolis.value >= warehouseTotalKolis.value,
            actionLabel: 'Perbesar QR Drop',
            raw: activeManifest.value,
        }];
    }

    return routeDisplayStops.value.map((element, idx) => {
        if (element.isWarehouseDropCard) {
            const wh = element.manifest?.destination_warehouse || {};
            return {
                stopKey: element.stopKey,
                order: idx + 1,
                kind: 'warehouse_drop',
                entity_id: wh.id,
                title: element.penerima,
                subtitle: element.alamat,
                koliLabel: `${element.scannedKolis}/${element.koli} Koli · ${element.deliveries.length} Resi`,
                maps_url: wh.maps_url || null,
                lat: wh.latitude ?? null,
                lng: wh.longitude ?? null,
                city: wh.city || null,
                completed: Boolean(element.selesai),
                actionLabel: element.selesai ? 'Lihat Detail Drop' : 'Buka QR Drop',
                raw: element,
            };
        }

        return {
            stopKey: element.stopKey || `del-${element.id}`,
            order: idx + 1,
            kind: 'delivery',
            entity_id: element.id,
            title: element.penerima,
            subtitle: element.alamatLengkap || element.alamat,
            koliLabel: `${element.koli} Koli`,
            maps_url: element.maps_url || null,
            lat: element.latitude ?? null,
            lng: element.longitude ?? null,
            village: element.village || null,
            district: element.district || null,
            city: element.city || null,
            province: element.province || null,
            completed: Boolean(element.selesai),
            actionLabel: element.selesai ? 'Selesai Diantar' : 'Scan Bukti Antar',
            raw: element,
        };
    });
});

const handleRouteMapAction = (stop) => {
    isRouteMapOpen.value = false;
    if (!stop) return;
    if (stop.kind === 'warehouse_drop') {
        if (isWarehouseDrop.value) {
            isQrZoomOpen.value = true;
        } else if (stop.raw?.manifest_id) {
            selectManifestScope(stop.raw.manifest_id);
        }
        return;
    }
    if (stop.raw) {
        bukaModal(stop.raw);
    }
};

const isSticky = ref(false);

const handleScroll = () => {
    isSticky.value = window.scrollY > 100;
};

// Hybrid Database & Sync Logic
const DB_STORE_KEY = 'driver_deliveries';
const DB_ROUTE_ORDER_KEY = 'driver_deliveries_route_order';
const DB_COMBINED_ROUTE_ORDER_KEY = 'driver_combined_route_order';
const DB_QUEUE_KEY = 'sync_queue';
const combinedRouteOrder = ref([]);

const initializeOfflineDB = async () => {
    if (operationalManifestEntries.value.length === 0) {
        pengantaranData.value = [];
        combinedRouteOrder.value = [];
        return;
    }

    const freshItems = getInitialPengantaran();
    const localData = (await localforage.getItem(DB_STORE_KEY)) || [];
    const savedOrder = (await localforage.getItem(DB_ROUTE_ORDER_KEY)) || [];
    const savedCombinedOrder = (await localforage.getItem(DB_COMBINED_ROUTE_ORDER_KEY)) || [];
    combinedRouteOrder.value = Array.isArray(savedCombinedOrder) ? savedCombinedOrder : [];
    const localMap = new Map(Array.isArray(localData) ? localData.map(item => [Number(item.id), item]) : []);

    const merged = freshItems.map((fresh) => {
        const cached = localMap.get(Number(fresh.id));
        if (!cached) return fresh;

        const cachedKolis = new Map((cached.kolis || []).map(k => [Number(k.id), k]));
        return {
            ...fresh,
            kolis: (fresh.kolis || []).map(k => ({
                ...k,
                scanned: Boolean(cachedKolis.get(Number(k.id))?.scanned),
            })),
            fotoBase64: cached.fotoBase64 || null,
            paymentMethod: cached.paymentMethod || fresh.paymentMethod,
            paymentNote: cached.paymentNote || fresh.paymentNote,
            paymentProofBase64: cached.paymentProofBase64 || null,
            kendala: cached.kendala || null,
            selesai: fresh.selesai || Boolean(cached.selesai),
        };
    });

    if (Array.isArray(savedOrder) && savedOrder.length > 0) {
        const orderIndex = new Map(savedOrder.map((id, idx) => [Number(id), idx]));
        merged.sort((a, b) => {
            const ai = orderIndex.has(Number(a.id)) ? orderIndex.get(Number(a.id)) : (a.route_order ?? Number.MAX_SAFE_INTEGER);
            const bi = orderIndex.has(Number(b.id)) ? orderIndex.get(Number(b.id)) : (b.route_order ?? Number.MAX_SAFE_INTEGER);
            if (ai !== bi) return ai - bi;
            return a.id - b.id;
        });
    }

    pengantaranData.value = merged;
    await localforage.setItem(DB_STORE_KEY, pengantaranData.value);
    syncToServer();
};

let saveDebounceTimer = null;
const saveToLocalDB = async () => {
    await localforage.setItem(DB_STORE_KEY, pengantaranData.value);
    await localforage.setItem(DB_ROUTE_ORDER_KEY, pengantaranData.value.map(d => d.id));
    await localforage.setItem(DB_COMBINED_ROUTE_ORDER_KEY, combinedRouteOrder.value);
};

// Pantau perubahan dengan debounce 1 detik agar tidak spam write ke IndexedDB
watch(pengantaranData, () => {
    clearTimeout(saveDebounceTimer);
    saveDebounceTimer = setTimeout(() => saveToLocalDB(), 1000);
}, { deep: true });

const queueSyncJob = async (action, data) => {
    let queue = await localforage.getItem(DB_QUEUE_KEY) || [];
    queue.push({ action, data, timestamp: new Date().getTime() });
    await localforage.setItem(DB_QUEUE_KEY, queue);
    syncToServer(); // Langsung coba sinkronkan
};

const syncToServer = async () => {
    if (!navigator.onLine) return; // Batal jika sedang offline
    
    let queue = await localforage.getItem(DB_QUEUE_KEY) || [];
    if (queue.length === 0) return;
    
    console.log(`Menyinkronkan ${queue.length} tugas ke server...`);
    let failedQueue = [];
    
    for (let job of queue) {
        try {
            // Ini akan ditembak ke Laravel API Endpoint Anda nanti
            await axios.post('/api/driver/sync', job);
            console.log('Sinkronisasi sukses:', job.action);
        } catch (error) {
            console.error('Sinkronisasi gagal, akan diulang:', error);
            failedQueue.push(job); // Simpan kembali yang gagal
        }
    }
    
    // Simpan sisa antrean yang gagal kembali ke HP
    await localforage.setItem(DB_QUEUE_KEY, failedQueue);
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
    
    // Konfigurasi sistem HP (Tampilkan status bar notifikasi atas)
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
            // Coba buka aplikasi
            window.location.href = `jeparacargo://${window.location.pathname.substring(1)}?token=${token}`;
        }
    }
    
    window.addEventListener('scroll', handleScroll);
    initSortableIfReady();
});

const initSortableIfReady = () => {
    if (sortableInstance) {
        try {
            sortableInstance.destroy();
        } catch (e) {}
        sortableInstance = null;
    }
    const el = sortableContainer.value?.$el || sortableContainer.value;
    if (!el) return;

    sortableInstance = new Sortable(el, {
        animation: 250,
        handle: '.drag-handle',
        disabled: !isReordering.value,
        forceFallback: true,
        fallbackClass: 'shadow-2xl ring-2 ring-primary opacity-95',
        ghostClass: 'opacity-30',
        onEnd: (evt) => {
            if (evt.oldIndex === evt.newIndex) return;
            const list = [...routeDisplayStops.value];
            const [item] = list.splice(evt.oldIndex, 1);
            if (!item) return;
            list.splice(evt.newIndex, 0, item);
            applyVisibleReorder(list);
        }
    });
};

watch(sortableContainer, () => {
    initSortableIfReady();
});

watch(isReordering, (val) => {
    if (sortableInstance) {
        sortableInstance.option('disabled', !val);
    } else if (val) {
        initSortableIfReady();
    }
});

const toggleReordering = async () => {
    isReordering.value = !isReordering.value;

    if (isReordering.value) {
        if (typeof window !== 'undefined' && window.scrollY > 20) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        return;
    }

    // Jika supir baru saja selesai mengatur rute
    await saveToLocalDB(); // Simpan urutan baru ke IndexedDB

    // Ambil daftar ID berurutan untuk dikirim ke server
    const newOrderIds = pengantaranData.value.map(item => item.id);
    await queueSyncJob('update_route_order', { order: newOrderIds });
};

onUnmounted(() => {
    window.removeEventListener('scroll', handleScroll);
    window.removeEventListener('online', syncToServer);
    
    if (typeof window !== 'undefined' && window.Capacitor?.isNativePlatform?.()) {
        StatusBar.show().catch(() => {});
        window.Capacitor?.Plugins?.SystemBars?.hide?.({ bar: 'NavigationBar' }).catch(() => {});
    }
});

// Modal State
const isModalOpen = ref(false);
const selectedAntaran = ref(null);
const uploadedImage = ref(null);
const namaPenerima = ref('');
const paymentMethod = ref('CASH_DRIVER');
const paymentNote = ref('');
const paymentProofImage = ref(null);
const isKoliValidatorOpen = ref(false);
const isScannerOpen = ref(false);

const bukaModal = (item) => {
    podValidationError.value = '';
    isKoliValidatorOpen.value = false;
    isScannerOpen.value = false;
    manualBarcode.value = '';
    koliMessage.value = { type: '', text: '' };
    selectedAntaran.value = item;
    isModalOpen.value = true;
    uploadedImage.value = item.fotoBase64 || null; // Ambil foto dari IndexedDB jika sudah pernah foto
    namaPenerima.value = item.penerima || '';
    paymentMethod.value = item.paymentMethod || (item.isCod ? 'CASH_DRIVER' : '');
    paymentNote.value = item.paymentNote || '';
    paymentProofImage.value = item.paymentProofBase64 || null;
};

const openKoliValidator = () => {
    koliMessage.value = { type: '', text: '' };
    manualBarcode.value = '';
    isKoliValidatorOpen.value = true;
    isScannerOpen.value = !semuaKoliTervalidasi.value;
};

const closeKoliValidator = () => {
    isScannerOpen.value = false;
    isKoliValidatorOpen.value = false;
};

watch(isModalOpen, (open) => {
    if (!open) {
        closeKoliValidator();
    }
});

const bukaScanner = () => {
    isScannerOpen.value = !isScannerOpen.value;
};

const manualBarcode = ref('');
const koliMessage = ref({ type: '', text: '' }); // type: 'success' | 'error'
let koliMessageTimer = null;

const showKoliMessage = (type, text) => {
    koliMessage.value = { type, text };
    clearTimeout(koliMessageTimer);
    koliMessageTimer = setTimeout(() => {
        koliMessage.value = { type: '', text: '' };
    }, 3000);
};

const handleMatchedKoli = (koli) => {
    if (koli.scanned) {
        if (navigator.vibrate) navigator.vibrate([40, 40]);
        showKoliMessage('error', `Koli ${koli.barcode || '#' + koli.id} sudah ter-scan sebelumnya.`);
        return;
    }

    koli.scanned = true;
    playDriverBeep(true);
    if (navigator.vibrate) navigator.vibrate(100);

    if (semuaKoliTervalidasi.value) {
        isScannerOpen.value = false;
        showKoliMessage('success', 'Semua koli berhasil divalidasi!');
    } else {
        showKoliMessage('success', `Koli cocok! (${selectedScannedCount.value}/${selectedTotalKoli.value})`);
    }
};

const submitManualBarcode = () => {
    let input = manualBarcode.value.trim().toUpperCase();
    if (!input) return;

    if (selectedAntaran.value && selectedAntaran.value.kolis) {
        // Cek kecocokan koli: barcode lengkap, akhiran suffix 3 huruf, atau resi + suffix
        const koli = selectedAntaran.value.kolis.find(k => {
            const b = (k.barcode || '').toUpperCase();
            return b === input || 
                   b.endsWith('-' + input) || 
                   b === (selectedAntaran.value.resi + '-' + input).toUpperCase();
        });

        if (koli) {
            manualBarcode.value = ''; // clear on success
            handleMatchedKoli(koli);
        } else {
            playDriverBeep(false);
            showKoliMessage('error', 'Kode salah atau tidak ditemukan di resi ini.');
        }
    }
};

const onBarcodeScanned = (barcode) => {
    if (selectedAntaran.value && selectedAntaran.value.kolis) {
        const cleanCode = (barcode || '').trim().toUpperCase();
        
        // 1. Cek kecocokan koli spesifik (barcode lengkap atau suffix)
        const koli = selectedAntaran.value.kolis.find(k => {
            const b = (k.barcode || '').toUpperCase();
            return b === cleanCode || b.endsWith('-' + cleanCode);
        });
        if (koli) {
            handleMatchedKoli(koli);
            return;
        }

        // 2. Jika yang discan adalah nomor resi (Bukan Koli)
        if (cleanCode === selectedAntaran.value.resi.toUpperCase() || cleanCode.includes(selectedAntaran.value.resi.toUpperCase())) {
            playDriverBeep(false);
            showKoliMessage('error', 'Ini Nomor Resi! Wajib scan Barcode Garis Koli fisik.');
            return;
        }

        playDriverBeep(false);
        showKoliMessage('error', 'Barcode tidak cocok dengan resi atau koli ini!');
    }
};

const selectedScannedCount = computed(() => {
    return selectedAntaran.value?.kolis?.filter(k => k.scanned).length || 0;
});

const selectedTotalKoli = computed(() => {
    return selectedAntaran.value?.kolis?.length || selectedAntaran.value?.koli || 0;
});

const selectedKoliProgressPct = computed(() => {
    if (!selectedTotalKoli.value) return 100;
    return Math.min(100, Math.round((selectedScannedCount.value / selectedTotalKoli.value) * 100));
});

const semuaKoliTervalidasi = computed(() => {
    if (!selectedAntaran.value) return false;
    if (!selectedAntaran.value.kolis || selectedAntaran.value.kolis.length === 0) return true;
    return selectedAntaran.value.kolis.every(k => k.scanned);
});

const totalTagihanCod = computed(() => {
    return visibleDeliveries.value
        .filter(d => d.isCod)
        .reduce((sum, d) => sum + Number(d.tagihanCod || 0), 0);
});

const tagihanTerkumpul = computed(() => {
    return visibleDeliveries.value
        .filter(d => d.isCod && d.selesai && (d.paymentMethod === 'CASH_DRIVER' || !d.paymentMethod))
        .reduce((sum, d) => sum + Number(d.tagihanCod || 0), 0);
});

const tagihanTransferTerkumpul = computed(() => {
    return visibleDeliveries.value
        .filter(d => d.isCod && d.selesai && d.paymentMethod === 'TRANSFER_BOSS')
        .reduce((sum, d) => sum + Number(d.tagihanCod || 0), 0);
});

// Progres Pengantaran Hari Ini (Opsi 2)
const totalTitik = computed(() => routeDisplayStops.value.length);
const selesaiTitik = computed(() => routeDisplayStops.value.filter(i => i.selesai).length);
const sisaTitik = computed(() => totalTitik.value - selesaiTitik.value);
const totalKoliRute = computed(() => routeDisplayStops.value.reduce((acc, curr) => acc + (curr.koli || 0), 0));
const progressPersen = computed(() => totalTitik.value > 0 ? Math.round((selesaiTitik.value / totalTitik.value) * 100) : 0);

const handleImageUpload = (e) => {
    const file = e.target.files[0];
    if (file) {
        // Ubah gambar menjadi Base64 string agar bisa disimpan di IndexedDB secara Offline
        const reader = new FileReader();
        reader.onload = (event) => {
            uploadedImage.value = event.target.result;
            if(selectedAntaran.value) {
                selectedAntaran.value.fotoBase64 = event.target.result;
            }
        };
        reader.readAsDataURL(file);
    }
};

const handlePaymentProofUpload = (e) => {
    const file = e.target.files[0];
    if (file) {
        const reader = new FileReader();
        reader.onload = (event) => {
            paymentProofImage.value = event.target.result;
            if (selectedAntaran.value) {
                selectedAntaran.value.paymentProofBase64 = event.target.result;
            }
        };
        reader.readAsDataURL(file);
    }
};

const isKendalaModalOpen = ref(false);
const kendalaAlasan = ref('');

const bukaModalKendala = () => {
    kendalaAlasan.value = '';
    isKendalaModalOpen.value = true;
};

const kirimKendala = async () => {
    if (kendalaAlasan.value.trim()) {
        if(selectedAntaran.value) {
            selectedAntaran.value.selesai = true; // Mark as done partially in UI
            selectedAntaran.value.kendala = kendalaAlasan.value.trim();
            
            await saveToLocalDB();
            await queueSyncJob('lapor_kendala', { id: selectedAntaran.value.id, alasan: selectedAntaran.value.kendala });
        }
        // Gunakan custom alert/toast nanti, sementara biarkan alert native atau hilangkan saja
        isKendalaModalOpen.value = false;
        isModalOpen.value = false;
    }
};

const selesaikanAntaran = async () => {
    podValidationError.value = '';
    if (selectedAntaran.value) {
        if (!uploadedImage.value && !selectedAntaran.value.fotoBase64) {
            podValidationError.value = 'Foto Bukti Terima wajib diambil terlebih dahulu.';
            return;
        }
        if (!namaPenerima.value.trim()) {
            podValidationError.value = 'Nama Penerima barang wajib diisi terlebih dahulu.';
            return;
        }
        if (selectedAntaran.value.isCod) {
            if (!paymentMethod.value) {
                podValidationError.value = 'Pilih status pembayaran COD terlebih dahulu (Tunai, Transfer, atau Tempo).';
                return;
            }
            if (paymentMethod.value === 'TRANSFER_BOSS' && !paymentProofImage.value && !selectedAntaran.value.paymentProofBase64) {
                podValidationError.value = 'Foto Bukti Transfer ke Bos wajib dilampirkan terlebih dahulu.';
                return;
            }
            if (paymentMethod.value === 'TEMPO' && !paymentNote.value.trim()) {
                podValidationError.value = 'Tuliskan alasan atau catatan tempo pembayaran terlebih dahulu.';
                return;
            }
        }

        selectedAntaran.value.selesai = true;
        selectedAntaran.value.paymentMethod = selectedAntaran.value.isCod ? paymentMethod.value : '';
        selectedAntaran.value.paymentNote = paymentNote.value.trim();

        await saveToLocalDB();
        await queueSyncJob('selesaikan_antaran', {
            id: selectedAntaran.value.id,
            fotoBase64: selectedAntaran.value.fotoBase64 || null,
            recipient_received_by: namaPenerima.value.trim() || selectedAntaran.value.penerima,
            payment_method: selectedAntaran.value.isCod ? paymentMethod.value : null,
            payment_note: selectedAntaran.value.isCod ? paymentNote.value.trim() : null,
            payment_proof_base64: selectedAntaran.value.isCod && paymentMethod.value === 'TRANSFER_BOSS'
                ? (selectedAntaran.value.paymentProofBase64 || null)
                : null,
        });
    }
    showNativeToast('Bukti terima & konfirmasi pembayaran tersimpan aman.', 'success');
    isModalOpen.value = false;
};

const formatRupiah = (angka) => {
    return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(angka);
};

// ==========================================
// REAL-TIME PARTNERSHIP & MANIFEST LISTENER FOR DRIVER
// ==========================================
import { router } from '@inertiajs/vue3';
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

const playDriverBeep = (isSuccess = true) => {
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.frequency.setValueAtTime(isSuccess ? 880 : 330, audioCtx.currentTime);
        gain.gain.setValueAtTime(0.2, audioCtx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.2);
        osc.start();
        osc.stop(audioCtx.currentTime + 0.2);
    } catch (e) {}
};

const handlePartnershipStatus = (e) => {
    if (navigator.vibrate) navigator.vibrate([200, 100, 200, 100, 300]);
    playDriverBeep(e.status === 'ACTIVE');

    const meta = getPartnershipStatusMeta(e.status);
    partnershipNotification.value = {
        status: e.status,
        title: e.title || meta.title,
        message: e.message || meta.buildMessage(e.expeditionName || 'Ekspedisi'),
    };

    setTimeout(() => {
        reloadDriverPageProps();
    }, 300);
};

let warehousePollTimer = null;

const handleWarehouseCompleted = (message = null) => {
    if (navigator.vibrate) navigator.vibrate([150, 80, 150]);
    playDriverBeep(true);
    partnershipNotification.value = {
        status: 'ACTIVE',
        title: 'Serah Terima Gudang Selesai! 🎉',
        message: message || `Seluruh muatan telah diterima di ${destinationWarehouse.value?.name || 'gudang tujuan'}.`,
    };
    setTimeout(() => {
        router.visit('/supir/lintas', { replace: true });
    }, 1800);
};

const setupDriverPageEcho = () => {
    const echo = getEcho();
    const user = usePage().props.auth?.user;
    if (!echo || !user) return;

    // Channel Manifest Realtime untuk semua tugas aktif Supir Lintas
    for (const entry of manifestEntries.value) {
        const mId = entry?.manifest?.id;
        if (!mId) continue;

        echo.channel(`manifest.${mId}`)
            .listen('.manifest.updated', (e) => {
                if (e?.actionType === 'completed') {
                    handleWarehouseCompleted(e?.message);
                    return;
                }
                if (navigator.vibrate) navigator.vibrate([100, 50, 100]);
                router.reload({
                    preserveScroll: true,
                    onSuccess: () => initializeOfflineDB(),
                });
            });
    }

    // Global Manifest Handshake (Untuk supir saat scan/claim manifest surat jalan)
    echo.channel('manifests')
        .listen('.manifest.handshaked', (e) => {
            if (e.driverId === user.driver?.id || e.driverId === user.id) {
                if (navigator.vibrate) navigator.vibrate([150, 80, 150]);
                playDriverBeep(true);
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
                    claimSuccessMessage.value = e.message || 'Admin menyetujui pengalihan surat jalan!';
                    playDriverBeep(true);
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
                showNativeToast(e.message || 'Surat jalan telah dialihkan admin ke supir lain.', 'info');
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
useBackHandler(isKendalaModalOpen, () => {
    isKendalaModalOpen.value = false;
});
useBackHandler(isQrZoomOpen, () => {
    isQrZoomOpen.value = false;
});
useBackHandler(isModalOpen, () => {
    isModalOpen.value = false;
});
useBackHandler(isKoliValidatorOpen, () => {
    closeKoliValidator();
});
useBackHandler(isScannerOpen, () => {
    isScannerOpen.value = false;
});
useBackHandler(() => reassignModal.value.show, () => {
    reassignModal.value.show = false;
});
useBackHandler(isReordering, () => {
    toggleReordering();
});

const statusBarAppearance = computed(() => {
    if (isDriverBlocked.value) {
        return { forceDark: true, bgColor: '#121417' };
    }
    if (isManifestScannerOpen.value) {
        return { forceDark: true, bgColor: '#111827' };
    }
    if (isQrZoomOpen.value || (isKoliValidatorOpen.value && isScannerOpen.value)) {
        return { forceDark: true, bgColor: '#000000' };
    }
    const hasAdaptiveHeaderModal =
        isProfileModalOpen.value ||
        isPartnershipModalOpen.value ||
        isHistoryModalOpen.value ||
        isFinanceModalOpen.value ||
        isActivityLogModalOpen.value ||
        isRouteMapOpen.value ||
        isModalOpen.value;
    if (hasAdaptiveHeaderModal || isReordering.value) {
        return { forceDark: false, bgColor: null };
    }
    if (!isStandby.value && pengantaranData.value.length > 0) {
        if (isSticky.value && !isWarehouseDrop.value && routeDisplayStops.value.length > 0) {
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
    if (isStandby.value || pengantaranData.value.length === 0) {
        return 'bg-[#F5F6F8]/95 dark:bg-[#121417]/95 backdrop-blur-md';
    }
    if (isReordering.value) {
        return 'bg-[#f8f9fc]/95 dark:bg-[#121417]/95 backdrop-blur-xl';
    }
    if (isSticky.value && !isWarehouseDrop.value && routeDisplayStops.value.length > 0) {
        return 'bg-white/95 dark:bg-[#242933] backdrop-blur-xl';
    }
    return 'bg-[#121417] dark:bg-[#1C2026]';
});

const isKoliScannerFullscreen = computed(() => isKoliValidatorOpen.value && isScannerOpen.value);

const syncKoliScannerStatusBar = (hideTopBar) => {
    if (typeof window === 'undefined' || !window.Capacitor?.isNativePlatform?.()) return;
    if (hideTopBar) {
        StatusBar.setOverlaysWebView({ overlay: true }).catch(() => {});
        StatusBar.hide().catch(() => {});
        window.Capacitor?.Plugins?.SystemBars?.hide?.({ bar: 'StatusBar' }).catch(() => {});
        window.Capacitor?.Plugins?.SystemBars?.hide?.({ bar: 'NavigationBar' }).catch(() => {});
    } else {
        StatusBar.setOverlaysWebView({ overlay: false }).catch(() => {});
        StatusBar.show().catch(() => {});
        window.Capacitor?.Plugins?.SystemBars?.show?.({ bar: 'StatusBar' }).catch(() => {});
        window.Capacitor?.Plugins?.SystemBars?.hide?.({ bar: 'NavigationBar' }).catch(() => {});
        syncStatusBar();
    }
};

watch(isKoliScannerFullscreen, (active) => {
    syncKoliScannerStatusBar(active);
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
        isKoliValidatorOpen.value ||
        isKendalaModalOpen.value ||
        isManifestScannerOpen.value ||
        showManualManifestInput.value ||
        isQrZoomOpen.value,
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

    // Fallback polling saat menunggu serah terima di Gudang Drop
    if (warehouseDropEntries.value.length > 0 && !isStandby.value) {
        warehousePollTimer = setInterval(() => {
            if (typeof document === 'undefined' || document.visibilityState === 'visible') {
                const prevWarehouseCount = warehouseDropEntries.value.length;
                router.reload({
                    only: ['manifest', 'deliveries', 'activeManifests'],
                    preserveScroll: true,
                    onSuccess: () => {
                        initializeOfflineDB();
                        if (props.manifest?.status === 'COMPLETED' || warehouseDropEntries.value.length < prevWarehouseCount) {
                            handleWarehouseCompleted();
                        }
                    },
                });
            }
        }, 10000);
    }
});

onUnmounted(() => {
    clearTimeout(nativeToastTimer);
    unmountDriverTheme();
    unmountHardwareBack();
    stopSync();
    if (warehousePollTimer) {
        clearInterval(warehousePollTimer);
        warehousePollTimer = null;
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
    <Head title="Surat Jalan" />

    <!-- Latar Belakang Status Bar Android -->
    <div
        v-if="!isKoliScannerFullscreen"
        class="fixed top-0 left-0 right-0 max-w-md mx-auto h-[35px] transition-colors duration-200 z-[100]"
        :class="topStatusBarClass"
    ></div>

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
        :class="(isStandby || pengantaranData.length === 0) ? 'bg-[#F5F6F8] dark:bg-[#121417]' : 'bg-[#f8f9fc] dark:bg-[#121417] pb-[95px]'"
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

        <!-- TAMPILAN 1: BERANDA SUPIR (Saat belum ada surat jalan aktif) -->
        <template v-else-if="isStandby || pengantaranData.length === 0">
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
                        <span class="text-[11px] text-gray-400 dark:text-gray-500 font-medium">Supir Antar</span>
                    </div>

                    <div class="space-y-1">
                        <h2 class="text-base font-bold text-gray-900 dark:text-white leading-snug">
                            Ambil Surat Jalan
                        </h2>
                        <p class="text-xs text-gray-500 dark:text-gray-400 leading-relaxed">
                            Scan QR dari gudang atau ketik kode surat jalan secara manual.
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
                            <span>{{ isClaimingManifest ? 'Memeriksa...' : 'Scan QR Surat Jalan' }}</span>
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

                <!-- Muatan Siap Diambil / Error / Sukses -->
                <div v-if="onboardingState.canScanManifest && manifest?.id && manifest?.status === 'PREPARING'" class="p-4 rounded-2xl bg-white dark:bg-[#1B1E24] border border-amber-300 dark:border-amber-500/40 text-amber-900 dark:text-amber-100 space-y-3 shadow-sm">
                    <div class="flex items-start gap-2.5">
                        <i class="ri-file-list-3-fill text-amber-500 dark:text-amber-400 text-lg shrink-0 mt-0.5"></i>
                        <div class="min-w-0">
                            <h4 class="font-bold text-xs text-gray-900 dark:text-white">Surat Jalan #{{ manifest.id }} Siap Diambil</h4>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 leading-snug">Daftar antaran sudah disiapkan gudang.</p>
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
                        <span>{{ isClaimingManifest ? 'Memproses...' : 'Terima Muatan Sekarang' }}</span>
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

        <!-- TAMPILAN 2: DAFTAR PENGANTARAN AKTIF -->
        <template v-else>
            <!-- Header Ringkas Tugas Aktif (Collapse halus saat Atur Rute) -->
            <div
                class="grid transition-[grid-template-rows,opacity] duration-300 ease-out"
                :class="isReordering ? 'grid-rows-[0fr] opacity-0 pointer-events-none' : 'grid-rows-[1fr] opacity-100'"
            >
            <div class="overflow-hidden">
            <header
                class="bg-[#121417] dark:bg-[#1C2026] dark:border-b dark:border-[#2D333D] text-white px-4 rounded-b-2xl relative z-10"
                :class="(operationalManifestEntries.length > 1 || (!isWarehouseDrop && totalTagihanCod > 0)) ? 'pb-5' : 'pb-7'"
                style="padding-top: calc(35px + 0.9rem);"
            >
                <div
                    class="flex justify-between items-center gap-3"
                    :class="{ 'mb-3': operationalManifestEntries.length > 1 || (!isWarehouseDrop && totalTagihanCod > 0) }"
                >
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
                        title="Scan Surat Jalan Lain"
                        aria-label="Scan Surat Jalan Lain"
                    >
                        <i class="ri-qr-scan-2-line text-sm text-gray-300"></i>
                        <span>Scan QR</span>
                    </button>
                </div>

                <div
                    v-if="operationalManifestEntries.length > 1 || (!isWarehouseDrop && totalTagihanCod > 0)"
                    class="flex flex-col items-start gap-2.5"
                >
                    <!-- Switcher Multi-Surat Jalan + Mode Rute Gabungan -->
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
                            <span class="max-w-[105px] truncate opacity-85">
                                {{ entry.manifest.destination_warehouse ? entry.manifest.destination_warehouse.name : entry.manifest.expedition_name }}
                            </span>
                        </button>
                    </div>

                    <div v-if="!isWarehouseDrop && totalTagihanCod > 0" class="flex flex-wrap items-center gap-1.5 text-xs font-semibold">
                        <div class="flex items-center gap-1.5 bg-[#1D2127] dark:bg-[#252A33] text-emerald-300 px-2.5 py-1 rounded-lg border border-[#2E343D] dark:border-[#363D4A]">
                            <i class="ri-money-dollar-circle-fill text-emerald-400 text-sm"></i>
                            <span>Tunai Setor: {{ formatRupiah(tagihanTerkumpul) }} / {{ formatRupiah(totalTagihanCod) }}</span>
                        </div>
                        <div v-if="tagihanTransferTerkumpul > 0" class="flex items-center gap-1 bg-[#1D2127] dark:bg-[#252A33] text-sky-300 px-2.5 py-1 rounded-lg border border-[#2E343D] dark:border-[#363D4A]">
                            <i class="ri-bank-card-line text-sky-400 text-sm"></i>
                            <span>Transfer Bos: {{ formatRupiah(tagihanTransferTerkumpul) }}</span>
                        </div>
                    </div>
                </div>

                <div v-if="trackingError" class="mt-2 flex items-center gap-1.5 bg-amber-500/15 text-amber-200 border border-amber-400/30 px-2.5 py-1 rounded-lg text-[11px] font-semibold">
                    <i class="ri-map-pin-time-line text-amber-300 shrink-0"></i>
                    <span class="truncate">{{ trackingError }}</span>
                </div>
            </header>
            </div>
            </div>

            <!-- MODE A: ANTAR KE GUDANG DROP (Misal: Jepara -> Gudang Pusat Makassar) -->
            <template v-if="isWarehouseDrop">
                <div class="px-4 -mt-4 relative z-40 space-y-3.5 pb-6">
                    <!-- Kartu Tujuan Gudang -->
                    <div class="bg-white dark:bg-[#1B1E24] rounded-2xl shadow-lg border border-gray-100 dark:border-[#2A3039] p-4 space-y-3">
                        <div class="flex items-start justify-between gap-2.5">
                            <div class="flex items-start gap-2.5 min-w-0">
                                <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
                                    <i class="ri-building-2-fill text-xl"></i>
                                </div>
                                <div class="min-w-0">
                                    <span class="text-[10px] font-extrabold uppercase tracking-wider text-primary">Gudang Tujuan</span>
                                    <h3 class="text-base font-black text-gray-900 dark:text-white leading-tight">{{ destinationWarehouse.name }}</h3>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5 leading-snug">
                                        {{ [destinationWarehouse.address, destinationWarehouse.city].filter(Boolean).join(', ') || destinationWarehouse.city || 'Gudang Ekspedisi' }}
                                    </p>
                                </div>
                            </div>
                            <span class="text-xs font-extrabold text-primary bg-primary/10 px-2.5 py-1 rounded-full shrink-0">
                                {{ warehouseTotalKolis }} Koli
                            </span>
                        </div>

                        <div class="flex items-center gap-2">
                            <a
                                :href="getWarehouseMapsLink(destinationWarehouse)"
                                target="_blank"
                                class="flex-1 h-10 rounded-xl bg-gray-50 dark:bg-[#23272F] hover:bg-gray-100 dark:hover:bg-[#2C313B] text-gray-800 dark:text-gray-200 border border-gray-200 dark:border-[#323844] text-xs font-bold flex items-center justify-center gap-1.5 transition active:scale-95"
                            >
                                <i class="ri-navigation-fill text-primary text-sm"></i>
                                <span>Rute ke Gudang</span>
                            </a>
                            <button
                                type="button"
                                @click="isRouteMapOpen = true"
                                class="h-10 px-3 rounded-xl bg-gray-50 dark:bg-[#23272F] hover:bg-gray-100 dark:hover:bg-[#2C313B] text-gray-800 dark:text-gray-200 border border-gray-200 dark:border-[#323844] text-xs font-bold flex items-center justify-center gap-1.5 transition active:scale-95 shrink-0"
                                title="Lihat Peta Lokasi Gudang"
                            >
                                <i class="ri-map-2-line text-primary text-sm"></i>
                                <span>Peta</span>
                            </button>
                            <a
                                v-if="getWarehouseWaLink(destinationWarehouse)"
                                :href="getWarehouseWaLink(destinationWarehouse)"
                                target="_blank"
                                class="flex-1 h-10 rounded-xl bg-emerald-50 dark:bg-emerald-500/15 hover:bg-emerald-100 dark:hover:bg-emerald-500/25 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30 text-xs font-bold flex items-center justify-center gap-1.5 transition active:scale-95"
                            >
                                <i class="ri-whatsapp-line text-emerald-600 dark:text-emerald-400 text-sm"></i>
                                <span>Hubungi Gudang</span>
                            </a>
                        </div>
                    </div>

                    <!-- Kartu QR Serah Terima Kedatangan di Gudang -->
                    <div class="bg-white dark:bg-[#1B1E24] rounded-xl border border-gray-200 dark:border-[#2A3039] p-5 text-center space-y-3">
                        <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-amber-50 dark:bg-amber-500/15 text-amber-800 dark:text-amber-300 border border-amber-200 dark:border-amber-500/30 text-xs font-bold">
                            <span class="w-2 h-2 rounded-full bg-amber-500"></span>
                            <span>{{ warehouseScannedKolis }}/{{ warehouseTotalKolis }} Koli Diterima Gudang</span>
                        </div>

                        <div>
                            <h4 class="text-sm font-black text-gray-900 dark:text-white">QR Serah Terima di Gudang</h4>
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                Tunjukkan QR ini ke petugas {{ destinationWarehouse.name }} saat bongkar muatan.
                            </p>
                        </div>

                        <button
                            type="button"
                            @click="isQrZoomOpen = true"
                            class="mx-auto p-3 bg-gray-50 dark:bg-[#23272F] hover:bg-gray-100 dark:hover:bg-[#2C313B] rounded-2xl border border-gray-200 dark:border-[#323844] inline-flex flex-col items-center gap-2 transition active:scale-[0.98]"
                        >
                            <img
                                v-if="warehouseDropQrUrl"
                                :src="warehouseDropQrUrl"
                                alt="QR Serah Terima Gudang"
                                class="w-44 h-44 object-contain rounded-xl bg-white p-1.5 shadow-xs"
                            />
                            <span class="text-[11px] font-bold text-primary flex items-center gap-1">
                                <i class="ri-zoom-in-line"></i> Ketuk untuk perbesar QR
                            </span>
                        </button>

                        <p class="text-[11px] font-mono font-bold text-gray-400 dark:text-gray-400">
                            Kode Surat Jalan: #{{ activeManifest.id }}
                        </p>
                    </div>

                    <!-- Ringkasan Isi Muatan Truk -->
                    <div class="space-y-2">
                        <h3 class="font-extrabold text-gray-500 dark:text-gray-400 text-xs uppercase tracking-wider px-0.5">
                            Daftar Muatan ({{ visibleDeliveries.length }} Resi)
                        </h3>

                        <div
                            v-for="(item, idx) in visibleDeliveries"
                            :key="item.id"
                            class="bg-white dark:bg-[#1B1E24] rounded-2xl border border-gray-100 dark:border-[#2A3039] p-3.5 flex items-center justify-between gap-3"
                        >
                            <div class="flex items-center gap-2.5 min-w-0">
                                <span class="w-7 h-7 rounded-xl bg-primary/10 text-primary text-xs font-black flex items-center justify-center shrink-0">
                                    {{ idx + 1 }}
                                </span>
                                <div class="min-w-0">
                                    <p class="font-mono font-bold text-xs text-gray-900 dark:text-white">{{ item.resi }}</p>
                                    <p class="text-xs font-semibold text-gray-600 dark:text-gray-300 truncate">{{ item.penerima }} · {{ item.tujuan || item.titik }}</p>
                                </div>
                            </div>
                            <span
                                class="text-[11px] font-bold px-2.5 py-1 rounded-full shrink-0"
                                :class="(item.kolis || []).every(k => k.physical_status === 'DI_GUDANG') ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : 'bg-gray-100 dark:bg-white/10 text-gray-700 dark:text-gray-300'"
                            >
                                {{ (item.kolis || []).filter(k => k.physical_status === 'DI_GUDANG').length }}/{{ item.koli }} Koli
                            </span>
                        </div>
                    </div>
                </div>
            </template>

            <!-- MODE B: ANTAR LANGSUNG KE KONSUMEN / RUTE GABUNGAN -->
            <template v-else>
            <!-- Progress Summary Sticky (Sembunyikan halus saat Atur Rute) -->
            <Transition
                enter-active-class="transition duration-250 ease-out"
                enter-from-class="opacity-0 -translate-y-3 scale-[0.98]"
                enter-to-class="opacity-100 translate-y-0 scale-100"
                leave-active-class="transition duration-200 ease-in"
                leave-from-class="opacity-100 translate-y-0 scale-100"
                leave-to-class="opacity-0 -translate-y-3 scale-[0.98]"
            >
            <div v-if="routeDisplayStops.length > 0 && !isReordering" class="relative z-40 transition-all duration-300 sticky top-[35px]" :class="isSticky ? 'px-0 pt-0' : 'px-4 -mt-4'">
                <div class="bg-white/95 dark:bg-[#242933] shadow-lg flex justify-between items-center border border-gray-100 dark:border-[#343B46] backdrop-blur-xl transition-all duration-300" :class="isSticky ? 'rounded-none border-t-0 py-2 px-3 shadow-sm' : 'rounded-2xl py-3 px-3'">
                    <div class="flex-1 border-r border-gray-100 dark:border-[#343B46] transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 dark:text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Titik</p>
                        <p class="font-black text-gray-800 dark:text-white transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ totalTitik }}</p>
                    </div>
                    <div class="flex-1 border-r border-gray-100 dark:border-[#343B46] transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 dark:text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Koli</p>
                        <p class="font-black text-gray-800 dark:text-white transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ totalKoliRute }}</p>
                    </div>
                    <div class="flex-1 transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 dark:text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Selesai</p>
                        <p class="font-black text-emerald-600 dark:text-emerald-400 transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ selesaiTitik }} <span class="text-gray-300 dark:text-gray-500 transition-all duration-300 text-xs">/ {{ totalTitik }}</span></p>
                    </div>
                </div>
            </div>
            </Transition>

        <!-- Destination List -->
        <div class="px-4 pb-4 space-y-3.5 transition-all duration-300" :class="[isReordering ? 'pt-0' : 'pt-4', { '-mt-2': routeDisplayStops.length === 0 && !isReordering }]">
            <div
                v-if="routeDisplayStops.length > 0"
                class="flex items-center justify-between gap-2 transition-all duration-300 z-30"
                :class="isReordering
                    ? 'sticky top-0 bg-[#f8f9fc]/95 dark:bg-[#121417]/95 backdrop-blur-xl pb-3 px-4 -mx-4 shadow-sm border-b border-gray-200/70 dark:border-[#2A3039]'
                    : 'px-0.5'"
                :style="isReordering ? 'padding-top: calc(35px + 0.75rem);' : ''"
            >
                <div class="min-w-0">
                    <h3
                        class="font-extrabold text-xs uppercase tracking-wider transition-colors"
                        :class="isReordering ? 'text-gray-900 dark:text-white' : 'text-gray-500 dark:text-gray-400'"
                    >
                        {{ isReordering ? 'Atur Urutan Rute' : (isAllScopeMode ? 'Rute Pengantaran Gabungan' : 'Daftar Pengantaran') }}
                    </h3>
                    <Transition
                        enter-active-class="transition duration-200 ease-out"
                        enter-from-class="opacity-0 -translate-y-1"
                        enter-to-class="opacity-100 translate-y-0"
                        leave-active-class="transition duration-150 ease-in"
                        leave-from-class="opacity-100 translate-y-0"
                        leave-to-class="opacity-0 -translate-y-1"
                    >
                        <p v-if="isReordering" class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 truncate">
                            Seret kartu atau pakai panah untuk ubah urutan
                        </p>
                    </Transition>
                </div>
                <div class="flex items-center gap-1.5 shrink-0">
                    <button
                        v-if="!isReordering"
                        type="button"
                        @click="isRouteMapOpen = true"
                        class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-bold bg-white dark:bg-[#1B1E24] text-gray-700 dark:text-gray-200 border border-gray-200 dark:border-[#2A3039] hover:bg-gray-50 dark:hover:bg-[#23272F] transition-all active:scale-95"
                        title="Lihat Visualisasi Peta Rute"
                    >
                        <i class="ri-map-2-line text-primary"></i>
                        <span>Peta</span>
                    </button>
                    <button
                        @click="toggleReordering"
                        class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-bold transition-all shrink-0 active:scale-95"
                        :class="isReordering ? 'bg-primary text-white shadow-sm' : 'bg-white dark:bg-[#1B1E24] text-gray-700 dark:text-gray-200 border border-gray-200 dark:border-[#2A3039] hover:bg-gray-50 dark:hover:bg-[#23272F]'"
                    >
                        <i :class="isReordering ? 'ri-check-line' : 'ri-list-settings-line'"></i>
                        <span>{{ isReordering ? 'Selesai Atur' : 'Atur Rute' }}</span>
                    </button>
                </div>
            </div>

            <!-- Kartu Titik Antar & Drop Gudang (Raw SortableJS & TransitionGroup) -->
            <transition-group v-if="routeDisplayStops.length > 0" name="list" tag="div" ref="sortableContainer" class="flex flex-col gap-3">
                <div
                    v-for="(element, index) in routeDisplayStops"
                    :key="element.stopKey || element.id"
                    class="bg-white dark:bg-[#1B1E24] rounded-2xl shadow-sm border transition-all duration-300"
                    :class="[
                        element.isWarehouseDropCard ? 'border-amber-200 dark:border-amber-500/35' : 'border-gray-100 dark:border-[#2A3039]',
                        element.selesai ? 'opacity-75' : '',
                        isReordering ? 'p-3' : 'p-4 space-y-3'
                    ]"
                >
                    <!-- Compact Mode saat Atur Rute -->
                    <div v-if="isReordering" class="flex justify-between items-center gap-2">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span
                                class="w-6 h-6 rounded-lg flex items-center justify-center text-[10px] font-black shrink-0"
                                :class="element.isWarehouseDropCard ? 'bg-amber-50 dark:bg-amber-500/15 text-amber-600 dark:text-amber-300' : 'bg-gray-100 dark:bg-white/10 text-gray-600 dark:text-gray-300'"
                            >
                                {{ index + 1 }}
                            </span>
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <h4 class="font-extrabold text-gray-800 dark:text-white text-xs leading-tight truncate">{{ element.penerima }}</h4>
                                    <span v-if="element.isWarehouseDropCard" class="text-[9px] font-bold px-1.5 py-0.2 rounded bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 shrink-0">Drop</span>
                                    <span v-if="isAllScopeMode" class="text-[9px] font-mono font-bold px-1.5 py-0.2 rounded bg-gray-100 dark:bg-white/10 text-gray-500 dark:text-gray-300 shrink-0">#{{ element.manifest_id }}</span>
                                </div>
                                <p class="text-[11px] text-gray-400 dark:text-gray-400 mt-0.5 truncate">{{ element.alamat }}</p>
                            </div>
                        </div>

                        <div class="flex items-center gap-1 shrink-0">
                            <div class="drag-handle touch-none p-1.5 text-gray-400 hover:text-primary cursor-grab active:cursor-grabbing bg-gray-50 dark:bg-[#23272F] rounded-lg">
                                <i class="ri-draggable text-lg"></i>
                            </div>
                            <button @click="moveUp(index)" :disabled="index === 0" class="w-8 h-8 flex items-center justify-center bg-gray-50 dark:bg-[#23272F] text-gray-500 dark:text-gray-300 rounded-lg disabled:opacity-30 active:scale-95 transition-all">
                                <i class="ri-arrow-up-s-line text-lg"></i>
                            </button>
                            <button @click="moveDown(index)" :disabled="index === routeDisplayStops.length - 1" class="w-8 h-8 flex items-center justify-center bg-gray-50 dark:bg-[#23272F] text-gray-500 dark:text-gray-300 rounded-lg disabled:opacity-30 active:scale-95 transition-all">
                                <i class="ri-arrow-down-s-line text-lg"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Normal Mode: Kartu Drop Gudang (Di dalam Rute Pengantaran Gabungan) -->
                    <template v-else-if="element.isWarehouseDropCard">
                        <div class="flex items-start justify-between gap-2.5">
                            <div class="flex items-start gap-2.5 min-w-0">
                                <span
                                    class="w-7 h-7 rounded-xl flex items-center justify-center text-xs font-black shrink-0 mt-0.5"
                                    :class="element.selesai ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : 'bg-amber-50 dark:bg-amber-500/15 text-amber-600 dark:text-amber-300'"
                                >
                                    <i v-if="element.selesai" class="ri-check-line"></i>
                                    <template v-else>{{ index + 1 }}</template>
                                </span>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded-md bg-gray-100 dark:bg-[#23272F] text-gray-700 dark:text-gray-200 border border-transparent dark:border-[#2E343D]">
                                            <span class="w-1.5 h-1.5 rounded-full" :style="{ backgroundColor: element.expedition_color || '#8B5A2B' }"></span>
                                            <span>#{{ element.manifest_id }} · {{ element.expedition_name }}</span>
                                        </span>
                                        <span class="text-[10px] font-bold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-500/15 px-1.5 py-0.5 rounded-md border border-amber-200/80 dark:border-amber-500/30">Drop Gudang</span>
                                        <span v-if="element.selesai" class="text-[10px] font-bold text-emerald-700 dark:text-emerald-300 bg-emerald-50 dark:bg-emerald-500/15 px-1.5 py-0.5 rounded-md">Selesai</span>
                                    </div>
                                    <h4 class="font-extrabold text-gray-900 dark:text-white text-sm leading-snug mt-0.5">{{ element.penerima }}</h4>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 flex items-start gap-1.5 leading-relaxed">
                                        <i class="ri-building-2-fill text-amber-600 dark:text-amber-400 text-sm shrink-0 mt-0.5"></i>
                                        <span>{{ element.alamat }}</span>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div class="bg-gray-50/80 dark:bg-[#23272F] dark:border dark:border-[#2E343D] rounded-xl px-3 py-2 flex items-center justify-between gap-2 text-xs">
                            <div class="flex items-center gap-1.5 font-bold text-gray-700 dark:text-gray-200 min-w-0">
                                <i class="ri-box-3-fill text-amber-600 dark:text-amber-400 shrink-0"></i>
                                <span>{{ element.scannedKolis }}/{{ element.koli }} Koli</span>
                                <span class="text-gray-400 dark:text-gray-400 font-medium truncate">· {{ element.deliveries.length }} Resi</span>
                            </div>
                            <span
                                class="text-[11px] font-bold px-2 py-0.5 rounded-lg shrink-0"
                                :class="element.selesai ? 'text-emerald-600 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-500/15' : 'text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-500/15'"
                            >
                                {{ element.selesai ? 'Diterima Gudang' : 'Serah Terima' }}
                            </span>
                        </div>

                        <div class="flex items-center gap-2 pt-0.5">
                            <a
                                :href="getWarehouseMapsLink(element.manifest.destination_warehouse)"
                                target="_blank"
                                @click.stop
                                class="w-10 h-10 rounded-xl bg-gray-50 dark:bg-[#23272F] hover:bg-gray-100 dark:hover:bg-[#2C313B] text-primary border border-gray-200 dark:border-[#323844] flex items-center justify-center shrink-0 transition active:scale-95"
                                title="Buka Petunjuk Arah Gudang"
                            >
                                <i class="ri-navigation-fill text-base"></i>
                            </a>

                            <a
                                v-if="getWarehouseWaLink(element.manifest.destination_warehouse, element.manifest_id)"
                                :href="getWarehouseWaLink(element.manifest.destination_warehouse, element.manifest_id)"
                                target="_blank"
                                @click.stop
                                class="w-10 h-10 rounded-xl bg-emerald-50 dark:bg-emerald-500/15 hover:bg-emerald-100 dark:hover:bg-emerald-500/25 text-emerald-600 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-500/30 flex items-center justify-center shrink-0 transition active:scale-95"
                                title="Hubungi WhatsApp Gudang"
                            >
                                <i class="ri-whatsapp-line text-base"></i>
                            </a>

                            <button
                                type="button"
                                @click="selectManifestScope(element.manifest_id)"
                                class="flex-1 h-10 rounded-xl font-bold text-xs flex items-center justify-center gap-2 transition-all active:scale-[0.98] bg-gray-900 dark:bg-primary hover:bg-black dark:hover:bg-primaryDark text-white"
                            >
                                <i class="ri-qr-code-line text-sm"></i>
                                <span>{{ element.selesai ? 'Lihat Detail Drop' : 'Buka QR Drop' }}</span>
                            </button>
                        </div>
                    </template>

                    <!-- Normal Mode Content (Antar Konsumen) -->
                    <template v-else>
                        <!-- Header Card -->
                        <div class="flex items-start justify-between gap-2.5">
                            <div class="flex items-start gap-2.5 min-w-0">
                                <span
                                    class="w-7 h-7 rounded-xl flex items-center justify-center text-xs font-black shrink-0 mt-0.5"
                                    :class="element.selesai ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : 'bg-primary/10 text-primary'"
                                >
                                    <i v-if="element.selesai" class="ri-check-line"></i>
                                    <template v-else>{{ index + 1 }}</template>
                                </span>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span
                                            v-if="isAllScopeMode"
                                            class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded-md bg-gray-100 dark:bg-[#23272F] text-gray-700 dark:text-gray-200 border border-transparent dark:border-[#2E343D]"
                                        >
                                            <span class="w-1.5 h-1.5 rounded-full" :style="{ backgroundColor: element.expedition_color || '#8B5A2B' }"></span>
                                            <span>#{{ element.manifest_id }} · {{ element.expedition_name }}</span>
                                        </span>
                                        <span class="text-[11px] font-mono font-bold text-gray-400 dark:text-gray-400">{{ element.resi }}</span>
                                        <span v-if="element.isCod" class="text-[10px] font-black text-red-600 dark:text-red-300 bg-red-50 dark:bg-red-500/15 px-1.5 py-0.5 rounded-md border border-red-200 dark:border-red-500/30">COD</span>
                                        <span v-if="element.selesai" class="text-[10px] font-bold text-emerald-700 dark:text-emerald-300 bg-emerald-50 dark:bg-emerald-500/15 px-1.5 py-0.5 rounded-md">Selesai</span>
                                    </div>
                                    <h4 class="font-extrabold text-gray-900 dark:text-white text-sm leading-snug mt-0.5">{{ element.penerima }}</h4>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 flex items-start gap-1.5 leading-relaxed">
                                        <i class="ri-map-pin-2-fill text-primary text-sm shrink-0 mt-0.5"></i>
                                        <span>{{ element.alamat }}</span>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Ringkasan Koli & Tagihan -->
                        <div class="bg-gray-50/80 dark:bg-[#23272F] dark:border dark:border-[#2E343D] rounded-xl px-3 py-2 flex items-center justify-between gap-2 text-xs">
                            <div class="flex items-center gap-1.5 font-bold text-gray-700 dark:text-gray-200 min-w-0">
                                <i class="ri-box-3-fill text-primary shrink-0"></i>
                                <span>{{ element.koli }} Koli</span>
                                <span v-if="element.deskripsi" class="text-gray-400 dark:text-gray-400 font-medium truncate">· {{ element.deskripsi }}</span>
                            </div>

                            <span v-if="element.isCod" class="font-black text-red-600 dark:text-red-400 text-xs shrink-0">
                                {{ formatRupiah(element.tagihanCod) }}
                            </span>
                            <span v-else class="text-[11px] font-bold text-emerald-600 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-500/15 px-2 py-0.5 rounded-lg shrink-0">
                                Lunas
                            </span>
                        </div>

                        <!-- Tombol Aksi Cepat -->
                        <div class="flex items-center gap-2 pt-0.5">
                            <a
                                :href="getMapsLink(element)"
                                target="_blank"
                                @click.stop
                                class="w-10 h-10 rounded-xl bg-gray-50 dark:bg-[#23272F] hover:bg-gray-100 dark:hover:bg-[#2C313B] text-primary border border-gray-200 dark:border-[#323844] flex items-center justify-center shrink-0 transition active:scale-95"
                                title="Buka Petunjuk Arah Google Maps"
                            >
                                <i class="ri-navigation-fill text-base"></i>
                            </a>

                            <a
                                v-if="getWaLink(element)"
                                :href="getWaLink(element)"
                                target="_blank"
                                @click.stop
                                class="w-10 h-10 rounded-xl bg-emerald-50 dark:bg-emerald-500/15 hover:bg-emerald-100 dark:hover:bg-emerald-500/25 text-emerald-600 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-500/30 flex items-center justify-center shrink-0 transition active:scale-95"
                                title="Hubungi WhatsApp Penerima"
                            >
                                <i class="ri-whatsapp-line text-base"></i>
                            </a>

                            <button
                                @click="bukaModal(element)"
                                :disabled="element.selesai"
                                class="flex-1 h-10 rounded-xl font-bold text-xs flex items-center justify-center gap-2 transition-all active:scale-[0.98]"
                                :class="element.selesai ? 'bg-gray-100 dark:bg-white/5 text-gray-400 dark:text-gray-500 border border-gray-200 dark:border-[#2A3039] cursor-not-allowed' : 'bg-primary hover:bg-primaryDark text-white shadow-sm shadow-primary/20'"
                            >
                                <i :class="element.selesai ? 'ri-checkbox-circle-fill text-emerald-500' : 'ri-camera-lens-fill'" class="text-sm"></i>
                                <span>{{ element.selesai ? 'Selesai Diantar' : 'Scan Bukti Antar' }}</span>
                            </button>
                        </div>
                    </template>
                </div>
            </transition-group>
        </div>
            </template>
        </template>

        <!-- Modal Detail Pengantaran & POD -->
        <Teleport to="body">
            <Transition
                enter-active-class="transition duration-250 ease-out"
                enter-from-class="translate-x-full opacity-90"
                enter-to-class="translate-x-0 opacity-100"
                leave-active-class="transition duration-200 ease-in"
                leave-from-class="translate-x-0 opacity-100"
                leave-to-class="translate-x-full opacity-90"
            >
                <div
                    v-if="isModalOpen"
                    class="fixed inset-0 z-[200] flex flex-col bg-[#F5F6F8] dark:bg-[#121417] text-gray-800 dark:text-gray-100 w-full h-full overflow-hidden"
                >
                    <!-- Header Fullscreen Native Mobile -->
                    <header
                        class="px-4 pb-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] text-gray-900 dark:text-white flex items-center justify-between gap-3 shrink-0"
                        style="padding-top: calc(35px + 0.65rem);"
                    >
                        <div class="flex items-center gap-3 min-w-0">
                            <button
                                type="button"
                                @click="isModalOpen = false"
                                class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center active:scale-95 transition shrink-0"
                                aria-label="Kembali"
                            >
                                <i class="ri-arrow-left-line text-xl"></i>
                            </button>
                            <div class="min-w-0">
                                <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight truncate">Detail Pengantaran</h3>
                                <p class="text-[11px] font-mono font-semibold text-primary truncate">{{ selectedAntaran?.resi }}</p>
                            </div>
                        </div>

                        <div v-if="selectedAntaran?.isCod" class="flex items-center gap-1.5 shrink-0">
                            <span class="px-2 py-0.5 rounded-full bg-red-50 dark:bg-red-500/15 text-red-600 dark:text-red-300 border border-red-200/80 dark:border-red-500/30 text-[10px] font-bold">
                                COD
                            </span>
                        </div>
                    </header>

                    <!-- Scrollable Content -->
                    <div class="p-4 pb-6 space-y-4 overflow-y-auto flex-1 bg-[#F5F6F8] dark:bg-[#121417]">
                        <!-- Informasi Penerima & Navigasi -->
                        <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-3">
                            <div class="flex items-start gap-3">
                                <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
                                    <i class="ri-user-location-fill text-lg"></i>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <h4 class="font-bold text-sm text-gray-900 dark:text-white truncate">{{ selectedAntaran?.penerima }}</h4>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 leading-relaxed">
                                        {{ selectedAntaran?.alamatLengkap || selectedAntaran?.alamat }}
                                    </p>
                                </div>
                            </div>

                            <div class="grid grid-cols-2 gap-2 pt-0.5">
                                <a
                                    v-if="getWaLink(selectedAntaran)"
                                    :href="getWaLink(selectedAntaran)"
                                    target="_blank"
                                    class="py-2.5 px-3 rounded-xl bg-emerald-50 dark:bg-emerald-500/15 hover:bg-emerald-100 dark:hover:bg-emerald-500/25 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30 font-semibold text-xs flex items-center justify-center gap-1.5 transition active:scale-[0.98]"
                                >
                                    <i class="ri-whatsapp-line text-sm"></i>
                                    <span>Hubungi WA</span>
                                </a>
                                <a
                                    :href="getMapsLink(selectedAntaran)"
                                    target="_blank"
                                    :class="getWaLink(selectedAntaran) ? '' : 'col-span-2'"
                                    class="py-2.5 px-3 rounded-xl bg-blue-50 dark:bg-blue-500/15 hover:bg-blue-100 dark:hover:bg-blue-500/25 text-blue-700 dark:text-blue-300 border border-blue-200 dark:border-blue-500/30 font-semibold text-xs flex items-center justify-center gap-1.5 transition active:scale-[0.98]"
                                >
                                    <i class="ri-navigation-fill text-sm"></i>
                                    <span>Petunjuk Arah</span>
                                </a>
                            </div>
                        </div>

                        <!-- Validasi Koli (Trigger ke Sub-Modal Scanner Fullscreen) -->
                        <button
                            type="button"
                            @click="openKoliValidator"
                            class="w-full bg-white dark:bg-[#1A1D22] hover:bg-gray-50 dark:hover:bg-[#23272F] p-4 rounded-xl border transition text-left flex items-center justify-between gap-3 active:scale-[0.99]"
                            :class="semuaKoliTervalidasi
                                ? 'border-emerald-200 dark:border-emerald-500/30'
                                : 'border-gray-200 dark:border-[#2A3039]'"
                        >
                            <div class="flex items-center gap-3 min-w-0">
                                <div
                                    class="w-10 h-10 rounded-xl flex items-center justify-center shrink-0"
                                    :class="semuaKoliTervalidasi
                                        ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                                        : 'bg-primary/10 text-primary'"
                                >
                                    <i :class="semuaKoliTervalidasi ? 'ri-checkbox-circle-fill' : 'ri-qr-scan-2-line'" class="text-lg"></i>
                                </div>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <h5 class="font-bold text-xs text-gray-900 dark:text-white">Validasi Koli</h5>
                                        <span
                                            class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                            :class="semuaKoliTervalidasi
                                                ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                                : 'bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300'"
                                        >
                                            {{ selectedScannedCount }}/{{ selectedTotalKoli }} koli
                                        </span>
                                    </div>
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 truncate">
                                        {{ semuaKoliTervalidasi ? 'Semua koli tervalidasi · Ketuk untuk lihat daftar' : 'Ketuk untuk scan barcode & cek daftar koli' }}
                                    </p>
                                </div>
                            </div>
                            <i class="ri-arrow-right-s-line text-lg text-gray-400 shrink-0"></i>
                        </button>

                        <!-- Foto Bukti Terima & Nama Penerima -->
                        <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-3.5">
                            <div>
                                <div class="flex items-center justify-between mb-1.5">
                                    <label class="text-xs font-bold text-gray-900 dark:text-white">
                                        Foto Bukti Terima (POD) <span class="text-red-500">*</span>
                                    </label>
                                    <span v-if="uploadedImage" class="text-[11px] font-semibold text-emerald-600 dark:text-emerald-400">Terlampir</span>
                                </div>
                                <label
                                    class="relative w-full border-2 border-dashed border-primary/35 dark:border-primary/40 rounded-xl flex flex-col items-center justify-center bg-primary/5 dark:bg-primary/10 text-primary cursor-pointer hover:bg-primary/10 transition-all overflow-hidden group"
                                    :class="uploadedImage ? 'h-36' : 'h-24'"
                                >
                                    <input type="file" accept="image/*" capture="environment" class="hidden" @change="handleImageUpload">

                                    <template v-if="!uploadedImage">
                                        <i class="ri-camera-fill text-xl mb-1"></i>
                                        <span class="text-xs font-bold">Ambil Foto Bukti Terima</span>
                                    </template>

                                    <img v-else :src="uploadedImage" alt="Foto Bukti Terima" class="absolute inset-0 w-full h-full object-cover" />

                                    <div v-if="uploadedImage" class="absolute bottom-2 right-2 bg-black/70 text-white text-[11px] font-semibold px-2.5 py-1 rounded-lg backdrop-blur-sm flex items-center gap-1">
                                        <i class="ri-camera-switch-line"></i>
                                        <span>Ganti Foto</span>
                                    </div>
                                </label>
                            </div>

                            <div>
                                <label class="block text-xs font-bold text-gray-900 dark:text-white mb-1.5">
                                    Nama Penerima <span class="text-red-500">*</span>
                                </label>
                                <div class="relative flex items-center">
                                    <i class="ri-user-smile-line text-gray-400 dark:text-gray-500 absolute left-3 text-sm"></i>
                                    <input
                                        type="text"
                                        v-model="namaPenerima"
                                        placeholder="Contoh: Budi (Keluarga)"
                                        class="w-full border border-gray-300 dark:border-[#2E343D] rounded-xl pl-9 pr-3 py-2.5 bg-white dark:bg-[#121417] focus:border-primary focus:ring-1 focus:ring-primary outline-none transition-all font-medium text-xs text-gray-900 dark:text-white placeholder-gray-400"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- Info & Konfirmasi COD -->
                        <div v-if="selectedAntaran?.isCod" class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-red-200 dark:border-red-500/30 space-y-3">
                            <div class="p-3.5 rounded-xl bg-red-50 dark:bg-red-500/10 border border-red-200/80 dark:border-red-500/25 flex items-center justify-between gap-3">
                                <div>
                                    <p class="text-[11px] font-bold text-red-600 dark:text-red-300 uppercase tracking-wider">Tagihan COD</p>
                                    <p class="font-black font-mono text-red-700 dark:text-red-300 text-xl leading-tight mt-0.5">{{ formatRupiah(selectedAntaran?.tagihanCod) }}</p>
                                </div>
                                <div class="w-10 h-10 rounded-xl bg-red-100 dark:bg-red-500/20 text-red-600 dark:text-red-300 flex items-center justify-center shrink-0">
                                    <i class="ri-money-dollar-circle-fill text-2xl"></i>
                                </div>
                            </div>

                            <div class="space-y-2">
                                <p class="text-xs font-bold text-gray-900 dark:text-white">
                                    Metode Pembayaran <span class="text-red-500">*</span>
                                </p>

                                <label
                                    class="flex items-start gap-2.5 p-3 rounded-xl border cursor-pointer transition-all bg-gray-50/70 dark:bg-[#121417]"
                                    :class="paymentMethod === 'CASH_DRIVER' ? 'border-emerald-500 ring-1 ring-emerald-500 bg-emerald-50/40 dark:bg-emerald-500/10' : 'border-gray-200 dark:border-[#2A3039]'"
                                >
                                    <input type="radio" v-model="paymentMethod" value="CASH_DRIVER" class="mt-0.5 text-emerald-600 focus:ring-emerald-500">
                                    <div class="min-w-0">
                                        <p class="text-xs font-bold text-gray-900 dark:text-white">Tunai ke Kurir</p>
                                        <p v-if="paymentMethod === 'CASH_DRIVER'" class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">Uang diterima kurir, masuk daftar setoran ke Keuangan.</p>
                                    </div>
                                </label>

                                <label
                                    class="flex items-start gap-2.5 p-3 rounded-xl border cursor-pointer transition-all bg-gray-50/70 dark:bg-[#121417]"
                                    :class="paymentMethod === 'TRANSFER_BOSS' ? 'border-sky-500 ring-1 ring-sky-500 bg-sky-50/40 dark:bg-sky-500/10' : 'border-gray-200 dark:border-[#2A3039]'"
                                >
                                    <input type="radio" v-model="paymentMethod" value="TRANSFER_BOSS" class="mt-0.5 text-sky-600 focus:ring-sky-500">
                                    <div class="min-w-0 flex-1">
                                        <p class="text-xs font-bold text-gray-900 dark:text-white">Transfer ke Rekening Bos / Ekspedisi</p>
                                        <p v-if="paymentMethod === 'TRANSFER_BOSS'" class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">Menunggu verifikasi mutasi oleh bagian Keuangan.</p>
                                    </div>
                                </label>

                                <div v-if="paymentMethod === 'TRANSFER_BOSS'" class="bg-sky-50/60 dark:bg-sky-500/10 p-3 rounded-xl border border-sky-200 dark:border-sky-500/30 space-y-2">
                                    <label class="block text-xs font-bold text-sky-800 dark:text-sky-300">Foto Bukti Transfer <span class="text-red-500">*</span></label>
                                    <label class="flex items-center justify-center gap-1.5 w-full py-2.5 px-3 rounded-xl border border-dashed border-sky-300 dark:border-sky-500/40 bg-white dark:bg-[#121417] text-sky-700 dark:text-sky-300 text-xs font-semibold cursor-pointer">
                                        <i class="ri-image-add-line text-sm"></i>
                                        <span>{{ paymentProofImage ? 'Bukti Transfer Terlampir (Ganti)' : 'Upload / Foto Bukti Transfer' }}</span>
                                        <input type="file" accept="image/*" capture="environment" class="hidden" @change="handlePaymentProofUpload">
                                    </label>
                                    <img v-if="paymentProofImage" :src="paymentProofImage" alt="Bukti Transfer" class="h-28 w-full object-cover rounded-xl border border-sky-200 dark:border-sky-500/30" />
                                </div>

                                <label
                                    class="flex items-start gap-2.5 p-3 rounded-xl border cursor-pointer transition-all bg-gray-50/70 dark:bg-[#121417]"
                                    :class="paymentMethod === 'TEMPO' ? 'border-amber-500 ring-1 ring-amber-500 bg-amber-50/40 dark:bg-amber-500/10' : 'border-gray-200 dark:border-[#2A3039]'"
                                >
                                    <input type="radio" v-model="paymentMethod" value="TEMPO" class="mt-0.5 text-amber-600 focus:ring-amber-500">
                                    <div class="min-w-0 flex-1">
                                        <p class="text-xs font-bold text-gray-900 dark:text-white">Belum Bayar / Tempo</p>
                                        <p v-if="paymentMethod === 'TEMPO'" class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">Atas izin pengirim/bos, tetap tercatat piutang di Keuangan.</p>
                                    </div>
                                </label>

                                <div v-if="paymentMethod === 'TEMPO'" class="bg-amber-50/60 dark:bg-amber-500/10 p-3 rounded-xl border border-amber-200 dark:border-amber-500/30 space-y-1.5">
                                    <label class="block text-xs font-bold text-amber-800 dark:text-amber-300">Catatan / Alasan Tempo <span class="text-red-500">*</span></label>
                                    <input
                                        type="text"
                                        v-model="paymentNote"
                                        placeholder="Contoh: Janji transfer besok atas izin bos"
                                        class="w-full text-xs border border-amber-200 dark:border-[#2E343D] bg-white dark:bg-[#121417] text-gray-900 dark:text-white placeholder-gray-400 rounded-xl px-3 py-2 outline-none focus:border-amber-500"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- Validation Error Banner -->
                        <div v-if="podValidationError" class="p-3 rounded-xl bg-red-50 dark:bg-red-500/15 border border-red-200 dark:border-red-500/30 text-red-700 dark:text-red-300 text-xs font-semibold flex items-center gap-2">
                            <i class="ri-error-warning-fill text-base shrink-0"></i>
                            <span>{{ podValidationError }}</span>
                        </div>
                    </div>

                    <!-- Footer Aksi -->
                    <div
                        class="px-4 py-3 bg-white dark:bg-[#1A1D22] border-t border-gray-200 dark:border-[#2A3039] shrink-0 flex items-center gap-2.5"
                        style="padding-bottom: max(0.95rem, env(safe-area-inset-bottom));"
                    >
                        <button
                            type="button"
                            @click="bukaModalKendala"
                            class="px-3.5 py-3 bg-red-50 dark:bg-red-500/15 hover:bg-red-100 dark:hover:bg-red-500/25 text-red-600 dark:text-red-300 border border-red-200 dark:border-red-500/30 rounded-xl font-bold text-xs active:scale-95 transition-all flex items-center justify-center gap-1.5 shrink-0"
                            title="Lapor Kendala Pengantaran"
                        >
                            <i class="ri-error-warning-fill text-sm"></i>
                            <span>Kendala</span>
                        </button>

                        <button
                            v-if="semuaKoliTervalidasi"
                            type="button"
                            @click="selesaikanAntaran"
                            class="flex-1 bg-emerald-600 hover:bg-emerald-700 text-white py-3.5 rounded-xl font-bold shadow-sm active:scale-[0.98] transition-all text-sm flex items-center justify-center gap-2"
                        >
                            <i class="ri-checkbox-circle-fill text-base"></i>
                            <span>Selesaikan Pengantaran</span>
                        </button>

                        <button
                            v-else
                            type="button"
                            @click="openKoliValidator"
                            class="flex-1 bg-gray-900 dark:bg-primary hover:bg-black dark:hover:bg-primaryDark text-white py-3.5 rounded-xl font-bold text-xs flex items-center justify-center gap-1.5 active:scale-[0.98] transition-all"
                        >
                            <i class="ri-qr-scan-2-line text-sm"></i>
                            <span>Scan Koli Dulu ({{ selectedScannedCount }}/{{ selectedTotalKoli }})</span>
                        </button>
                    </div>
                </div>
            </Transition>
        </Teleport>

        <!-- Sub-Modal Fullscreen Validasi Koli (Scanner di Atas + Daftar Koli di Bawah seperti Halaman Muat) -->
        <Teleport to="body">
            <Transition
                enter-active-class="transition duration-250 ease-out"
                enter-from-class="translate-x-full opacity-90"
                enter-to-class="translate-x-0 opacity-100"
                leave-active-class="transition duration-200 ease-in"
                leave-from-class="translate-x-0 opacity-100"
                leave-to-class="translate-x-full opacity-90"
            >
                <div
                    v-if="isKoliValidatorOpen"
                    class="fixed inset-0 z-[220] flex flex-col bg-[#F5F6F8] dark:bg-[#121417] text-gray-800 dark:text-gray-100 w-full h-full overflow-hidden"
                >
                    <!-- Header (Disembunyikan saat scanner aktif agar kamera berada paling atas) -->
                    <header
                        v-if="!isScannerOpen"
                        class="px-4 pb-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] text-gray-900 dark:text-white flex items-center justify-between gap-3 shrink-0"
                        style="padding-top: calc(35px + 0.65rem);"
                    >
                        <div class="flex items-center gap-3 min-w-0">
                            <button
                                type="button"
                                @click="closeKoliValidator"
                                class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center active:scale-95 transition shrink-0"
                                aria-label="Kembali"
                            >
                                <i class="ri-arrow-left-line text-xl"></i>
                            </button>
                            <div class="min-w-0">
                                <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight truncate">Validasi Koli</h3>
                                <p class="text-[11px] font-mono font-semibold text-primary truncate">{{ selectedAntaran?.resi }}</p>
                            </div>
                        </div>

                        <span
                            class="px-2.5 py-1 rounded-full text-xs font-bold shrink-0"
                            :class="semuaKoliTervalidasi
                                ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                : 'bg-gray-100 dark:bg-[#242931] text-gray-700 dark:text-gray-200'"
                        >
                            {{ selectedScannedCount }}/{{ selectedTotalKoli }} koli
                        </span>
                    </header>

                    <!-- Area Scanner Atas (Sama seperti Halaman Muat Mode Scanner Aktif) -->
                    <div class="bg-white dark:bg-[#1A1D22] shrink-0">
                        <!-- 1. Live Camera Preview (Ketika Scanner Aktif) -->
                        <div
                            v-if="isScannerOpen"
                            class="w-full h-[230px] bg-black relative"
                        >
                            <BarcodeScanner
                                :cleanView="true"
                                :showClose="true"
                                initialMode="koli"
                                :allowModeSwitch="false"
                                @close="isScannerOpen = false"
                                @scan="onBarcodeScanned"
                            >
                                <template #below-frame>
                                    <form @submit.prevent="submitManualBarcode" class="flex items-center gap-1.5 w-full">
                                        <div class="relative flex-1">
                                            <i class="ri-barcode-line absolute left-2.5 top-1/2 -translate-y-1/2 text-white/70 text-xs"></i>
                                            <input
                                                type="text"
                                                v-model="manualBarcode"
                                                placeholder="Ketik kode / 3 digit akhir..."
                                                class="w-full pl-7 pr-2 py-1 bg-black/75 hover:bg-black/90 focus:bg-black backdrop-blur-md border border-white/30 rounded-xl text-xs font-mono font-bold text-white placeholder-white/50 focus:ring-1 focus:ring-primary focus:border-primary outline-none transition-all uppercase h-[32px] shadow-lg"
                                            />
                                        </div>
                                        <Transition name="fade">
                                            <button
                                                v-if="manualBarcode && manualBarcode.trim().length > 0"
                                                type="submit"
                                                class="px-3 bg-primary hover:bg-primaryDark text-white text-xs font-bold rounded-xl transition-all active:scale-95 shrink-0 h-[32px] flex items-center justify-center shadow-lg"
                                            >
                                                Cek
                                            </button>
                                        </Transition>
                                    </form>
                                </template>
                            </BarcodeScanner>
                        </div>

                        <!-- 2. Control & Status Bar -->
                        <div
                            :class="isScannerOpen
                                ? 'px-4 py-2 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] flex items-center justify-between'
                                : 'p-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039]'"
                        >
                            <!-- 2A. Saat Kamera Aktif -->
                            <template v-if="isScannerOpen">
                                <div class="flex items-center gap-2 text-xs">
                                    <span class="font-semibold text-gray-500 dark:text-gray-400">Tervalidasi:</span>
                                    <span class="bg-primary/10 text-primary text-xs font-black px-2.5 py-0.5 rounded-full font-mono">
                                        {{ selectedScannedCount }}/{{ selectedTotalKoli }} Koli
                                    </span>
                                </div>
                                <span class="text-[11px] text-emerald-700 dark:text-emerald-300 font-bold bg-emerald-50 dark:bg-emerald-500/15 border border-emerald-200 dark:border-emerald-500/30 px-2.5 py-0.5 rounded-full flex items-center gap-1.5">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                                    Scan Aktif
                                </span>
                            </template>

                            <!-- 2B. Saat Kamera Ditutup: Bar Ramping [Input Barcode] + [Cek / Buka Kamera] -->
                            <form v-else @submit.prevent="submitManualBarcode" class="flex items-center gap-2">
                                <div class="relative flex-1">
                                    <i class="ri-barcode-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                                    <input
                                        type="text"
                                        v-model="manualBarcode"
                                        placeholder="Ketik 3 digit akhir atau kode koli..."
                                        class="w-full pl-8 pr-3 py-2 bg-gray-50 dark:bg-[#121417] border border-gray-300 dark:border-[#2E343D] rounded-xl text-xs font-mono font-bold text-gray-900 dark:text-white placeholder:font-sans placeholder-gray-400 focus:ring-1 focus:ring-primary focus:border-primary outline-none transition-all uppercase"
                                    />
                                </div>
                                <button
                                    v-if="manualBarcode && manualBarcode.trim().length > 0"
                                    type="submit"
                                    class="px-3.5 py-2 bg-primary hover:bg-primaryDark text-white text-xs font-bold rounded-xl transition active:scale-95 shrink-0"
                                >
                                    Cek
                                </button>
                                <button
                                    v-else
                                    type="button"
                                    @click="isScannerOpen = true"
                                    class="px-3.5 py-2 rounded-xl bg-gray-900 dark:bg-primary hover:bg-black dark:hover:bg-primaryDark text-white text-xs font-bold flex items-center gap-1.5 transition active:scale-95 shrink-0"
                                >
                                    <i class="ri-qr-scan-2-line text-sm"></i>
                                    <span>Kamera</span>
                                </button>
                            </form>
                        </div>

                        <!-- Progress Bar Ramping 2.5px -->
                        <div class="w-full bg-gray-100 dark:bg-[#242931] h-[2.5px] overflow-hidden">
                            <div
                                class="h-full transition-all duration-300"
                                :class="semuaKoliTervalidasi ? 'bg-emerald-500' : 'bg-gradient-to-r from-primary to-emerald-500'"
                                :style="{ width: selectedKoliProgressPct + '%' }"
                            ></div>
                        </div>

                        <!-- Feedback Toast Scan -->
                        <Transition name="fade">
                            <div
                                v-if="koliMessage.text"
                                class="mx-4 mt-2.5 mb-2 p-2.5 rounded-xl text-xs font-semibold flex items-center justify-between gap-2 border"
                                :class="koliMessage.type === 'error'
                                    ? 'bg-red-50 dark:bg-red-500/15 text-red-700 dark:text-red-300 border-red-200 dark:border-red-500/30'
                                    : 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30'"
                            >
                                <div class="flex items-center gap-2 min-w-0">
                                    <i :class="koliMessage.type === 'error' ? 'ri-error-warning-fill' : 'ri-checkbox-circle-fill'" class="text-sm shrink-0"></i>
                                    <span class="truncate">{{ koliMessage.text }}</span>
                                </div>
                                <button type="button" @click="koliMessage = { type: '', text: '' }" class="opacity-60 hover:opacity-100 shrink-0">
                                    <i class="ri-close-line"></i>
                                </button>
                            </div>
                        </Transition>
                    </div>

                    <!-- Daftar Koli Scrollable di Bawah -->
                    <div class="p-4 pb-6 space-y-2.5 overflow-y-auto flex-1 bg-[#F5F6F8] dark:bg-[#121417]">
                        <div class="flex items-center justify-between px-0.5">
                            <p class="text-[11px] font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Daftar Koli</p>
                            <span class="text-[11px] text-gray-400 dark:text-gray-500">Ketuk baris untuk cek manual</span>
                        </div>

                        <div
                            v-if="selectedAntaran?.kolis && selectedAntaran.kolis.length > 0"
                            class="bg-white dark:bg-[#1A1D22] divide-y divide-gray-100 dark:divide-[#262B33] border border-gray-200 dark:border-[#2A3039] rounded-xl overflow-hidden"
                        >
                            <div
                                v-for="k in selectedAntaran.kolis"
                                :key="k.id"
                                @click="k.scanned = !k.scanned"
                                class="px-4 py-3 flex items-center justify-between gap-3 cursor-pointer transition select-none"
                                :class="k.scanned
                                    ? 'bg-emerald-50/70 dark:bg-emerald-500/10'
                                    : 'bg-white dark:bg-[#1A1D22] hover:bg-gray-50 dark:hover:bg-[#23272F]'"
                            >
                                <div class="flex items-center gap-3 min-w-0">
                                    <div
                                        class="w-7 h-7 rounded-lg flex items-center justify-center shrink-0 transition-colors"
                                        :class="k.scanned
                                            ? 'bg-emerald-600 text-white'
                                            : 'bg-gray-100 dark:bg-[#242931] text-gray-400 dark:text-gray-500'"
                                    >
                                        <i :class="k.scanned ? 'ri-check-line text-sm' : 'ri-box-3-line text-sm'"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-xs font-semibold text-gray-900 dark:text-white truncate">{{ k.deskripsi || 'Paket' }}</p>
                                        <p class="text-[11px] font-mono text-gray-400 dark:text-gray-500 mt-0.5 truncate">{{ k.barcode || 'Koli #' + k.id }}</p>
                                    </div>
                                </div>

                                <span
                                    v-if="k.scanned"
                                    class="px-2 py-0.5 rounded-full bg-emerald-100 dark:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300 text-[11px] font-semibold shrink-0"
                                >
                                    Ter-scan
                                </span>
                            </div>
                        </div>

                        <div v-else class="text-center py-8 bg-white dark:bg-[#1A1D22] rounded-xl border border-dashed border-gray-200 dark:border-[#2A3039] px-4">
                            <i class="ri-inbox-line text-2xl text-gray-400 block mb-1"></i>
                            <p class="text-xs font-semibold text-gray-600 dark:text-gray-300">Tidak ada daftar barcode individual</p>
                        </div>
                    </div>

                    <!-- Footer -->
                    <div
                        class="px-4 py-3 bg-white dark:bg-[#1A1D22] border-t border-gray-200 dark:border-[#2A3039] shrink-0"
                        style="padding-bottom: max(0.95rem, env(safe-area-inset-bottom));"
                    >
                        <button
                            type="button"
                            @click="closeKoliValidator"
                            class="w-full py-3.5 rounded-xl font-bold text-sm text-white flex items-center justify-center gap-2 transition active:scale-[0.98]"
                            :class="semuaKoliTervalidasi
                                ? 'bg-emerald-600 hover:bg-emerald-700 shadow-sm'
                                : 'bg-gray-900 dark:bg-primary hover:bg-black dark:hover:bg-primaryDark'"
                        >
                            <i :class="semuaKoliTervalidasi ? 'ri-checkbox-circle-fill' : 'ri-arrow-left-line'"></i>
                            <span>{{ semuaKoliTervalidasi ? 'Selesai Validasi Koli' : `Kembali (${selectedScannedCount}/${selectedTotalKoli} Koli)` }}</span>
                        </button>
                    </div>
                </div>
            </Transition>
        </Teleport>

        <!-- Modal Kendala (Lapor Masalah) -->
        <Teleport to="body">
            <Transition name="fade">
                <div v-if="isKendalaModalOpen" class="fixed inset-0 z-[250] bg-black/70 backdrop-blur-sm flex items-center justify-center p-4 pt-[35px] pb-[40px]">
                    <div class="bg-white dark:bg-[#1A1D22] border border-gray-200 dark:border-[#2A3039] w-full max-w-sm rounded-3xl shadow-2xl overflow-hidden flex flex-col transform transition-all">
                        <!-- Modal Header -->
                        <div class="bg-red-50 dark:bg-red-500/10 border-b border-red-100 dark:border-red-500/20 p-4 flex items-center justify-between">
                            <div class="flex items-center gap-2.5">
                                <div class="w-8 h-8 rounded-xl bg-red-100 dark:bg-red-500/20 text-red-600 dark:text-red-300 flex items-center justify-center shrink-0">
                                    <i class="ri-error-warning-fill text-lg"></i>
                                </div>
                                <h3 class="font-bold text-red-700 dark:text-red-300 text-sm">Lapor Kendala Koli</h3>
                            </div>
                            <button @click="isKendalaModalOpen = false" class="text-red-400 hover:text-red-600 dark:hover:text-red-200 transition-colors w-8 h-8 flex items-center justify-center rounded-lg hover:bg-red-100 dark:hover:bg-red-500/20">
                                <i class="ri-close-line text-xl"></i>
                            </button>
                        </div>

                        <!-- Modal Body -->
                        <div class="p-4 bg-[#F5F6F8] dark:bg-[#121417] space-y-2.5">
                            <p class="text-xs text-gray-600 dark:text-gray-300 leading-relaxed">Ada koli yang belum ter-scan. Harap masukkan alasan jika koli kurang/hilang atau ada kendala lain di lapangan.</p>

                            <div class="space-y-1.5">
                                <label class="block text-xs font-bold text-gray-800 dark:text-gray-200">Alasan Kendala <span class="text-red-500">*</span></label>
                                <textarea
                                    v-model="kendalaAlasan"
                                    rows="3"
                                    placeholder="Contoh: Barang tertinggal di gudang, atau rusak..."
                                    class="w-full border border-gray-300 dark:border-[#2E343D] rounded-xl p-3 bg-white dark:bg-[#1A1D22] focus:border-red-400 focus:ring-1 focus:ring-red-400 outline-none transition-all text-xs text-gray-900 dark:text-white placeholder-gray-400 resize-none"
                                ></textarea>
                            </div>
                        </div>

                        <!-- Modal Footer -->
                        <div class="p-3.5 border-t border-gray-200 dark:border-[#2A3039] bg-white dark:bg-[#1A1D22] flex gap-2">
                            <button @click="isKendalaModalOpen = false" class="flex-1 py-2.5 rounded-xl font-bold text-gray-700 dark:text-gray-200 bg-gray-100 dark:bg-[#242931] hover:bg-gray-200 dark:hover:bg-[#2E343D] active:scale-95 transition-all text-xs">Batal</button>
                            <button
                                @click="kirimKendala"
                                :disabled="!kendalaAlasan.trim()"
                                class="flex-1 py-2.5 rounded-xl font-bold text-white shadow-sm active:scale-95 transition-all text-xs flex items-center justify-center gap-1.5"
                                :class="kendalaAlasan.trim() ? 'bg-red-600 hover:bg-red-700 shadow-red-600/30' : 'bg-red-300 dark:bg-red-500/30 cursor-not-allowed shadow-none'"
                            >
                                <i class="ri-send-plane-fill"></i> Kirim Laporan
                            </button>
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>

    </div>

    <!-- Modal Profil & Akun Supir -->
    <DriverProfileModal
        v-if="!isDriverBlocked"
        :show="isProfileModalOpen"
        :manifest="activeManifest"
        driver-role="DRIVER_LINTAS"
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
        :stops="routeMapStops"
        :driver-location="driverCurrentLocation"
        :manifest-token="activeManifest?.token || ''"
        title="Peta Rute Pengantaran"
        @close="isRouteMapOpen = false"
        @select-action="handleRouteMapAction"
    />

    <!-- Floating Banner Tawaran Kunci Layar HP / Biometrik Supir Lintas -->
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

    <!-- Modal Scanner QR Surat Jalan (Handshake Manifest) -->
    <Teleport to="body">
        <div v-if="isManifestScannerOpen" class="fixed inset-0 z-[250] bg-black flex flex-col">
            <div class="p-4 bg-gray-900/95 text-white flex items-center justify-between z-10 border-b border-gray-800">
                <div class="flex items-center gap-2.5">
                    <div class="w-8 h-8 rounded-lg bg-primary/20 text-primary border border-primary/40 flex items-center justify-center font-bold">
                        <i class="ri-qr-scan-2-line"></i>
                    </div>
                    <div>
                        <h4 class="font-extrabold text-sm text-white">Scan Surat Jalan</h4>
                        <p class="text-[10px] text-gray-400">Arahkan kamera ke QR code pada surat jalan</p>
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

    <!-- Modal Input Kode Surat Jalan Manual -->
    <Teleport to="body">
        <div v-if="showManualManifestInput" class="fixed inset-0 z-[240] bg-black/60 backdrop-blur-sm flex items-center justify-center p-4" @click.self="showManualManifestInput = false">
            <div class="bg-white dark:bg-[#1B1E24] w-full max-w-sm rounded-3xl p-5 shadow-2xl border border-gray-100 dark:border-white/10">
                <div class="flex items-center justify-between mb-3">
                    <div class="flex items-center gap-2">
                        <div class="w-8 h-8 rounded-xl bg-primary/10 text-primary flex items-center justify-center font-bold">
                            <i class="ri-keyboard-line"></i>
                        </div>
                        <div>
                            <h4 class="font-extrabold text-sm text-gray-900 dark:text-white">Masukkan Kode Surat Jalan</h4>
                            <p class="text-[10px] text-gray-500 dark:text-gray-400">Contoh: SJ-001 atau 12</p>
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
                        placeholder="Ketik kode surat jalan..."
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
                        <span>{{ isClaimingManifest ? 'Memeriksa...' : 'Ambil Muatan' }}</span>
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

    <!-- Modal Zoom QR Serah Terima Gudang -->
    <Teleport to="body">
        <div
            v-if="isQrZoomOpen && warehouseDropQrUrl"
            class="fixed inset-0 z-[260] bg-black/85 backdrop-blur-sm flex items-center justify-center p-6"
            @click="isQrZoomOpen = false"
        >
            <div class="bg-white rounded-3xl p-6 max-w-xs w-full text-center space-y-3 shadow-2xl" @click.stop>
                <h4 class="font-black text-sm text-gray-900">QR Surat Jalan #{{ activeManifest.id }}</h4>
                <p class="text-xs text-gray-500">{{ destinationWarehouse?.name }}</p>
                <img :src="warehouseDropQrUrl" alt="QR Serah Terima Gudang" class="w-60 h-60 mx-auto object-contain rounded-2xl bg-white p-2 border border-gray-100" />
                <button
                    type="button"
                    @click="isQrZoomOpen = false"
                    class="w-full py-2.5 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs transition"
                >
                    Tutup
                </button>
            </div>
        </div>
    </Teleport>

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
.fade-enter-active, .fade-leave-active { transition: opacity 0.3s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }

.list-move {
    transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}
.animate-scan-line {
    animation: scanLine 2.4s ease-in-out infinite;
}
@keyframes scanLine {
    0%, 100% { top: 18%; opacity: 0.25; }
    50% { top: 78%; opacity: 0.9; }
}
</style>
