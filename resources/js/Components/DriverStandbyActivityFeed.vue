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
            return 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400';
        case 'amber':
            return 'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400';
        case 'rose':
            return 'bg-red-50 text-red-600 dark:bg-red-500/15 dark:text-red-400';
        case 'blue':
            return 'bg-sky-50 text-sky-600 dark:bg-sky-500/15 dark:text-sky-400';
        default:
            return 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300';
    }
};
</script>

<template>
    <div class="space-y-2">
        <div class="flex items-center justify-between px-1">
            <h4 class="text-xs font-bold text-gray-600 dark:text-gray-300">Aktivitas Terakhir</h4>
            <button
                type="button"
                @click="emit('open-all')"
                class="text-xs font-semibold text-primary hover:underline flex items-center gap-0.5"
            >
                <span>Lihat semua</span>
                <i class="ri-arrow-right-s-line text-sm"></i>
            </button>
        </div>

        <div class="rounded-2xl bg-white dark:bg-[#1B1E24] border border-gray-200 dark:border-white/10 overflow-hidden shadow-sm">
            <div v-if="isLoading && logs.length === 0" class="py-5 text-center text-xs text-gray-400">
                Memuat aktivitas...
            </div>

            <div v-else-if="logs.length === 0" class="py-5 px-4 text-center text-xs text-gray-400 dark:text-gray-500">
                Belum ada aktivitas tercatat.
            </div>

            <div v-else class="divide-y divide-gray-100 dark:divide-white/[0.06]">
                <div
                    v-for="item in logs.slice(0, 5)"
                    :key="item.id"
                    class="px-3.5 py-3 flex items-start gap-3"
                >
                    <div
                        class="w-8 h-8 rounded-lg flex items-center justify-center text-sm shrink-0 mt-0.5"
                        :class="toneClass(item.tone)"
                    >
                        <i :class="item.icon || 'ri-time-line'"></i>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-xs font-semibold text-gray-900 dark:text-gray-100 leading-snug line-clamp-1">
                            {{ item.title }}
                        </p>
                        <div class="flex items-center justify-between gap-2 mt-0.5">
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">{{ item.subtitle }}</p>
                            <span class="text-[10px] text-gray-400 dark:text-gray-500 shrink-0">{{ item.time_human }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
