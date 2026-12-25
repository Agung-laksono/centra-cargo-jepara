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

const isLoading = ref(false);
const manifests = ref([]);
const summary = ref({
    total_manifests: 0,
    completed_manifests: 0,
    active_manifests: 0,
    total_shipments: 0,
    total_kolis: 0,
});
const statusFilter = ref('ALL');
const expandedId = ref(null);

const fetchHistory = async () => {
    try {
        isLoading.value = true;
        const res = await axios.get('/api/driver/history', {
            params: { status: statusFilter.value },
        });
        summary.value = res.data?.summary || summary.value;
        manifests.value = Array.isArray(res.data?.manifests) ? res.data.manifests : [];
    } catch (e) {
        console.warn('Gagal memuat riwayat pengiriman:', e);
    } finally {
        isLoading.value = false;
    }
};

watch(() => props.show, (isOpen) => {
    if (isOpen) {
        fetchHistory();
    }
});

watch(statusFilter, () => {
    if (props.show) {
        fetchHistory();
    }
});

const toggleExpand = (id) => {
    expandedId.value = expandedId.value === id ? null : id;
};

const formatCurrency = (val) => {
    return 'Rp ' + Number(val || 0).toLocaleString('id-ID');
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
                            <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight truncate">History Pengiriman</h3>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Riwayat surat tugas &amp; muatan supir</p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="fetchHistory"
                        class="w-9 h-9 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-600 dark:text-gray-300 flex items-center justify-center transition"
                        title="Segarkan"
                    >
                        <i class="ri-refresh-line text-lg" :class="{ 'animate-spin': isLoading }"></i>
                    </button>
                </header>

                <!-- Ringkasan & Filter -->
                <div class="px-4 py-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] space-y-3 shrink-0">
                    <div class="grid grid-cols-3 gap-2">
                        <div class="p-2.5 rounded-xl bg-gray-50 dark:bg-[#22262E] border border-gray-200/70 dark:border-[#2E343D] text-center">
                            <p class="text-[10px] text-gray-500 dark:text-gray-400 font-medium">Total Tugas</p>
                            <p class="text-sm font-extrabold text-gray-900 dark:text-white mt-0.5">{{ summary.total_manifests }}</p>
                        </div>
                        <div class="p-2.5 rounded-xl bg-emerald-50/70 dark:bg-emerald-500/10 border border-emerald-200/70 dark:border-emerald-500/20 text-center">
                            <p class="text-[10px] text-emerald-700 dark:text-emerald-300 font-medium">Selesai</p>
                            <p class="text-sm font-extrabold text-emerald-700 dark:text-emerald-300 mt-0.5">{{ summary.completed_manifests }}</p>
                        </div>
                        <div class="p-2.5 rounded-xl bg-blue-50/70 dark:bg-blue-500/10 border border-blue-200/70 dark:border-blue-500/20 text-center">
                            <p class="text-[10px] text-blue-700 dark:text-blue-300 font-medium">Total Koli</p>
                            <p class="text-sm font-extrabold text-blue-700 dark:text-blue-300 mt-0.5">{{ summary.total_kolis }}</p>
                        </div>
                    </div>

                    <div class="flex gap-1.5">
                        <button
                            v-for="tab in [
                                { key: 'ALL', label: 'Semua' },
                                { key: 'ACTIVE', label: 'Berjalan' },
                                { key: 'COMPLETED', label: 'Selesai' },
                            ]"
                            :key="tab.key"
                            type="button"
                            @click="statusFilter = tab.key"
                            class="flex-1 py-1.5 rounded-lg text-xs font-semibold transition"
                            :class="statusFilter === tab.key
                                ? 'bg-primary text-white shadow-sm'
                                : 'bg-gray-100 dark:bg-[#242931] text-gray-600 dark:text-gray-300'"
                        >
                            {{ tab.label }}
                        </button>
                    </div>
                </div>

                <!-- Daftar Riwayat Manifest -->
                <div class="p-4 pb-8 space-y-3 overflow-y-auto flex-1">
                    <div v-if="isLoading && manifests.length === 0" class="py-12 text-center text-gray-400 text-xs">
                        <i class="ri-loader-4-line animate-spin text-2xl block mb-2"></i>
                        Memuat riwayat pengiriman...
                    </div>

                    <div v-else-if="manifests.length === 0" class="py-12 text-center bg-white dark:bg-[#1A1D22] rounded-2xl border border-dashed border-gray-200 dark:border-[#2A3039] px-4">
                        <i class="ri-route-line text-3xl text-gray-400 block mb-2"></i>
                        <p class="text-xs font-semibold text-gray-700 dark:text-gray-200">Belum ada riwayat pengiriman</p>
                        <p class="text-[11px] text-gray-400 mt-0.5">Surat tugas yang pernah Anda jalankan akan tersimpan di sini.</p>
                    </div>

                    <div
                        v-else
                        v-for="m in manifests"
                        :key="m.id"
                        class="bg-white dark:bg-[#1A1D22] rounded-xl border border-gray-200 dark:border-[#2A3039] overflow-hidden"
                    >
                        <button
                            type="button"
                            @click="toggleExpand(m.id)"
                            class="w-full p-3.5 text-left flex items-start justify-between gap-3 hover:bg-gray-50/70 dark:hover:bg-white/[0.02] transition"
                        >
                            <div class="min-w-0 space-y-1">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="text-xs font-mono font-extrabold text-gray-900 dark:text-white">#{{ m.id }}</span>
                                    <span
                                        class="px-2 py-0.5 rounded text-[10px] font-bold"
                                        :class="m.manifest_type === 'PICKUP'
                                            ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300'
                                            : 'bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300'"
                                    >
                                        {{ m.manifest_type_label }}
                                    </span>
                                    <span
                                        class="px-2 py-0.5 rounded-full text-[10px] font-semibold"
                                        :class="m.is_completed
                                            ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
                                            : 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'"
                                    >
                                        {{ m.is_completed ? 'Selesai' : m.status }}
                                    </span>
                                </div>

                                <p class="text-xs font-semibold text-gray-700 dark:text-gray-200 truncate">
                                    {{ m.expedition_name }}
                                    <span v-if="m.destination_name" class="text-gray-400 font-normal">→ {{ m.destination_name }}</span>
                                </p>
                                <p class="text-[11px] text-gray-400 dark:text-gray-500">
                                    {{ m.total_shipments }} resi · {{ m.total_kolis }} koli · {{ m.updated_at || m.created_at }}
                                </p>
                            </div>

                            <i
                                class="ri-arrow-down-s-line text-lg text-gray-400 shrink-0 transition-transform"
                                :class="{ 'rotate-180': expandedId === m.id }"
                            ></i>
                        </button>

                        <!-- Rincian Resi di Dalam Manifest -->
                        <div
                            v-if="expandedId === m.id"
                            class="border-t border-gray-100 dark:border-[#2A3039] bg-gray-50/70 dark:bg-[#15181D] divide-y divide-gray-100 dark:divide-[#262B33]"
                        >
                            <div v-if="m.shipments.length === 0" class="px-3.5 py-3 text-[11px] text-gray-400">
                                Tidak ada rincian resi pada surat tugas ini.
                            </div>
                            <div
                                v-for="s in m.shipments"
                                :key="s.id"
                                class="px-3.5 py-2.5 flex items-start justify-between gap-2 text-xs"
                            >
                                <div class="min-w-0">
                                    <p class="font-mono font-bold text-gray-900 dark:text-white text-[11px]">{{ s.tracking_number }}</p>
                                    <p class="text-[11px] text-gray-600 dark:text-gray-300 truncate">
                                        {{ s.party_name }} · {{ s.destination }}
                                    </p>
                                    <p class="text-[10px] text-gray-400 dark:text-gray-500 mt-0.5">
                                        {{ s.koli_count }} koli · {{ s.status }}
                                        <span v-if="s.delivered_at"> · {{ s.delivered_at }}</span>
                                    </p>
                                </div>
                                <div class="text-right shrink-0 space-y-1">
                                    <span
                                        v-if="s.total_cod > 0"
                                        class="block text-[11px] font-bold font-mono text-amber-700 dark:text-amber-300"
                                    >
                                        COD {{ formatCurrency(s.total_cod) }}
                                    </span>
                                    <a
                                        v-if="s.pod_photo_url"
                                        :href="s.pod_photo_url"
                                        target="_blank"
                                        class="inline-flex items-center gap-1 text-[10px] font-semibold text-primary hover:underline"
                                    >
                                        <i class="ri-image-line"></i> Bukti Terima
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
