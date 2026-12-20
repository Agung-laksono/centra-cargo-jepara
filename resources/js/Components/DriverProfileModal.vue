<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { useDriverPartnershipSync } from '@/Composables/useDriverPartnershipSync';
import { useBiometricAuth } from '@/Composables/useBiometricAuth';
import DriverAvatar from '@/Components/DriverAvatar.vue';
import { compressAvatarImage } from '@/Utils/imageCompression';
import { Capacitor } from '@capacitor/core';
import { Camera, CameraResultType, CameraSource } from '@capacitor/camera';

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

const emit = defineEmits(['close', 'open-partnership']);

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
    return driverProfile.value?.avatar_url
        || driverProfile.value?.selfie_photo_url
        || page.props.auth?.driver_photo_url
        || props.manifest?.driver_photo_url
        || '';
});

// Handshake & Kemitraan Ekspedisi (shared sync dengan halaman utama supir)
const {
    partnerships,
    vehicles,
    driverProfile,
    syncVehiclesLocal,
    syncAvatarLocal,
    setModalOpen,
} = useDriverPartnershipSync();

// Unggah Foto Profil Ringan
const avatarFileInput = ref(null);
const isUploadingAvatar = ref(false);
const avatarMsg = ref(null);

const uploadCompressedAvatar = async (source) => {
    if (isUploadingAvatar.value) return;

    try {
        isUploadingAvatar.value = true;
        avatarMsg.value = null;

        const { file, sizeBytes } = await compressAvatarImage(source, {
            size: 400,
            maxBytes: 65 * 1024,
        });

        const formData = new FormData();
        formData.append('avatar', file);

        const res = await axios.post('/api/driver/profile/avatar', formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });

        if (res.data?.avatar_url) {
            syncAvatarLocal(res.data.avatar_url);
        }

        const kb = Math.max(1, Math.round(sizeBytes / 1024));
        avatarMsg.value = {
            type: 'success',
            text: `Foto profil diperbarui (${kb} KB).`,
        };
        router.reload({ only: ['auth', 'manifest'], preserveScroll: true, preserveState: true });
        setTimeout(() => { avatarMsg.value = null; }, 4000);
    } catch (err) {
        avatarMsg.value = {
            type: 'error',
            text: err.response?.data?.message || err.message || 'Gagal mengunggah foto profil.',
        };
        setTimeout(() => { avatarMsg.value = null; }, 4500);
    } finally {
        isUploadingAvatar.value = false;
        if (avatarFileInput.value) {
            avatarFileInput.value.value = '';
        }
    }
};

const triggerAvatarPicker = async () => {
    if (isUploadingAvatar.value) return;
    avatarMsg.value = null;

    if (Capacitor.isNativePlatform()) {
        try {
            const photo = await Camera.getPhoto({
                quality: 75,
                width: 640,
                allowEditing: false,
                resultType: CameraResultType.DataUrl,
                source: CameraSource.Prompt,
                promptLabelHeader: 'Foto Profil',
                promptLabelPhoto: 'Pilih dari Galeri',
                promptLabelPicture: 'Ambil Foto Kamera',
            });
            if (photo?.dataUrl) {
                await uploadCompressedAvatar(photo.dataUrl);
            }
            return;
        } catch (err) {
            const msg = (err?.message || '').toLowerCase();
            if (msg.includes('cancel') || msg.includes('dismiss')) {
                return;
            }
        }
    }

    avatarFileInput.value?.click();
};

const onAvatarFileSelected = async (event) => {
    const file = event.target?.files?.[0];
    if (!file) return;
    await uploadCompressedAvatar(file);
};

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

watch(() => props.show, (isOpen) => {
    setModalOpen(isOpen);
    if (!isOpen) {
        showLogoutConfirm.value = false;
    }
});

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
                        <div class="bg-white p-4 rounded-xl border border-gray-200 space-y-2.5">
                            <div class="flex items-center gap-3.5">
                                <button
                                    type="button"
                                    @click="triggerAvatarPicker"
                                    :disabled="isUploadingAvatar"
                                    class="relative group shrink-0 rounded-xl focus:outline-none disabled:opacity-70"
                                    title="Ubah Foto Profil"
                                >
                                    <DriverAvatar
                                        :src="driverAvatarUrl"
                                        :name="driverName"
                                        variant="modal"
                                    />
                                    <span
                                        class="absolute -bottom-1 -right-1 w-5 h-5 rounded-full bg-gray-900 text-white border-2 border-white flex items-center justify-center text-[10px] shadow-sm"
                                    >
                                        <i v-if="isUploadingAvatar" class="ri-loader-4-line animate-spin"></i>
                                        <i v-else class="ri-camera-line"></i>
                                    </span>
                                </button>

                                <input
                                    ref="avatarFileInput"
                                    type="file"
                                    accept="image/*"
                                    class="hidden"
                                    @change="onAvatarFileSelected"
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

                                <button
                                    type="button"
                                    @click="triggerAvatarPicker"
                                    :disabled="isUploadingAvatar"
                                    class="px-2.5 py-1.5 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 text-[11px] font-semibold transition shrink-0 disabled:opacity-50"
                                >
                                    {{ isUploadingAvatar ? 'Mengunggah...' : 'Ganti Foto' }}
                                </button>
                            </div>

                            <div
                                v-if="avatarMsg"
                                class="p-2 rounded-lg text-[11px] font-medium flex items-center gap-1.5"
                                :class="avatarMsg.type === 'success' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'"
                            >
                                <i :class="avatarMsg.type === 'success' ? 'ri-checkbox-circle-fill' : 'ri-error-warning-fill'"></i>
                                <span>{{ avatarMsg.text }}</span>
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

                        <!-- Tombol Buka Modal Kemitraan Ekspedisi (Terpisah agar ringkas) -->
                        <button
                            type="button"
                            @click="emit('open-partnership')"
                            class="w-full bg-white hover:bg-gray-50 p-4 rounded-xl border border-gray-200 flex items-center justify-between gap-3 text-left transition active:scale-[0.99]"
                        >
                            <div class="flex items-center gap-3 min-w-0">
                                <div class="w-9 h-9 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0">
                                    <i class="ri-building-2-line text-base"></i>
                                </div>
                                <div class="min-w-0">
                                    <h5 class="font-bold text-xs text-gray-900">Ekspedisi Mitra</h5>
                                    <p class="text-[11px] text-gray-500 truncate">
                                        {{ partnerships.length > 0 ? `${partnerships.length} gudang terdaftar` : 'Scan QR / hubungkan ekspedisi' }}
                                    </p>
                                </div>
                            </div>
                            <i class="ri-arrow-right-s-line text-lg text-gray-400 shrink-0"></i>
                        </button>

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
