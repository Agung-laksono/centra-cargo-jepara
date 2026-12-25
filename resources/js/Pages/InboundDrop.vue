<script setup>
import { ref, computed, onMounted, onUnmounted, nextTick } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import axios from 'axios';
import { useEcho } from '@/Composables/useEcho';
import { Capacitor } from '@capacitor/core';
import { BarcodeScanner as NativeBarcodeScanner, BarcodeFormat } from '@capacitor-mlkit/barcode-scanning';
import { Camera, CameraResultType, CameraSource } from '@capacitor/camera';

const props = defineProps({
    activeWarehouse: {
        type: Object,
        default: null,
    },
    dropWarehouses: {
        type: Array,
        default: () => [],
    },
    incomingManifests: {
        type: Array,
        default: () => [],
    },
    stockShipments: {
        type: Array,
        default: () => [],
    },
    completedManifestsToday: {
        type: Array,
        default: () => [],
    },
    completedSelfPickupsToday: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const userWarehouseId = computed(() => page.props.auth?.user?.warehouse_id || null);

const activeTab = ref('incoming'); // 'incoming' | 'stock' | 'history'
const selectedManifestId = ref(props.incomingManifests?.[0]?.id || null);
const manifestCodeInput = ref('');
const isManifestScannerOpen = ref(false);
const isKoliScannerOpen = ref(false);
const barcodeInput = ref('');
const koliInputRef = ref(null);
const isReceivingManifest = ref(false);
const isScanningKoli = ref(false);
const scanFeedback = ref(null);
const stockSearch = ref('');

let feedbackTimer = null;

// Self-pickup modal state
const handoverShipment = ref(null);
const receiverName = ref('');
const podFile = ref(null);
const podBase64 = ref('');
const podPreviewUrl = ref('');
const paymentMethod = ref('CASH_OFFICE');
const paymentProofFile = ref(null);
const paymentProofBase64 = ref('');
const paymentProofPreviewUrl = ref('');
const paymentNotes = ref('');
const handoverError = ref('');
const isSubmittingHandover = ref(false);

const { getEcho } = useEcho();

const selectedManifest = computed(() => {
    if (!props.incomingManifests?.length) return null;
    return props.incomingManifests.find(m => m.id === selectedManifestId.value) || props.incomingManifests[0] || null;
});

const filteredStockShipments = computed(() => {
    const q = stockSearch.value.trim().toLowerCase();
    if (!q) return props.stockShipments || [];
    return (props.stockShipments || []).filter(s =>
        (s.tracking_number && s.tracking_number.toLowerCase().includes(q)) ||
        (s.recipient_name && s.recipient_name.toLowerCase().includes(q)) ||
        (s.recipient_phone && s.recipient_phone.toLowerCase().includes(q)) ||
        (s.sender && s.sender.toLowerCase().includes(q))
    );
});

const totalHistoryCount = computed(() => {
    return (props.completedManifestsToday?.length || 0) + (props.completedSelfPickupsToday?.length || 0);
});

const formatCurrency = (val) => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        minimumFractionDigits: 0,
    }).format(Number(val || 0));
};

const showFeedback = (type, text) => {
    scanFeedback.value = { type, text };
    clearTimeout(feedbackTimer);
    feedbackTimer = setTimeout(() => {
        scanFeedback.value = null;
    }, 4000);
};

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
        } else {
            osc.type = 'sawtooth';
            osc.frequency.setValueAtTime(220, audioCtx.currentTime);
            gain.gain.setValueAtTime(0.25, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.25);
            osc.start();
            osc.stop(audioCtx.currentTime + 0.25);
        }
    } catch (e) {}
};

const reloadData = () => {
    router.reload({
        only: [
            'activeWarehouse',
            'incomingManifests',
            'stockShipments',
            'completedManifestsToday',
            'completedSelfPickupsToday',
        ],
        preserveScroll: true,
        preserveState: true,
    });
};

const switchDropWarehouse = (warehouseId) => {
    router.get(route('inbound.drop'), { warehouse_id: warehouseId }, {
        preserveState: false,
        preserveScroll: false,
    });
};

const lookupIncomingManifest = async (rawCode) => {
    const clean = (rawCode ?? manifestCodeInput.value).trim();
    if (!clean || isReceivingManifest.value) return;

    try {
        isReceivingManifest.value = true;
        const res = await axios.post('/inbound/receive-manifest', {
            token: clean,
            receive_all: false,
        });

        if (res.data?.status === 'success' && res.data.manifest) {
            const foundId = res.data.manifest.id;
            selectedManifestId.value = foundId;
            manifestCodeInput.value = '';
            isManifestScannerOpen.value = false;
            activeTab.value = 'incoming';
            playBeep('success');
            showFeedback('ok', `Surat Jalan #${foundId} ditemukan (${res.data.manifest.total_koli} koli).`);
            reloadData();
        }
    } catch (err) {
        playBeep('error');
        showFeedback('error', err.response?.data?.message || 'QR / Kode Surat Jalan tidak ditemukan.');
    } finally {
        isReceivingManifest.value = false;
    }
};

