<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';
import { useDriverPartnershipSync } from '@/Composables/useDriverPartnershipSync';
import { useBackHandler } from '@/Composables/useDriverBackHandler';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import { BarcodeScanner as NativeBarcodeScanner, BarcodeFormat } from '@capacitor-mlkit/barcode-scanning';
import { Capacitor } from '@capacitor/core';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['close']);
useBackHandler(() => props.show, () => emit('close'));

const {
    partnerships,
    isLoadingPartnerships,
    latestStatusEvent,
    fetchPartnerships,
    setModalOpen,
} = useDriverPartnershipSync();

const isHandshakeScannerOpen = ref(false);
useBackHandler(isHandshakeScannerOpen, () => {
    isHandshakeScannerOpen.value = false;
});
const showManualInput = ref(false);
const manualTokenInput = ref('');
const isSubmittingHandshake = ref(false);
const handshakeMsg = ref(null);

watch(latestStatusEvent, (event) => {
    if (!event || !props.show) return;

    const type = event.status === 'ACTIVE'
        ? 'success'
        : (event.status === 'REJECTED' ? 'error' : 'pending');

    handshakeMsg.value = {
        type,
        text: event.message || 'Status kemitraan armada telah diperbarui!',
    };

    setTimeout(() => {
        if (handshakeMsg.value?.text === event.message) {
            handshakeMsg.value = null;
        }
    }, 7000);
});

watch(() => props.show, (isOpen) => {
    setModalOpen(isOpen);
    if (!isOpen) {
        showManualInput.value = false;
        isHandshakeScannerOpen.value = false;
    }
});

const handleConnectHandshake = async (tokenCode) => {
    const cleanToken = (tokenCode || manualTokenInput.value).trim();
    if (!cleanToken) return;

    try {
        isSubmittingHandshake.value = true;
        handshakeMsg.value = null;

        const res = await axios.post('/api/driver/handshake', {
            token: cleanToken,
        });

        if (res.data.status === 'success' || res.data.status === 'pending') {
            if (navigator.vibrate) navigator.vibrate([100, 50, 100]);
            handshakeMsg.value = {
                type: res.data.status === 'success' ? 'success' : 'pending',
                text: res.data.message,
            };
            isHandshakeScannerOpen.value = false;
            manualTokenInput.value = '';
            showManualInput.value = false;
            await fetchPartnerships({ detectChanges: false, silent: true });
            setTimeout(() => { handshakeMsg.value = null; }, 6000);
        } else {
            handshakeMsg.value = { type: 'error', text: res.data.message || 'Gagal menghubungkan kemitraan.' };
        }
    } catch (err) {
        const errorText = err.response?.data?.message || err.message || 'Kode kemitraan tidak cocok.';
        handshakeMsg.value = { type: 'error', text: errorText };
        if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
    } finally {
        isSubmittingHandshake.value = false;
    }
};

