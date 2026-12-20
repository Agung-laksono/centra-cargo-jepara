<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { useDriverPartnershipSync } from '@/Composables/useDriverPartnershipSync';
import { useBiometricAuth } from '@/Composables/useBiometricAuth';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import { BarcodeScanner as NativeBarcodeScanner, BarcodeFormat } from '@capacitor-mlkit/barcode-scanning';
import { Capacitor } from '@capacitor/core';
import DriverAvatar from '@/Components/DriverAvatar.vue';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    manifest: {
        type: Object,
        default: () => ({}),
    },
    driverRole: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['close']);

const page = usePage();
const currentUser = computed(() => page.props.auth?.user || null);

// Identitas Supir
const driverName = computed(() => {
    return props.manifest?.driver_name || currentUser.value?.name || 'Supir Cargo';
});

const activeExpeditionName = computed(() => {
    if (props.manifest?.expedition_name) return props.manifest.expedition_name;
    if (partnerships.value.length > 0) {
        return activePartnerships.value[0]?.name || null;
    }
    return currentUser.value?.expedition?.name || page.props.company?.name || null;
});

const expeditionName = computed(() => {
    return activeExpeditionName.value || 'Belum ada mitra aktif';
});

const activePartnerships = computed(() => {
    return partnerships.value.filter(p => p.status === 'ACTIVE' || !p.status);
});

const isMultiExpedition = computed(() => {
    return activePartnerships.value.length > 1;
});

const roleLabel = computed(() => {
    const role = props.driverRole || currentUser.value?.role;
    if (role === 'DRIVER_PICKUP') return 'Supir Jemput (Lokal)';
    if (role === 'DRIVER_LINTAS') return 'Supir Pengantaran (Gudang / Konsumen)';
    return 'Staf Lapangan';
});

// Biometric & Kunci Layar
const {
    isSupported: isBiometricSupported,
    isRegistering: isBiometricRegistering,
    registeredUser: biometricRegisteredUser,
    checkSupport: checkBiometricSupport,
    loadRegisteredDevice: loadBiometricDevice,
    registerDevice: registerBiometricDevice,
    removeBiometric: removeBiometricDevice,
} = useBiometricAuth();

const biometricMsg = ref(null);

const driverPhone = computed(() => {
    return props.manifest?.driver_phone || driverProfile.value?.phone || currentUser.value?.phone || 'Belum diisi';
});

const vehicleName = computed(() => {
    const active = vehicles.value.find(v => v.is_active);
    return active?.name || driverProfile.value?.vehicle_name || props.manifest?.vehicle_name || 'Armada Standar';
});

const driverAvatarUrl = computed(() => {
    return driverProfile.value?.selfie_photo_url
        || page.props.auth?.driver_photo_url
        || props.manifest?.driver_photo_url
        || '';
});

// Handshake & Kemitraan Ekspedisi (shared sync dengan halaman utama supir)
const {
    partnerships,
    vehicles,
    driverProfile,
    isLoadingPartnerships,
    latestStatusEvent,
    fetchPartnerships,
    syncVehiclesLocal,
    setModalOpen,
} = useDriverPartnershipSync();

// Kelola Banyak Armada
const showAddVehicleForm = ref(false);
const newVehicleName = ref('');
const isSavingVehicle = ref(false);
const activatingVehicleId = ref(null);
const deletingVehicleId = ref(null);
const vehicleMsg = ref(null);

const handleAddVehicle = async () => {
    const trimmed = newVehicleName.value.trim();
    if (!trimmed || isSavingVehicle.value) return;

    try {
        isSavingVehicle.value = true;
        vehicleMsg.value = null;

        const res = await axios.post('/api/driver/vehicles', {
            name: trimmed,
            set_active: true,
        });

        syncVehiclesLocal(res.data.vehicles, res.data.vehicle_name);
        newVehicleName.value = '';
        showAddVehicleForm.value = false;
        vehicleMsg.value = { type: 'success', text: res.data.message || 'Armada baru ditambahkan.' };
        router.reload({ only: ['manifest'], preserveScroll: true });
        setTimeout(() => { vehicleMsg.value = null; }, 4000);
    } catch (err) {
        vehicleMsg.value = {
            type: 'error',
            text: err.response?.data?.message || 'Gagal menambah armada.',
        };
    } finally {
        isSavingVehicle.value = false;
    }
};

