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
    <div class="w-full rounded-2xl bg-white dark:bg-[#1B1E24] border border-gray-200 dark:border-white/10 p-5 space-y-4 shadow-sm text-left">
        <div class="flex items-start gap-3.5">
            <div
                class="w-11 h-11 rounded-xl flex items-center justify-center text-xl shrink-0"
                :class="{
                    'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400': onboardingState.tone === 'pending' || onboardingState.tone === 'inactive',
                    'bg-red-50 text-red-600 dark:bg-red-500/15 dark:text-red-400': onboardingState.tone === 'rejected',
                    'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-200': onboardingState.tone === 'needs_expedition',
                }"
            >
                <i
                    :class="{
                        'ri-time-line': onboardingState.tone === 'pending',
                        'ri-error-warning-line': onboardingState.tone === 'rejected',
                        'ri-store-2-line': onboardingState.tone === 'needs_expedition' || onboardingState.tone === 'inactive',
                    }"
                ></i>
            </div>

            <div class="min-w-0 flex-1 space-y-1">
                <h2 class="text-[15px] font-bold text-gray-900 dark:text-white leading-snug">
                    {{ onboardingState.title }}
                </h2>
                <p v-if="onboardingState.message" class="text-xs text-gray-500 dark:text-gray-400 leading-relaxed">
                    {{ onboardingState.message }}
                </p>
            </div>
        </div>

        <button
            type="button"
            @click="emit('open-profile')"
            class="w-full py-3 px-4 rounded-xl font-bold text-xs flex items-center justify-center gap-2 transition active:scale-[0.99]"
            :class="onboardingState.tone === 'rejected'
                ? 'bg-red-600 hover:bg-red-700 text-white'
                : 'bg-primary hover:bg-primaryDark text-white'"
        >
            <i class="ri-qr-scan-2-line text-base"></i>
            <span>Scan QR Mitra</span>
        </button>
    </div>
</template>
