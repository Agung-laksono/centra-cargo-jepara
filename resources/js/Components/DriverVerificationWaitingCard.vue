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
    <div class="w-full max-w-xs py-6 text-center flex flex-col items-center gap-4">
        <!-- Ilustrasi Animasi -->
        <div class="relative mx-auto w-36 h-36 flex items-center justify-center">
            <span
                class="absolute inset-2 rounded-full animate-ping opacity-20"
                :class="{
                    'bg-amber-400': onboardingState.tone === 'pending' || onboardingState.tone === 'inactive',
                    'bg-red-400': onboardingState.tone === 'rejected',
                    'bg-blue-400': onboardingState.tone === 'needs_expedition',
                }"
                style="animation-duration: 2.6s;"
            ></span>
            <span
                class="absolute inset-4 rounded-full border"
                :class="{
                    'border-amber-400/25 bg-amber-500/10': onboardingState.tone === 'pending' || onboardingState.tone === 'inactive',
                    'border-red-400/25 bg-red-500/10': onboardingState.tone === 'rejected',
                    'border-blue-400/25 bg-blue-500/10': onboardingState.tone === 'needs_expedition',
                }"
            ></span>

            <!-- Animasi Menunggu Verifikasi Data -->
            <svg
                v-if="onboardingState.tone === 'pending'"
                viewBox="0 0 120 120"
                class="relative z-10 w-28 h-28 drop-shadow-lg"
                fill="none"
            >
                <rect x="18" y="28" width="72" height="52" rx="10" fill="#232934" stroke="#F59E0B" stroke-opacity="0.55" stroke-width="2" />
                <rect x="26" y="38" width="20" height="24" rx="4" fill="#334155" />
                <circle cx="36" cy="46" r="4.5" fill="#94A3B8" />
                <path d="M29 59C29 55.5 32 53.5 36 53.5C40 53.5 43 55.5 43 59" fill="#94A3B8" />
                <rect x="52" y="40" width="28" height="4.5" rx="2.25" fill="#CBD5E1" fill-opacity="0.85" />
                <rect x="52" y="49" width="22" height="4" rx="2" fill="#64748B" />
                <rect x="52" y="57" width="16" height="4" rx="2" fill="#64748B" />
                <rect x="22" y="32" width="64" height="2.5" rx="1.25" fill="#FBBF24" fill-opacity="0.8" class="animate-verify-sweep" />

                <g class="animate-verify-float">
                    <circle cx="88" cy="78" r="18" fill="#F59E0B" />
                    <circle cx="88" cy="78" r="14.5" stroke="#171B22" stroke-opacity="0.2" stroke-width="1.5" />
                    <path d="M88 70V78.5L93.5 81.5" stroke="#171B22" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" />
                </g>
            </svg>

            <!-- Animasi Ditolak -->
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

            <!-- Animasi Perlu Hubungkan Ekspedisi -->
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

        <!-- Teks Status Sederhana -->
        <p v-if="onboardingState.tone === 'pending'" class="text-sm font-bold text-gray-200 tracking-wide">
            Menunggu verifikasi data
        </p>

        <template v-else>
            <p class="text-sm font-bold text-white">
                {{ onboardingState.title }}
            </p>
            <p v-if="onboardingState.message" class="text-xs text-gray-400 leading-relaxed px-2">
                {{ onboardingState.message }}
            </p>
            <button
                type="button"
                @click="emit('open-profile')"
                class="px-4 py-2.5 rounded-xl font-bold text-xs flex items-center justify-center gap-2 transition active:scale-[0.98]"
                :class="onboardingState.tone === 'rejected'
                    ? 'bg-red-600 hover:bg-red-500 text-white'
                    : (onboardingState.tone === 'inactive'
                        ? 'bg-amber-600 hover:bg-amber-500 text-white'
                        : 'bg-blue-600 hover:bg-blue-500 text-white')"
            >
                <i class="ri-qr-scan-2-line text-sm"></i>
                <span>{{ onboardingState.tone === 'needs_expedition' || onboardingState.tone === 'inactive' ? 'Scan QR Ekspedisi Mitra' : 'Buka Profil' }}</span>
            </button>
        </template>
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
