<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';
import { useBackHandler } from '@/Composables/useDriverBackHandler';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['close']);
useBackHandler(() => props.show, () => emit('close'));

const logs = ref([]);
const isLoading = ref(false);
const category = ref('all');

const categories = [
    { key: 'all', label: 'Semua' },
    { key: 'partnership', label: 'Kemitraan' },
    { key: 'manifest', label: 'Tugas' },
    { key: 'finance', label: 'COD' },
];

const fetchLogs = async () => {
    try {
        isLoading.value = true;
        const res = await axios.get('/api/driver/activity-logs', {
            params: { limit: 60, category: category.value },
        });
        logs.value = Array.isArray(res.data?.logs) ? res.data.logs : [];
    } catch (e) {
        console.warn('Gagal memuat log aktivitas:', e);
    } finally {
        isLoading.value = false;
    }
};

watch(() => props.show, (isOpen) => {
    if (isOpen) {
        fetchLogs();
    }
});

watch(category, () => {
    if (props.show) {
        fetchLogs();
    }
});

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
            return 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300';
        case 'amber':
            return 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300';
        case 'rose':
            return 'bg-red-50 text-red-700 dark:bg-red-500/15 dark:text-red-300';
        case 'blue':
            return 'bg-blue-50 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300';
        default:
            return 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300';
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
                class="fixed inset-0 z-[220] flex flex-col bg-[#F5F6F8] dark:bg-[#121417] w-full h-full overflow-hidden"
            >
                <header
                    class="px-4 pb-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] text-gray-900 dark:text-white flex items-center justify-between gap-3 shrink-0"
                    style="padding-top: calc(35px + 0.65rem);"
                >
                    <div class="flex items-center gap-3 min-w-0">
                        <button
                            type="button"
                            @click="emit('close')"
                            class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center active:scale-95 transition shrink-0"
                            aria-label="Kembali"
                        >
                            <i class="ri-arrow-left-line text-xl"></i>
                        </button>
                        <div class="min-w-0">
                            <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight truncate">Log Aktivitas</h3>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Riwayat kemitraan, tugas &amp; COD</p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="fetchLogs"
                        class="w-9 h-9 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-600 dark:text-gray-300 flex items-center justify-center transition"
                        title="Segarkan"
                    >
                        <i class="ri-refresh-line text-lg" :class="{ 'animate-spin': isLoading }"></i>
                    </button>
                </header>

                <!-- Filter Kategori -->
                <div class="px-4 py-2.5 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] flex gap-1.5 overflow-x-auto shrink-0">
                    <button
                        v-for="cat in categories"
                        :key="cat.key"
                        type="button"
                        @click="category = cat.key"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition whitespace-nowrap"
                        :class="category === cat.key
                            ? 'bg-primary text-white shadow-sm'
                            : 'bg-gray-100 dark:bg-[#242931] text-gray-600 dark:text-gray-300 hover:bg-gray-200 dark:hover:bg-[#2D333D]'"
                    >
                        {{ cat.label }}
                    </button>
                </div>

                <!-- List Log -->
                <div class="p-4 pb-8 space-y-2.5 overflow-y-auto flex-1">
                    <div v-if="isLoading && logs.length === 0" class="py-12 text-center text-gray-400 text-xs">
                        <i class="ri-loader-4-line animate-spin text-2xl block mb-2"></i>
                        Memuat log aktivitas...
                    </div>

                    <div v-else-if="logs.length === 0" class="py-12 text-center bg-white dark:bg-[#1A1D22] rounded-2xl border border-dashed border-gray-200 dark:border-[#2A3039] px-4">
                        <i class="ri-history-line text-3xl text-gray-400 block mb-2"></i>
                        <p class="text-xs font-semibold text-gray-700 dark:text-gray-200">Belum ada aktivitas</p>
                        <p class="text-[11px] text-gray-400 mt-0.5">Catatan kemitraan, tugas, dan COD akan muncul di sini.</p>
                    </div>

                    <div
                        v-else
                        v-for="item in logs"
                        :key="item.id"
                        class="bg-white dark:bg-[#1A1D22] p-3.5 rounded-xl border border-gray-200 dark:border-[#2A3039] flex items-start gap-3"
                    >
                        <div
                            class="w-9 h-9 rounded-xl flex items-center justify-center text-base shrink-0"
                            :class="toneClass(item.tone)"
                        >
                            <i :class="item.icon || 'ri-time-line'"></i>
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-start justify-between gap-2">
                                <p class="text-xs font-bold text-gray-900 dark:text-white leading-snug">
                                    {{ item.title }}
                                </p>
                                <span
                                    class="px-2 py-0.5 rounded-full text-[10px] font-semibold shrink-0"
                                    :class="badgeClass(item.tone)"
                                >
                                    {{ item.badge }}
                                </span>
                            </div>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 leading-snug">
                                {{ item.subtitle }}
                            </p>
                            <p class="text-[10px] text-gray-400 dark:text-gray-500 mt-1.5 font-mono">
                                {{ item.time_formatted }} · {{ item.time_human }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
