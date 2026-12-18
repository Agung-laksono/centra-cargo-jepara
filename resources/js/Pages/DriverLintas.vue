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
import { BarcodeScanner as NativeBarcodeScanner, BarcodeFormat } from '@capacitor-mlkit/barcode-scanning';
import { Capacitor } from '@capacitor/core';

const props = defineProps({
    manifest: Object,
    deliveries: Array,
});

const isProfileModalOpen = ref(false);

// Identifikasi status Standby (belum ada manifest aktif atau muatan kosong / belum handshake)
const isStandby = computed(() => {
    return props.manifest?.status === 'STANDBY' || props.manifest?.status === 'PREPARING' || !props.manifest?.id || (!props.deliveries || props.deliveries.length === 0);
});

// Gunakan props jika ada, atau kembalikan array kosong jika standby
const getInitialPengantaran = () => {
    if (props.deliveries && props.deliveries.length > 0) {
        return props.deliveries.map(d => ({
            id: d.id,
            titik: d.tujuan,
            resi: d.resi,
            penerima: d.penerima,
            telepon: d.telepon || null,
            alamat: d.tujuan, 
            alamatLengkap: d.alamat_lengkap || d.tujuan,
            koli: d.kolis ? d.kolis.length : 1, 
            kolis: d.kolis ? d.kolis.map(k => ({ ...k, scanned: false })) : [],
            deskripsi: d.deskripsi || (d.kolis ? d.kolis[0]?.deskripsi : ''),
            isCod: d.isCod !== undefined ? d.isCod : false, 
            tagihanCod: d.tagihanCod || 0,
            selesai: d.status === 'Selesai',
        }));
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
    claimManifestError.value = '';

    // Khusus Android / iOS Native Capacitor: Gunakan QR Scanner Native langsung tanpa buka web modal
    if (Capacitor.isNativePlatform()) {
        try {
            const perm = await NativeBarcodeScanner.checkPermissions();
            if (perm.camera !== 'granted') {
                const req = await NativeBarcodeScanner.requestPermissions();
                if (req.camera !== 'granted' && req.camera !== 'limited') {
                    alert('Izin kamera ditolak. Harap izinkan akses kamera di pengaturan HP.');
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
    message: '',
});

const handleClaimManifest = async (scannedCode, forceReassign = false) => {
    const code = (scannedCode || manualManifestCode.value || reassignModal.value.code).trim();
    if (!code) return;

    try {
        isClaimingManifest.value = true;
        claimManifestError.value = '';

        const res = await axios.post('/api/driver/claim-manifest', {
            token: code,
            force_reassign: forceReassign,
        });

        if (res.data.status === 'confirm_reassign') {
            reassignModal.value = {
                show: true,
                code: code,
                driverName: res.data.current_driver?.name || 'Supir Lain',
                vehicleName: res.data.current_driver?.vehicle_name || 'Armada Terdaftar',
                manifestId: res.data.manifest?.id || '',
                message: res.data.message || '',
            };
            isManifestScannerOpen.value = false;
            showManualManifestInput.value = false;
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

const confirmReassign = () => {
    handleClaimManifest(reassignModal.value.code, true);
};

const onManifestQrScanned = (scannedText) => {
    isManifestScannerOpen.value = false;
    handleClaimManifest(scannedText);
};

const moveUp = (index) => {
    if (index > 0) {
        const temp = pengantaranData.value[index];
        pengantaranData.value[index] = pengantaranData.value[index - 1];
        pengantaranData.value[index - 1] = temp;
    }
};

const moveDown = (index) => {
    if (index < pengantaranData.value.length - 1) {
        const temp = pengantaranData.value[index];
        pengantaranData.value[index] = pengantaranData.value[index + 1];
        pengantaranData.value[index + 1] = temp;
    }
};

const activeManifest = computed(() => props.manifest || {
    id: null,
    status: 'STANDBY',
    driver_name: page.props.auth?.user?.name || 'Supir Lintas',
});

const getWaLink = (item) => {
    if (!item?.telepon) return null;
    let cleanPhone = item.telepon.replace(/\D/g, '');
    if (cleanPhone.startsWith('0')) cleanPhone = '62' + cleanPhone.substring(1);
    const text = encodeURIComponent(`Halo Bpk/Ibu ${item.penerima}, saya supir ekspedisi yang sedang mengantar paket kargo Anda (Resi: ${item.resi}). Apakah saat ini ada di lokasi?`);
    return `https://wa.me/${cleanPhone}?text=${text}`;
};

const getMapsLink = (item) => {
    const query = encodeURIComponent((item?.alamatLengkap || item?.alamat || '') + ' Indonesia');
    return `https://www.google.com/maps/search/?api=1&query=${query}`;
};

// Mulai lacak lokasi supir otomatis jika ada token manifest
const { isTracking, hasSynced, lastSyncTime, trackingError } = useLocationTracking(activeManifest.value?.token);

const isSticky = ref(false);

const handleScroll = () => {
    isSticky.value = window.scrollY > 100;
};

// Hybrid Database & Sync Logic
const DB_STORE_KEY = 'driver_deliveries';
const DB_QUEUE_KEY = 'sync_queue';

const initializeOfflineDB = async () => {
    if (isStandby.value) {
        pengantaranData.value = [];
        return;
    }

    const queue = await localforage.getItem(DB_QUEUE_KEY) || [];
    const isLocalClean = queue.length === 0;

    if (navigator.onLine && isLocalClean && props.deliveries && props.deliveries.length > 0) {
        pengantaranData.value = getInitialPengantaran();
        await localforage.setItem(DB_STORE_KEY, pengantaranData.value);
    } else {
        const localData = await localforage.getItem(DB_STORE_KEY);
        if (localData && Array.isArray(localData) && localData.length > 0) {
            pengantaranData.value = localData;
        } else {
            pengantaranData.value = getInitialPengantaran();
            await localforage.setItem(DB_STORE_KEY, pengantaranData.value);
        }
    }
    
    syncToServer();
};

let saveDebounceTimer = null;
const saveToLocalDB = async () => {
    await localforage.setItem(DB_STORE_KEY, pengantaranData.value);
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
            alert('Sesi supir belum terhubung.');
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
            alert(e.message || 'Gagal mengaktifkan kunci layar.');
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
        StatusBar.setOverlaysWebView({ overlay: false }).catch(() => {});
        StatusBar.show().catch(() => {});
    } else if (typeof window !== 'undefined' && !window.Capacitor?.isNativePlatform?.()) {
        const urlParams = new URLSearchParams(window.location.search);
        const token = urlParams.get('token');
        if (token && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
            // Coba buka aplikasi
            window.location.href = `jeparacargo://${window.location.pathname.substring(1)}?token=${token}`;
        }
    }
    
    window.addEventListener('scroll', handleScroll);
    
    const el = sortableContainer.value?.$el || sortableContainer.value;
    
    if (el) {
        sortableInstance = new Sortable(el, {
            animation: 250,
            handle: '.drag-handle',
            disabled: !isReordering.value,
            forceFallback: true,
            fallbackClass: 'shadow-2xl ring-2 ring-primary bg-white opacity-90',
            ghostClass: 'opacity-30',
            onEnd: (evt) => {
                const item = pengantaranData.value.splice(evt.oldIndex, 1)[0];
                pengantaranData.value.splice(evt.newIndex, 0, item);
            }
        });
    }
});

watch(isReordering, (val) => {
    if (sortableInstance) {
        sortableInstance.option('disabled', !val);
    }
});

const toggleReordering = async () => {
    isReordering.value = !isReordering.value;
    
    // Jika supir baru saja selesai mengatur rute
    if (!isReordering.value) {
        await saveToLocalDB(); // Simpan urutan baru ke IndexedDB
        
        // Ambil daftar ID berurutan untuk dikirim ke server
        const newOrderIds = pengantaranData.value.map(item => item.id);
        await queueSyncJob('update_route_order', { order: newOrderIds });
    }
};

onUnmounted(() => {
    window.removeEventListener('scroll', handleScroll);
    window.removeEventListener('online', syncToServer);
    
    if (typeof window !== 'undefined' && window.Capacitor?.isNativePlatform?.()) {
        StatusBar.show().catch(() => {});
    }
});

// Modal State
const isModalOpen = ref(false);
const selectedAntaran = ref(null);
const uploadedImage = ref(null);
const namaPenerima = ref('');
const isScannerOpen = ref(false);

const bukaModal = (item) => {
    selectedAntaran.value = item;
    isModalOpen.value = true;
    uploadedImage.value = item.fotoBase64 || null; // Ambil foto dari IndexedDB jika sudah pernah foto
    namaPenerima.value = item.penerima || '';
};

const bukaScanner = () => {
    isScannerOpen.value = true;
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
            koli.scanned = true;
            manualBarcode.value = ''; // clear on success
            showKoliMessage('success', 'Koli berhasil divalidasi!');
        } else {
            showKoliMessage('error', 'Kode salah atau tidak ditemukan di resi ini.');
        }
    }
};

const onBarcodeScanned = (barcode) => {
    isScannerOpen.value = false;
    if (selectedAntaran.value && selectedAntaran.value.kolis) {
        const cleanCode = (barcode || '').trim().toUpperCase();
        
        // 1. Cek kecocokan koli spesifik (barcode lengkap atau suffix)
        const koli = selectedAntaran.value.kolis.find(k => {
            const b = (k.barcode || '').toUpperCase();
            return b === cleanCode || b.endsWith('-' + cleanCode);
        });
        if (koli) {
            koli.scanned = true;
            showKoliMessage('success', 'Barcode cocok! Koli divalidasi.');
            return;
        }

        // 2. Jika yang discan adalah nomor resi (Bukan Koli)
        if (cleanCode === selectedAntaran.value.resi.toUpperCase() || cleanCode.includes(selectedAntaran.value.resi.toUpperCase())) {
            showKoliMessage('error', '⚠️ Ini Nomor Resi! Wajib scan Barcode Garis Koli fisik.');
            return;
        }

        showKoliMessage('error', 'Barcode tidak cocok dengan resi atau koli ini!');
    }
};

const semuaKoliTervalidasi = computed(() => {
    if (!selectedAntaran.value) return false;
    if (!selectedAntaran.value.kolis || selectedAntaran.value.kolis.length === 0) return true;
    return selectedAntaran.value.kolis.every(k => k.scanned);
});

const totalTagihanCod = computed(() => {
    return pengantaranData.value
        .filter(d => d.isCod)
        .reduce((sum, d) => sum + Number(d.tagihanCod || 0), 0);
});

const tagihanTerkumpul = computed(() => {
    return pengantaranData.value
        .filter(d => d.isCod && d.selesai)
        .reduce((sum, d) => sum + Number(d.tagihanCod || 0), 0);
});

// Progres Pengantaran Hari Ini (Opsi 2)
const totalTitik = computed(() => pengantaranData.value.length);
const selesaiTitik = computed(() => pengantaranData.value.filter(i => i.selesai).length);
const sisaTitik = computed(() => totalTitik.value - selesaiTitik.value);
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
    if(selectedAntaran.value) {
        selectedAntaran.value.selesai = true;
        
        await saveToLocalDB();
        await queueSyncJob('selesaikan_antaran', { 
            id: selectedAntaran.value.id,
            fotoBase64: selectedAntaran.value.fotoBase64 || null
        });
    }
    alert("Berhasil! Data POD tersimpan aman (Otomatis tersinkron jika ada sinyal).");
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
const { getEcho } = useEcho();
const partnershipNotification = ref(null);
let driverPageEchoChannel = null;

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

const setupDriverPageEcho = () => {
    const echo = getEcho();
    const user = usePage().props.auth?.user;
    if (!echo || !user) return;

    driverPageEchoChannel = echo.channel(`user.${user.id}`);

    const handlePartnershipStatus = (e) => {
        if (navigator.vibrate) navigator.vibrate([200, 100, 200, 100, 300]);
        playDriverBeep(e.status === 'ACTIVE');

        partnershipNotification.value = {
            status: e.status,
            title: e.status === 'ACTIVE' ? 'Kemitraan Disetujui! 🎉' : 'Permohonan Kemitraan Ditolak',
            message: e.message || (e.status === 'ACTIVE' 
                ? `Selamat! Anda telah disetujui sebagai Mitra Aktif di ${e.expeditionName || 'Ekspedisi'}.`
                : `Permohonan kemitraan Anda di ${e.expeditionName || 'Ekspedisi'} telah ditolak.`),
        };

        setTimeout(() => {
            router.reload({ preserveScroll: true });
        }, 1500);
    };

    driverPageEchoChannel.listen('.partnership.status_updated', handlePartnershipStatus);
    driverPageEchoChannel.listen('partnership.status_updated', handlePartnershipStatus);

    // Channel Manifest Realtime untuk Tugas Antaran Supir Lintas
    if (props.manifest?.id) {
        echo.channel(`manifest.${props.manifest.id}`)
            .listen('.manifest.updated', () => {
                if (navigator.vibrate) navigator.vibrate([100, 50, 100]);
                router.reload({ 
                    preserveScroll: true,
                    onSuccess: () => initializeOfflineDB() 
                });
            });
    }

    // Global Manifest Handshake (Untuk supir saat scan/claim manifest surat jalan)
    echo.channel('manifests')
        .listen('.manifest.handshaked', (e) => {
            if (e.driverId === user.driver?.id || e.driverId === user.id) {
                if (navigator.vibrate) navigator.vibrate([150, 80, 150]);
                playDriverBeep(true);
                router.reload({ preserveScroll: true });
            }
        });
};

onMounted(() => {
    setupDriverPageEcho();
});

onUnmounted(() => {
    try {
        const echo = getEcho();
        const user = usePage().props.auth?.user;
        if (echo && user) {
            echo.leave(`user.${user.id}`);
            if (props.manifest?.id) {
                echo.leave(`manifest.${props.manifest.id}`);
            }
            echo.leave('manifests');
        }
    } catch (e) {}
});
</script>

<template>
    <Head title="Surat Jalan" />

    <!-- Latar Belakang Status Bar Android -->
    <div class="fixed top-0 left-0 right-0 h-[35px] transition-colors duration-300 z-[100]" :class="isSticky ? 'bg-primary' : 'bg-transparent'"></div>

    <div class="bg-[#f8f9fc] min-h-[100dvh] font-sans antialiased text-gray-800 pb-[95px] max-w-md mx-auto shadow-2xl relative selection:bg-primary/20">
        
        <!-- Header with Glassmorphism -->
        <header class="bg-gradient-to-br from-primary to-primaryDark text-white px-4 pb-5 rounded-b-[1.75rem] shadow-md relative z-10 overflow-hidden" style="padding-top: calc(35px + 1.25rem);">
            <!-- Decorative circle -->
            <div class="absolute -top-10 -right-10 w-32 h-32 bg-white/10 rounded-full blur-2xl pointer-events-none"></div>
            
            <!-- Top Row: Brand Identity & Compact Actions -->
            <div class="flex justify-between items-center gap-3 mb-4 relative z-10">
                <div class="flex items-center gap-2.5 min-w-0">
                    <div class="w-9 h-9 rounded-xl flex items-center justify-center backdrop-blur-sm transition-colors duration-1000 shadow-sm shrink-0"
                         :class="hasSynced && !trackingError ? 'bg-green-400/20 border border-green-300/40' : 'bg-white/20 border border-white/30'">
                        <i class="ri-truck-fill text-lg transition-all duration-1000" :class="hasSynced && !trackingError ? 'text-green-100 animate-pulse' : 'text-white'"></i>
                    </div>
                    <div class="min-w-0">
                        <span class="text-[9px] text-white/70 font-bold uppercase tracking-widest block truncate">{{ activeManifest.expedition_name || $page.props.company?.name || 'Aplikasi Cargo' }}</span>
                        <h1 class="font-extrabold text-sm tracking-wide text-white whitespace-nowrap">Surat Jalan Lintas</h1>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <!-- Tombol Scan Handshake Surat Jalan (muncul saat tugas aktif; saat standby sudah ada CTA utama di bawah) -->
                    <button
                        v-if="!isStandby && pengantaranData.length > 0"
                        type="button"
                        @click="openManifestScanner"
                        class="w-9 h-9 flex items-center justify-center bg-white/20 hover:bg-white/30 rounded-xl border border-white/30 text-white active:scale-95 transition-all shadow-sm shrink-0"
                        title="Ambil / Ganti Surat Jalan (Scan QR)"
                        aria-label="Ambil atau Ganti Surat Jalan"
                    >
                        <i class="ri-qr-scan-2-line text-base text-amber-300"></i>
                    </button>

                    <!-- Single Tombol Profil & Logout Supir -->
                    <button
                        type="button"
                        @click="isProfileModalOpen = true"
                        class="flex items-center gap-1.5 bg-white/20 hover:bg-white/30 px-3 py-1.5 rounded-xl border border-white/30 text-white text-xs font-bold active:scale-95 transition-all shadow-sm whitespace-nowrap"
                        title="Profil Supir & Kunci Layar HP"
                    >
                        <i class="ri-user-star-fill text-amber-300 shrink-0"></i>
                        <span class="truncate" :class="(!isStandby && pengantaranData.length > 0) ? 'max-w-[125px]' : 'max-w-[165px]'">{{ activeManifest.driver_name }}</span>
                        <i v-if="biometricRegisteredUser" class="ri-fingerprint-line text-emerald-300 text-xs shrink-0" title="Kunci Layar HP Aktif"></i>
                    </button>
                </div>
            </div>

            <!-- Bottom Row: Status Pill & Progres Pengantaran -->
            <div class="relative z-10 flex flex-col items-start">
                <div class="w-full flex items-center justify-between gap-2 mb-1">
                    <div class="flex items-center gap-1.5 text-[10px] text-white/80 font-bold uppercase tracking-wider min-w-0">
                        <i class="ri-map-pin-range-line text-amber-300 shrink-0"></i>
                        <span class="truncate">Tugas Pengantaran Hari Ini</span>
                        <span v-if="activeManifest.id" class="text-white/40 font-mono text-[9px] shrink-0">#{{ activeManifest.id }}</span>
                    </div>

                    <div class="inline-flex items-center gap-1.5 text-[10px] bg-white/20 px-2.5 py-0.5 rounded-full font-black tracking-wider uppercase border border-white/20 backdrop-blur-md whitespace-nowrap shrink-0">
                        <span class="w-1.5 h-1.5 rounded-full bg-amber-300 animate-pulse"></span>
                        <span>{{ isStandby ? 'Siap Muat' : 'Tugas Lintas' }}</span>
                    </div>
                </div>

                <h2 class="text-xl sm:text-2xl font-black tracking-tight drop-shadow-sm text-white leading-tight">
                    <template v-if="isStandby || totalTitik === 0">
                        Standby (Siap Muat)
                    </template>
                    <template v-else-if="sisaTitik === 0">
                        Semua Paket Terkirim! 🎉
                    </template>
                    <template v-else-if="selesaiTitik === 0">
                        {{ totalTitik }} Titik Antar Siap Kirim
                    </template>
                    <template v-else>
                        Sisa {{ sisaTitik }} dari {{ totalTitik }} Titik Antar
                    </template>
                </h2>

                <div v-if="!isStandby && totalTitik > 0" class="flex flex-wrap items-center gap-1.5 mt-2">
                    <div class="flex items-center gap-1.5 text-xs font-bold bg-white/15 px-2.5 py-1 rounded-lg backdrop-blur-sm border border-white/20 text-white shadow-inner">
                        <i class="ri-checkbox-circle-fill text-emerald-300 text-xs"></i>
                        <span>{{ selesaiTitik }}/{{ totalTitik }} Selesai ({{ progressPersen }}%)</span>
                    </div>

                    <div v-if="totalTagihanCod > 0" class="flex items-center gap-1.5 text-xs font-bold bg-emerald-500/25 text-emerald-100 px-2.5 py-1 rounded-lg border border-emerald-400/30 backdrop-blur-sm shadow-inner">
                        <i class="ri-money-dollar-circle-fill text-emerald-300 text-sm"></i>
                        <span>COD: {{ formatRupiah(tagihanTerkumpul) }} / {{ formatRupiah(totalTagihanCod) }}</span>
                    </div>
                </div>
            </div>
        </header>

        <!-- TAMPILAN 1: STATUS STANDBY / SIAP MUAT (Jika belum ada manifest aktif) -->
        <div v-if="isStandby || pengantaranData.length === 0" class="px-4 py-8">
            <div class="bg-white rounded-3xl p-6 shadow-sm border border-gray-100 max-w-sm mx-auto text-center">
                <!-- Icon Animasi Scan -->
                <div class="relative w-24 h-24 mx-auto mb-4 flex items-center justify-center">
                    <div class="absolute inset-0 rounded-full bg-primary/10 animate-ping opacity-30"></div>
                    <div class="w-20 h-20 rounded-2xl bg-gradient-to-br from-primary/15 to-primary/5 border-2 border-dashed border-primary/40 flex items-center justify-center text-primary shadow-inner">
                        <i class="ri-qr-scan-2-line text-4xl"></i>
                    </div>
                </div>

                <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[11px] font-extrabold uppercase mb-2">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    Armada Siap Bertugas
                </div>

                <h3 class="text-lg font-black text-gray-900 leading-snug">
                    Belum Ada Muatan Aktif
                </h3>
                
                <p class="text-xs text-gray-500 mt-1.5 leading-relaxed">
                    Surat Jalan (Manifest) belum ditugaskan. Ambil surat jalan dari staf gudang dengan memindai kode QR.
                </p>

                <!-- Box Konfirmasi Handshake jika Manifest Siap tapi belum diserahterimakan -->
                <div v-if="manifest?.id && manifest?.status === 'PREPARING'" class="mt-4 p-3.5 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-left">
                    <div class="flex items-start gap-2">
                        <i class="ri-information-fill text-lg text-amber-600 shrink-0 mt-0.5"></i>
                        <div>
                            <h4 class="font-extrabold text-xs text-amber-900">Surat Jalan #{{ manifest.id }} Menunggu Serah Terima</h4>
                            <p class="text-[11px] text-amber-700 mt-0.5 leading-snug">
                                Dokumen telah disiapkan di gudang. Lakukan serah terima muatan (handshake) untuk memuat daftar antaran.
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        @click="handleClaimManifest(manifest.token || String(manifest.id))"
                        :disabled="isClaimingManifest"
                        class="mt-3 w-full py-2.5 px-3 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-extrabold text-xs flex items-center justify-center gap-2 shadow-md shadow-amber-600/20 active:scale-[0.98] transition disabled:opacity-50"
                    >
                        <i v-if="isClaimingManifest" class="ri-loader-4-line animate-spin text-sm"></i>
                        <i v-else class="ri-shake-hands-line text-sm"></i>
                        <span>{{ isClaimingManifest ? 'Memproses Serah Terima...' : 'Konfirmasi Terima Muatan (Handshake)' }}</span>
                    </button>
                </div>

                <!-- Pesan Error / Sukses Handshake jika ada -->
                <div v-if="claimManifestError" class="mt-4 p-3 rounded-xl bg-red-50 text-red-700 border border-red-200 text-xs font-semibold flex items-center gap-2 text-left">
                    <i class="ri-error-warning-fill text-lg shrink-0 text-red-500"></i>
                    <span>{{ claimManifestError }}</span>
                </div>

                <div v-if="claimSuccessMessage" class="mt-4 p-3 rounded-xl bg-emerald-50 text-emerald-700 border border-emerald-200 text-xs font-semibold flex items-center gap-2 text-left">
                    <i class="ri-checkbox-circle-fill text-lg shrink-0 text-emerald-500"></i>
                    <span>{{ claimSuccessMessage }}</span>
                </div>

                <!-- Action CTA Buttons -->
                <div class="mt-6 space-y-2.5">
                    <button
                        type="button"
                        @click="openManifestScanner"
                        :disabled="isClaimingManifest"
                        class="w-full py-3.5 px-4 rounded-2xl bg-gradient-to-r from-primary to-primaryDark hover:opacity-95 text-white font-extrabold text-sm flex items-center justify-center gap-2.5 shadow-lg shadow-primary/25 active:scale-[0.98] transition-all disabled:opacity-50"
                    >
                        <i v-if="isClaimingManifest" class="ri-loader-4-line animate-spin text-lg"></i>
                        <i v-else class="ri-qr-scan-2-line text-lg"></i>
                        <span>{{ isClaimingManifest ? 'Memverifikasi...' : 'Scan QR Surat Jalan (Handshake)' }}</span>
                    </button>

                    <button
                        type="button"
                        @click="showManualManifestInput = true"
                        class="w-full py-2.5 px-4 rounded-xl bg-gray-50 hover:bg-gray-100 text-gray-700 font-bold text-xs flex items-center justify-center gap-2 border border-gray-200 active:scale-[0.98] transition-all"
                    >
                        <i class="ri-keyboard-line text-sm text-gray-400"></i>
                        <span>Ketik Kode / ID Surat Jalan</span>
                    </button>
                </div>

                <!-- Info Kemitraan Ekspedisi -->
                <div class="mt-6 pt-4 border-t border-gray-100 flex items-center justify-between text-left">
                    <div>
                        <p class="text-[10px] text-gray-400 font-bold uppercase tracking-wider">Kemitraan Ekspedisi</p>
                        <p class="text-xs font-extrabold text-gray-800">Bisa Ambil dari Semua Mitra</p>
                    </div>
                    <button 
                        type="button"
                        @click="isProfileModalOpen = true"
                        class="text-xs font-bold text-primary hover:underline flex items-center gap-0.5"
                    >
                        <span>Cek Profil</span>
                        <i class="ri-arrow-right-s-line"></i>
                    </button>
                </div>
            </div>
        </div>

        <!-- TAMPILAN 2: DAFTAR PENGANTARAN AKTIF -->
        <template v-else>
            <!-- Progress Summary -->
            <div class="relative z-40 transition-all duration-300" :class="[!isReordering ? 'sticky top-[35px]' : '', (isSticky && !isReordering) ? 'px-0 pt-0' : 'px-4 -mt-4']">
                <div class="bg-white/95 shadow-lg flex justify-between items-center border border-gray-100/50 backdrop-blur-xl transition-all duration-300" :class="(isSticky && !isReordering) ? 'rounded-none py-2 px-3 shadow-sm' : 'rounded-xl py-3 px-3'">
                    <div class="flex-1 border-r border-gray-100 transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Titik</p>
                        <p class="font-black text-gray-800 transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ pengantaranData.length }}</p>
                    </div>
                    <div class="flex-1 border-r border-gray-100 transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Koli</p>
                        <p class="font-black text-gray-800 transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ pengantaranData.reduce((acc, curr) => acc + curr.koli, 0) }}</p>
                    </div>
                    <div class="flex-1 transition-all duration-300" :class="isSticky ? 'flex justify-center items-center gap-1.5' : 'text-center'">
                        <p class="font-bold text-gray-400 uppercase tracking-widest transition-all duration-300 text-[9px] mb-0.5">Selesai</p>
                        <p class="font-black text-green-500 transition-all duration-300" :class="isSticky ? 'text-sm' : 'text-lg'">{{ pengantaranData.filter(i => i.selesai).length }} <span class="text-gray-300 transition-all duration-300 text-xs">/ {{ pengantaranData.length }}</span></p>
                    </div>
                </div>
            </div>

        <!-- Destination List -->
        <div class="px-3 pt-3 pb-4 mt-1 space-y-3">
            <div 
                class="flex items-center justify-between transition-all duration-300 z-30"
                :class="isReordering ? 'sticky top-[35px] bg-[#f8f9fc]/95 backdrop-blur-xl py-3 px-4 -mx-3 shadow-sm border-b border-gray-200/60 rounded-b-lg mb-3' : 'mb-2 px-1'"
            >
                <div class="flex items-center gap-2">
                    <h3 class="font-black text-gray-800 text-xs uppercase tracking-widest">Daftar Pengantaran</h3>
                </div>
                <!-- Tombol Atur Rute -->
                <button @click="toggleReordering" class="flex items-center gap-1 px-2.5 py-1 rounded text-[10px] font-bold transition-all" :class="isReordering ? 'bg-primary text-white shadow' : 'bg-gray-200 text-gray-600 hover:bg-gray-300'">
                    <i :class="isReordering ? 'ri-check-line' : 'ri-list-settings-line'"></i>
                    {{ isReordering ? 'Selesai' : 'Atur Rute' }}
                </button>
            </div>

            <!-- Kartu Titik Antar (Raw SortableJS & TransitionGroup) -->
            <transition-group name="list" tag="div" ref="sortableContainer" class="flex flex-col gap-2.5">
                <div 
                    v-for="(element, index) in pengantaranData"
                    :key="element.id"
                    class="bg-white rounded-xl shadow-sm hover:shadow-md border border-gray-100/80 overflow-hidden transition-all duration-300 hover:-translate-y-1.5 active:scale-[0.98] cursor-pointer relative group"
                    :class="[
                        element.selesai ? 'opacity-75 grayscale-[20%]' : '',
                        isReordering ? 'py-1.5' : ''
                    ]"
                >
                        <!-- Border Kiri -->
                        <div class="absolute left-0 top-0 w-1 h-full" :class="element.selesai ? 'bg-green-400' : 'bg-primary'"></div>
                        
                        <div v-show="!isReordering" class="border-b border-gray-50 p-2.5 flex justify-between items-center" :class="element.isCod ? 'bg-gradient-to-r from-primary/5 to-white' : ''">
                            <div class="flex items-center gap-1.5">
                                <span class="w-4 h-4 rounded flex items-center justify-center text-[8px] font-black shadow-sm" :class="element.selesai ? 'bg-green-100 text-green-600' : 'bg-primary/10 text-primary'">{{ index + 1 }}</span>
                                <span class="text-[10px] font-bold text-gray-500 tracking-wider">RESI: <span class="text-gray-800">{{ element.resi }}</span></span>
                            </div>
                            <div class="flex items-center gap-1">
                                <span v-if="element.isCod" class="text-[8px] font-black text-red-600 bg-red-100 px-1 py-0.5 rounded border border-red-200">COD</span>
                                <span v-if="element.selesai" class="text-[8px] font-black text-green-600 bg-green-100 px-1 py-0.5 rounded border border-green-200"><i class="ri-check-double-line"></i> SELESAI</span>
                            </div>
                        </div>
                        
                        <div class="p-2.5" :class="isReordering ? 'flex justify-between items-center' : 'pt-2'">
                            <!-- Compact Mode Header -->
                            <div v-if="isReordering" class="flex items-center gap-2.5">
                                <div class="w-5 h-5 rounded flex items-center justify-center text-[9px] font-black bg-gray-100 text-gray-500">
                                    {{ index + 1 }}
                                </div>
                                <div>
                                    <h4 class="font-extrabold text-gray-800 text-xs leading-tight">{{ element.penerima }}</h4>
                                    <p class="text-[10px] text-gray-500 mt-0.5 font-medium truncate max-w-[160px]">{{ element.alamat }}</p>
                                </div>
                            </div>
                            
                            <!-- Up/Down arrows and Drag Handle in compact mode -->
                            <div v-if="isReordering" class="flex items-center gap-0.5 shrink-0">
                                <div class="drag-handle touch-none p-1.5 text-gray-400 hover:text-primary cursor-grab active:cursor-grabbing bg-gray-50 rounded">
                                    <i class="ri-draggable text-lg"></i>
                                </div>
                                <button @click="moveUp(index)" :disabled="index === 0" class="w-7 h-7 flex items-center justify-center bg-gray-50 text-gray-400 rounded disabled:opacity-30 active:scale-95 transition-all">
                                    <i class="ri-arrow-up-s-line text-lg"></i>
                                </button>
                                <button @click="moveDown(index)" :disabled="index === pengantaranData.length - 1" class="w-7 h-7 flex items-center justify-center bg-gray-50 text-gray-400 rounded disabled:opacity-30 active:scale-95 transition-all">
                                    <i class="ri-arrow-down-s-line text-lg"></i>
                                </button>
                            </div>

                            <!-- Normal Mode Content -->
                            <div v-if="!isReordering">
                                <div class="flex items-start gap-2.5">
                                    <div class="w-7 h-7 rounded bg-gray-50 flex items-center justify-center text-primary border border-gray-100 shrink-0 mt-0.5">
                                        <i class="ri-user-location-fill text-sm"></i>
                                    </div>
                                    <div>
                                        <h4 class="font-bold text-gray-800 text-xs leading-tight">{{ element.penerima }}</h4>
                                        <p class="text-[10px] text-gray-500 mt-0.5 leading-snug font-medium line-clamp-2">
                                            {{ element.alamat }}
                                        </p>
                                    </div>
                                </div>

                                <div class="mt-2.5 p-1.5 bg-gray-50/80 rounded border border-gray-100 flex justify-between items-center">
                                    <div class="flex items-center gap-1.5 text-[10px] font-bold text-gray-700">
                                        <i class="ri-box-3-fill text-primary"></i> 
                                        <span>{{ element.koli }} Koli <span class="text-gray-400 font-medium ml-0.5 inline-block text-[9px] truncate max-w-[100px] align-bottom">{{ element.deskripsi }}</span></span>
                                    </div>
                                    
                                    <div v-if="element.isCod" class="text-right">
                                        <p class="font-black text-red-600 text-xs drop-shadow-sm">{{ formatRupiah(element.tagihanCod) }}</p>
                                    </div>
                                    <div v-else class="text-right flex items-center gap-0.5 text-green-600 bg-green-50 px-1.5 py-0.5 rounded border border-green-100">
                                        <i class="ri-check-line text-xs"></i>
                                        <span class="text-[8px] font-black tracking-wider uppercase">Lunas</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-show="!isReordering" class="p-2 bg-gray-50/50 border-t border-gray-50 flex items-center gap-1.5">
                            <!-- Quick WhatsApp Direct Button -->
                            <a 
                                v-if="getWaLink(element)"
                                :href="getWaLink(element)"
                                target="_blank"
                                @click.stop
                                class="w-8 h-8 rounded-lg bg-green-50 hover:bg-green-100 text-green-600 border border-green-200 flex items-center justify-center shrink-0 transition shadow-sm active:scale-95"
                                title="Chat WhatsApp Penerima"
                            >
                                <i class="ri-whatsapp-line text-sm"></i>
                            </a>
                            <!-- Quick Maps Navigation Button -->
                            <a 
                                :href="getMapsLink(element)"
                                target="_blank"
                                @click.stop
                                class="w-8 h-8 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-600 border border-blue-200 flex items-center justify-center shrink-0 transition shadow-sm active:scale-95"
                                title="Buka Petunjuk Arah Google Maps"
                            >
                                <i class="ri-direction-line text-sm"></i>
                            </a>
                            <!-- Action button -->
                            <button 
                                @click="bukaModal(element)"
                                :disabled="element.selesai"
                                class="flex-1 py-1.5 flex items-center justify-center gap-1.5 rounded-lg shadow-sm font-bold active:scale-95 transition-all text-xs"
                                :class="element.selesai ? 'bg-gray-100 text-gray-400 border border-gray-200 cursor-not-allowed shadow-none' : 'bg-primary text-white hover:bg-primaryDark hover:shadow-md'"
                            >
                                <i :class="element.selesai ? 'ri-checkbox-circle-fill text-green-500' : 'ri-camera-lens-fill'" class="text-sm"></i>
                                <span>{{ element.selesai ? 'Selesai Diantar' : 'Scan Bukti Antar' }}</span>
                            </button>
                        </div>
                    </div>
            </transition-group>
        </div>
        </template>

        <!-- Modal POD -->
        <Transition name="fade">
            <div v-if="isModalOpen" class="fixed inset-0 z-50 bg-[#f8f9fc] flex flex-col max-w-md mx-auto shadow-2xl pt-[35px] pb-[40px]">
                <!-- Header -->
                <div class="px-3 py-2.5 bg-white border-b border-gray-100 flex items-center gap-2.5 sticky top-0 z-20">
                    <button @click="isModalOpen = false" class="w-7 h-7 flex items-center justify-center bg-gray-50 rounded text-gray-600 hover:bg-gray-100 active:scale-95 transition-all">
                        <i class="ri-arrow-left-line text-lg"></i>
                    </button>
                    <div>
                        <h3 class="font-black text-gray-800 text-sm leading-none">Detail Pengantaran</h3>
                        <p class="text-[9px] font-bold text-primary tracking-widest uppercase mt-0.5">{{ selectedAntaran?.resi }}</p>
                    </div>
                </div>

                <div class="flex-1 overflow-y-auto pb-20">
                    <!-- Informasi Penerima & Aksi -->
                    <div class="bg-white px-3 py-2.5 mb-1.5 border-b border-gray-100">
                        <div class="flex items-start gap-2.5">
                            <div class="w-8 h-8 rounded bg-primary/10 flex items-center justify-center text-primary shrink-0">
                                <i class="ri-user-location-fill text-lg"></i>
                            </div>
                            <div class="min-w-0">
                                <h4 class="font-extrabold text-gray-800 text-xs leading-tight truncate">{{ selectedAntaran?.penerima }}</h4>
                                <p class="text-[10px] text-gray-500 mt-0.5 font-medium leading-snug line-clamp-2">{{ selectedAntaran?.alamatLengkap || selectedAntaran?.alamat }}</p>
                            </div>
                        </div>

                        <div class="mt-2.5 flex gap-2">
                            <a 
                                v-if="getWaLink(selectedAntaran)"
                                :href="getWaLink(selectedAntaran)"
                                target="_blank"
                                class="flex-1 flex items-center justify-center gap-1 bg-green-50 hover:bg-green-100 text-green-700 font-bold py-2 rounded-lg border border-green-200 active:scale-95 transition-all text-xs"
                            >
                                <i class="ri-whatsapp-line text-sm"></i> Hubungi WA
                            </a>
                            <a 
                                :href="getMapsLink(selectedAntaran)"
                                target="_blank"
                                class="flex-1 flex items-center justify-center gap-1 bg-blue-50 hover:bg-blue-100 text-blue-700 font-bold py-2 rounded-lg border border-blue-200 active:scale-95 transition-all text-xs"
                            >
                                <i class="ri-direction-line text-sm"></i> Petunjuk Arah
                            </a>
                        </div>
                    </div>
                    
                    <div class="p-3 space-y-3">
                        <!-- Kotak Validasi Koli (Hybrid Checklist + Barcode) -->
                        <div class="bg-white p-2.5 rounded-lg border border-gray-100 shadow-sm">
                            <div class="flex items-center justify-between mb-2">
                                <label class="block text-[10px] font-bold text-gray-700 uppercase tracking-wider">Validasi Koli ({{ selectedAntaran?.kolis?.filter(k => k.scanned).length || 0 }}/{{ selectedAntaran?.koli }})</label>
                                <div class="flex items-center gap-1.5">
                                    <input type="text" v-model="manualBarcode" @keyup.enter="submitManualBarcode" placeholder="3 digit..." class="w-16 text-[9px] font-bold border border-gray-200 rounded px-1.5 py-1 focus:ring-primary focus:border-primary bg-gray-50 outline-none uppercase transition-all">
                                    <button @click="bukaScanner" class="text-[9px] font-bold bg-primary text-white px-2 py-1 rounded active:scale-95 transition-all flex items-center gap-0.5 shrink-0">
                                        <i class="ri-barcode-box-line text-[10px]"></i> Scan
                                    </button>
                                </div>
                            </div>
                            
                            <!-- Scanner View (Inline) -->
                            <div v-if="isScannerOpen" class="mb-3 h-[40vh] rounded-lg overflow-hidden relative shadow-sm border border-gray-200">
                                <BarcodeScanner 
                                    :showClose="false"
                                    initialMode="koli"
                                    :allowModeSwitch="false"
                                    :clean-view="true"
                                    @scan="onBarcodeScanned" 
                                    @close="isScannerOpen = false" 
                                />
                                <button @click="isScannerOpen = false" class="absolute top-2 right-2 z-50 bg-black/50 text-white w-8 h-8 flex items-center justify-center rounded-full backdrop-blur">
                                    <i class="ri-close-line text-lg"></i>
                                </button>
                            </div>
                            
                            <!-- Inline Notification -->
                            <Transition name="fade">
                                <div v-if="koliMessage.text" class="mb-2 px-2 py-1.5 rounded flex items-center gap-1.5 text-[9px] font-bold transition-all" :class="koliMessage.type === 'error' ? 'bg-red-50 text-red-600 border border-red-100' : 'bg-green-50 text-green-600 border border-green-100'">
                                    <i :class="koliMessage.type === 'error' ? 'ri-error-warning-fill' : 'ri-checkbox-circle-fill'"></i>
                                    <span>{{ koliMessage.text }}</span>
                                </div>
                            </Transition>
                            
                            <div class="space-y-1.5">
                                <div v-for="k in selectedAntaran?.kolis" :key="k.id" @click="k.scanned = !k.scanned" class="flex items-center justify-between bg-gray-50/50 p-1.5 rounded border border-gray-100 transition-colors cursor-pointer hover:bg-gray-100 active:scale-[0.99]" :class="k.scanned ? 'border-primary/30 bg-primary/5' : ''" :title="k.scanned ? 'Klik untuk membatalkan verifikasi' : 'Klik untuk verifikasi manual koli ini'">
                                    <div class="flex items-center gap-2">
                                        <div class="w-6 h-6 rounded flex items-center justify-center shrink-0 transition-colors" :class="k.scanned ? 'bg-primary text-white' : 'bg-gray-200 text-gray-400'">
                                            <i :class="k.scanned ? 'ri-check-line text-xs' : 'ri-box-3-line text-xs'"></i>
                                        </div>
                                        <div class="min-w-0">
                                            <p class="text-[10px] font-bold text-gray-800 truncate">{{ k.deskripsi || 'Paket' }}</p>
                                            <p class="text-[8px] font-mono text-gray-500 mt-0.5 truncate">{{ k.barcode || 'Koli #' + k.id }}</p>
                                        </div>
                                    </div>
                                    <div v-if="k.scanned" class="text-primary text-[8px] font-bold px-1 py-0.5 rounded border border-primary/20 bg-white">TER-SCAN</div>
                                    <div v-else class="text-gray-400 text-[8px] font-semibold px-1 py-0.5 rounded border border-gray-200 bg-white">TAP CEK</div>
                                </div>
                            </div>
                        </div>

                        <!-- Camera Upload Area -->
                        <div class="bg-white p-2.5 rounded-lg border border-gray-100 shadow-sm">
                            <label class="block text-[10px] font-bold text-gray-700 uppercase tracking-wider mb-1.5">Foto Bukti Terima (POD) <span class="text-red-500">*</span></label>
                            <label class="relative w-full h-20 border border-dashed border-primary/30 rounded-lg flex flex-col items-center justify-center bg-primary/5 text-primary cursor-pointer hover:bg-primary/10 transition-colors overflow-hidden group">
                                <input type="file" accept="image/*" capture="environment" class="hidden" @change="handleImageUpload">
                                
                                <template v-if="!uploadedImage">
                                    <i class="ri-camera-fill text-xl mb-0.5"></i>
                                    <span class="text-[9px] font-bold">Jepret Kamera</span>
                                </template>
                                
                                <img v-else :src="uploadedImage" class="absolute inset-0 w-full h-full object-cover" />
                                
                                <div v-if="uploadedImage" class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center transition-opacity">
                                    <span class="text-white font-bold text-[9px] bg-black/50 px-2 py-0.5 rounded backdrop-blur-sm"><i class="ri-camera-switch-line mr-1"></i> Ganti</span>
                                </div>
                            </label>
                        </div>
                        
                        <!-- Input Nama Penerima -->
                        <div class="bg-white p-2.5 rounded-lg border border-gray-100 shadow-sm">
                            <label class="block text-[10px] font-bold text-gray-700 uppercase tracking-wider mb-1.5">Nama Penerima <span class="text-red-500">*</span></label>
                            <div class="relative flex items-center">
                                <i class="ri-user-smile-line text-gray-400 absolute left-2.5 text-sm"></i>
                                <input type="text" v-model="namaPenerima" placeholder="Contoh: Budi (Keluarga)" class="w-full border border-gray-200 rounded pl-7 pr-2 py-1.5 bg-gray-50 focus:bg-white focus:border-primary outline-none transition-all font-medium text-xs text-gray-800">
                            </div>
                        </div>

                        <!-- Info COD -->
                        <div v-if="selectedAntaran?.isCod" class="bg-red-50 p-2.5 rounded-lg border border-red-200 relative overflow-hidden flex items-center justify-between">
                            <div class="relative z-10 flex-1">
                                <p class="text-[8px] font-black text-red-600 tracking-widest uppercase mb-0.5">Tagihan COD</p>
                                <p class="font-black text-red-700 text-lg leading-none mb-1.5">{{ formatRupiah(selectedAntaran?.tagihanCod) }}</p>
                                
                                <label class="flex items-center gap-1.5 cursor-pointer">
                                    <input type="checkbox" class="w-3 h-3 text-primary border-gray-300 rounded focus:ring-primary accent-primary shrink-0">
                                    <span class="text-[9px] font-bold text-gray-700 leading-tight">
                                        Konfirmasi terima tunai
                                    </span>
                                </label>
                            </div>
                            <i class="ri-money-dollar-circle-fill text-red-200 text-4xl absolute -right-2 -bottom-2 opacity-50 z-0"></i>
                        </div>
                    </div>
                </div>

                <div class="p-2.5 bg-white border-t border-gray-100 fixed left-0 right-0 z-20 max-w-md mx-auto flex gap-2 shadow-[0_-2px_10px_rgba(0,0,0,0.02)]" style="bottom: 40px;">
                    <button v-if="!semuaKoliTervalidasi" @click="bukaModalKendala" class="w-10 flex-none bg-red-50 text-red-600 border border-red-100 rounded font-bold active:scale-95 transition-all flex items-center justify-center">
                        <i class="ri-error-warning-fill text-sm"></i>
                    </button>
                    <button v-if="semuaKoliTervalidasi" @click="selesaikanAntaran" class="flex-1 bg-primary text-white py-2 rounded font-bold shadow-sm active:scale-95 transition-all text-xs flex items-center justify-center gap-1">
                        <i class="ri-check-double-line text-sm"></i> Selesaikan
                    </button>
                    <div v-else class="flex-1 bg-gray-100 text-gray-400 py-2 rounded font-bold text-[10px] flex items-center justify-center gap-1 cursor-not-allowed">
                        <i class="ri-scan-2-line text-xs"></i> Scan Koli Dulu
                    </div>
                </div>
            </div>
        </Transition>

        <!-- Modal Kendala (Lapor Masalah) -->
        <Transition name="fade">
            <div v-if="isKendalaModalOpen" class="fixed inset-0 z-[60] bg-black/60 backdrop-blur-sm flex items-center justify-center p-4 pt-[35px] pb-[40px]">
                <div class="bg-white w-full max-w-sm rounded-2xl shadow-2xl overflow-hidden flex flex-col transform transition-all">
                    <!-- Modal Header -->
                    <div class="bg-red-50 border-b border-red-100 p-4 flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <div class="w-8 h-8 rounded-full bg-red-100 text-red-600 flex items-center justify-center shrink-0">
                                <i class="ri-error-warning-fill text-lg"></i>
                            </div>
                            <h3 class="font-black text-red-700 text-sm">Lapor Kendala Koli</h3>
                        </div>
                        <button @click="isKendalaModalOpen = false" class="text-red-400 hover:text-red-600 transition-colors w-6 h-6 flex items-center justify-center rounded-full hover:bg-red-100">
                            <i class="ri-close-line text-xl"></i>
                        </button>
                    </div>

                    <!-- Modal Body -->
                    <div class="p-4 bg-gray-50/50">
                        <p class="text-[10px] text-gray-600 font-medium mb-3 leading-relaxed">Ada koli yang belum terscan. Harap masukkan alasan jika koli kurang/hilang atau ada kendala lain di lapangan.</p>
                        
                        <div class="space-y-2">
                            <label class="block text-[10px] font-bold text-gray-700 uppercase tracking-wider">Alasan Kendala <span class="text-red-500">*</span></label>
                            <textarea 
                                v-model="kendalaAlasan" 
                                rows="3" 
                                placeholder="Contoh: Barang tertinggal di gudang, atau rusak..." 
                                class="w-full border border-gray-200 rounded-lg p-3 bg-white focus:bg-white focus:border-red-400 focus:ring-2 focus:ring-red-100 outline-none transition-all text-xs text-gray-800 resize-none shadow-inner"
                            ></textarea>
                        </div>
                    </div>

                    <!-- Modal Footer -->
                    <div class="p-3 border-t border-gray-100 bg-white flex gap-2">
                        <button @click="isKendalaModalOpen = false" class="flex-1 py-2 rounded-lg font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 active:scale-95 transition-all text-xs">Batal</button>
                        <button 
                            @click="kirimKendala" 
                            :disabled="!kendalaAlasan.trim()"
                            class="flex-1 py-2 rounded-lg font-bold text-white shadow-sm active:scale-95 transition-all text-xs flex items-center justify-center gap-1.5"
                            :class="kendalaAlasan.trim() ? 'bg-red-600 hover:bg-red-700 shadow-red-600/30' : 'bg-red-300 cursor-not-allowed shadow-none'"
                        >
                            <i class="ri-send-plane-fill"></i> Kirim Laporan
                        </button>
                    </div>
                </div>
            </div>
        </Transition>

    </div>

    <!-- Modal Profil & Akun Supir -->
    <DriverProfileModal
        :show="isProfileModalOpen"
        :manifest="activeManifest"
        driver-role="DRIVER_LINTAS"
        @close="isProfileModalOpen = false"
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
            class="fixed bottom-12 left-3 right-3 max-w-md mx-auto z-[95] bg-gradient-to-br from-slate-900 to-gray-900 text-white p-4 rounded-2xl shadow-2xl border border-primary/30 backdrop-blur-md"
        >
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-xl bg-primary/20 border border-primary/40 flex items-center justify-center shrink-0 text-primary shadow-inner">
                    <i class="ri-fingerprint-line text-2xl"></i>
                </div>
                <div class="flex-1 min-w-0">
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] font-extrabold uppercase px-2 py-0.5 rounded bg-primary/20 text-primary border border-primary/30">
                            Login Kilat
                        </span>
                        <button @click="dismissBiometricPrompt" class="text-gray-400 hover:text-white p-1">
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>
                    <h4 class="font-extrabold text-sm text-white mt-1">Aktifkan Sidik Jari / Kunci Layar HP?</h4>
                    <p class="text-xs text-gray-300 mt-0.5 leading-snug">
                        Surat jalan & rute antar berikutnya cukup dibuka tempel sidik jari atau PIN tanpa repot ketik kata sandi.
                    </p>
                    <div class="mt-3 flex items-center gap-2">
                        <button
                            @click="handleActivateBiometric"
                            :disabled="isBiometricRegistering"
                            class="flex-1 bg-primary hover:bg-primaryDark text-white text-xs font-bold py-2.5 px-3 rounded-xl flex items-center justify-center gap-1.5 transition active:scale-[0.98] shadow-md shadow-primary/25 disabled:opacity-50"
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
                        <h4 class="font-extrabold text-sm text-white">Scan Surat Jalan (Manifest)</h4>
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
            <div class="bg-white w-full max-w-sm rounded-3xl p-5 shadow-2xl border border-gray-100">
                <div class="flex items-center justify-between mb-3">
                    <div class="flex items-center gap-2">
                        <div class="w-8 h-8 rounded-xl bg-primary/10 text-primary flex items-center justify-center font-bold">
                            <i class="ri-keyboard-line"></i>
                        </div>
                        <div>
                            <h4 class="font-extrabold text-sm text-gray-900">Ketik Kode Manifest</h4>
                            <p class="text-[10px] text-gray-500">Contoh: MNF-001, #12, atau token</p>
                        </div>
                    </div>
                    <button @click="showManualManifestInput = false" class="text-gray-400 hover:text-gray-600 p-1">
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>

                <div class="mt-3">
                    <input
                        v-model="manualManifestCode"
                        type="text"
                        placeholder="Contoh: MNF-001 atau token..."
                        class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm font-mono focus:border-primary focus:ring-1 focus:ring-primary uppercase"
                        @keyup.enter="handleClaimManifest()"
                    />
                </div>

                <div v-if="claimManifestError" class="mt-2.5 p-2 rounded-lg bg-red-50 text-red-700 text-xs font-semibold flex items-center gap-1.5">
                    <i class="ri-error-warning-fill"></i>
                    <span>{{ claimManifestError }}</span>
                </div>

                <div class="mt-4 flex gap-2">
                    <button
                        type="button"
                        @click="showManualManifestInput = false"
                        class="flex-1 py-2.5 rounded-xl border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50"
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

    <!-- Modal Konfirmasi Ambil Alih Tugas (Reassignment) -->
    <Teleport to="body">
        <div v-if="reassignModal.show" class="fixed inset-0 z-[250] bg-black/60 backdrop-blur-sm flex items-center justify-center p-4 animate-fadeIn">
            <div class="bg-white w-full max-w-sm rounded-3xl p-5 shadow-2xl border border-gray-100">
                <div class="w-12 h-12 rounded-2xl bg-amber-100 text-amber-700 flex items-center justify-center text-2xl mx-auto mb-3 shadow-inner">
                    <i class="ri-alert-fill"></i>
                </div>
                <h4 class="font-black text-center text-base text-gray-900 leading-tight">
                    Konfirmasi Pengalihan Tugas
                </h4>
                <p class="text-xs text-gray-500 text-center mt-2 leading-relaxed">
                    Surat jalan ini sebelumnya telah dijadwalkan untuk:
                </p>
                <div class="mt-2.5 p-3 rounded-2xl bg-gray-50 border border-gray-200 text-center">
                    <p class="text-xs font-black text-gray-900">{{ reassignModal.driverName }}</p>
                    <p class="text-[11px] font-semibold text-gray-500 mt-0.5"><i class="ri-truck-line text-gray-400"></i> {{ reassignModal.vehicleName }}</p>
                </div>
                <p class="text-[11px] text-amber-800 bg-amber-50 p-2.5 rounded-xl border border-amber-200 mt-3 text-center leading-snug font-medium">
                    Apakah Anda supir pengganti resmi yang akan mengambil alih muatan ini?
                </p>
                <div class="mt-4 flex gap-2">
                    <button
                        type="button"
                        @click="reassignModal.show = false"
                        class="flex-1 py-2.5 rounded-xl border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 active:scale-95 transition cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        @click="confirmReassign"
                        :disabled="isClaimingManifest"
                        class="flex-1 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold shadow-md shadow-amber-600/20 active:scale-95 transition flex items-center justify-center gap-1.5 cursor-pointer disabled:opacity-50"
                    >
                        <i v-if="isClaimingManifest" class="ri-loader-4-line animate-spin"></i>
                        <span>{{ isClaimingManifest ? 'Memproses...' : 'Ya, Ambil Alih' }}</span>
                    </button>
                </div>
            </div>
        </div>
    </Teleport>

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
            <div class="bg-white rounded-3xl p-6 max-w-sm w-full text-center shadow-2xl border border-gray-100 ring-1 ring-black/5">
                <div 
                    class="w-16 h-16 rounded-2xl mx-auto flex items-center justify-center text-3xl mb-4 shadow-lg"
                    :class="partnershipNotification.status === 'ACTIVE' ? 'bg-emerald-500 text-white shadow-emerald-500/30' : 'bg-rose-500 text-white shadow-rose-500/30'"
                >
                    <i :class="partnershipNotification.status === 'ACTIVE' ? 'ri-checkbox-circle-fill' : 'ri-close-circle-fill'"></i>
                </div>
                <h3 class="text-lg font-black text-gray-900 mb-1.5">{{ partnershipNotification.title }}</h3>
                <p class="text-xs text-gray-600 leading-relaxed mb-6">{{ partnershipNotification.message }}</p>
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
</template>
<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.3s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }

.list-move {
    transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}
</style>
