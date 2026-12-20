<script setup>
import { ref, onUnmounted, nextTick } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import InputError from '@/Components/InputError.vue';
import BarcodeScanner from '@/Components/BarcodeScanner.vue';
import { Capacitor } from '@capacitor/core';
import { Camera, CameraResultType, CameraSource, CameraDirection } from '@capacitor/camera';
import { BarcodeScanner as NativeBarcodeScanner, BarcodeFormat } from '@capacitor-mlkit/barcode-scanning';
import { stopAllActiveCameraStreams } from '@/Composables/useCameraManager';

const props = defineProps({
    pairingToken: { type: String, default: null },
    expedition: { type: Object, default: null },
});

const form = useForm({
    name: '',
    phone: '',
    nik: '',
    ktp_photo: null,
    selfie_photo: null,
    vehicle_name: '',
    extra_vehicles: [],
    role: 'DRIVER_LINTAS',
    password: '',
    password_confirmation: '',
    pairing_token: props.pairingToken || '',
});

const matchedExpedition = ref(props.expedition || null);
const pairingInput = ref(props.pairingToken || '');
const isLookingUpExpedition = ref(false);
const pairingLookupError = ref('');
const isQrScannerOpen = ref(false);

const lookupExpeditionCode = async (rawCode) => {
    const code = (rawCode ?? pairingInput.value).trim();
    pairingLookupError.value = '';
    form.clearErrors('pairing_token');

    if (!code) {
        matchedExpedition.value = null;
        form.pairing_token = '';
        return;
    }

    try {
        isLookingUpExpedition.value = true;
        const res = await axios.get('/api/driver/lookup-expedition', {
            params: { token: code },
        });
        if (res.data?.expedition) {
            matchedExpedition.value = res.data.expedition;
            form.pairing_token = res.data.expedition.partnership_token || code;
            pairingInput.value = form.pairing_token;
        }
    } catch (err) {
        matchedExpedition.value = null;
        form.pairing_token = code;
        pairingLookupError.value = err.response?.data?.message || 'Kode atau QR Ekspedisi tidak ditemukan.';
    } finally {
        isLookingUpExpedition.value = false;
    }
};

const clearMatchedExpedition = () => {
    matchedExpedition.value = null;
    pairingInput.value = '';
    form.pairing_token = '';
    pairingLookupError.value = '';
    form.clearErrors('pairing_token');
};

const openExpeditionQrScanner = async () => {
    pairingLookupError.value = '';

    if (Capacitor.isNativePlatform()) {
        try {
            const perm = await NativeBarcodeScanner.checkPermissions();
            if (perm.camera !== 'granted') {
                const req = await NativeBarcodeScanner.requestPermissions();
                if (req.camera !== 'granted' && req.camera !== 'limited') {
                    pairingLookupError.value = 'Izin kamera ditolak. Harap izinkan akses kamera di pengaturan HP.';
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
                    await lookupExpeditionCode(scannedCode);
                }
            }
            return;
        } catch (err) {
            const errMsg = (err?.message || '').toLowerCase();
            if (errMsg.includes('cancel') || errMsg.includes('canceled') || errMsg.includes('cancelled') || errMsg.includes('dismissed') || errMsg.includes('abort')) {
                return;
            }
        }
    }

    isQrScannerOpen.value = true;
};

const onExpeditionQrScanned = (scannedText) => {
    isQrScannerOpen.value = false;
    lookupExpeditionCode(scannedText);
};

const ktpPreviewUrl = ref('');
const selfiePreviewUrl = ref('');
const kycClientError = ref('');

// Guided Camera Modal (Aktif untuk Native APK maupun Web / Browser agar bingkai pemandu selalu tampil)
const showSelfieGuide = ref(false);
const activeCameraType = ref(null); // 'ktp' | 'selfie' | null
const videoRef = ref(null);
const cameraStream = ref(null);
const cameraError = ref('');
const isCameraLoading = ref(false);
const isCapturing = ref(false);

const dataUrlToFile = (dataUrl, filename) => {
    const arr = dataUrl.split(',');
    const mimeMatch = arr[0].match(/:(.*?);/);
    const mime = mimeMatch ? mimeMatch[1] : 'image/jpeg';
    const bstr = atob(arr[1]);
    let n = bstr.length;
    const u8arr = new Uint8Array(n);
    while (n--) {
        u8arr[n] = bstr.charCodeAt(n);
    }
    return new File([u8arr], filename, { type: mime });
};

