<script setup>
import { ref, onMounted } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import { useBiometricAuth } from '@/Composables/useBiometricAuth';

defineProps({
    status: { type: String, default: '' },
});

const form = useForm({
    phone: '',
    password: '',
    remember: true,
});

const showPassword = ref(false);

const {
    isAuthenticating,
    registeredUser,
    errorMessage: biometricError,
    checkSupport,
    loadRegisteredDevice,
    loginWithBiometric,
    removeBiometric,
} = useBiometricAuth();

onMounted(async () => {
    await checkSupport();
    await loadRegisteredDevice();
});

const handleBiometricLogin = async () => {
    try {
        await loginWithBiometric();
    } catch (e) {
        console.warn('Biometric login error:', e);
    }
};

const handleRemoveBiometric = async () => {
    if (confirm('Lepas sidik jari / kunci HP dari perangkat ini?')) {
        await removeBiometric();
    }
};

const submit = () => {
    form.transform((data) => ({
        email: data.phone,
        password: data.password,
        remember: data.remember,
    })).post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Masuk - Jepara Cargo" />

    <div
        class="min-h-screen bg-white text-gray-900 font-sans flex flex-col justify-between px-6 pb-8"
        style="padding-top: calc(35px + 2.5rem);"
    >
        <div class="w-full max-w-sm mx-auto space-y-7">
            <!-- Judul Layar Native -->
            <div class="space-y-1">
                <h1 class="text-[26px] font-extrabold tracking-tight text-gray-900">Masuk</h1>
                <p class="text-sm text-gray-500">Masukkan nomor WhatsApp yang terdaftar</p>
            </div>

            <div v-if="status" class="p-3 rounded-xl bg-emerald-50 text-emerald-800 text-xs font-medium">
                {{ status }}
            </div>

            <!-- Form Langsung di Atas Canvas (Tanpa Card Pembungkus) -->
            <form @submit.prevent="submit" autocomplete="off" class="space-y-4">
                <div class="space-y-1.5">
                    <label for="driver_phone" class="block text-xs font-semibold text-gray-700">No. WhatsApp</label>
                    <input
                        id="driver_phone"
                        name="driver_whatsapp"
                        type="tel"
                        inputmode="tel"
                        v-model="form.phone"
                        required
                        autofocus
                        autocomplete="off"
                        data-lpignore="true"
                        placeholder="081234567890"
                        class="w-full px-4 py-3.5 bg-white border border-gray-300 rounded-xl text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                    />
                    <InputError :message="form.errors.email" />
                </div>

                <div class="space-y-1.5">
                    <label for="driver_password" class="block text-xs font-semibold text-gray-700">Kata Sandi</label>
                    <div class="relative">
                        <input
                            id="driver_password"
                            name="driver_pin"
                            :type="showPassword ? 'text' : 'password'"
                            v-model="form.password"
                            required
                            autocomplete="new-password"
                            data-lpignore="true"
                            placeholder="Masukkan kata sandi"
                            class="w-full px-4 pr-11 py-3.5 bg-white border border-gray-300 rounded-xl text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                        />
                        <button
                            type="button"
                            @click="showPassword = !showPassword"
                            class="absolute right-2.5 top-2.5 w-9 h-9 rounded-lg text-gray-400 hover:text-gray-700 flex items-center justify-center"
                            tabindex="-1"
                        >
                            <i :class="showPassword ? 'ri-eye-off-line' : 'ri-eye-line'" class="text-lg"></i>
                        </button>
                    </div>
                    <InputError :message="form.errors.password" />
                </div>

                <div class="pt-2 space-y-2.5">
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="w-full py-3.5 px-4 rounded-xl bg-primary hover:bg-primaryDark text-white font-bold text-sm flex items-center justify-center gap-2 active:scale-[0.99] transition disabled:opacity-60"
                    >
                        <i v-if="form.processing" class="ri-loader-4-line animate-spin text-base"></i>
                        <span>{{ form.processing ? 'Memeriksa...' : 'Masuk' }}</span>
                    </button>

                    <!-- Opsi Kunci Layar HP (Sidik Jari / Wajah / PIN / Pola) jika aktif di HP ini -->
                    <div v-if="registeredUser" class="flex items-center gap-2">
                        <button
                            type="button"
                            @click="handleBiometricLogin"
                            :disabled="isAuthenticating"
                            class="flex-1 py-3 px-4 rounded-xl border border-gray-300 hover:bg-gray-50 text-gray-800 font-semibold text-sm flex items-center justify-center gap-2 active:scale-[0.99] transition disabled:opacity-60"
                        >
                            <i v-if="isAuthenticating" class="ri-loader-4-line animate-spin text-base"></i>
                            <i v-else class="ri-fingerprint-line text-lg text-primary"></i>
                            <span class="truncate">{{ isAuthenticating ? 'Memeriksa...' : `Kunci Layar HP · ${registeredUser.name.split(' ')[0]}` }}</span>
                        </button>
                        <button
                            type="button"
                            @click="handleRemoveBiometric"
                            class="w-11 h-11 rounded-xl border border-gray-200 text-gray-400 hover:text-gray-700 flex items-center justify-center shrink-0"
                            title="Lepas Kunci Layar HP"
                        >
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>
                </div>

                <div v-if="biometricError" class="p-3 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 font-medium flex items-center gap-2">
                    <i class="ri-error-warning-fill shrink-0"></i>
                    <span>{{ biometricError }}</span>
                </div>
            </form>
        </div>

        <!-- Tautan Daftar di Bagian Bawah Layar -->
        <div class="w-full max-w-sm mx-auto pt-8 text-center">
            <p class="text-sm text-gray-500">
                Belum punya akun?
                <Link :href="route('register.driver')" class="text-primary font-bold ml-1">
                    Daftar
                </Link>
            </p>
        </div>
    </div>
</template>