const openManifestQrScanner = async () => {
    if (Capacitor.isNativePlatform()) {
        try {
            const perm = await NativeBarcodeScanner.checkPermissions();
            if (perm.camera !== 'granted') {
                const req = await NativeBarcodeScanner.requestPermissions();
                if (req.camera !== 'granted' && req.camera !== 'limited') {
                    showFeedback('error', 'Izin kamera ditolak.');
                    return;
                }
            }
            const { barcodes } = await NativeBarcodeScanner.scan({
                formats: [BarcodeFormat.QrCode],
            });
            if (barcodes?.length > 0) {
                const val = barcodes[0].displayValue || barcodes[0].rawValue;
                if (val) {
                    await lookupIncomingManifest(val);
                }
            }
            return;
        } catch (err) {
            if ((err?.message || '').toLowerCase().includes('cancel')) return;
        }
    }
    isManifestScannerOpen.value = true;
};

const receiveAllFromSelectedManifest = async () => {
    if (!selectedManifest.value || isReceivingManifest.value) return;

    try {
        isReceivingManifest.value = true;
        const res = await axios.post('/inbound/receive-manifest', {
            token: selectedManifest.value.token || String(selectedManifest.value.id),
            receive_all: true,
        });

        if (res.data?.status === 'success') {
            playBeep('success');
            if (navigator.vibrate) navigator.vibrate([80, 40, 80]);
            showFeedback('ok', res.data.message || 'Seluruh muatan surat jalan berhasil diterima.');
            selectedManifestId.value = null;
            isKoliScannerOpen.value = false;
            reloadData();
        }
    } catch (err) {
        playBeep('error');
        showFeedback('error', err.response?.data?.message || 'Gagal menerima surat jalan.');
    } finally {
        isReceivingManifest.value = false;
    }
};

const processDropKoliScan = async (rawCode) => {
    const val = (rawCode ?? barcodeInput.value).trim().toUpperCase();
    barcodeInput.value = '';
    if (!val || !selectedManifest.value || isScanningKoli.value) return;

    const kolis = selectedManifest.value.kolis || [];
    let matched = kolis.find(k => (k.barcode_id || '').toUpperCase() === val);

    if (!matched && val.length === 3) {
        const suffixMatches = kolis.filter(k => {
            const code = (k.barcode_id || '').toUpperCase();
            return code.endsWith('-' + val) || code.endsWith(val);
        });
        if (suffixMatches.length === 1) {
            matched = suffixMatches[0];
        } else if (suffixMatches.length > 1) {
            playBeep('error');
            showFeedback('error', `Suffix "${val}" cocok dengan lebih dari 1 koli. Scan/ketik barcode penuh.`);
            return;
        }
    }

    if (!matched) {
        playBeep('error');
        showFeedback('error', `Barcode "${val}" tidak terdaftar pada Surat Jalan #${selectedManifest.value.id}.`);
        return;
    }

    if (matched.physical_status === 'DI_GUDANG') {
        playBeep('error');
        showFeedback('warn', `Koli "${matched.barcode_id}" sudah berstatus Di Gudang.`);
        return;
    }

    try {
        isScanningKoli.value = true;
        const res = await axios.post('/inbound/scan', {
            koli_ids: [matched.id],
            manifest_id: selectedManifest.value.id,
            warehouse_id: props.activeWarehouse?.id || null,
        });

        matched.physical_status = 'DI_GUDANG';
        playBeep('success');
        if (navigator.vibrate) navigator.vibrate(70);

        const completed = (res.data?.completed_manifests || []).includes(selectedManifest.value.id);
        if (completed) {
            showFeedback('ok', `Koli terakhir ${matched.barcode_id} diterima! Surat Jalan #${selectedManifest.value.id} selesai.`);
            isKoliScannerOpen.value = false;
        } else {
            showFeedback('ok', `Koli ${matched.barcode_id} (${matched.tracking_number}) berhasil diterima.`);
        }
        reloadData();
    } catch (err) {
        playBeep('error');
        showFeedback('error', err.response?.data?.message || 'Gagal menyimpan scan koli.');
    } finally {
        isScanningKoli.value = false;
        nextTick(() => {
            if (koliInputRef.value) koliInputRef.value.focus();
        });
    }
};

// Self-Pickup Handover Helpers
const openHandoverModal = (shipment) => {
    handoverShipment.value = shipment;
    receiverName.value = shipment.recipient_name || '';
    podFile.value = null;
    podBase64.value = '';
    podPreviewUrl.value = '';
    paymentMethod.value = 'CASH_OFFICE';
    paymentProofFile.value = null;
    paymentProofBase64.value = '';
    paymentProofPreviewUrl.value = '';
    paymentNotes.value = '';
    handoverError.value = '';
};

const closeHandoverModal = () => {
    handoverShipment.value = null;
};

const captureNativePhoto = async (target = 'pod') => {
    if (Capacitor.isNativePlatform()) {
        try {
            const photo = await Camera.getPhoto({
                quality: 75,
                allowEditing: false,
                resultType: CameraResultType.DataUrl,
                source: CameraSource.Prompt,
            });
            if (photo?.dataUrl) {
                if (target === 'pod') {
                    podBase64.value = photo.dataUrl;
                    podPreviewUrl.value = photo.dataUrl;
                    podFile.value = null;
                } else {
                    paymentProofBase64.value = photo.dataUrl;
                    paymentProofPreviewUrl.value = photo.dataUrl;
                    paymentProofFile.value = null;
                }
            }
        } catch (e) {}
    }
};