const openHandshakeScanner = async () => {
    handshakeMsg.value = null;

    if (Capacitor.isNativePlatform()) {
        try {
            const perm = await NativeBarcodeScanner.checkPermissions();
            if (perm.camera !== 'granted') {
                const req = await NativeBarcodeScanner.requestPermissions();
                if (req.camera !== 'granted' && req.camera !== 'limited') {
                    handshakeMsg.value = { type: 'error', text: 'Izin kamera ditolak. Harap izinkan akses kamera di pengaturan HP.' };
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
                    onHandshakeQrScanned(scannedCode);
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

    isHandshakeScannerOpen.value = true;
};

const onHandshakeQrScanned = (scannedText) => {
    isHandshakeScannerOpen.value = false;
    handleConnectHandshake(scannedText);
};
</script>

<template>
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
                v-if="show"
                class="fixed inset-0 z-[210] flex flex-col bg-[#F5F6F8] dark:bg-[#121417] w-full h-full overflow-hidden"
            >
                <!-- Header Fullscreen Native Mobile -->
                <header
                    class="px-4 pb-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] text-gray-900 dark:text-white flex items-center justify-between gap-3 shrink-0"
                    style="padding-top: calc(35px + 0.65rem);"
                >
                    <div class="flex items-center gap-3 min-w-0">
                        <button
                            type="button"
                            @click="emit('close')"
                            class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center active:scale-95 transition shrink-0"
                            aria-label="Kembali"
                        >
                            <i class="ri-arrow-left-line text-xl"></i>
                        </button>
                        <div class="min-w-0">
                            <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight truncate">Ekspedisi Mitra</h3>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Gudang ekspedisi yang terhubung</p>
                        </div>
                    </div>

                    <span class="text-xs font-semibold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-[#242931] px-2.5 py-1 rounded-full shrink-0">
                        {{ partnerships.length }} mitra
                    </span>
                </header>

                <!-- Scrollable Content -->
                <div class="p-4 pb-6 space-y-4 overflow-y-auto flex-1 bg-[#F5F6F8] dark:bg-[#121417] text-gray-800 dark:text-gray-100">
                    <div
                        v-if="handshakeMsg"
                        class="p-3 rounded-xl text-xs font-medium flex items-center gap-2"
                        :class="{
                            'bg-emerald-50 text-emerald-800 border border-emerald-200': handshakeMsg.type === 'success',
                            'bg-amber-50 text-amber-800 border border-amber-300': handshakeMsg.type === 'pending',
                            'bg-red-50 text-red-800 border border-red-200': handshakeMsg.type === 'error'
                        }"
                    >
                        <i
                            :class="{
                                'ri-checkbox-circle-fill text-emerald-600': handshakeMsg.type === 'success',
                                'ri-time-line text-amber-600': handshakeMsg.type === 'pending',
                                'ri-error-warning-fill text-red-600': handshakeMsg.type === 'error'
                            }"
                        ></i>
                        <span>{{ handshakeMsg.text }}</span>
                    </div>

                    <!-- Daftar Ekspedisi Mitra -->
                    <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-3">
                        <div class="flex items-center justify-between">
                            <h5 class="font-bold text-xs text-gray-900 dark:text-white">Daftar Kemitraan</h5>
                            <button
                                type="button"
                                @click="fetchPartnerships({ detectChanges: false, silent: false })"
                                class="text-[11px] font-semibold text-primary hover:underline flex items-center gap-1"
                            >
                                <i class="ri-refresh-line" :class="{ 'animate-spin': isLoadingPartnerships }"></i>
                                <span>Segarkan</span>
                            </button>
                        </div>

                        <div v-if="isLoadingPartnerships && partnerships.length === 0" class="text-center py-6 text-gray-400">
                            <i class="ri-loader-4-line animate-spin text-lg block mb-1"></i>
                            <p class="text-xs">Memuat daftar mitra...</p>
                        </div>

                        <div v-else-if="partnerships.length > 0" class="divide-y divide-gray-100 dark:divide-[#262B33] border border-gray-200 dark:border-[#2A3039] rounded-xl overflow-hidden">
                            <div v-for="p in partnerships" :key="p.id" class="px-3.5 py-3 bg-white dark:bg-[#1A1D22] flex items-center justify-between text-xs gap-3">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <span class="w-3 h-3 rounded-full shrink-0" :style="{ backgroundColor: p.theme_color || '#8B5A2B' }"></span>
                                    <div class="min-w-0">
                                        <p class="font-semibold text-gray-900 dark:text-white truncate leading-tight">{{ p.name }}</p>
                                        <p class="text-[11px] text-gray-400 dark:text-gray-500 mt-0.5">{{ p.phone || 'Mitra resmi' }}</p>
                                    </div>
                                </div>

                                <span
                                    v-if="p.status === 'ACTIVE'"
                                    class="px-2 py-0.5 rounded-full bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 text-[11px] font-semibold shrink-0"
                                >
                                    Aktif
                                </span>
                                <span
                                    v-else-if="p.status === 'PENDING'"
                                    class="px-2 py-0.5 rounded-full bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 text-[11px] font-semibold shrink-0"
                                >
                                    Menunggu
                                </span>
                                <span
                                    v-else-if="p.status === 'REJECTED'"
                                    class="px-2 py-0.5 rounded-full bg-red-50 dark:bg-red-500/15 text-red-600 dark:text-red-300 text-[11px] font-semibold shrink-0"
                                >
                                    Ditolak
                                </span>
                                <span
                                    v-else
                                    class="px-2 py-0.5 rounded-full bg-gray-100 dark:bg-white/10 text-gray-500 dark:text-gray-400 text-[11px] font-semibold shrink-0"
                                >
                                    Nonaktif
                                </span>
                            </div>
                        </div>

                        <div v-else class="text-center py-6 bg-gray-50 dark:bg-[#121417] rounded-xl border border-dashed border-gray-200 dark:border-[#2A3039] px-4">
                            <i class="ri-building-2-line text-2xl text-gray-400 block mb-1"></i>
                            <p class="text-xs text-gray-600 dark:text-gray-200 font-semibold">Belum ada ekspedisi mitra</p>
                            <p class="text-[11px] text-gray-400 mt-0.5">Scan QR di kantor ekspedisi untuk menghubungkan akun Anda.</p>
                        </div>
                    </div>

                    <!-- Hubungkan Ekspedisi Baru -->
                    <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-3">
                        <div>
                            <h5 class="font-bold text-xs text-gray-900 dark:text-white">Tambah Ekspedisi Mitra</h5>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400">Scan QR atau ketik kode undangan dari admin ekspedisi</p>
                        </div>

                        <div class="flex gap-2">
                            <button
                                type="button"
                                @click="openHandshakeScanner"
                                class="flex-1 py-2.5 px-3 rounded-lg bg-gray-900 dark:bg-primary hover:bg-black dark:hover:bg-primaryDark text-white font-semibold text-xs flex items-center justify-center gap-1.5 transition"
                            >
                                <i class="ri-qr-scan-2-line text-sm"></i>
                                <span>Scan QR Kemitraan</span>
                            </button>
                            <button
                                type="button"
                                @click="showManualInput = !showManualInput"
                                class="py-2.5 px-3 rounded-lg bg-gray-100 dark:bg-[#242931] hover:bg-gray-200 dark:hover:bg-[#2E343D] text-gray-700 dark:text-gray-200 font-semibold text-xs transition flex items-center gap-1.5"
                                title="Ketik Kode Manual"
                            >
                                <i class="ri-keyboard-line"></i>
                                <span>Kode</span>
                            </button>
                        </div>

                        <div v-if="showManualInput" class="pt-1 flex gap-1.5">
                            <input
                                type="text"
                                v-model="manualTokenInput"
                                @keyup.enter="handleConnectHandshake()"
                                placeholder="Contoh: EXP-A1B2C3D4"
                                class="flex-1 px-3 py-2 text-xs font-mono border border-gray-300 dark:border-[#2E343D] bg-white dark:bg-[#121417] rounded-lg text-gray-800 dark:text-white uppercase focus:border-primary focus:ring-1 focus:ring-primary"
                            />
                            <button
                                type="button"
                                @click="handleConnectHandshake()"
                                :disabled="!manualTokenInput.trim() || isSubmittingHandshake"
                                class="px-3 py-2 bg-primary hover:bg-primaryDark text-white text-xs font-semibold rounded-lg transition disabled:opacity-50"
                            >
                                <i v-if="isSubmittingHandshake" class="ri-loader-4-line animate-spin"></i>
                                <span v-else>Sambungkan</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>

        <!-- SCANNER MODAL OVERLAY UNTUK HANDSHAKE -->
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0 scale-95"
            enter-to-class="opacity-100 scale-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100 scale-100"
            leave-to-class="opacity-0 scale-95"
        >
            <div v-if="isHandshakeScannerOpen" class="fixed inset-0 z-[250] bg-black flex flex-col">
                <div
                    class="px-4 pb-3 bg-gray-900 text-white flex items-center justify-between z-10"
                    style="padding-top: calc(35px + 0.65rem);"
                >
                    <div class="flex items-center gap-2">
                        <i class="ri-qr-scan-2-line text-primary text-xl"></i>
                        <div>
                            <h4 class="font-bold text-sm">Scan QR Kemitraan Ekspedisi</h4>
                            <p class="text-[11px] text-gray-400">Arahkan kamera ke QR di gudang / kantor ekspedisi</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        @click="isHandshakeScannerOpen = false"
                        class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center"
                    >
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>
                <div class="flex-1 relative bg-black">
                    <BarcodeScanner
                        :show-close="false"
                        initial-mode="resi"
                        :allow-mode-switch="false"
                        :clean-view="true"
                        @scan="onHandshakeQrScanned"
                        @close="isHandshakeScannerOpen = false"
                    />
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
