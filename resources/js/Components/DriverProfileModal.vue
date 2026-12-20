<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { useDriverPartnershipSync } from '@/Composables/useDriverPartnershipSync';
import { useBiometricAuth } from '@/Composables/useBiometricAuth';
import { useDriverTheme } from '@/Composables/useDriverTheme';
import { useBackHandler } from '@/Composables/useDriverBackHandler';
import DriverAvatar from '@/Components/DriverAvatar.vue';
import DriverAvatarCropModal from '@/Components/DriverAvatarCropModal.vue';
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

const emit = defineEmits(['close', 'open-partnership', 'open-history', 'open-finance', 'open-logs']);

const { themeMode, setThemeMode } = useDriverTheme();
useBackHandler(() => props.show, () => emit('close'));

const page = usePage();
const currentUser = computed(() => page.props.auth?.user || null);

// Identitas Supir
const driverName = computed(() => {
    return props.manifest?.driver_name || currentUser.value?.name || 'Supir Cargo';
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

// Unggah Foto Profil Ringan dengan Crop Interaktif
const avatarFileInput = ref(null);
const isUploadingAvatar = ref(false);
const avatarMsg = ref(null);
const isCropModalOpen = ref(false);
const pendingCropSource = ref(null);

const openCropForSource = (source) => {
    pendingCropSource.value = source;
    isCropModalOpen.value = true;
};

const closeCropModal = () => {
    if (isUploadingAvatar.value) return;
    isCropModalOpen.value = false;
    pendingCropSource.value = null;
    if (avatarFileInput.value) {
        avatarFileInput.value.value = '';
    }
};

const handleCropConfirmed = async ({ file, previewUrl, sizeBytes }) => {
    if (isUploadingAvatar.value || !file) return;

    try {
        isUploadingAvatar.value = true;
        avatarMsg.value = null;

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
        isCropModalOpen.value = false;
        pendingCropSource.value = null;
        router.reload({ only: ['auth', 'manifest'], preserveScroll: true, preserveState: true });
        setTimeout(() => { avatarMsg.value = null; }, 4000);
    } catch (err) {
        avatarMsg.value = {
            type: 'error',
            text: err.response?.data?.message || err.message || 'Gagal mengunggah foto profil.',
        };
        isCropModalOpen.value = false;
        pendingCropSource.value = null;
        setTimeout(() => { avatarMsg.value = null; }, 4500);
    } finally {
        isUploadingAvatar.value = false;
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
        }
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
                quality: 85,
                width: 960,
                allowEditing: false,
                resultType: CameraResultType.DataUrl,
                source: CameraSource.Prompt,
                promptLabelHeader: 'Foto Profil',
                promptLabelPhoto: 'Pilih dari Galeri',
                promptLabelPicture: 'Ambil Foto Kamera',
            });
            if (photo?.dataUrl) {
                openCropForSource(photo.dataUrl);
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

const onAvatarFileSelected = (event) => {
    const file = event.target?.files?.[0];
    if (!file) return;
    openCropForSource(file);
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

const showBiometricRemoveConfirm = ref(false);
const isRemovingBiometric = ref(false);

const handleRemoveBiometric = () => {
    showBiometricRemoveConfirm.value = true;
};

const confirmRemoveBiometric = async () => {
    if (isRemovingBiometric.value) return;
    isRemovingBiometric.value = true;
    try {
        await removeBiometricDevice();
        showBiometricRemoveConfirm.value = false;
        biometricMsg.value = { type: 'success', text: 'Kunci layar dinonaktifkan.' };
        setTimeout(() => { biometricMsg.value = null; }, 3000);
    } finally {
        isRemovingBiometric.value = false;
    }
};

useBackHandler(showBiometricRemoveConfirm, () => {
    if (!isRemovingBiometric.value) showBiometricRemoveConfirm.value = false;
});

// Ubah Kata Sandi Handler
const showPasswordModal = ref(false);
const passwordForm = ref({
    current_password: '',
    password: '',
    password_confirmation: '',
});
const showPwdCurrent = ref(false);
const showPwdNew = ref(false);
const isUpdatingPassword = ref(false);
const passwordMsg = ref(null);
const passwordErrors = ref({});

const openPasswordModal = () => {
    passwordForm.value = { current_password: '', password: '', password_confirmation: '' };
    passwordMsg.value = null;
    passwordErrors.value = {};
    showPwdCurrent.value = false;
    showPwdNew.value = false;
    showPasswordModal.value = true;
};

const closePasswordModal = () => {
    if (isUpdatingPassword.value) return;
    showPasswordModal.value = false;
};

useBackHandler(showPasswordModal, closePasswordModal);

const submitPasswordUpdate = async () => {
    if (isUpdatingPassword.value) return;
    passwordErrors.value = {};
    passwordMsg.value = null;

    if (!passwordForm.value.current_password) {
        passwordErrors.value.current_password = 'Kata sandi saat ini wajib diisi.';
        return;
    }
    if (!passwordForm.value.password || passwordForm.value.password.length < 8) {
        passwordErrors.value.password = 'Kata sandi baru minimal 8 karakter.';
        return;
    }
    if (passwordForm.value.password !== passwordForm.value.password_confirmation) {
        passwordErrors.value.password_confirmation = 'Konfirmasi kata sandi baru tidak cocok.';
        return;
    }

    try {
        isUpdatingPassword.value = true;
        const res = await axios.put('/password', passwordForm.value);
        passwordMsg.value = {
            type: 'success',
            text: res.data?.message || 'Kata sandi berhasil diperbarui.',
        };
        passwordForm.value = { current_password: '', password: '', password_confirmation: '' };
        setTimeout(() => {
            showPasswordModal.value = false;
            passwordMsg.value = null;
        }, 1200);
    } catch (err) {
        const errors = err.response?.data?.errors;
        if (errors) {
            passwordErrors.value = Object.fromEntries(
                Object.entries(errors).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v])
            );
        } else {
            passwordMsg.value = {
                type: 'error',
                text: err.response?.data?.message || 'Gagal memperbarui kata sandi.',
            };
        }
    } finally {
        isUpdatingPassword.value = false;
    }
};

// Logout Handler
const isLoggingOut = ref(false);
const showLogoutConfirm = ref(false);

useBackHandler(showLogoutConfirm, () => {
    if (!isLoggingOut.value) showLogoutConfirm.value = false;
});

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
                class="fixed inset-0 z-[200] flex flex-col bg-[#F5F6F8] dark:bg-[#121417] w-full h-full overflow-hidden"
            >
                <!-- Header Fullscreen Native Mobile -->
                <header
                    class="px-4 pb-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] text-gray-900 dark:text-white flex items-center gap-3 shrink-0"
                    style="padding-top: calc(35px + 0.65rem);"
                >
                    <button
                        type="button"
                        @click="emit('close')"
                        class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center active:scale-95 transition shrink-0"
                        aria-label="Kembali"
                    >
                        <i class="ri-arrow-left-line text-xl"></i>
                    </button>
                    <div class="min-w-0">
                        <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight">Profil & Akun</h3>
                    </div>
                </header>

                <!-- Scrollable Content -->
                <div class="p-4 pb-6 space-y-4 overflow-y-auto flex-1 bg-[#F5F6F8] dark:bg-[#121417] text-gray-800 dark:text-gray-100">
                        
                        <!-- Kartu Profil Utama -->
                        <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-2.5">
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
                                    <h4 class="font-bold text-base text-gray-900 dark:text-white truncate leading-snug">{{ driverName }}</h4>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 truncate">{{ roleLabel }}</p>
                                </div>

                                <button
                                    type="button"
                                    @click="triggerAvatarPicker"
                                    :disabled="isUploadingAvatar"
                                    class="px-2.5 py-1.5 rounded-lg bg-gray-100 dark:bg-[#242931] hover:bg-gray-200 dark:hover:bg-[#2E343D] text-gray-700 dark:text-gray-200 text-[11px] font-semibold transition shrink-0 disabled:opacity-50"
                                >
                                    {{ isUploadingAvatar ? 'Mengunggah...' : 'Ganti Foto' }}
                                </button>
                            </div>

                            <div
                                v-if="avatarMsg"
                                class="p-2 rounded-lg text-[11px] font-medium flex items-center gap-1.5"
                                :class="avatarMsg.type === 'success' ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30' : 'bg-red-50 dark:bg-red-500/15 text-red-700 dark:text-red-300 border border-red-200 dark:border-red-500/30'"
                            >
                                <i :class="avatarMsg.type === 'success' ? 'ri-checkbox-circle-fill' : 'ri-error-warning-fill'"></i>
                                <span>{{ avatarMsg.text }}</span>
                            </div>
                        </div>

                        <!-- Data Kontak & Tugas Aktif -->
                        <div class="bg-white dark:bg-[#1A1D22] rounded-xl border border-gray-200 dark:border-[#2A3039] divide-y divide-gray-100 dark:divide-[#262B33] overflow-hidden text-xs">
                            <div class="px-4 py-3 flex items-center justify-between">
                                <span class="text-gray-500 dark:text-gray-400">No. WhatsApp</span>
                                <span class="font-semibold text-gray-900 dark:text-white font-mono">{{ driverPhone }}</span>
                            </div>

                            <div class="px-4 py-3 flex items-center justify-between">
                                <span class="text-gray-500 dark:text-gray-400">Identitas (KTP & Wajah)</span>
                                <span
                                    v-if="driverProfile?.kyc_status === 'VERIFIED'"
                                    class="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400"
                                >
                                    Terverifikasi
                                </span>
                                <span
                                    v-else-if="driverProfile?.kyc_status === 'REJECTED'"
                                    class="text-[11px] font-semibold text-red-600 dark:text-red-400"
                                >
                                    Ditolak
                                </span>
                                <span
                                    v-else
                                    class="text-[11px] font-semibold text-amber-700 dark:text-amber-400"
                                >
                                    {{ driverProfile?.nik ? 'Menunggu Cek Gudang' : 'Belum Lengkap' }}
                                </span>
                            </div>

                            <div class="px-4 py-3 flex items-center justify-between gap-3">
                                <span class="text-gray-500 dark:text-gray-400 shrink-0">Armada Dipakai</span>
                                <span class="font-semibold text-gray-900 dark:text-white text-right truncate max-w-[190px]">{{ vehicleName }}</span>
                            </div>

                            <div v-if="manifest?.id" class="px-4 py-3 flex items-center justify-between">
                                <span class="text-gray-500 dark:text-gray-400">Tugas Aktif</span>
                                <span class="font-bold font-mono text-gray-900 dark:text-white">#{{ manifest.id }}</span>
                            </div>
                        </div>

                        <!-- SEKSI ARMADA SAYA (MULTI-ARMADA) -->
                        <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <h5 class="font-bold text-xs text-gray-900 dark:text-white">Daftar Armada</h5>
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400">Pilih armada yang sedang dibawa</p>
                                </div>
                                <button
                                    type="button"
                                    @click="showAddVehicleForm = !showAddVehicleForm"
                                    class="text-xs font-semibold px-2.5 py-1 rounded-lg bg-gray-100 dark:bg-[#242931] hover:bg-gray-200 dark:hover:bg-[#2E343D] text-gray-800 dark:text-gray-200 transition flex items-center gap-1"
                                >
                                    <i :class="showAddVehicleForm ? 'ri-close-line' : 'ri-add-line'"></i>
                                    <span>{{ showAddVehicleForm ? 'Batal' : 'Tambah' }}</span>
                                </button>
                            </div>

                            <div
                                v-if="vehicleMsg"
                                class="p-2.5 rounded-lg text-xs font-medium flex items-center gap-2"
                                :class="vehicleMsg.type === 'success' ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30' : 'bg-red-50 dark:bg-red-500/15 text-red-700 dark:text-red-300 border border-red-200 dark:border-red-500/30'"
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
                                    class="flex-1 px-3 py-2 text-xs border border-gray-300 dark:border-[#2E343D] bg-white dark:bg-[#121417] rounded-lg text-gray-900 dark:text-white focus:border-primary focus:ring-1 focus:ring-primary"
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

                            <div v-if="vehicles.length > 0" class="divide-y divide-gray-100 dark:divide-[#262B33] border border-gray-200 dark:border-[#2A3039] rounded-lg overflow-hidden">
                                <div
                                    v-for="v in vehicles"
                                    :key="v.id"
                                    class="px-3 py-2.5 flex items-center justify-between gap-2 text-xs"
                                    :class="v.is_active ? 'bg-primary/5 dark:bg-primary/15' : 'bg-white dark:bg-[#1A1D22]'"
                                >
                                    <div class="flex items-center gap-2 min-w-0">
                                        <i class="ri-truck-line shrink-0" :class="v.is_active ? 'text-primary' : 'text-gray-400'"></i>
                                        <span class="font-semibold text-gray-800 dark:text-gray-100 truncate">{{ v.name }}</span>
                                    </div>
                                    <div class="flex items-center gap-1.5 shrink-0">
                                        <span
                                            v-if="v.is_active"
                                            class="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400"
                                        >
                                            Dipakai
                                        </span>
                                        <button
                                            v-else
                                            type="button"
                                            @click="handleActivateVehicle(v)"
                                            :disabled="activatingVehicleId === v.id"
                                            class="text-[11px] font-semibold px-2.5 py-1 rounded-md bg-gray-100 dark:bg-[#242931] hover:bg-primary hover:text-white text-gray-700 dark:text-gray-200 transition disabled:opacity-50"
                                        >
                                            {{ activatingVehicleId === v.id ? '...' : 'Pakai' }}
                                        </button>
                                        <button
                                            v-if="vehicles.length > 1"
                                            type="button"
                                            @click="handleDeleteVehicle(v)"
                                            :disabled="deletingVehicleId === v.id"
                                            class="w-6 h-6 rounded text-gray-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-500/15 flex items-center justify-center transition disabled:opacity-50"
                                            title="Hapus Armada"
                                        >
                                            <i :class="deletingVehicleId === v.id ? 'ri-loader-4-line animate-spin' : 'ri-delete-bin-line'"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Sub Menu: History, Keuangan, Log, & Mitra -->
                        <div class="bg-white dark:bg-[#1A1D22] rounded-xl border border-gray-200 dark:border-[#2A3039] divide-y divide-gray-100 dark:divide-[#262B33] overflow-hidden">
                            <button
                                type="button"
                                @click="emit('open-history')"
                                class="w-full px-4 py-3.5 hover:bg-gray-50 dark:hover:bg-white/[0.03] flex items-center justify-between gap-3 text-left transition active:scale-[0.99]"
                            >
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="w-9 h-9 rounded-lg bg-sky-500/10 text-sky-600 dark:text-sky-400 flex items-center justify-center shrink-0">
                                        <i class="ri-route-line text-base"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <h5 class="font-bold text-xs text-gray-900 dark:text-white">History Pengiriman</h5>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Riwayat surat tugas &amp; daftar resi</p>
                                    </div>
                                </div>
                                <i class="ri-arrow-right-s-line text-lg text-gray-400 shrink-0"></i>
                            </button>

                            <button
                                type="button"
                                @click="emit('open-finance')"
                                class="w-full px-4 py-3.5 hover:bg-gray-50 dark:hover:bg-white/[0.03] flex items-center justify-between gap-3 text-left transition active:scale-[0.99]"
                            >
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="w-9 h-9 rounded-lg bg-amber-500/10 text-amber-600 dark:text-amber-400 flex items-center justify-center shrink-0">
                                        <i class="ri-wallet-3-line text-base"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <h5 class="font-bold text-xs text-gray-900 dark:text-white">Keuangan (COD &amp; Setoran)</h5>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Tagihan COD di tangan &amp; riwayat setor tunai</p>
                                    </div>
                                </div>
                                <i class="ri-arrow-right-s-line text-lg text-gray-400 shrink-0"></i>
                            </button>

                            <button
                                type="button"
                                @click="emit('open-logs')"
                                class="w-full px-4 py-3.5 hover:bg-gray-50 dark:hover:bg-white/[0.03] flex items-center justify-between gap-3 text-left transition active:scale-[0.99]"
                            >
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="w-9 h-9 rounded-lg bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                                        <i class="ri-history-line text-base"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <h5 class="font-bold text-xs text-gray-900 dark:text-white">Log Aktivitas</h5>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Catatan kemitraan, tugas &amp; setoran COD</p>
                                    </div>
                                </div>
                                <i class="ri-arrow-right-s-line text-lg text-gray-400 shrink-0"></i>
                            </button>

                            <button
                                type="button"
                                @click="emit('open-partnership')"
                                class="w-full px-4 py-3.5 hover:bg-gray-50 dark:hover:bg-white/[0.03] flex items-center justify-between gap-3 text-left transition active:scale-[0.99]"
                            >
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="w-9 h-9 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0">
                                        <i class="ri-building-2-line text-base"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <h5 class="font-bold text-xs text-gray-900 dark:text-white">Ekspedisi Mitra</h5>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">
                                            {{ partnerships.length > 0 ? `${partnerships.length} gudang terdaftar` : 'Scan QR / hubungkan ekspedisi' }}
                                        </p>
                                    </div>
                                </div>
                                <i class="ri-arrow-right-s-line text-lg text-gray-400 shrink-0"></i>
                            </button>

                            <button
                                type="button"
                                @click="openPasswordModal"
                                class="w-full px-4 py-3.5 hover:bg-gray-50 dark:hover:bg-white/[0.03] flex items-center justify-between gap-3 text-left transition active:scale-[0.99]"
                            >
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="w-9 h-9 rounded-lg bg-gray-100 dark:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center shrink-0">
                                        <i class="ri-lock-password-line text-base"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <h5 class="font-bold text-xs text-gray-900 dark:text-white">Ubah Kata Sandi</h5>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Perbarui sandi masuk akun Anda</p>
                                    </div>
                                </div>
                                <i class="ri-arrow-right-s-line text-lg text-gray-400 shrink-0"></i>
                            </button>
                        </div>

                        <!-- Pengaturan Tampilan (Dark / Light / Auto) khusus di Detail Profil -->
                        <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-2.5">
                            <div>
                                <h5 class="font-bold text-xs text-gray-900 dark:text-white">Tampilan Aplikasi</h5>
                                <p class="text-[11px] text-gray-500 dark:text-gray-400">Pilih mode otomatis, terang, atau gelap</p>
                            </div>
                            <div class="grid grid-cols-3 gap-1.5 bg-gray-100 dark:bg-[#121417] p-1 rounded-xl">
                                <button
                                    v-for="opt in [
                                        { key: 'auto', label: 'Otomatis', icon: 'ri-contrast-2-line' },
                                        { key: 'light', label: 'Terang', icon: 'ri-sun-line' },
                                        { key: 'dark', label: 'Gelap', icon: 'ri-moon-line' },
                                    ]"
                                    :key="opt.key"
                                    type="button"
                                    @click="setThemeMode(opt.key)"
                                    class="py-2 px-2 rounded-lg text-[11px] font-semibold flex items-center justify-center gap-1.5 transition"
                                    :class="themeMode === opt.key
                                        ? 'bg-white dark:bg-[#242931] text-gray-900 dark:text-white shadow-sm'
                                        : 'text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200'"
                                >
                                    <i :class="opt.icon"></i>
                                    <span>{{ opt.label }}</span>
                                </button>
                            </div>
                        </div>

                        <!-- Kunci Layar HP / Biometrik Section -->
                        <div class="bg-white dark:bg-[#1A1D22] p-4 rounded-xl border border-gray-200 dark:border-[#2A3039] space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <h5 class="font-bold text-xs text-gray-900 dark:text-white">Kunci Layar HP (Sidik Jari / Wajah / PIN / Pola)</h5>
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400">Masuk cepat tanpa ketik ulang sandi</p>
                                </div>

                                <span
                                    v-if="isBiometricSupported"
                                    class="text-[11px] font-semibold shrink-0"
                                    :class="biometricRegisteredUser ? 'text-emerald-700 dark:text-emerald-400' : 'text-gray-400'"
                                >
                                    {{ biometricRegisteredUser ? 'Aktif' : 'Belum aktif' }}
                                </span>
                                <span v-else class="text-[11px] font-semibold text-amber-600 dark:text-amber-400 shrink-0">
                                    Belum siap
                                </span>
                            </div>

                            <div v-if="biometricMsg" class="p-2.5 rounded-lg text-xs font-medium flex items-center gap-2" :class="biometricMsg.type === 'success' ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30' : 'bg-red-50 dark:bg-red-500/15 text-red-700 dark:text-red-300 border border-red-200 dark:border-red-500/30'">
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
                                    class="w-full py-2 px-3 rounded-lg bg-gray-100 dark:bg-[#242931] hover:bg-red-50 dark:hover:bg-red-500/15 text-gray-700 dark:text-gray-200 hover:text-red-600 font-semibold text-xs flex items-center justify-center gap-1.5 transition"
                                >
                                    <i class="ri-delete-bin-line"></i>
                                    <span>Lepas Kunci HP</span>
                                </button>
                            </template>
                            <p v-else class="text-[11px] text-gray-500 dark:text-gray-400 bg-gray-50 dark:bg-[#121417] border border-gray-200 dark:border-[#2A3039] rounded-lg p-2.5 leading-snug">
                                Aktifkan PIN, Pola, atau Sidik Jari di Pengaturan Keamanan HP (atau buka lewat aplikasi mobile resmi / HTTPS) untuk mengaktifkan login kunci layar.
                            </p>
                        </div>

                        <!-- Aksi Keluar Akun (ringkas & tidak mencolok di bagian paling bawah scroll) -->
                        <div class="pt-2 pb-4 flex justify-center">
                            <button
                                type="button"
                                @click="openLogoutConfirm"
                                class="px-4 py-2 rounded-lg text-[11px] font-medium text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300 hover:bg-gray-200/60 dark:hover:bg-white/5 flex items-center gap-1.5 transition"
                            >
                                <i class="ri-logout-box-r-line text-xs"></i>
                                <span>Keluar Akun</span>
                            </button>
                        </div>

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
                <div class="bg-white dark:bg-[#1A1D22] w-full max-w-xs rounded-3xl p-6 shadow-2xl border border-gray-100 dark:border-[#2A3039] text-center space-y-4 animate-fadeIn">
                    <div class="w-14 h-14 mx-auto rounded-2xl bg-red-50 dark:bg-red-500/15 border border-red-100 dark:border-red-500/25 text-red-600 dark:text-red-400 flex items-center justify-center text-2xl shadow-inner">
                        <i class="ri-logout-box-r-line"></i>
                    </div>

                    <div class="space-y-1.5">
                        <h4 class="text-base font-black text-gray-900 dark:text-white">Keluar dari Aplikasi?</h4>
                        <p class="text-xs text-gray-500 dark:text-gray-400 leading-relaxed">
                            Anda harus masuk kembali menggunakan kata sandi atau kunci layar HP untuk melanjutkan tugas.
                        </p>
                    </div>

                    <div class="flex gap-2.5 pt-1">
                        <button
                            type="button"
                            @click="showLogoutConfirm = false"
                            :disabled="isLoggingOut"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-gray-100 dark:bg-[#242931] hover:bg-gray-200 dark:hover:bg-[#2E343D] text-gray-700 dark:text-gray-200 font-bold text-xs transition disabled:opacity-50"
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

        <!-- MODAL KONFIRMASI LEPAS KUNCI LAYAR -->
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="showBiometricRemoveConfirm"
                class="fixed inset-0 z-[260] flex items-center justify-center p-5 bg-black/70 backdrop-blur-sm"
                @click.self="!isRemovingBiometric && (showBiometricRemoveConfirm = false)"
            >
                <div class="bg-white dark:bg-[#1A1D22] w-full max-w-xs rounded-3xl p-6 shadow-2xl border border-gray-100 dark:border-[#2A3039] text-center space-y-4 animate-fadeIn">
                    <div class="w-12 h-12 mx-auto rounded-2xl bg-amber-50 dark:bg-amber-500/15 border border-amber-100 dark:border-amber-500/25 text-amber-600 dark:text-amber-400 flex items-center justify-center text-2xl">
                        <i class="ri-fingerprint-line"></i>
                    </div>
                    <div class="space-y-1.5">
                        <h4 class="text-base font-black text-gray-900 dark:text-white">Lepas Kunci Layar HP?</h4>
                        <p class="text-xs text-gray-500 dark:text-gray-400 leading-relaxed">
                            Anda tetap bisa masuk kembali menggunakan nomor WhatsApp dan kata sandi.
                        </p>
                    </div>
                    <div class="flex gap-2.5 pt-1">
                        <button
                            type="button"
                            @click="showBiometricRemoveConfirm = false"
                            :disabled="isRemovingBiometric"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-gray-100 dark:bg-[#242931] hover:bg-gray-200 dark:hover:bg-[#2E343D] text-gray-700 dark:text-gray-200 font-bold text-xs transition disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            @click="confirmRemoveBiometric"
                            :disabled="isRemovingBiometric"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-bold text-xs transition flex items-center justify-center gap-1.5 disabled:opacity-75"
                        >
                            <i v-if="isRemovingBiometric" class="ri-loader-4-line animate-spin"></i>
                            <span>Ya, Lepas</span>
                        </button>
                    </div>
                </div>
            </div>
        </Transition>

        <!-- MODAL UBAH KATA SANDI -->
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="showPasswordModal"
                class="fixed inset-0 z-[260] flex items-center justify-center p-4 bg-black/70 backdrop-blur-sm"
                @click.self="closePasswordModal"
            >
                <form
                    @submit.prevent="submitPasswordUpdate"
                    class="bg-white dark:bg-[#1A1D22] w-full max-w-sm rounded-3xl p-5 shadow-2xl border border-gray-100 dark:border-[#2A3039] space-y-4 animate-fadeIn"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5">
                            <div class="w-9 h-9 rounded-xl bg-primary/10 text-primary flex items-center justify-center text-lg">
                                <i class="ri-lock-password-line"></i>
                            </div>
                            <div>
                                <h4 class="font-bold text-sm text-gray-900 dark:text-white">Ubah Kata Sandi</h4>
                                <p class="text-[11px] text-gray-500 dark:text-gray-400">Masukkan sandi lama dan sandi baru</p>
                            </div>
                        </div>
                        <button
                            type="button"
                            @click="closePasswordModal"
                            :disabled="isUpdatingPassword"
                            class="w-8 h-8 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-400 flex items-center justify-center"
                        >
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>

                    <div
                        v-if="passwordMsg"
                        class="p-2.5 rounded-xl text-xs font-medium flex items-center gap-2"
                        :class="passwordMsg.type === 'success'
                            ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30'
                            : 'bg-red-50 dark:bg-red-500/15 text-red-700 dark:text-red-300 border border-red-200 dark:border-red-500/30'"
                    >
                        <i :class="passwordMsg.type === 'success' ? 'ri-checkbox-circle-fill' : 'ri-error-warning-fill'"></i>
                        <span>{{ passwordMsg.text }}</span>
                    </div>

                    <div class="space-y-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-gray-600 dark:text-gray-300 mb-1">Kata Sandi Saat Ini</label>
                            <div class="relative">
                                <input
                                    v-model="passwordForm.current_password"
                                    :type="showPwdCurrent ? 'text' : 'password'"
                                    autocomplete="current-password"
                                    placeholder="Masukkan sandi saat ini"
                                    class="w-full px-3 py-2.5 pr-9 rounded-xl border border-gray-200 dark:border-[#2E343D] bg-white dark:bg-[#121417] text-xs text-gray-900 dark:text-white focus:border-primary focus:ring-1 focus:ring-primary"
                                />
                                <button
                                    type="button"
                                    @click="showPwdCurrent = !showPwdCurrent"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200"
                                >
                                    <i :class="showPwdCurrent ? 'ri-eye-off-line' : 'ri-eye-line'"></i>
                                </button>
                            </div>
                            <p v-if="passwordErrors.current_password" class="text-[11px] text-red-600 dark:text-red-400 mt-1">{{ passwordErrors.current_password }}</p>
                        </div>

                        <div>
                            <label class="block text-[11px] font-semibold text-gray-600 dark:text-gray-300 mb-1">Kata Sandi Baru</label>
                            <div class="relative">
                                <input
                                    v-model="passwordForm.password"
                                    :type="showPwdNew ? 'text' : 'password'"
                                    autocomplete="new-password"
                                    placeholder="Minimal 8 karakter"
                                    class="w-full px-3 py-2.5 pr-9 rounded-xl border border-gray-200 dark:border-[#2E343D] bg-white dark:bg-[#121417] text-xs text-gray-900 dark:text-white focus:border-primary focus:ring-1 focus:ring-primary"
                                />
                                <button
                                    type="button"
                                    @click="showPwdNew = !showPwdNew"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200"
                                >
                                    <i :class="showPwdNew ? 'ri-eye-off-line' : 'ri-eye-line'"></i>
                                </button>
                            </div>
                            <p v-if="passwordErrors.password" class="text-[11px] text-red-600 dark:text-red-400 mt-1">{{ passwordErrors.password }}</p>
                        </div>

                        <div>
                            <label class="block text-[11px] font-semibold text-gray-600 dark:text-gray-300 mb-1">Ulangi Kata Sandi Baru</label>
                            <input
                                v-model="passwordForm.password_confirmation"
                                :type="showPwdNew ? 'text' : 'password'"
                                autocomplete="new-password"
                                placeholder="Ketik ulang sandi baru"
                                class="w-full px-3 py-2.5 rounded-xl border border-gray-200 dark:border-[#2E343D] bg-white dark:bg-[#121417] text-xs text-gray-900 dark:text-white focus:border-primary focus:ring-1 focus:ring-primary"
                            />
                            <p v-if="passwordErrors.password_confirmation" class="text-[11px] text-red-600 dark:text-red-400 mt-1">{{ passwordErrors.password_confirmation }}</p>
                        </div>
                    </div>

                    <div class="flex gap-2.5 pt-1">
                        <button
                            type="button"
                            @click="closePasswordModal"
                            :disabled="isUpdatingPassword"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-gray-100 dark:bg-[#242931] hover:bg-gray-200 dark:hover:bg-[#2E343D] text-gray-700 dark:text-gray-200 font-bold text-xs transition disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="isUpdatingPassword"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-primary hover:bg-primaryDark text-white font-bold text-xs transition flex items-center justify-center gap-1.5 disabled:opacity-75"
                        >
                            <i v-if="isUpdatingPassword" class="ri-loader-4-line animate-spin"></i>
                            <span>{{ isUpdatingPassword ? 'Menyimpan...' : 'Simpan Sandi' }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </Transition>

        <!-- MODAL CROP FOTO PROFIL -->
        <DriverAvatarCropModal
            :show="isCropModalOpen"
            :source="pendingCropSource"
            :is-uploading="isUploadingAvatar"
            @close="closeCropModal"
            @confirm="handleCropConfirmed"
        />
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
