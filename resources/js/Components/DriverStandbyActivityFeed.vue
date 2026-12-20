<script setup>
defineProps({
    logs: {
        type: Array,
        default: () => [],
    },
    isLoading: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['open-all']);

const toneClass = (tone) => {
    switch (tone) {
        case 'emerald':
            return 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400';
        case 'amber':
            return 'bg-amber-500/15 text-amber-600 dark:text-amber-400';
        case 'rose':
            return 'bg-red-500/15 text-red-600 dark:text-red-400';
        case 'blue':
            return 'bg-blue-500/15 text-blue-600 dark:text-blue-400';
        default:
            return 'bg-gray-500/15 text-gray-600 dark:text-gray-300';
    }
};

const badgeClass = (tone) => {
    switch (tone) {
        case 'emerald':
            return 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300';
        case 'amber':
            return 'bg-amber-500/15 text-amber-700 dark:text-amber-300';
        case 'rose':
            return 'bg-red-500/15 text-red-700 dark:text-red-300';
        case 'blue':
            return 'bg-blue-500/15 text-blue-700 dark:text-blue-300';
        default:
            return 'bg-gray-200 text-gray-700 dark:bg-white/10 dark:text-gray-300';
    }
};
</script>

<template>
    <div class="rounded-2xl bg-white dark:bg-[#1A1D22] border border-gray-200 dark:border-[#2A3039] p-3.5 space-y-2.5 shadow-sm">
        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 min-w-0">
                <i class="ri-history-line text-sm text-primary shrink-0"></i>
                <h4 class="text-xs font-bold text-gray-900 dark:text-white truncate">Log Aktivitas Terbaru</h4>
            </div>
            <button
                type="button"
                @click="emit('open-all')"
                class="text-[11px] font-semibold text-primary hover:underline shrink-0 flex items-center gap-0.5"
            >
                <span>Semua</span>
                <i class="ri-arrow-right-s-line text-xs"></i>
            </button>
        </div>

        <div v-if="isLoading && logs.length === 0" class="py-3 text-center text-[11px] text-gray-400">
            <i class="ri-loader-4-line animate-spin mr-1"></i> Memuat aktivitas...
        </div>

        <div v-else-if="logs.length === 0" class="py-3 text-center text-[11px] text-gray-400">
            Belum ada aktivitas tercatat.
        </div>

        <div v-else class="divide-y divide-gray-100 dark:divide-[#262B33]">
            <div
                v-for="item in logs.slice(0, 5)"
                :key="item.id"
                class="py-2 first:pt-0.5 last:pb-0.5 flex items-start gap-2.5"
            >
                <div
                    class="w-7 h-7 rounded-lg flex items-center justify-center text-xs shrink-0 mt-0.5"
                    :class="toneClass(item.tone)"
                >
                    <i :class="item.icon || 'ri-time-line'"></i>
                </div>
                <div class="flex-1 min-w-0">
                    <div class="flex items-start justify-between gap-2">
                        <p class="text-[11px] font-semibold text-gray-900 dark:text-gray-100 leading-snug line-clamp-1">
                            {{ item.title }}
                        </p>
                        <span
                            class="px-1.5 py-0.5 rounded text-[9px] font-bold shrink-0 leading-none"
                            :class="badgeClass(item.tone)"
                        >
                            {{ item.badge }}
                        </span>
                    </div>
                    <div class="flex items-center justify-between gap-2 mt-0.5">
                        <p class="text-[10px] text-gray-500 dark:text-gray-400 truncate">{{ item.subtitle }}</p>
                        <span class="text-[10px] text-gray-400 dark:text-gray-500 shrink-0">{{ item.time_human }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