const assignKycPhoto = (type, file, previewUrl) => {
    kycClientError.value = '';
    if (type === 'ktp') {
        form.ktp_photo = file;
        ktpPreviewUrl.value = previewUrl;
    } else {
        form.selfie_photo = file;
        selfiePreviewUrl.value = previewUrl;
    }
};

const stopWebCamera = () => {
    if (cameraStream.value) {
        cameraStream.value.getTracks().forEach(t => {
            t.stop();
            t.enabled = false;
        });
        cameraStream.value = null;
    }
    if (videoRef.value) {
        videoRef.value.srcObject = null;
    }
    stopAllActiveCameraStreams();
    activeCameraType.value = null;
    cameraError.value = '';
    isCameraLoading.value = false;
};

const openNativeFallbackCamera = async (type) => {
    if (!type) return;
    if (Capacitor.isNativePlatform()) {
        try {
            isCapturing.value = true;
            const photo = await Camera.getPhoto({
                quality: 82,
                width: 1280,
                allowEditing: false,
                resultType: CameraResultType.DataUrl,
                source: CameraSource.Camera,
                direction: type === 'selfie' ? CameraDirection.Front : CameraDirection.Rear,
            });
            if (photo?.dataUrl) {
                const file = dataUrlToFile(photo.dataUrl, `${type}-${Date.now()}.jpg`);
                assignKycPhoto(type, file, photo.dataUrl);
                stopWebCamera();
            }
        } catch (err) {
            const msg = (err?.message || '').toLowerCase();
            if (!msg.includes('cancel') && !msg.includes('dismiss')) {
                cameraError.value = 'Gagal membuka kamera HP. Silakan cek izin kamera di pengaturan.';
            }
        } finally {
            isCapturing.value = false;
        }
    }
};

const startWebCamera = async (type) => {
    if (cameraStream.value) {
        cameraStream.value.getTracks().forEach(t => t.stop());
        cameraStream.value = null;
    }
    stopAllActiveCameraStreams();

    activeCameraType.value = type;
    cameraError.value = '';
    isCameraLoading.value = true;

    await nextTick();

    if (Capacitor.isNativePlatform()) {
        try {
            const perm = await Camera.checkPermissions();
            if (perm.camera !== 'granted' && perm.camera !== 'limited') {
                const req = await Camera.requestPermissions({ permissions: ['camera'] });
                if (req.camera !== 'granted' && req.camera !== 'limited') {
                    isCameraLoading.value = false;
                    cameraError.value = 'Izin kamera ditolak. Harap izinkan akses kamera di pengaturan HP.';
                    return;
                }
            }
        } catch (permErr) {
            try {
                await NativeBarcodeScanner.requestPermissions();
            } catch (e) {}
        }
    }

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        isCameraLoading.value = false;
        cameraError.value = 'Kamera langsung tidak didukung di perangkat ini. Gunakan tombol Kamera HP di bawah.';
        return;
    }

    const facingMode = type === 'selfie' ? 'user' : 'environment';
    let stream = null;

    try {
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode,
                    width: { ideal: 1280 },
                    height: { ideal: 960 },
                },
                audio: false,
            });
        } catch (constraintErr) {
            stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode },
                audio: false,
            });
        }

        // Jika modal sudah ditutup sebelum stream siap, segera matikan stream
        if (activeCameraType.value !== type) {
            stream.getTracks().forEach(t => t.stop());
            return;
        }

        cameraStream.value = stream;
        if (videoRef.value) {
            videoRef.value.srcObject = stream;
            await videoRef.value.play().catch(() => {});
        }
        isCameraLoading.value = false;
    } catch (err) {
        isCameraLoading.value = false;
        cameraError.value = 'Kamera langsung tidak dapat diakses. Pastikan izin kamera aktif atau gunakan tombol Kamera HP di bawah.';
    }
};

const snapWebPhoto = () => {
    if (!videoRef.value || !activeCameraType.value || !videoRef.value.videoWidth) return;
    const video = videoRef.value;
    const canvas = document.createElement('canvas');
    const w = video.videoWidth || 960;
    const h = video.videoHeight || 720;
    canvas.width = w;
    canvas.height = h;
    const ctx = canvas.getContext('2d');
    if (activeCameraType.value === 'selfie') {
        ctx.translate(w, 0);
        ctx.scale(-1, 1);
    }
    ctx.drawImage(video, 0, 0, w, h);

    const dataUrl = canvas.toDataURL('image/jpeg', 0.85);
    const filename = `${activeCameraType.value}-${Date.now()}.jpg`;
    const file = dataUrlToFile(dataUrl, filename);
    assignKycPhoto(activeCameraType.value, file, dataUrl);
    stopWebCamera();
};

