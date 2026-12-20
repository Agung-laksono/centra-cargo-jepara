<script setup>
import { ref, computed } from 'vue';
import axios from 'axios';
import DriverAvatar from '@/Components/DriverAvatar.vue';

const props = defineProps({
    driverName: {
        type: String,
        default: 'Supir',
    },
    avatarUrl: {
        type: String,
        default: '',
    },
    reason: {
        type: String,
        default: '',
    },
    blockedAt: {
        type: String,
        default: '',
    },
    supportPhone: {
        type: String,
        default: '',
    },
});

const isLoggingOut = ref(false);

const supportWaUrl = computed(() => {
    const clean = (props.supportPhone || '').replace(/\D/g, '');
    if (!clean) return null;
    const intl = clean.startsWith('0') ? `62${clean.slice(1)}` : clean;
    const text = encodeURIComponent(`Halo Admin, akun supir saya (${props.driverName}) diblokir. Mohon informasi lebih lanjut.`);
    return `https://wa.me/${intl}?text=${text}`;
});

const handleLogout = async () => {
    if (isLoggingOut.value) return;
    isLoggingOut.value = true;

    try {
        await axios.post(route('logout'), { mobile: true }, {
            headers: { Accept: 'application/json' },
        });
    } catch (e) {
    } finally {
        window.location.replace(route('login', { mode: 'app' }));
    }
};
</script>

<template>
    <section
        class="bg-[#121417] text-white px-6 pb-8 flex-1 flex flex-col justify-between min-h-[100dvh]"
        style="padding-top: calc(35px + 1.25rem);"
    >
        <!-- Identitas Ringkas di Atas (Non-Interaktif) -->
        <div class="flex items-center justify-center">
            <div class="inline-flex items-center gap-2.5 bg-[#1A1D22] px-3.5 py-2 rounded-full border border-[#2C313A]">
                <DriverAvatar :src="avatarUrl" :name="driverName" variant="header" />
                <span class="text-xs font-bold text-gray-200 max-w-[190px] truncate">{{ driverName }}</span>
            </div>
        </div>

        <!-- Konten Utama Layar Blokir -->
        <div class="my-auto py-8 flex flex-col items-center text-center max-w-xs mx-auto space-y-5">
            <div class="relative w-28 h-28 flex items-center justify-center">
                <span class="absolute inset-1 rounded-full bg-rose-500/20 animate-ping" style="animation-duration: 2.8s;"></span>
                <span class="absolute inset-3 rounded-full bg-rose-500/15 border border-rose-500/40"></span>
                <div class="relative z-10 w-16 h-16 rounded-2xl bg-rose-600 text-white flex items-center justify-center shadow-xl shadow-rose-600/30">
                    <i class="ri-forbid-2-line text-3xl"></i>
                </div>
            </div>

            <div class="space-y-2">
                <h2 class="text-xl font-black text-white tracking-tight">Akun Supir Diblokir</h2>
                <p class="text-xs text-gray-400 leading-relaxed">
                    Akses pengambilan tugas, surat jalan, dan kemitraan pada akun ini telah dinonaktifkan sementara oleh pengelola platform.
                </p>
            </div>

            <div class="w-full rounded-2xl bg-[#1A1D22] border border-rose-500/30 p-4 text-left space-y-1.5">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold uppercase tracking-wider text-rose-400">Alasan Pemblokiran</span>
                    <span v-if="blockedAt" class="text-[10px] text-gray-500 font-mono">{{ blockedAt }}</span>
                </div>
                <p class="text-xs text-gray-200 leading-relaxed">
                    {{ reason || 'Pelanggaran kebijakan operasional atau peninjauan akun oleh admin.' }}
                </p>
            </div>
        </div>

        <!-- Aksi Terbatas: Hubungi Admin & Keluar -->
        <div class="space-y-2.5 max-w-xs w-full mx-auto">
            <a
                v-if="supportWaUrl"
                :href="supportWaUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="w-full py-3 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs flex items-center justify-center gap-2 transition active:scale-[0.98]"
            >
                <i class="ri-whatsapp-line text-base"></i>
                <span>Hubungi Admin</span>
            </a>

            <button
                type="button"
                @click="handleLogout"
                :disabled="isLoggingOut"
                class="w-full py-3 px-4 rounded-xl bg-[#1D2127] hover:bg-[#262B33] border border-[#2E343D] text-gray-200 font-bold text-xs flex items-center justify-center gap-2 transition active:scale-[0.98] disabled:opacity-50"
            >
                <i v-if="isLoggingOut" class="ri-loader-4-line animate-spin"></i>
                <i v-else class="ri-logout-box-r-line text-sm text-rose-400"></i>
                <span>{{ isLoggingOut ? 'Keluar...' : 'Keluar Akun' }}</span>
            </button>
        </div>
    </section>
</template>