const onFileSelected = (event, target = 'pod') => {
    const file = event.target.files?.[0];
    if (!file) return;
    const objectUrl = URL.createObjectURL(file);
    if (target === 'pod') {
        podFile.value = file;
        podBase64.value = '';
        podPreviewUrl.value = objectUrl;
    } else {
        paymentProofFile.value = file;
        paymentProofBase64.value = '';
        paymentProofPreviewUrl.value = objectUrl;
    }
};

const submitHandover = async () => {
    if (!handoverShipment.value || isSubmittingHandover.value) return;
    handoverError.value = '';

    if (!receiverName.value.trim()) {
        handoverError.value = 'Nama pengambil / penerima wajib diisi.';
        return;
    }
    if (!podFile.value && !podBase64.value) {
        handoverError.value = 'Foto bukti serah terima (POD) wajib diambil.';
        return;
    }

    const formData = new FormData();
    formData.append('shipment_id', String(handoverShipment.value.id));
    formData.append('received_by_name', receiverName.value.trim());

    if (podFile.value) {
        formData.append('pod_photo', podFile.value);
    } else if (podBase64.value) {
        formData.append('pod_photo_base64', podBase64.value);
    }

    const needsPayment = handoverShipment.value.needs_cod_payment || handoverShipment.value.needs_freight_payment;
    if (needsPayment) {
        formData.append('payment_method', paymentMethod.value);
        if (paymentProofFile.value) {
            formData.append('payment_proof', paymentProofFile.value);
        } else if (paymentProofBase64.value) {
            formData.append('payment_proof_base64', paymentProofBase64.value);
        }
        if (paymentNotes.value.trim()) {
            formData.append('payment_notes', paymentNotes.value.trim());
        }
    }

    try {
        isSubmittingHandover.value = true;
        const res = await axios.post(route('inbound.drop.self_pickup'), formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        if (res.data?.status === 'success') {
            playBeep('success');
            showFeedback('ok', res.data.message || 'Paket berhasil diserahkan ke penerima.');
            closeHandoverModal();
            reloadData();
        }
    } catch (err) {
        playBeep('error');
        const errors = err.response?.data?.errors;
        if (errors) {
            handoverError.value = Object.values(errors).flat().join(' ');
        } else {
            handoverError.value = err.response?.data?.message || 'Gagal menyelesaikan serah terima.';
        }
    } finally {
        isSubmittingHandover.value = false;
    }
};

onMounted(() => {
    const echo = getEcho();
    if (echo) {
        echo.channel('warehouse').listen('.koli.inbound.scanned', () => reloadData());
        echo.channel('shipments')
            .listen('.shipment.status_updated', () => reloadData())
            .listen('.shipment.delivered', () => reloadData());
        echo.channel('manifests')
            .listen('.manifest.handshaked', () => reloadData())
            .listen('.manifest.updated', () => reloadData());
    }
});

onUnmounted(() => {
    clearTimeout(feedbackTimer);
    try {
        const echo = getEcho();
        if (echo) {
            echo.leave('warehouse');
            echo.leave('shipments');
            echo.leave('manifests');
        }
    } catch (e) {}
});
</script>

<template>
    <AdminLayout title="Gudang Drop" :noPaddingTop="true" :hideHeader="isKoliScannerOpen">
        <Head title="Portal Gudang Drop" />

        <div class="max-w-5xl mx-auto space-y-3 pb-6">
            <!-- Header Identitas Gudang Drop -->
            <div class="bg-slate-900 text-white rounded-2xl p-4 shadow-md flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="w-11 h-11 rounded-2xl bg-amber-500/20 border border-amber-400/40 text-amber-300 flex items-center justify-center shrink-0">
                        <i class="ri-store-2-fill text-xl"></i>
                    </div>
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <span class="text-[10px] font-black uppercase tracking-wider px-2 py-0.5 rounded bg-amber-500/20 text-amber-300">
                                Portal Gudang Drop
                            </span>
                        </div>
                        <h2 class="text-base sm:text-lg font-black truncate mt-0.5">
                            {{ activeWarehouse ? `${activeWarehouse.name} (${activeWarehouse.city})` : 'Belum Ada Gudang Drop' }}
                        </h2>
                    </div>
                </div>

                <!-- Switcher khusus Admin (tidak terikat 1 warehouse_id) -->
                <div v-if="!userWarehouseId && dropWarehouses.length > 0" class="shrink-0">
                    <select
                        :value="activeWarehouse?.id"
                        @change="switchDropWarehouse($event.target.value)"
                        class="w-full sm:w-auto px-3 py-2 rounded-xl bg-white/10 border border-white/20 text-white text-xs font-bold focus:ring-primary focus:border-primary outline-none"
                    >
                        <option v-for="w in dropWarehouses" :key="w.id" :value="w.id" class="text-gray-900">
                            {{ w.name }} ({{ w.city }})
                        </option>
                    </select>
                </div>
            </div>

            <!-- Feedback Banner -->
            <div
                v-if="scanFeedback"
                class="px-4 py-2.5 rounded-xl text-xs font-bold flex items-center justify-between gap-2 border shadow-sm"
                :class="[
                    scanFeedback.type === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' :
                    scanFeedback.type === 'warn' ? 'bg-amber-50 border-amber-200 text-amber-800' :
                    'bg-red-50 border-red-200 text-red-800'
                ]"
            >
                <span class="flex items-center gap-2">
                    <i :class="[
                        scanFeedback.type === 'ok' ? 'ri-checkbox-circle-fill text-emerald-600' :
                        scanFeedback.type === 'warn' ? 'ri-information-fill text-amber-600' :
                        'ri-error-warning-fill text-red-600'
                    ]" class="text-base"></i>
                    <span>{{ scanFeedback.text }}</span>
                </span>
                <button @click="scanFeedback = null" class="opacity-60 hover:opacity-100">
                    <i class="ri-close-line text-base"></i>
                </button>
            </div>

            <!-- Empty state jika ekspedisi belum memiliki Gudang Drop -->
            <div v-if="!activeWarehouse" class="bg-white rounded-2xl border border-gray-200 p-8 text-center">
                <i class="ri-store-3-line text-4xl text-gray-300"></i>
                <h3 class="font-bold text-gray-800 mt-2">Belum Ada Gudang Drop Terdaftar</h3>
                <p class="text-xs text-gray-500 mt-1">Tambahkan gudang bertipe Drop di menu Pengaturan → Gudang Cabang.</p>
            </div>

            <template v-else>
                <!-- Navigasi Tab Portal Gudang Drop -->
                <div class="grid grid-cols-3 gap-2 bg-white p-1.5 rounded-2xl border border-gray-200 shadow-sm">
                    <button
                        type="button"
                        @click="activeTab = 'incoming'"
                        class="py-2.5 px-2 rounded-xl text-xs font-extrabold flex items-center justify-center gap-1.5 transition"
                        :class="activeTab === 'incoming' ? 'bg-primary text-white shadow' : 'text-gray-600 hover:bg-gray-50'"
                    >
                        <i class="ri-truck-line"></i>
                        <span class="truncate">Truk Masuk</span>
                        <span class="px-1.5 py-0.5 rounded-full text-[10px]" :class="activeTab === 'incoming' ? 'bg-white/20 text-white' : 'bg-amber-100 text-amber-800'">
                            {{ incomingManifests.length }}
                        </span>
                    </button>

                    <button
                        type="button"
                        @click="activeTab = 'stock'"
                        class="py-2.5 px-2 rounded-xl text-xs font-extrabold flex items-center justify-center gap-1.5 transition"
                        :class="activeTab === 'stock' ? 'bg-primary text-white shadow' : 'text-gray-600 hover:bg-gray-50'"
                    >
                        <i class="ri-archive-drawer-line"></i>
                        <span class="truncate">Stok &amp; Ambil</span>
                        <span class="px-1.5 py-0.5 rounded-full text-[10px]" :class="activeTab === 'stock' ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-700'">
                            {{ stockShipments.length }}
                        </span>
                    </button>

                    <button
                        type="button"
                        @click="activeTab = 'history'"
                        class="py-2.5 px-2 rounded-xl text-xs font-extrabold flex items-center justify-center gap-1.5 transition"
                        :class="activeTab === 'history' ? 'bg-primary text-white shadow' : 'text-gray-600 hover:bg-gray-50'"
                    >
                        <i class="ri-history-line"></i>
                        <span class="truncate">Hari Ini</span>
                        <span class="px-1.5 py-0.5 rounded-full text-[10px]" :class="activeTab === 'history' ? 'bg-white/20 text-white' : 'bg-emerald-100 text-emerald-700'">
                            {{ totalHistoryCount }}
                        </span>
                    </button>
                </div>

                <!-- ==========================================
                     TAB 1: TRUK MASUK (TERIMA DARI UTAMA / DROP LAIN)
                     ========================================== -->
                <div v-if="activeTab === 'incoming'" class="space-y-3">
                    <!-- Bar Scan QR Surat Jalan & Input Kode -->
                    <div class="bg-white rounded-2xl border border-gray-200 p-3.5 shadow-sm">
                        <form @submit.prevent="lookupIncomingManifest()" class="flex items-center gap-2">
                            <div class="relative flex-1">
                                <i class="ri-file-list-3-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                                <input
                                    v-model="manifestCodeInput"
                                    type="text"
                                    placeholder="Ketik #ID atau token Surat Jalan..."
                                    class="w-full pl-9 pr-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono font-bold focus:bg-white focus:ring-1 focus:ring-primary focus:border-primary outline-none"
                                />
                            </div>
                            <button
                                v-if="manifestCodeInput.trim().length > 0"
                                type="submit"
                                :disabled="isReceivingManifest"
                                class="px-3.5 py-2 rounded-xl bg-gray-900 hover:bg-black text-white text-xs font-bold shrink-0"
                            >
                                Cari
                            </button>
                            <button
                                type="button"
                                @click="openManifestQrScanner"
                                class="px-3.5 py-2 rounded-xl bg-primary hover:bg-primaryDark text-white text-xs font-bold flex items-center gap-1.5 shrink-0 shadow-sm"
                            >
                                <i class="ri-qr-scan-2-line text-sm"></i>
                                <span>Scan QR Truk</span>
                            </button>
                        </form>
                    </div>

                    <!-- Daftar Truk Menuju Gudang Drop Ini -->
                    <div v-if="incomingManifests.length === 0" class="bg-white rounded-2xl border border-gray-200 p-8 text-center">
                        <div class="w-14 h-14 bg-emerald-50 text-emerald-600 rounded-full flex items-center justify-center mx-auto mb-3">
                            <i class="ri-truck-line text-2xl"></i>
                        </div>
                        <h4 class="font-bold text-gray-800 text-sm">Tidak Ada Armada Menuju Gudang Ini</h4>
                        <p class="text-xs text-gray-500 mt-1">Armada dari Gudang Utama atau Drop lain akan otomatis muncul di sini saat Surat Jalan dibuat.</p>
                    </div>

                    <template v-else>
                        <div class="flex gap-2 overflow-x-auto pb-1 scrollbar-none">
                            <button
                                v-for="m in incomingManifests"
                                :key="m.id"
                                type="button"
                                @click="selectedManifestId = m.id"
                                class="shrink-0 text-left px-3.5 py-2.5 rounded-2xl border transition"
                                :class="selectedManifest?.id === m.id ? 'bg-slate-900 text-white border-slate-900 shadow-md' : 'bg-white text-gray-800 border-gray-200 hover:border-amber-300'"
                            >
                                <div class="flex items-center gap-2">
                                    <span class="text-[10px] font-mono font-black px-1.5 py-0.5 rounded" :class="selectedManifest?.id === m.id ? 'bg-amber-400/20 text-amber-300' : 'bg-amber-100 text-amber-800'">
                                        #{{ m.id }}
                                    </span>
                                    <span class="text-xs font-extrabold">{{ m.driver_name }}</span>
                                </div>
                                <p class="text-[11px] mt-1" :class="selectedManifest?.id === m.id ? 'text-gray-300' : 'text-gray-500'">
                                    Dari {{ m.origin_warehouse_name }} · <b>{{ m.scanned_koli_count }}/{{ m.total_koli }}</b> koli
                                </p>
                            </button>
                        </div>

                        <!-- Detail Bongkar Truk Terpilih -->
                        <div v-if="selectedManifest" class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                            <div v-if="isKoliScannerOpen" class="w-full h-[220px] bg-black relative">
                                <BarcodeScanner
                                    :cleanView="true"
                                    :showClose="true"
                                    initialMode="koli"
                                    :allowModeSwitch="false"
                                    @close="isKoliScannerOpen = false"
                                    @scan="processDropKoliScan"
                                />
                            </div>

                            <div class="p-4 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono text-xs font-black px-2 py-0.5 rounded bg-slate-900 text-white">#{{ selectedManifest.id }}</span>
                                        <span class="font-extrabold text-sm text-gray-900">{{ selectedManifest.driver_name }}</span>
                                        <span class="text-xs text-gray-500">({{ selectedManifest.vehicle_name }})</span>
                                    </div>
                                    <p class="text-xs text-gray-500 mt-1">
                                        Asal: <b class="text-gray-700">{{ selectedManifest.origin_warehouse_name }}</b> ·
                                        Diterima: <b class="text-primary">{{ selectedManifest.scanned_koli_count }}/{{ selectedManifest.total_koli }} Koli</b>
                                    </p>
                                </div>

                                <button
                                    type="button"
                                    @click="receiveAllFromSelectedManifest"
                                    :disabled="isReceivingManifest"
                                    class="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center justify-center gap-1.5 shadow-sm disabled:opacity-50"
                                >
                                    <i v-if="isReceivingManifest" class="ri-loader-4-line animate-spin"></i>
                                    <i v-else class="ri-checkbox-circle-fill"></i>
                                    <span>Terima Semua ({{ selectedManifest.total_koli }} Koli)</span>
                                </button>
                            </div>

                            <!-- Input Scan Koli Per Barang -->
                            <div class="p-3 bg-gray-50 border-b border-gray-100">
                                <form @submit.prevent="processDropKoliScan()" class="flex items-center gap-2">
                                    <div class="relative flex-1">
                                        <i class="ri-barcode-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                                        <input
                                            ref="koliInputRef"
                                            v-model="barcodeInput"
                                            type="text"
                                            placeholder="Scan gun / ketik barcode koli (misal: KW9)..."
                                            class="w-full pl-9 pr-3 py-2 bg-white border border-gray-200 rounded-xl text-xs font-mono font-bold uppercase focus:ring-1 focus:ring-primary focus:border-primary outline-none"
                                        />
                                    </div>
                                    <button
                                        v-if="barcodeInput.trim().length > 0"
                                        type="submit"
                                        :disabled="isScanningKoli"
                                        class="px-3.5 py-2 rounded-xl bg-gray-900 text-white text-xs font-bold"
                                    >
                                        Terima
                                    </button>
                                    <button
                                        type="button"
                                        @click="isKoliScannerOpen = !isKoliScannerOpen"
                                        class="w-9 h-9 rounded-xl bg-primary text-white flex items-center justify-center shrink-0"
                                        title="Scan Barcode Koli dengan Kamera"
                                    >
                                        <i class="ri-barcode-box-line text-lg"></i>
                                    </button>
                                </form>
                            </div>

                            <!-- Checklist Koli di Truk -->
                            <div class="p-3 space-y-2 max-h-[420px] overflow-y-auto">
                                <div
                                    v-for="koli in selectedManifest.kolis"
                                    :key="koli.id"
                                    class="flex items-center justify-between gap-3 p-2.5 rounded-xl border text-xs"
                                    :class="koli.physical_status === 'DI_GUDANG' ? 'bg-emerald-50/70 border-emerald-200 text-emerald-950' : 'bg-white border-gray-200 text-gray-800'"
                                >
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 font-mono font-bold">
                                            <span>{{ koli.barcode_id }}</span>
                                            <span class="text-[10px] font-sans px-1.5 py-0.5 rounded bg-gray-100 text-gray-700">
                                                {{ koli.tracking_number }}
                                            </span>
                                            <span v-if="koli.koli_number" class="text-[10px] text-gray-500">
                                                Koli {{ koli.koli_number }}/{{ koli.total_koli }}
                                            </span>
                                        </div>
                                        <p class="text-[11px] text-gray-500 truncate mt-0.5">
                                            {{ koli.description || 'Paket' }} · Penerima: {{ koli.recipient_name }}
                                        </p>
                                    </div>
                                    <span
                                        class="shrink-0 px-2 py-1 rounded-lg text-[10px] font-extrabold"
                                        :class="koli.physical_status === 'DI_GUDANG' ? 'bg-emerald-600 text-white' : 'bg-amber-100 text-amber-800'"
                                    >
                                        {{ koli.physical_status === 'DI_GUDANG' ? 'Diterima' : 'Di Truk' }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- ==========================================
                     TAB 2: STOK GUDANG DROP & AMBIL DI TEMPAT (SELF-PICKUP)
                     ========================================== -->
                <div v-if="activeTab === 'stock'" class="space-y-3">
                    <div class="bg-white rounded-2xl border border-gray-200 p-3 shadow-sm">
                        <div class="relative">
                            <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                            <input
                                v-model="stockSearch"
                                type="text"
                                placeholder="Cari no. resi, nama penerima, no. HP, atau pengirim..."
                                class="w-full pl-9 pr-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs focus:bg-white focus:ring-1 focus:ring-primary focus:border-primary outline-none"
                            />
                        </div>
                    </div>

                    <div v-if="filteredStockShipments.length === 0" class="bg-white rounded-2xl border border-gray-200 p-8 text-center">
                        <i class="ri-inbox-line text-3xl text-gray-300"></i>
                        <p class="text-xs text-gray-500 mt-2">Tidak ada stok barang yang berada di gudang drop ini.</p>
                    </div>

                    <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div
                            v-for="s in filteredStockShipments"
                            :key="s.id"
                            class="bg-white rounded-2xl border border-gray-200 p-4 shadow-sm flex flex-col justify-between gap-3"
                        >
                            <div>
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <span class="font-mono font-black text-sm text-gray-900">{{ s.tracking_number }}</span>
                                        <span class="ml-2 text-[10px] font-bold px-2 py-0.5 rounded-full bg-gray-100 text-gray-700">
                                            {{ s.total_koli }} Koli
                                        </span>
                                    </div>
                                    <span
                                        class="text-[10px] font-extrabold px-2 py-0.5 rounded-full shrink-0"
                                        :class="['Di Gudang', 'DI_GUDANG'].includes(s.current_status) ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-800'"
                                    >
                                        {{ s.current_status }}
                                    </span>
                                </div>

                                <div class="mt-2 space-y-1 text-xs text-gray-600">
                                    <p><b class="text-gray-800">Penerima:</b> {{ s.recipient_name }} <span v-if="s.recipient_phone">({{ s.recipient_phone }})</span></p>
                                    <p class="truncate"><b class="text-gray-800">Alamat:</b> {{ s.recipient_address || s.destination }}</p>
                                    <p><b class="text-gray-800">Pengirim:</b> {{ s.sender }}</p>
                                </div>

                                <div v-if="s.needs_cod_payment || s.needs_freight_payment" class="mt-2.5 flex flex-wrap gap-1.5">
                                    <span v-if="s.needs_cod_payment" class="text-[10px] font-extrabold px-2 py-1 rounded-lg bg-amber-50 border border-amber-200 text-amber-800">
                                        Tagihan COD: {{ formatCurrency(s.total_cod) }}
                                    </span>
                                    <span v-if="s.needs_freight_payment" class="text-[10px] font-extrabold px-2 py-1 rounded-lg bg-sky-50 border border-sky-200 text-sky-800">
                                        Ongkir Tujuan: {{ formatCurrency(s.freight_fee) }}
                                    </span>
                                </div>
                            </div>

                            <div class="pt-2 border-t border-gray-100 flex items-center justify-between gap-2">
                                <button
                                    type="button"
                                    @click="openHandoverModal(s)"
                                    :disabled="!['Di Gudang', 'DI_GUDANG'].includes(s.current_status)"
                                    class="w-full py-2.5 px-3 rounded-xl text-xs font-extrabold flex items-center justify-center gap-1.5 transition"
                                    :class="['Di Gudang', 'DI_GUDANG'].includes(s.current_status)
                                        ? 'bg-slate-900 hover:bg-black text-white shadow-sm'
                                        : 'bg-gray-100 text-gray-400 cursor-not-allowed'"
                                >
                                    <i class="ri-hand-heart-line text-sm"></i>
                                    <span>Serahkan ke Penerima (Ambil di Gudang)</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ==========================================
                     TAB 3: RIWAYAT HARI INI
                     ========================================== -->
                <div v-if="activeTab === 'history'" class="space-y-4">
                    <div class="bg-white rounded-2xl border border-gray-200 p-4 shadow-sm space-y-3">
                        <h3 class="font-extrabold text-sm text-gray-900 flex items-center gap-2">
                            <i class="ri-truck-fill text-emerald-600"></i>
                            <span>Surat Jalan Truk Selesai Hari Ini ({{ completedManifestsToday.length }})</span>
                        </h3>
                        <div v-if="completedManifestsToday.length === 0" class="text-xs text-gray-500">
                            Belum ada armada yang selesai dibongkar hari ini.
                        </div>
                        <div v-else class="space-y-2">
                            <div v-for="m in completedManifestsToday" :key="m.id" class="p-3 rounded-xl bg-emerald-50/50 border border-emerald-200 flex items-center justify-between text-xs">
                                <div>
                                    <p class="font-bold text-gray-900">#{{ m.id }} · {{ m.driver_name }} ({{ m.vehicle_name }})</p>
                                    <p class="text-[11px] text-gray-500">Dari {{ m.origin_warehouse_name }} · {{ m.total_koli }} koli</p>
                                </div>
                                <span class="text-[11px] font-bold text-emerald-700">{{ m.completed_at }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl border border-gray-200 p-4 shadow-sm space-y-3">
                        <h3 class="font-extrabold text-sm text-gray-900 flex items-center gap-2">
                            <i class="ri-checkbox-circle-fill text-primary"></i>
                            <span>Diambil Penerima di Gudang Hari Ini ({{ completedSelfPickupsToday.length }})</span>
                        </h3>
                        <div v-if="completedSelfPickupsToday.length === 0" class="text-xs text-gray-500">
                            Belum ada paket diambil langsung hari ini.
                        </div>
                        <div v-else class="space-y-2">
                            <div v-for="sp in completedSelfPickupsToday" :key="sp.id" class="p-3 rounded-xl bg-gray-50 border border-gray-200 flex items-center justify-between gap-3 text-xs">
                                <div class="min-w-0">
                                    <p class="font-mono font-bold text-gray-900">{{ sp.tracking_number }} <span class="font-sans text-gray-500 font-normal">({{ sp.total_koli }} koli)</span></p>
                                    <p class="text-[11px] text-gray-600 truncate">Diambil oleh: <b>{{ sp.received_by_name }}</b> · Jam {{ sp.delivered_at }}</p>
                                </div>
                                <a v-if="sp.pod_photo_url" :href="sp.pod_photo_url" target="_blank" class="shrink-0 px-2.5 py-1 rounded-lg bg-white border border-gray-200 text-[11px] font-bold text-primary hover:bg-gray-50">
                                    Lihat POD
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </div>

        <!-- Modal Scanner QR Surat Jalan Truk -->
        <Teleport to="body">
            <div v-if="isManifestScannerOpen" class="fixed inset-0 z-[250] bg-black flex flex-col">
                <div class="p-4 bg-gray-900 text-white flex items-center justify-between border-b border-gray-800">
                    <div>
                        <h4 class="font-extrabold text-sm">Scan QR Surat Jalan Truk</h4>
                        <p class="text-[10px] text-gray-400">Scan QR dari HP supir atau kertas surat jalan</p>
                    </div>
                    <button @click="isManifestScannerOpen = false" class="w-8 h-8 rounded-full bg-white/10 text-gray-300 flex items-center justify-center">
                        <i class="ri-close-line text-xl"></i>
                    </button>
                </div>
                <div class="flex-1 relative bg-black">
                    <BarcodeScanner
                        initial-mode="resi"
                        :allow-mode-switch="false"
                        :clean-view="true"
                        :show-close="false"
                        @scan="lookupIncomingManifest"
                        @close="isManifestScannerOpen = false"
                    />
                </div>
            </div>
        </Teleport>

        <!-- Modal Serah Terima Self-Pickup Penerima di Gudang Drop -->
        <Teleport to="body">
            <div v-if="handoverShipment" class="fixed inset-0 z-[240] flex items-center justify-center p-4">
                <div class="absolute inset-0 bg-gray-900/60 backdrop-blur-sm" @click="closeHandoverModal"></div>
                <div class="bg-white rounded-2xl w-full max-w-md relative z-10 shadow-2xl overflow-hidden max-h-[90vh] flex flex-col">
                    <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between shrink-0">
                        <div>
                            <h3 class="font-extrabold text-base text-gray-900">Serahkan ke Penerima</h3>
                            <p class="text-xs font-mono text-gray-500">{{ handoverShipment.tracking_number }} · {{ handoverShipment.total_koli }} Koli</p>
                        </div>
                        <button @click="closeHandoverModal" class="w-8 h-8 rounded-full bg-gray-100 text-gray-500 flex items-center justify-center">
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>

                    <form @submit.prevent="submitHandover" class="p-5 space-y-4 overflow-y-auto">
                        <div v-if="handoverError" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-bold">
                            {{ handoverError }}
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 mb-1">Nama Pengambil / Penerima <span class="text-red-500">*</span></label>
                            <input
                                v-model="receiverName"
                                type="text"
                                required
                                placeholder="Masukkan nama lengkap penerima..."
                                class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:bg-white focus:ring-1 focus:ring-primary focus:border-primary outline-none"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 mb-1">Foto Bukti Terima (POD) <span class="text-red-500">*</span></label>
                            <div v-if="podPreviewUrl" class="mb-2 relative rounded-xl overflow-hidden border border-gray-200 h-40 bg-gray-100">
                                <img :src="podPreviewUrl" alt="Preview POD" class="w-full h-full object-cover" />
                            </div>
                            <div class="flex gap-2">
                                <button
                                    v-if="Capacitor.isNativePlatform()"
                                    type="button"
                                    @click="captureNativePhoto('pod')"
                                    class="flex-1 py-2.5 px-3 rounded-xl bg-slate-900 text-white text-xs font-bold flex items-center justify-center gap-1.5"
                                >
                                    <i class="ri-camera-line"></i>
                                    <span>Ambil Foto Kamera</span>
                                </button>
                                <label class="flex-1 py-2.5 px-3 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-800 text-xs font-bold flex items-center justify-center gap-1.5 cursor-pointer">
                                    <i class="ri-image-add-line"></i>
                                    <span>{{ podPreviewUrl ? 'Ganti Foto POD' : 'Pilih / Ambil Foto POD' }}</span>
                                    <input type="file" accept="image/*" capture="environment" class="hidden" @change="onFileSelected($event, 'pod')" />
                                </label>
                            </div>
                        </div>

                        <div v-if="handoverShipment.needs_cod_payment || handoverShipment.needs_freight_payment" class="p-3.5 rounded-xl bg-amber-50/70 border border-amber-200 space-y-3">
                            <div class="text-xs">
                                <p class="font-extrabold text-amber-900">Konfirmasi Pembayaran di Gudang Drop</p>
                                <p v-if="handoverShipment.needs_cod_payment" class="text-amber-800 mt-0.5">
                                    Tagihan COD: <b>{{ formatCurrency(handoverShipment.total_cod) }}</b>
                                </p>
                                <p v-if="handoverShipment.needs_freight_payment" class="text-amber-800 mt-0.5">
                                    Ongkir Bayar Tujuan: <b>{{ formatCurrency(handoverShipment.freight_fee) }}</b>
                                </p>
                            </div>

                            <div class="space-y-1.5">
                                <label class="flex items-center gap-2 p-2.5 rounded-xl bg-white border border-gray-200 cursor-pointer text-xs">
                                    <input v-model="paymentMethod" type="radio" value="CASH_OFFICE" class="text-primary focus:ring-primary" />
                                    <span class="font-bold text-gray-800">Tunai di Gudang Drop</span>
                                </label>
                                <label class="flex items-center gap-2 p-2.5 rounded-xl bg-white border border-gray-200 cursor-pointer text-xs">
                                    <input v-model="paymentMethod" type="radio" value="TRANSFER_BOSS" class="text-primary focus:ring-primary" />
                                    <span class="font-bold text-gray-800">Transfer ke Rekening Bos / Ekspedisi</span>
                                </label>
                                <label class="flex items-center gap-2 p-2.5 rounded-xl bg-white border border-gray-200 cursor-pointer text-xs">
                                    <input v-model="paymentMethod" type="radio" value="TEMPO" class="text-primary focus:ring-primary" />
                                    <span class="font-bold text-gray-800">Tempo / Belum Dibayar</span>
                                </label>
                            </div>

                            <div v-if="paymentMethod === 'TRANSFER_BOSS'">
                                <label class="block text-[11px] font-bold text-gray-700 mb-1">Bukti Transfer (Opsional)</label>
                                <div v-if="paymentProofPreviewUrl" class="mb-2 h-28 rounded-xl overflow-hidden border border-gray-200">
                                    <img :src="paymentProofPreviewUrl" alt="Bukti Transfer" class="w-full h-full object-cover" />
                                </div>
                                <label class="w-full py-2 px-3 rounded-xl bg-white border border-gray-200 text-gray-700 text-xs font-bold flex items-center justify-center gap-1.5 cursor-pointer">
                                    <i class="ri-upload-2-line"></i>
                                    <span>{{ paymentProofPreviewUrl ? 'Ganti Bukti Transfer' : 'Upload Bukti Transfer' }}</span>
                                    <input type="file" accept="image/*" class="hidden" @change="onFileSelected($event, 'proof')" />
                                </label>
                            </div>

                            <div>
                                <input
                                    v-model="paymentNotes"
                                    type="text"
                                    placeholder="Catatan pembayaran (opsional)..."
                                    class="w-full px-3 py-2 bg-white border border-gray-200 rounded-xl text-xs outline-none"
                                />
                            </div>
                        </div>

                        <div class="pt-2 flex gap-2">
                            <button type="button" @click="closeHandoverModal" class="flex-1 py-2.5 rounded-xl bg-gray-100 text-gray-700 text-xs font-bold">
                                Batal
                            </button>
                            <button
                                type="submit"
                                :disabled="isSubmittingHandover"
                                class="flex-1 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold disabled:opacity-50"
                            >
                                {{ isSubmittingHandover ? 'Menyimpan...' : 'Selesaikan Serah Terima' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>
    </AdminLayout>
</template>