const handleFallbackFileInput = (type, event) => {
    const file = event.target.files?.[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = (e) => {
        assignKycPhoto(type, file, e.target.result);
        stopWebCamera();
    };
    reader.readAsDataURL(file);
};

const launchCameraForType = async (type) => {
    kycClientError.value = '';
    showSelfieGuide.value = false;
    await startWebCamera(type);
};

const captureKycPhoto = async (type) => {
    kycClientError.value = '';
    if (type === 'selfie') {
        showSelfieGuide.value = true;
        return;
    }

    await launchCameraForType(type);
};

onUnmounted(() => {
    stopWebCamera();
});

const addExtraVehicleField = () => {
    form.extra_vehicles.push('');
};

const removeExtraVehicleField = (index) => {
    form.extra_vehicles.splice(index, 1);
};

const showPassword = ref(false);

const submit = () => {
    if (!form.ktp_photo || !form.selfie_photo) {
        kycClientError.value = 'Harap ambil Foto KTP/SIM dan Selfie Pegang KTP menggunakan kamera sebelum mendaftar.';
        return;
    }

    if (pairingInput.value.trim() && !form.pairing_token) {
        form.pairing_token = pairingInput.value.trim();
    }

    form.post(route('register.driver.store'), {
        forceFormData: true,
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <Head title="Daftar Supir Baru - Jepara Cargo" />

    <div class="min-h-screen bg-white text-gray-900 font-sans flex flex-col">
        <!-- Sticky Native Top Bar -->
        <header
            class="sticky top-0 z-20 bg-white border-b border-gray-200 px-4 pb-3 flex items-center gap-3"
            style="padding-top: calc(35px + 0.65rem);"
        >
            <Link
                :href="route('driver.login')"
                class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 text-gray-800 flex items-center justify-center shrink-0"
                aria-label="Kembali"
            >
                <i class="ri-arrow-left-line text-xl"></i>
            </Link>
            <div class="min-w-0">
                <h1 class="text-base font-bold text-gray-900 leading-tight">Daftar Supir Baru</h1>
                <p v-if="matchedExpedition" class="text-[11px] text-emerald-700 font-medium truncate">Mitra {{ matchedExpedition.name }}</p>
                <p v-else class="text-[11px] text-gray-500 truncate">Supir Independen / Mitra Ekspedisi</p>
            </div>
        </header>

        <div class="w-full max-w-md mx-auto px-5 py-5 flex-1">
            <form @submit.prevent="submit" class="space-y-4">

                    <!-- Tujuan Ekspedisi (Scan QR / Kode atau Independen) -->
                    <div class="p-3.5 rounded-xl border border-gray-200 bg-gray-50/70 space-y-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-bold text-gray-900">Kode / QR Ekspedisi</span>
                            <span class="text-[10px] font-semibold px-2 py-0.5 rounded-md bg-white border border-gray-200 text-gray-600">
                                {{ matchedExpedition ? 'Mitra Ekspedisi' : 'Opsional' }}
                            </span>
                        </div>

                        <div v-if="matchedExpedition" class="flex items-center justify-between gap-2 p-2.5 rounded-lg bg-emerald-50 border border-emerald-200">
                            <div class="flex items-center gap-2 min-w-0">
                                <i class="ri-building-2-fill text-emerald-600 text-base shrink-0"></i>
                                <div class="min-w-0">
                                    <p class="text-xs font-bold text-emerald-900 truncate">{{ matchedExpedition.name }}</p>
                                    <p class="text-[10px] text-emerald-700 leading-snug">Persetujuan akan dikirim ke admin ekspedisi ini.</p>
                                </div>
                            </div>
                            <button
                                v-if="!props.expedition"
                                type="button"
                                @click="clearMatchedExpedition"
                                class="text-[11px] font-semibold text-gray-600 hover:text-red-600 px-2 py-1 rounded bg-white border border-gray-200 shrink-0"
                            >
                                Hapus
                            </button>
                        </div>

                        <template v-else>
                            <div class="flex gap-1.5">
                                <input
                                    type="text"
                                    v-model="pairingInput"
                                    @input="form.pairing_token = pairingInput.trim(); pairingLookupError = ''; form.clearErrors('pairing_token')"
                                    @keyup.enter.prevent="lookupExpeditionCode()"
                                    placeholder="Kode ekspedisi (cth: EXP-XXXX)"
                                    class="flex-1 min-w-0 px-3 py-2 bg-white border border-gray-300 rounded-lg text-xs font-mono uppercase text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                                />
                                <button
                                    type="button"
                                    @click="lookupExpeditionCode()"
                                    :disabled="!pairingInput.trim() || isLookingUpExpedition"
                                    class="px-3 py-2 rounded-lg bg-gray-900 hover:bg-black text-white text-xs font-semibold transition disabled:opacity-50 shrink-0"
                                >
                                    <i v-if="isLookingUpExpedition" class="ri-loader-4-line animate-spin"></i>
                                    <span v-else>Cek</span>
                                </button>
                                <button
                                    type="button"
                                    @click="openExpeditionQrScanner"
                                    class="px-3 py-2 rounded-lg bg-white hover:bg-gray-100 border border-gray-300 text-gray-800 text-xs font-semibold flex items-center gap-1 transition shrink-0"
                                    title="Scan QR Poster Ekspedisi"
                                >
                                    <i class="ri-qr-scan-2-line text-sm"></i>
                                    <span>Scan</span>
                                </button>
                            </div>
                            <p class="text-[11px] text-gray-500 leading-snug">
                                Punya kode/QR dari gudang ekspedisi? Scan atau ketik di atas. Kosongkan jika mendaftar mandiri (diverifikasi oleh <b>Super Admin</b>).
                            </p>
                        </template>

                        <InputError :message="pairingLookupError || form.errors.pairing_token" />
                    </div>

                    <!-- Nama Lengkap -->
                    <div class="space-y-1.5">
                        <label for="name" class="block text-xs font-semibold text-gray-700">Nama Lengkap Sesuai KTP</label>
                        <input
                            id="name"
                            type="text"
                            v-model="form.name"
                            required
                            placeholder="Contoh: Bambang Sudiro"
                            class="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                        />
                        <InputError :message="form.errors.name" />
                    </div>

                    <!-- Nomor WhatsApp -->
                    <div class="space-y-1.5">
                        <label for="phone" class="block text-xs font-semibold text-gray-700">No. WhatsApp / HP</label>
                        <input
                            id="phone"
                            type="tel"
                            v-model="form.phone"
                            required
                            placeholder="08xxxxxxxxxx"
                            class="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                        />
                        <InputError :message="form.errors.phone" />
                    </div>

                    <!-- Verifikasi Identitas (NIK + Foto KTP + Selfie Wajah) -->
                    <div class="space-y-3 pt-2 border-t border-gray-100">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold text-gray-900">Identitas & Foto</span>
                            <span class="text-[11px] font-medium text-gray-500">Kamera langsung</span>
                        </div>

                        <div class="space-y-1.5">
                            <label for="nik" class="block text-xs font-semibold text-gray-700">NIK (KTP) / No. SIM</label>
                            <input
                                id="nik"
                                type="text"
                                inputmode="numeric"
                                v-model="form.nik"
                                required
                                maxlength="32"
                                placeholder="332001xxxxxxxxxx"
                                class="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary font-mono"
                            />
                            <InputError :message="form.errors.nik" />
                        </div>

                        <div class="grid grid-cols-2 gap-2.5">
                            <div class="space-y-1">
                                <button
                                    type="button"
                                    @click="captureKycPhoto('ktp')"
                                    :disabled="isCapturing"
                                    class="w-full aspect-[4/3] rounded-lg border overflow-hidden flex flex-col items-center justify-center gap-1 transition relative"
                                    :class="ktpPreviewUrl ? 'border-emerald-500 bg-gray-100' : 'border-dashed border-gray-300 bg-gray-50 hover:bg-gray-100'"
                                >
                                    <img v-if="ktpPreviewUrl" :src="ktpPreviewUrl" alt="Foto KTP" class="w-full h-full object-cover" />
                                    <template v-else>
                                        <i class="ri-bank-card-2-line text-xl text-gray-600"></i>
                                        <span class="text-xs font-semibold text-gray-800">Foto KTP / SIM</span>
                                        <span class="text-[11px] text-gray-400">Ketuk kamera</span>
                                    </template>
                                    <span v-if="ktpPreviewUrl" class="absolute bottom-1.5 right-1.5 px-2 py-0.5 rounded bg-black/75 text-[10px] font-semibold text-white">
                                        Ulang
                                    </span>
                                </button>
                                <InputError :message="form.errors.ktp_photo" />
                            </div>

                            <div class="space-y-1">
                                <button
                                    type="button"
                                    @click="captureKycPhoto('selfie')"
                                    :disabled="isCapturing"
                                    class="w-full aspect-[4/3] rounded-lg border overflow-hidden flex flex-col items-center justify-center gap-1 transition relative"
                                    :class="selfiePreviewUrl ? 'border-emerald-500 bg-gray-100' : 'border-dashed border-gray-300 bg-gray-50 hover:bg-gray-100'"
                                >
                                    <img v-if="selfiePreviewUrl" :src="selfiePreviewUrl" alt="Selfie Pegang KTP" class="w-full h-full object-cover" />
                                    <template v-else>
                                        <i class="ri-user-smile-line text-xl text-gray-600"></i>
                                        <span class="text-xs font-semibold text-gray-800">Selfie Pegang KTP</span>
                                        <span class="text-[11px] text-gray-400">Wajah & KTP terlihat</span>
                                    </template>
                                    <span v-if="selfiePreviewUrl" class="absolute bottom-1.5 right-1.5 px-2 py-0.5 rounded bg-black/75 text-[10px] font-semibold text-white">
                                        Ulang
                                    </span>
                                </button>
                                <InputError :message="form.errors.selfie_photo" />
                            </div>
                        </div>

                        <p v-if="kycClientError" class="text-xs text-red-600 font-medium flex items-center gap-1.5">
                            <i class="ri-error-warning-fill shrink-0"></i>
                            <span>{{ kycClientError }}</span>
                        </p>
                    </div>

                    <!-- Jenis & Plat Nomor Truk -->
                    <div class="space-y-2 pt-2 border-t border-gray-100">
                        <div class="flex items-center justify-between">
                            <label for="vehicle_name" class="block text-xs font-semibold text-gray-700">Armada & Plat Nomor</label>
                            <button
                                type="button"
                                @click="addExtraVehicleField"
                                class="text-xs font-semibold text-primary hover:underline flex items-center gap-1"
                            >
                                <i class="ri-add-line"></i> Tambah Armada
                            </button>
                        </div>
                        <input
                            id="vehicle_name"
                            type="text"
                            v-model="form.vehicle_name"
                            required
                            placeholder="Contoh: K 8921 CL - Canter Box"
                            class="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                        />
                        <div v-for="(extra, idx) in form.extra_vehicles" :key="idx" class="flex items-center gap-2">
                            <input
                                type="text"
                                v-model="form.extra_vehicles[idx]"
                                :placeholder="`Armada #${idx + 2}`"
                                class="flex-1 px-3.5 py-2 bg-white border border-gray-300 rounded-lg text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                            />
                            <button
                                type="button"
                                @click="removeExtraVehicleField(idx)"
                                class="p-2 rounded-lg border border-gray-200 text-gray-400 hover:text-red-600 hover:bg-red-50 transition"
                                title="Hapus"
                            >
                                <i class="ri-close-line"></i>
                            </button>
                        </div>
                        <InputError :message="form.errors.vehicle_name" />
                    </div>

                    <!-- Pilihan Tugas -->
                    <div class="space-y-1.5">
                        <label class="block text-xs font-semibold text-gray-700">Jenis Tugas</label>
                        <div class="grid grid-cols-2 gap-2">
                            <button
                                type="button"
                                @click="form.role = 'DRIVER_LINTAS'"
                                class="p-3 rounded-lg border text-left transition"
                                :class="form.role === 'DRIVER_LINTAS' ? 'bg-primary/5 border-primary text-gray-900' : 'bg-white border-gray-200 text-gray-600 hover:border-gray-300'"
                            >
                                <p class="text-xs font-bold text-gray-900">Supir Pengantaran</p>
                                <p class="text-[11px] text-gray-500 mt-0.5 leading-snug">Antar ke gudang / konsumen</p>
                            </button>

                            <button
                                type="button"
                                @click="form.role = 'DRIVER_PICKUP'"
                                class="p-3 rounded-lg border text-left transition"
                                :class="form.role === 'DRIVER_PICKUP' ? 'bg-primary/5 border-primary text-gray-900' : 'bg-white border-gray-200 text-gray-600 hover:border-gray-300'"
                            >
                                <p class="text-xs font-bold text-gray-900">Supir Jemput</p>
                                <p class="text-[11px] text-gray-500 mt-0.5 leading-snug">Jemput barang di toko</p>
                            </button>
                        </div>
                    </div>

                    <!-- Kata Sandi / PIN -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-gray-100">
                        <div class="space-y-1.5">
                            <label for="password" class="block text-xs font-semibold text-gray-700">Kata Sandi / PIN</label>
                            <div class="relative">
                                <input
                                    id="password"
                                    :type="showPassword ? 'text' : 'password'"
                                    v-model="form.password"
                                    required
                                    placeholder="Minimal 6 karakter"
                                    class="w-full px-3.5 pr-9 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary font-mono"
                                />
                                <button
                                    type="button"
                                    @click="showPassword = !showPassword"
                                    class="absolute right-2.5 top-2.5 text-gray-400 hover:text-gray-700"
                                >
                                    <i :class="showPassword ? 'ri-eye-off-line' : 'ri-eye-line'"></i>
                                </button>
                            </div>
                            <InputError :message="form.errors.password" />
                        </div>

                        <div class="space-y-1.5">
                            <label for="password_confirmation" class="block text-xs font-semibold text-gray-700">Ulangi Sandi</label>
                            <input
                                id="password_confirmation"
                                :type="showPassword ? 'text' : 'password'"
                                v-model="form.password_confirmation"
                                required
                                placeholder="Ketik ulang"
                                class="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary font-mono"
                            />
                        </div>
                    </div>

                    <!-- Tombol Submit -->
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="w-full py-3 px-4 rounded-xl bg-primary hover:bg-primaryDark text-white font-bold text-sm flex items-center justify-center gap-2 active:scale-[0.99] transition disabled:opacity-50"
                    >
                        <i v-if="form.processing" class="ri-loader-4-line animate-spin"></i>
                        <span>{{ form.processing ? 'Mendaftar...' : 'Daftar Sekarang' }}</span>
                    </button>

                </form>

                <!-- Footer Tautan -->
                <div class="pt-5 pb-6 text-center">
                    <p class="text-sm text-gray-500">
                        Sudah punya akun?
                        <Link :href="route('driver.login')" class="text-primary font-bold ml-1">
                            Masuk
                        </Link>
                    </p>
                </div>
            </div>

        <!-- Panduan Posisi Sebelum Foto Pegang KTP -->
        <div
            v-if="showSelfieGuide"
            class="fixed inset-0 z-50 bg-black/60 flex items-end sm:items-center justify-center p-4"
            @click.self="showSelfieGuide = false"
        >
            <div class="bg-white w-full max-w-sm rounded-xl p-5 space-y-4 border border-gray-200">
                <div class="flex items-center justify-between">
                    <h4 class="text-sm font-bold text-gray-900">Panduan Selfie Pegang KTP</h4>
                    <button
                        type="button"
                        @click="showSelfieGuide = false"
                        class="w-8 h-8 rounded-lg hover:bg-gray-100 text-gray-500 flex items-center justify-center"
                    >
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>

                <!-- Ilustrasi Sederhana Wajah + KTP -->
                <div class="bg-[#F5F6F8] border border-gray-200 rounded-xl p-4 flex flex-col items-center gap-2">
                    <div class="w-16 h-20 rounded-full border-2 border-dashed border-emerald-600 bg-white flex flex-col items-center justify-center text-emerald-700">
                        <i class="ri-user-smile-line text-2xl"></i>
                        <span class="text-[9px] font-bold">WAJAH</span>
                    </div>
                    <div class="w-28 h-16 rounded-lg border-2 border-dashed border-primary bg-white flex items-center justify-center gap-1.5 text-primary px-2">
                        <i class="ri-bank-card-2-line text-lg"></i>
                        <span class="text-[10px] font-bold">KTP / SIM</span>
                    </div>
                </div>

                <ul class="text-xs text-gray-600 space-y-1.5">
                    <li class="flex items-start gap-2">
                        <i class="ri-check-line text-emerald-600 font-bold mt-0.5"></i>
                        <span>Pegang KTP di bawah dagu, <b>jangan menutupi wajah</b>.</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <i class="ri-check-line text-emerald-600 font-bold mt-0.5"></i>
                        <span>Pastikan wajah dan KTP terlihat terang dan tidak buram.</span>
                    </li>
                </ul>

                <button
                    type="button"
                    @click="launchCameraForType('selfie')"
                    class="w-full py-3 px-4 rounded-xl bg-primary hover:bg-primaryDark text-white font-bold text-sm flex items-center justify-center gap-2 transition"
                >
                    <i class="ri-camera-line text-base"></i>
                    <span>Buka Kamera Depan</span>
                </button>
            </div>
        </div>

        <!-- Guided Camera Overlay Modal (Aktif di APK & Browser Web) -->
        <div
            v-if="activeCameraType"
            class="fixed inset-0 z-50 bg-[#121417] flex flex-col justify-between px-4 pb-6"
            style="padding-top: calc(35px + 0.75rem);"
        >
            <div class="flex items-center justify-between text-white shrink-0">
                <button
                    type="button"
                    @click="stopWebCamera"
                    class="w-10 h-10 rounded-xl bg-[#1D2127] hover:bg-[#262B33] border border-[#2E343D] flex items-center justify-center"
                >
                    <i class="ri-arrow-left-line text-xl"></i>
                </button>
                <div class="text-center">
                    <p class="text-sm font-bold">
                        {{ activeCameraType === 'ktp' ? 'Foto KTP / SIM' : 'Selfie Pegang KTP' }}
                    </p>
                    <p class="text-[11px] text-gray-300">
                        {{ activeCameraType === 'ktp' ? 'Posisikan KTP tepat di dalam bingkai' : 'Posisikan wajah di lingkaran & KTP di kotak bawah' }}
                    </p>
                </div>
                <div class="w-10"></div>
            </div>

            <div class="relative flex-1 min-h-0 my-3 rounded-2xl overflow-hidden bg-black flex items-center justify-center">
                <template v-if="!cameraError">
                    <video
                        ref="videoRef"
                        autoplay
                        playsinline
                        muted
                        class="absolute inset-0 w-full h-full object-cover z-0"
                        :class="{ '-scale-x-100': activeCameraType === 'selfie' }"
                    ></video>

                    <!-- Loading Kamera -->
                    <div
                        v-if="isCameraLoading"
                        class="absolute inset-0 z-30 bg-black/70 flex flex-col items-center justify-center gap-2 text-white pointer-events-none"
                    >
                        <i class="ri-loader-4-line text-2xl animate-spin text-emerald-400"></i>
                        <span class="text-xs text-gray-300 font-medium">Menyiapkan kamera...</span>
                    </div>

                    <!-- Bingkai Panduan KTP -->
                    <div
                        v-if="activeCameraType === 'ktp'"
                        class="relative z-20 w-[88%] max-w-sm aspect-[1.586/1] rounded-2xl border-2 border-white/90 shadow-[0_0_0_9999px_rgba(0,0,0,0.6)] pointer-events-none flex flex-col justify-between p-3"
                    >
                        <!-- Sudut Bingkai -->
                        <span class="absolute -top-0.5 -left-0.5 w-6 h-6 border-t-4 border-l-4 border-emerald-400 rounded-tl-xl"></span>
                        <span class="absolute -top-0.5 -right-0.5 w-6 h-6 border-t-4 border-r-4 border-emerald-400 rounded-tr-xl"></span>
                        <span class="absolute -bottom-0.5 -left-0.5 w-6 h-6 border-b-4 border-l-4 border-emerald-400 rounded-bl-xl"></span>
                        <span class="absolute -bottom-0.5 -right-0.5 w-6 h-6 border-b-4 border-r-4 border-emerald-400 rounded-br-xl"></span>

                        <div class="flex justify-end items-start pt-2 pr-1">
                            <div class="w-14 h-16 sm:w-16 sm:h-20 rounded-md border border-dashed border-white/60 bg-white/5 flex items-center justify-center">
                                <span class="text-[9px] text-white/75 font-semibold text-center leading-tight">Foto<br>KTP</span>
                            </div>
                        </div>

                        <div class="flex justify-center">
                            <span class="px-2.5 py-1 rounded-full bg-black/70 border border-white/20 text-[10px] font-semibold text-white">
                                Posisikan KTP / SIM di dalam bingkai
                            </span>
                        </div>
                    </div>

                    <!-- Bingkai Panduan Ganda: Wajah + Pegang KTP -->
                    <div
                        v-else
                        class="relative z-20 w-full h-full flex flex-col items-center justify-center gap-3 pointer-events-none bg-black/20 px-4 py-3"
                    >
                        <div class="w-36 h-44 sm:w-44 sm:h-52 rounded-full border-2 border-dashed border-emerald-400 bg-emerald-400/5 shadow-[0_0_0_1px_rgba(0,0,0,0.4)] flex items-end justify-center pb-2.5">
                            <span class="px-2.5 py-0.5 rounded-full bg-black/75 border border-emerald-400/40 text-[10px] font-semibold text-emerald-300">Wajah di sini</span>
                        </div>
                        <div class="relative w-60 h-36 sm:w-64 sm:h-40 rounded-xl border-2 border-dashed border-amber-300 bg-amber-300/5 shadow-[0_0_0_1px_rgba(0,0,0,0.4)] flex items-end justify-center pb-2.5">
                            <span class="absolute -top-0.5 -left-0.5 w-4 h-4 border-t-[3px] border-l-[3px] border-amber-300 rounded-tl-lg"></span>
                            <span class="absolute -top-0.5 -right-0.5 w-4 h-4 border-t-[3px] border-r-[3px] border-amber-300 rounded-tr-lg"></span>
                            <span class="absolute -bottom-0.5 -left-0.5 w-4 h-4 border-b-[3px] border-l-[3px] border-amber-300 rounded-bl-lg"></span>
                            <span class="absolute -bottom-0.5 -right-0.5 w-4 h-4 border-b-[3px] border-r-[3px] border-amber-300 rounded-br-lg"></span>
                            <span class="px-2.5 py-0.5 rounded-full bg-black/75 border border-amber-300/40 text-[10px] font-semibold text-amber-200">Pegang KTP di sini</span>
                        </div>
                    </div>
                </template>
                <div v-else class="relative z-20 p-6 text-center space-y-4 max-w-xs">
                    <i class="ri-camera-off-line text-4xl text-gray-400"></i>
                    <p class="text-xs text-gray-300 leading-relaxed">{{ cameraError }}</p>
                    <div class="flex flex-col gap-2">
                        <button
                            type="button"
                            @click="startWebCamera(activeCameraType)"
                            class="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-[#1D2127] hover:bg-[#262B33] border border-[#2E343D] text-white text-xs font-bold"
                        >
                            <i class="ri-refresh-line text-base"></i>
                            <span>Coba Lagi</span>
                        </button>
                        <button
                            v-if="Capacitor.isNativePlatform()"
                            type="button"
                            @click="openNativeFallbackCamera(activeCameraType)"
                            :disabled="isCapturing"
                            class="inline-flex items-center justify-center gap-2 px-4 py-3 rounded-xl bg-primary text-white text-xs font-extrabold cursor-pointer disabled:opacity-50"
                        >
                            <i class="ri-camera-line text-base"></i>
                            <span>Buka Kamera HP</span>
                        </button>
                        <label
                            v-else
                            class="inline-flex items-center justify-center gap-2 px-4 py-3 rounded-xl bg-primary text-white text-xs font-extrabold cursor-pointer"
                        >
                            <i class="ri-camera-line text-base"></i>
                            <span>Buka Kamera HP</span>
                            <input
                                type="file"
                                accept="image/*"
                                :capture="activeCameraType === 'selfie' ? 'user' : 'environment'"
                                class="hidden"
                                @change="handleFallbackFileInput(activeCameraType, $event)"
                            />
                        </label>
                    </div>
                </div>
            </div>

            <div v-if="!cameraError" class="flex justify-center pt-1 pb-2 shrink-0">
                <button
                    type="button"
                    @click="snapWebPhoto"
                    :disabled="isCameraLoading"
                    class="w-16 h-16 rounded-full bg-white border-4 border-emerald-400 flex items-center justify-center shadow-2xl active:scale-95 transition disabled:opacity-50"
                    title="Ambil Foto"
                >
                    <span class="w-12 h-12 rounded-full bg-emerald-500"></span>
                </button>
            </div>
        </div>

        <!-- Modal Scanner QR Ekspedisi (Fallback Browser Web) -->
        <div
            v-if="isQrScannerOpen"
            class="fixed inset-0 z-50 bg-black/80 backdrop-blur-sm flex items-center justify-center p-4"
        >
            <div class="w-full max-w-sm bg-white rounded-2xl overflow-hidden shadow-2xl border border-gray-200">
                <div class="px-4 py-3 bg-gray-900 text-white flex items-center justify-between">
                    <span class="text-xs font-bold">Scan QR Kemitraan Ekspedisi</span>
                    <button
                        type="button"
                        @click="isQrScannerOpen = false"
                        class="w-8 h-8 rounded-lg bg-white/10 hover:bg-white/20 flex items-center justify-center"
                    >
                        <i class="ri-close-line"></i>
                    </button>
                </div>
                <div class="p-3">
                    <BarcodeScanner
                        initial-mode="resi"
                        :allow-mode-switch="false"
                        @scan="onExpeditionQrScanned"
                        @close="isQrScannerOpen = false"
                    />
                </div>
            </div>
        </div>

    </div>
</template>
