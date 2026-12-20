<script setup>
defineProps({
    onboardingState: {
        type: Object,
        required: true,
    },
});

const emit = defineEmits(['open-profile']);
</script>

<template>
    <div
        class="w-full max-w-sm rounded-3xl border p-6 text-center space-y-5 shadow-2xl"
        :class="{
            'bg-[#171B22] border-amber-500/30': onboardingState.tone === 'pending',
            'bg-[#1C1618] border-red-500/35': onboardingState.tone === 'rejected',
            'bg-[#151A24] border-blue-500/35': onboardingState.tone === 'needs_expedition',
        }"
    >
        <!-- Ilustrasi Animasi -->
        <div class="relative mx-auto w-36 h-36 flex items-center justify-center">
            <!-- Radar / Halo Rings -->
            <span
                class="absolute inset-2 rounded-full animate-ping opacity-20"
                :class="{
                    'bg-amber-400': onboardingState.tone === 'pending',
                    'bg-red-400': onboardingState.tone === 'rejected',
                    'bg-blue-400': onboardingState.tone === 'needs_expedition',
                }"
                style="animation-duration: 2.6s;"
            ></span>
            <span
                class="absolute inset-4 rounded-full border"
                :class="{
                    'border-amber-400/25 bg-amber-500/10': onboardingState.tone === 'pending',
                    'border-red-400/25 bg-red-500/10': onboardingState.tone === 'rejected',
                    'border-blue-400/25 bg-blue-500/10': onboardingState.tone === 'needs_expedition',
                }"
            ></span>

            <!-- Ilustrasi SVG: Dokumen & Verifikasi -->
            <svg
                v-if="onboardingState.tone === 'pending'"
                viewBox="0 0 120 120"
                class="relative z-10 w-28 h-28 drop-shadow-lg"
                fill="none"
            >
                <!-- Kartu Identitas Supir -->
                <rect x="18" y="28" width="72" height="52" rx="10" fill="#232934" stroke="#F59E0B" stroke-opacity="0.55" stroke-width="2" />
                <!-- Foto Avatar di KTP -->
                <rect x="26" y="38" width="20" height="24" rx="4" fill="#334155" />
                <circle cx="36" cy="46" r="4.5" fill="#94A3B8" />
                <path d="M29 59C29 55.5 32 53.5 36 53.5C40 53.5 43 55.5 43 59" fill="#94A3B8" />
                <!-- Baris Teks Data -->
                <rect x="52" y="40" width="28" height="4.5" rx="2.25" fill="#CBD5E1" fill-opacity="0.85" />
                <rect x="52" y="49" width="22" height="4" rx="2" fill="#64748B" />
                <rect x="52" y="57" width="16" height="4" rx="2" fill="#64748B" />
                <!-- Garis Scanner Animasi di Kartu -->
                <rect x="22" y="32" width="64" height="2.5" rx="1.25" fill="#FBBF24" fill-opacity="0.8" class="animate-verify-sweep" />

                <!-- Badge Jam / Pemeriksaan Mengambang -->
                <g class="animate-verify-float">
                    <circle cx="88" cy="78" r="18" fill="#F59E0B" />
                    <circle cx="88" cy="78" r="14.5" stroke="#171B22" stroke-opacity="0.2" stroke-width="1.5" />
                    <path d="M88 70V78.5L93.5 81.5" stroke="#171B22" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" />
                </g>
            </svg>

            <!-- Ilustrasi SVG: Ditolak -->
            <svg
                v-else-if="onboardingState.tone === 'rejected'"
                viewBox="0 0 120 120"
                class="relative z-10 w-28 h-28 drop-shadow-lg"
                fill="none"
            >
                <rect x="20" y="28" width="70" height="52" rx="10" fill="#2A1F23" stroke="#EF4444" stroke-opacity="0.6" stroke-width="2" />
                <rect x="28" y="39" width="18" height="22" rx="4" fill="#472B32" />
                <rect x="52" y="41" width="28" height="4.5" rx="2.25" fill="#FCA5A5" fill-opacity="0.7" />
                <rect x="52" y="50" width="20" height="4" rx="2" fill="#991B1B" />
                <g class="animate-verify-float">
                    <circle cx="88" cy="78" r="18" fill="#EF4444" />
                    <path d="M82 72L94 84M94 72L82 84" stroke="#FFFFFF" stroke-width="2.8" stroke-linecap="round" />
                </g>
            </svg>

            <!-- Ilustrasi SVG: Perlu Hubungkan Ekspedisi -->
            <svg
                v-else
                viewBox="0 0 120 120"
                class="relative z-10 w-28 h-28 drop-shadow-lg"
                fill="none"
            >
                <rect x="20" y="26" width="68" height="56" rx="10" fill="#1E293B" stroke="#3B82F6" stroke-opacity="0.6" stroke-width="2" />
                <rect x="32" y="38" width="14" height="14" rx="2" stroke="#93C5FD" stroke-width="2.5" />
                <rect x="54" y="38" width="14" height="14" rx="2" stroke="#93C5FD" stroke-width="2.5" />
                <rect x="32" y="58" width="14" height="14" rx="2" stroke="#93C5FD" stroke-width="2.5" />
                <rect x="54" y="58" width="6" height="6" rx="1" fill="#93C5FD" />
                <rect x="62" y="66" width="6" height="6" rx="1" fill="#93C5FD" />
                <g class="animate-verify-float">
                    <circle cx="88" cy="78" r="18" fill="#3B82F6" />
                    <path d="M82 78H94M94 78L89.5 73.5M94 78L89.5 82.5" stroke="#FFFFFF" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" />
                </g>
            </svg>
        </div>

        <!-- Judul & Penjelasan -->
        <div class="space-y-1.5">
            <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-bold"
                :class="{
                    'bg-amber-500/15 text-amber-300 border border-amber-500/30': onboardingState.tone === 'pending',
                    'bg-red-500/15 text-red-300 border border-red-500/30': onboardingState.tone === 'rejected',
                    'bg-blue-500/15 text-blue-300 border border-blue-500/30': onboardingState.tone === 'needs_expedition',
                }"
            >
                <span
                    class="w-1.5 h-1.5 rounded-full animate-pulse"
                    :class="{
                        'bg-amber-400': onboardingState.tone === 'pending',
                        'bg-red-400': onboardingState.tone === 'rejected',
                        'bg-blue-400': onboardingState.tone === 'needs_expedition',
                    }"
                ></span>
                <span>{{ onboardingState.badgeText || 'Status Akun' }}</span>
            </div>

            <h3 class="text-base font-extrabold text-white leading-snug pt-1">
                {{ onboardingState.title }}
            </h3>
            <p class="text-xs text-gray-300 leading-relaxed">
                {{ onboardingState.message }}
            </p>
        </div>

        <!-- Tahapan Status (khusus saat menunggu konfirmasi) -->
        <div
            v-if="onboardingState.tone === 'pending'"
            class="grid grid-cols-3 gap-1.5 pt-1 text-[10px] font-semibold"
        >
            <div class="rounded-xl bg-emerald-500/10 border border-emerald-500/25 py-2 px-1.5 text-emerald-300 flex flex-col items-center gap-1">
                <i class="ri-checkbox-circle-fill text-sm text-emerald-400"></i>
                <span>Data Terkirim</span>
            </div>
            <div class="rounded-xl bg-amber-500/15 border border-amber-500/35 py-2 px-1.5 text-amber-200 flex flex-col items-center gap-1">
                <i class="ri-loader-4-line text-sm text-amber-400 animate-spin"></i>
                <span>Konfirmasi</span>
            </div>
            <div class="rounded-xl bg-white/5 border border-white/10 py-2 px-1.5 text-gray-400 flex flex-col items-center gap-1">
                <i class="ri-truck-line text-sm text-gray-500"></i>
                <span>Siap Tugas</span>
            </div>
        </div>

        <!-- Tombol Aksi Profil / Scan QR Ekspedisi -->
        <button
            type="button"
            @click="emit('open-profile')"
            class="w-full py-3 px-4 rounded-xl font-bold text-xs flex items-center justify-center gap-2 transition active:scale-[0.98]"
            :class="{
                'bg-amber-500 hover:bg-amber-400 text-[#121417]': onboardingState.tone === 'pending',
                'bg-red-600 hover:bg-red-500 text-white': onboardingState.tone === 'rejected',
                'bg-blue-600 hover:bg-blue-500 text-white': onboardingState.tone === 'needs_expedition',
            }"
        >
            <i class="ri-qr-scan-2-line text-sm"></i>
            <span>{{ onboardingState.tone === 'needs_expedition' ? 'Scan QR Ekspedisi Mitra' : 'Buka Profil &amp; Status Mitra' }}</span>
        </button>
    </div>
</template>

<style scoped>
@keyframes verifySweep {
    0%, 100% {
        transform: translateY(0px);
        opacity: 0.35;
    }
    50% {
        transform: translateY(42px);
        opacity: 0.95;
    }
}

@keyframes verifyFloat {
    0%, 100% {
        transform: translateY(0px);
    }
    50% {
        transform: translateY(-4px);
    }
}

.animate-verify-sweep {
    animation: verifySweep 2.4s ease-in-out infinite;
}

.animate-verify-float {
    animation: verifyFloat 2.2s ease-in-out infinite;
}
</style>