const handleActivateVehicle = async (vehicle) => {
    if (!vehicle || vehicle.is_active || activatingVehicleId.value) return;

    try {
        activatingVehicleId.value = vehicle.id;
        vehicleMsg.value = null;

        const res = await axios.post(`/api/driver/vehicles/${vehicle.id}/activate`);
        syncVehiclesLocal(res.data.vehicles, res.data.vehicle_name);
        vehicleMsg.value = { type: 'success', text: res.data.message || 'Armada aktif diperbarui.' };
        router.reload({ only: ['manifest'], preserveScroll: true });
        setTimeout(() => { vehicleMsg.value = null; }, 3500);
    } catch (err) {
        vehicleMsg.value = {
            type: 'error',
            text: err.response?.data?.message || 'Gagal mengganti armada aktif.',
        };
    } finally {
        activatingVehicleId.value = null;
    }
};

const handleDeleteVehicle = async (vehicle) => {
    if (!vehicle || vehicles.value.length <= 1 || deletingVehicleId.value) return;

    try {
        deletingVehicleId.value = vehicle.id;
        vehicleMsg.value = null;

        const res = await axios.delete(`/api/driver/vehicles/${vehicle.id}`);
        syncVehiclesLocal(res.data.vehicles, res.data.vehicle_name);
        vehicleMsg.value = { type: 'success', text: res.data.message || 'Armada dihapus.' };
        router.reload({ only: ['manifest'], preserveScroll: true });
        setTimeout(() => { vehicleMsg.value = null; }, 3500);
    } catch (err) {
        vehicleMsg.value = {
            type: 'error',
            text: err.response?.data?.message || 'Gagal menghapus armada.',
        };
    } finally {
        deletingVehicleId.value = null;
    }
};

const isHandshakeScannerOpen = ref(false);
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
        showLogoutConfirm.value = false;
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
                text: res.data.message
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

    // Fallback jika dibuka di desktop browser
    isHandshakeScannerOpen.value = true;
};

const onHandshakeQrScanned = (scannedText) => {
    isHandshakeScannerOpen.value = false;
    handleConnectHandshake(scannedText);
};

onMounted(async () => {
    await checkBiometricSupport();
    await loadBiometricDevice();
});

const handleActivateBiometric = async () => {
    try {
        if (!currentUser.value) {
            biometricMsg.value = { type: 'error', text: 'Sesi supir belum terhubung. Silakan login atau buka dari link tugas resmi.' };
            setTimeout(() => { biometricMsg.value = null; }, 4000);
            return;
        }
        await registerBiometricDevice(currentUser.value);
        biometricMsg.value = { type: 'success', text: 'Kunci layar HP berhasil dihubungkan! Masuk berikutnya tanpa sandi.' };
        setTimeout(() => { biometricMsg.value = null; }, 3500);
    } catch (e) {
        if (e.message && !e.message.includes('dibatalkan')) {
            biometricMsg.value = { type: 'error', text: e.message || 'Gagal mengaktifkan kunci layar.' };
            setTimeout(() => { biometricMsg.value = null; }, 4000);
        }
    }
};

const handleRemoveBiometric = async () => {
    if (confirm('Lepas kunci layar dari HP ini? Anda tetap bisa masuk dengan sandi.')) {
        await removeBiometricDevice();
        biometricMsg.value = { type: 'success', text: 'Kunci layar dinonaktifkan.' };
        setTimeout(() => { biometricMsg.value = null; }, 3000);
    }
};

// Logout Handler
const isLoggingOut = ref(false);
const showLogoutConfirm = ref(false);

const openLogoutConfirm = () => {
    if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
        navigator.vibrate([80, 40, 80]);
    }
    showLogoutConfirm.value = true;
};

const handleLogout = async () => {
    if (isLoggingOut.value) return;
    isLoggingOut.value = true;

    try {
        await axios.post(route('logout'), { mobile: true }, {
            headers: { Accept: 'application/json' },
        });
    } catch (e) {
        // Jika sesi/CSRF sudah kedaluwarsa, tetap arahkan bersih ke login mobile
    } finally {
        window.location.replace(route('login', { mode: 'app' }));
    }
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
                class="fixed inset-0 z-[200] flex flex-col bg-[#F5F6F8] w-full h-full overflow-hidden"
            >
                <!-- Header Fullscreen Native Mobile -->
                <header
                    class="px-4 pb-3 bg-white border-b border-gray-200 text-gray-900 flex items-center gap-3 shrink-0"
                    style="padding-top: calc(35px + 0.65rem);"
                >
                    <button
                        type="button"
                        @click="emit('close')"
                        class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 text-gray-700 flex items-center justify-center active:scale-95 transition shrink-0"
                        aria-label="Kembali"
                    >
                        <i class="ri-arrow-left-line text-xl"></i>
                    </button>
                    <div class="min-w-0">
                        <h3 class="font-bold text-base text-gray-900 leading-tight">Profil & Akun</h3>
                    </div>
                </header>

                <!-- Scrollable Content -->
                <div class="p-4 pb-6 space-y-4 overflow-y-auto flex-1 bg-[#F5F6F8] text-gray-800">
                        
                        <!-- Kartu Profil Utama -->
                        <div class="bg-white p-4 rounded-xl border border-gray-200 flex items-center gap-3.5">
                            <DriverAvatar
                                :src="driverAvatarUrl"
                                :name="driverName"
                                variant="modal"
                            />
                            <div class="flex-1 min-w-0">
                                <h4 class="font-bold text-base text-gray-900 truncate leading-snug">{{ driverName }}</h4>
                                <p class="text-xs text-gray-500 truncate">{{ roleLabel }}</p>

                                <div v-if="isMultiExpedition" class="mt-1.5 flex flex-wrap gap-1">
                                    <span
                                        v-for="p in activePartnerships"
                                        :key="p.id"
                                        class="inline-flex items-center gap-1 text-[11px] font-medium px-2 py-0.5 rounded bg-gray-100 text-gray-700"
                                    >
                                        <span class="w-1.5 h-1.5 rounded-full shrink-0" :style="{ backgroundColor: p.theme_color || '#8B5A2B' }"></span>
                                        <span class="truncate max-w-[110px]">{{ p.name }}</span>
                                    </span>
                                </div>
                                <p v-else class="text-xs text-gray-400 truncate mt-0.5">
                                    {{ activeExpeditionName || expeditionName }}
                                </p>
                            </div>
                        </div>

                        <!-- Data Kontak & Tugas Aktif -->
                        <div class="bg-white rounded-xl border border-gray-200 divide-y divide-gray-100 overflow-hidden text-xs">
                            <div class="px-4 py-3 flex items-center justify-between">
                                <span class="text-gray-500">No. WhatsApp</span>
                                <span class="font-semibold text-gray-900 font-mono">{{ driverPhone }}</span>
                            </div>

                            <div class="px-4 py-3 flex items-center justify-between">
                                <span class="text-gray-500">Identitas (KTP & Wajah)</span>
                                <span
                                    v-if="driverProfile?.kyc_status === 'VERIFIED'"
                                    class="text-[11px] font-semibold text-emerald-700"
                                >
                                    Terverifikasi
                                </span>
                                <span
                                    v-else-if="driverProfile?.kyc_status === 'REJECTED'"
                                    class="text-[11px] font-semibold text-red-600"
                                >
                                    Ditolak
                                </span>
                                <span
                                    v-else
                                    class="text-[11px] font-semibold text-amber-700"
                                >
                                    {{ driverProfile?.nik ? 'Menunggu Cek Gudang' : 'Belum Lengkap' }}
                                </span>
                            </div>

                            <div class="px-4 py-3 flex items-center justify-between gap-3">
                                <span class="text-gray-500 shrink-0">Armada Dipakai</span>
                                <span class="font-semibold text-gray-900 text-right truncate max-w-[190px]">{{ vehicleName }}</span>
                            </div>

                            <div v-if="manifest?.id" class="px-4 py-3 flex items-center justify-between">
                                <span class="text-gray-500">Tugas Aktif</span>
                                <span class="font-bold font-mono text-gray-900">#{{ manifest.id }}</span>
                            </div>
                        </div>

                        <!-- SEKSI ARMADA SAYA (MULTI-ARMADA) -->
                        <div class="bg-white p-4 rounded-xl border border-gray-200 space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <h5 class="font-bold text-xs text-gray-900">Daftar Armada</h5>
                                    <p class="text-[11px] text-gray-500">Pilih armada yang sedang dibawa</p>
                                </div>
                                <button
                                    type="button"
                                    @click="showAddVehicleForm = !showAddVehicleForm"
                                    class="text-xs font-semibold px-2.5 py-1 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-800 transition flex items-center gap-1"
                                >
                                    <i :class="showAddVehicleForm ? 'ri-close-line' : 'ri-add-line'"></i>
                                    <span>{{ showAddVehicleForm ? 'Batal' : 'Tambah' }}</span>
                                </button>
                            </div>

                            <div
                                v-if="vehicleMsg"
                                class="p-2.5 rounded-lg text-xs font-medium flex items-center gap-2"
                                :class="vehicleMsg.type === 'success' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'"
                            >
                                <i :class="vehicleMsg.type === 'success' ? 'ri-checkbox-circle-fill' : 'ri-error-warning-fill'"></i>
                                <span>{{ vehicleMsg.text }}</span>
                            </div>

                            <div v-if="showAddVehicleForm" class="flex gap-1.5">
                                <input
                                    type="text"
                                    v-model="newVehicleName"
                                    @keyup.enter="handleAddVehicle"
                                    placeholder="Misal: K 5678 CD - L300 Box"
                                    class="flex-1 px-3 py-2 text-xs border border-gray-300 rounded-lg text-gray-900 focus:border-primary focus:ring-1 focus:ring-primary"
                                />
                                <button
                                    type="button"
                                    @click="handleAddVehicle"
                                    :disabled="!newVehicleName.trim() || isSavingVehicle"
                                    class="px-3 py-2 bg-primary hover:bg-primaryDark text-white text-xs font-semibold rounded-lg transition disabled:opacity-50"
                                >
                                    <i v-if="isSavingVehicle" class="ri-loader-4-line animate-spin"></i>
                                    <span v-else>Simpan</span>
                                </button>
                            </div>

                            <div v-if="vehicles.length > 0" class="divide-y divide-gray-100 border border-gray-200 rounded-lg overflow-hidden">
                                <div
                                    v-for="v in vehicles"
                                    :key="v.id"
                                    class="px-3 py-2.5 flex items-center justify-between gap-2 text-xs"
                                    :class="v.is_active ? 'bg-primary/5' : 'bg-white'"
                                >
                                    <div class="flex items-center gap-2 min-w-0">
                                        <i class="ri-truck-line shrink-0" :class="v.is_active ? 'text-primary' : 'text-gray-400'"></i>
                                        <span class="font-semibold text-gray-800 truncate">{{ v.name }}</span>
                                    </div>
                                    <div class="flex items-center gap-1.5 shrink-0">
                                        <span
                                            v-if="v.is_active"
                                            class="text-[11px] font-semibold text-emerald-700"
                                        >
                                            Dipakai
                                        </span>
                                        <button
                                            v-else
                                            type="button"
                                            @click="handleActivateVehicle(v)"
                                            :disabled="activatingVehicleId === v.id"
                                            class="text-[11px] font-semibold px-2.5 py-1 rounded-md bg-gray-100 hover:bg-primary hover:text-white text-gray-700 transition disabled:opacity-50"
                                        >
                                            {{ activatingVehicleId === v.id ? '...' : 'Pakai' }}
                                        </button>
                                        <button
                                            v-if="vehicles.length > 1"
                                            type="button"
                                            @click="handleDeleteVehicle(v)"
                                            :disabled="deletingVehicleId === v.id"
                                            class="w-6 h-6 rounded text-gray-400 hover:text-red-600 hover:bg-red-50 flex items-center justify-center transition disabled:opacity-50"
                                            title="Hapus Armada"
                                        >
                                            <i :class="deletingVehicleId === v.id ? 'ri-loader-4-line animate-spin' : 'ri-delete-bin-line'"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Kunci Layar HP / Biometrik Section -->
                        <div class="bg-white p-4 rounded-xl border border-gray-200 space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <h5 class="font-bold text-xs text-gray-900">Kunci Layar HP (Sidik Jari / Wajah / PIN / Pola)</h5>
                                    <p class="text-[11px] text-gray-500">Masuk cepat tanpa ketik ulang sandi</p>
                                </div>

                                <span
                                    v-if="isBiometricSupported"
                                    class="text-[11px] font-semibold shrink-0"
                                    :class="biometricRegisteredUser ? 'text-emerald-700' : 'text-gray-400'"
                                >
                                    {{ biometricRegisteredUser ? 'Aktif' : 'Belum aktif' }}
                                </span>
                                <span v-else class="text-[11px] font-semibold text-amber-600 shrink-0">
                                    Belum siap
                                </span>
                            </div>

                            <div v-if="biometricMsg" class="p-2.5 rounded-lg text-xs font-medium flex items-center gap-2" :class="biometricMsg.type === 'success' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'">
                                <i :class="biometricMsg.type === 'success' ? 'ri-checkbox-circle-fill' : 'ri-error-warning-fill'"></i>
                                <span>{{ biometricMsg.text }}</span>
                            </div>

                            <template v-if="isBiometricSupported">
                                <button
                                    v-if="!biometricRegisteredUser"
                                    type="button"
                                    @click="handleActivateBiometric"
                                    :disabled="isBiometricRegistering"
                                    class="w-full py-2.5 px-3 rounded-lg bg-primary hover:bg-primaryDark text-white font-semibold text-xs flex items-center justify-center gap-2 transition disabled:opacity-50"
                                >
                                    <i v-if="isBiometricRegistering" class="ri-loader-4-line animate-spin"></i>
                                    <i v-else class="ri-fingerprint-line text-sm"></i>
                                    <span>{{ isBiometricRegistering ? 'Memproses...' : 'Aktifkan Kunci HP' }}</span>
                                </button>

                                <button
                                    v-else
                                    type="button"
                                    @click="handleRemoveBiometric"
                                    class="w-full py-2 px-3 rounded-lg bg-gray-100 hover:bg-red-50 text-gray-700 hover:text-red-600 font-semibold text-xs flex items-center justify-center gap-1.5 transition"
                                >
                                    <i class="ri-delete-bin-line"></i>
                                    <span>Lepas Kunci HP</span>
                                </button>
                            </template>
                            <p v-else class="text-[11px] text-gray-500 bg-gray-50 border border-gray-200 rounded-lg p-2.5 leading-snug">
                                Aktifkan PIN, Pola, atau Sidik Jari di Pengaturan Keamanan HP (atau buka lewat aplikasi mobile resmi / HTTPS) untuk mengaktifkan login kunci layar.
                            </p>
                        </div>

                        <!-- SEKSI KEMITRAAN EKSPEDISI (HANDSHAKE) -->
                        <div class="bg-white p-4 rounded-xl border border-gray-200 space-y-3">
                            <div class="flex items-center justify-between">
                                <div>
                                    <h5 class="font-bold text-xs text-gray-900">Ekspedisi Mitra</h5>
                                    <p class="text-[11px] text-gray-500">Daftar gudang ekspedisi yang terhubung</p>
                                </div>
                                <span class="text-xs font-semibold text-gray-500">
                                    {{ partnerships.length }} mitra
                                </span>
                            </div>

                            <div
                                v-if="handshakeMsg"
                                class="p-2.5 rounded-lg text-xs font-medium flex items-center gap-2"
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

                            <div v-if="isLoadingPartnerships && partnerships.length === 0" class="text-center py-4 text-gray-400">
                                <i class="ri-loader-4-line animate-spin text-lg block mb-1"></i>
                                <p class="text-xs">Memuat daftar mitra...</p>
                            </div>
                            <div v-else-if="partnerships.length > 0" class="divide-y divide-gray-100 border border-gray-200 rounded-lg overflow-hidden max-h-40 overflow-y-auto">
                                <div v-for="p in partnerships" :key="p.id" class="px-3 py-2.5 bg-white flex items-center justify-between text-xs">
                                    <div class="flex items-center gap-2.5 min-w-0">
                                        <span class="w-2.5 h-2.5 rounded-full shrink-0" :style="{ backgroundColor: p.theme_color || '#8B5A2B' }"></span>
                                        <div class="min-w-0">
                                            <p class="font-semibold text-gray-900 truncate leading-tight">{{ p.name }}</p>
                                            <p class="text-[11px] text-gray-400">{{ p.phone || 'Mitra resmi' }}</p>
                                        </div>
                                    </div>

                                    <span v-if="p.status === 'ACTIVE'" class="text-[11px] font-semibold text-emerald-700 shrink-0">Aktif</span>
                                    <span v-else-if="p.status === 'PENDING'" class="text-[11px] font-semibold text-amber-700 shrink-0">Menunggu</span>
                                    <span v-else-if="p.status === 'REJECTED'" class="text-[11px] font-semibold text-red-600 shrink-0">Ditolak</span>
                                    <span v-else class="text-[11px] font-semibold text-gray-500 shrink-0">Nonaktif</span>
                                </div>
                            </div>
                            <div v-else class="text-center py-4 bg-gray-50 rounded-lg border border-dashed border-gray-200 px-3">
                                <p class="text-xs text-gray-600 font-semibold">Belum ada ekspedisi mitra</p>
                                <p class="text-[11px] text-gray-400 mt-0.5">Scan QR di kantor ekspedisi untuk mulai bertugas.</p>
                            </div>

                            <!-- Tombol Handshake Scan QR Baru -->
                            <div class="pt-1 flex gap-2">
                                <button
                                    type="button"
                                    @click="openHandshakeScanner"
                                    class="flex-1 py-2.5 px-3 rounded-lg bg-gray-900 hover:bg-black text-white font-semibold text-xs flex items-center justify-center gap-1.5 transition"
                                >
                                    <i class="ri-qr-scan-2-line text-sm"></i>
                                    <span>Scan QR Kemitraan</span>
                                </button>
                                <button
                                    type="button"
                                    @click="showManualInput = !showManualInput"
                                    class="py-2.5 px-3 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold text-xs transition"
                                    title="Ketik Kode Manual"
                                >
                                    <i class="ri-keyboard-line"></i>
                                </button>
                            </div>

                            <div v-if="showManualInput" class="pt-1 flex gap-1.5">
                                <input
                                    type="text"
                                    v-model="manualTokenInput"
                                    placeholder="Contoh: EXP-A1B2C3D4"
                                    class="flex-1 px-3 py-2 text-xs font-mono border border-gray-300 rounded-lg text-gray-800 uppercase focus:border-primary focus:ring-1 focus:ring-primary"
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

                    <!-- Footer Action -->
                    <div class="p-4 bg-white border-t border-gray-200 shrink-0 pb-6">
                        <button
                            type="button"
                            @click="openLogoutConfirm"
                            class="w-full py-3 px-4 rounded-xl bg-white hover:bg-red-50 text-red-600 font-semibold text-xs flex items-center justify-center gap-2 transition border border-red-200 active:scale-[0.99]"
                        >
                            <i class="ri-logout-box-r-line text-base"></i>
                            <span>Keluar Akun</span>
                        </button>
                    </div>

            </div>
        </Transition>

        <!-- MODAL KONFIRMASI LOGOUT -->
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="showLogoutConfirm"
                class="fixed inset-0 z-[260] flex items-center justify-center p-5 bg-black/70 backdrop-blur-sm"
                @click.self="!isLoggingOut && (showLogoutConfirm = false)"
            >
                <div class="bg-white w-full max-w-xs rounded-3xl p-6 shadow-2xl border border-gray-100 text-center space-y-4 animate-fadeIn">
                    <div class="w-14 h-14 mx-auto rounded-2xl bg-red-50 border border-red-100 text-red-600 flex items-center justify-center text-2xl shadow-inner">
                        <i class="ri-logout-box-r-line"></i>
                    </div>

                    <div class="space-y-1.5">
                        <h4 class="text-base font-black text-gray-900">Keluar dari Aplikasi?</h4>
                        <p class="text-xs text-gray-500 leading-relaxed">
                            Anda harus masuk kembali menggunakan kata sandi atau kunci layar HP untuk melanjutkan tugas.
                        </p>
                    </div>

                    <div class="flex gap-2.5 pt-1">
                        <button
                            type="button"
                            @click="showLogoutConfirm = false"
                            :disabled="isLoggingOut"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs transition disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            @click="handleLogout"
                            :disabled="isLoggingOut"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-xs transition flex items-center justify-center gap-1.5 shadow-lg shadow-red-600/25 disabled:opacity-75"
                        >
                            <i v-if="isLoggingOut" class="ri-loader-4-line animate-spin"></i>
                            <span>{{ isLoggingOut ? 'Keluar...' : 'Ya, Keluar' }}</span>
                        </button>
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
                <div class="p-4 bg-gray-900 text-white flex items-center justify-between z-10">
                    <div class="flex items-center gap-2">
                        <i class="ri-qr-scan-2-line text-primary text-xl"></i>
                        <div>
                            <h4 class="font-bold text-sm">Scan QR Kemitraan Ekspedisi</h4>
                            <p class="text-[11px] text-gray-400">Arahkan kamera ke QR di gudang / kantor ekspedisi</p>
                        </div>
                    </div>
                    <button 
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

<style scoped>
.animate-slide-up {
    animation: slideUp 0.28s cubic-bezier(0.16, 1, 0.3, 1);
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
.animate-fadeIn {
    animation: fadeIn 0.2s ease-out;
}
@keyframes fadeIn {
    from { opacity: 0; transform: scale(0.98); }
    to { opacity: 1; transform: scale(1); }
}
</style>
