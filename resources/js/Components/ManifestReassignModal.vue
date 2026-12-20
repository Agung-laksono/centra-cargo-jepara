<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { useEcho } from '@/Composables/useEcho';

const props = defineProps({
    show: { type: Boolean, default: false },
    manifestType: { type: String, default: 'ALL' }, // 'ALL' | 'PICKUP' | 'DELIVERY'
    expeditionId: { type: [Number, String], default: null },
});

const emit = defineEmits(['close', 'updated']);

const page = usePage();
const { getEcho } = useEcho();

const requests = ref([]);
const isLoading = ref(false);
const statusFilter = ref('PENDING'); // 'PENDING' | 'ALL' | 'APPROVED' | 'REJECTED'
const typeFilter = ref(props.manifestType || 'ALL');
const processingId = ref(null);
const rejectTarget = ref(null);
const rejectReason = ref('');
const feedbackMsg = ref(null);

let echoChannels = [];
let pollTimer = null;
let feedbackTimer = null;

const showFeedback = (type, text) => {
    clearTimeout(feedbackTimer);
    feedbackMsg.value = { type, text };
    feedbackTimer = setTimeout(() => {
        if (feedbackMsg.value?.text === text) {
            feedbackMsg.value = null;
        }
    }, 5000);
};

const fetchRequests = async ({ silent = false } = {}) => {
    try {
        if (!silent) isLoading.value = true;
        const res = await axios.get('/api/expedition/manifest-reassign-requests', {
            params: {
                expedition_id: props.expeditionId || undefined,
                manifest_type: typeFilter.value,
                status: 'ALL',
            },
        });
        if (res.data?.requests) {
            requests.value = res.data.requests;
        }
    } catch (e) {
        console.warn('Gagal memuat permintaan pengalihan surat jalan:', e);
    } finally {
        if (!silent) isLoading.value = false;
    }
};

const filteredRequests = computed(() => {
    return requests.value.filter((item) => {
        if (typeFilter.value !== 'ALL' && item.manifest_type !== typeFilter.value) return false;
        if (statusFilter.value !== 'ALL' && item.status !== statusFilter.value) return false;
        return true;
    });
});

const pendingCount = computed(() => requests.value.filter((r) => r.status === 'PENDING').length);

const syncAuthBadge = () => {
    router.reload({
        only: ['auth'],
        preserveScroll: true,
        preserveState: true,
    });
};

const handleAction = async (item, targetStatus, reason = '') => {
    try {
        processingId.value = item.id;
        const res = await axios.post(`/api/expedition/manifest-reassign-requests/${item.id}/status`, {
            status: targetStatus,
            rejection_reason: reason || null,
        });
        showFeedback('success', res.data?.message || 'Status pengalihan diperbarui.');
        rejectTarget.value = null;
        rejectReason.value = '';
        await fetchRequests({ silent: true });
        syncAuthBadge();
        emit('updated', res.data?.request);
    } catch (e) {
        showFeedback('error', e.response?.data?.message || 'Gagal memproses pengalihan.');
    } finally {
        processingId.value = null;
    }
};

const setupEcho = () => {
    cleanupEcho();
    const echo = getEcho();
    if (!echo) return;

    const expId = props.expeditionId || page.props.auth?.user?.expedition_id;
    const channelNames = ['manifests'];
    if (expId) {
        channelNames.push(`expedition.${expId}`);
    }

    channelNames.forEach((name) => {
        const ch = echo.channel(name);
        const onChanged = () => {
            if (props.show) {
                fetchRequests({ silent: true });
            }
        };
        ch.listen('.manifest.reassign_requested', onChanged);
        ch.listen('.manifest.reassign_updated', onChanged);
        echoChannels.push({ channel: ch, name });
    });
};

const cleanupEcho = () => {
    echoChannels.forEach(({ channel }) => {
        try {
            channel.stopListening('.manifest.reassign_requested');
            channel.stopListening('.manifest.reassign_updated');
        } catch (e) {}
    });
    echoChannels = [];
};

const startPolling = () => {
    stopPolling();
    pollTimer = setInterval(() => {
        if (props.show) fetchRequests({ silent: true });
    }, 8000);
};

const stopPolling = () => {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
};

watch(() => props.manifestType, (val) => {
    typeFilter.value = val || 'ALL';
});

watch(() => props.show, (isOpen) => {
    if (isOpen) {
        typeFilter.value = props.manifestType || 'ALL';
        fetchRequests();
        setupEcho();
        startPolling();
    } else {
        rejectTarget.value = null;
        rejectReason.value = '';
        stopPolling();
        cleanupEcho();
    }
});

onBeforeUnmount(() => {
    stopPolling();
    cleanupEcho();
    clearTimeout(feedbackTimer);
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="show"
            class="fixed inset-0 z-[260] bg-black/60 backdrop-blur-xs flex items-end sm:items-center justify-center p-0 sm:p-4 animate-fadeIn"
            @click.self="emit('close')"
        >
            <div class="bg-white w-full max-w-lg rounded-t-3xl sm:rounded-3xl shadow-2xl border border-gray-100 max-h-[88dvh] flex flex-col overflow-hidden">
                <!-- Header -->
                <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3 bg-gradient-to-r from-amber-50/70 to-white shrink-0">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-10 h-10 rounded-2xl bg-amber-100 text-amber-700 flex items-center justify-center text-xl shrink-0">
                            <i class="ri-route-line"></i>
                        </div>
                        <div class="min-w-0">
                            <h3 class="font-black text-gray-900 text-sm sm:text-base flex items-center gap-2">
                                <span class="truncate">Pengalihan Surat Jalan</span>
                                <span v-if="pendingCount > 0" class="px-2 py-0.5 rounded-full bg-amber-500 text-white text-[10px] font-black shrink-0">
                                    {{ pendingCount }} Menunggu
                                </span>
                            </h3>
                            <p class="text-[11px] text-gray-500 truncate">Persetujuan resmi admin jika supir pengganti men-scan surat jalan</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        @click="emit('close')"
                        class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center shrink-0 cursor-pointer"
                    >
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>

                <!-- Filters -->
                <div class="px-5 py-3 border-b border-gray-100 bg-gray-50/70 flex flex-wrap items-center justify-between gap-2 shrink-0">
                    <div class="flex items-center gap-1.5">
                        <button
                            v-for="tab in [
                                { key: 'PENDING', label: `Menunggu (${pendingCount})` },
                                { key: 'APPROVED', label: 'Disetujui' },
                                { key: 'REJECTED', label: 'Ditolak' },
                                { key: 'ALL', label: 'Semua' },
                            ]"
                            :key="tab.key"
                            type="button"
                            @click="statusFilter = tab.key"
                            class="px-2.5 py-1 rounded-xl text-[11px] font-bold transition cursor-pointer"
                            :class="statusFilter === tab.key ? 'bg-primary text-white shadow-xs' : 'bg-white text-gray-600 border border-gray-200 hover:bg-gray-100'"
                        >
                            {{ tab.label }}
                        </button>
                    </div>
                    <div class="flex items-center gap-1">
                        <button
                            v-for="t in [
                                { key: 'ALL', label: 'Semua Tipe' },
                                { key: 'PICKUP', label: 'Pickup' },
                                { key: 'DELIVERY', label: 'Lintas' },
                            ]"
                            :key="t.key"
                            type="button"
                            @click="typeFilter = t.key"
                            class="px-2 py-1 rounded-lg text-[10px] font-bold transition cursor-pointer"
                            :class="typeFilter === t.key ? 'bg-gray-900 text-white' : 'text-gray-500 hover:bg-gray-200/70'"
                        >
                            {{ t.label }}
                        </button>
                    </div>
                </div>

                <!-- Feedback -->
                <div v-if="feedbackMsg" class="px-5 pt-3 shrink-0">
                    <div
                        class="p-3 rounded-2xl text-xs font-bold flex items-center gap-2 border"
                        :class="feedbackMsg.type === 'success' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-red-50 text-red-700 border-red-200'"
                    >
                        <i :class="feedbackMsg.type === 'success' ? 'ri-checkbox-circle-fill text-emerald-600' : 'ri-error-warning-fill text-red-600'" class="text-base shrink-0"></i>
                        <span>{{ feedbackMsg.text }}</span>
                    </div>
                </div>

                <!-- Body -->
                <div class="p-5 overflow-y-auto space-y-3 flex-1">
                    <div v-if="isLoading" class="py-12 text-center text-gray-400 text-xs font-semibold">
                        <i class="ri-loader-4-line animate-spin text-2xl block mb-2 text-primary"></i>
                        Memuat daftar permintaan pengalihan...
                    </div>

                    <div v-else-if="filteredRequests.length === 0" class="py-12 text-center space-y-2">
                        <div class="w-12 h-12 rounded-2xl bg-gray-100 text-gray-400 flex items-center justify-center mx-auto text-2xl">
                            <i class="ri-shield-check-line"></i>
                        </div>
                        <p class="text-xs font-bold text-gray-600">Tidak ada permintaan pengalihan pada filter ini.</p>
                        <p class="text-[11px] text-gray-400">Jika supir lain men-scan surat jalan yang sedang aktif, pengajuannya akan muncul di sini.</p>
                    </div>

                    <div
                        v-for="item in filteredRequests"
                        :key="item.id"
                        class="p-4 rounded-2xl border transition space-y-3"
                        :class="item.status === 'PENDING' ? 'bg-amber-50/40 border-amber-200' : 'bg-white border-gray-200'"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5 flex-wrap">
                                    <span class="px-2 py-0.5 rounded-lg bg-gray-900 text-white text-[10px] font-black font-mono">
                                        {{ item.manifest_code }}
                                    </span>
                                    <span
                                        class="px-2 py-0.5 rounded-lg text-[10px] font-bold"
                                        :class="item.manifest_type === 'PICKUP' ? 'bg-indigo-100 text-indigo-700' : 'bg-sky-100 text-sky-700'"
                                    >
                                        {{ item.manifest_type === 'PICKUP' ? 'Pickup' : 'Lintas' }}
                                    </span>
                                    <span class="text-[10px] font-bold text-gray-500">
                                        {{ item.koli_count }} Koli
                                    </span>
                                    <span v-if="item.manifest_status === 'IN_TRANSIT'" class="px-2 py-0.5 rounded-lg bg-rose-100 text-rose-700 text-[10px] font-bold">
                                        Sedang Jalan (IN_TRANSIT)
                                    </span>
                                </div>
                                <p class="text-[11px] text-gray-400 mt-1">
                                    {{ item.expedition_name }} • {{ item.created_human || item.created_at }}
                                </p>
                            </div>
                            <span
                                class="px-2.5 py-0.5 rounded-full text-[10px] font-black shrink-0"
                                :class="{
                                    'bg-amber-100 text-amber-800': item.status === 'PENDING',
                                    'bg-emerald-100 text-emerald-700': item.status === 'APPROVED',
                                    'bg-red-100 text-red-700': item.status === 'REJECTED',
                                }"
                            >
                                {{ item.status === 'PENDING' ? 'MENUNGGU' : (item.status === 'APPROVED' ? 'DISETUJUI' : 'DITOLAK') }}
                            </span>
                        </div>

                        <!-- Alih Tugas Dari -> Ke -->
                        <div class="grid grid-cols-[1fr_auto_1fr] items-center gap-2 p-2.5 rounded-xl bg-white border border-gray-200/80 text-xs">
                            <div class="min-w-0">
                                <p class="text-[10px] font-bold text-gray-400 uppercase">Supir Saat Ini</p>
                                <p class="font-black text-gray-800 truncate">{{ item.from_driver_name }}</p>
                                <p class="text-[10px] text-gray-500 truncate">{{ item.from_vehicle_name }}</p>
                            </div>
                            <div class="w-7 h-7 rounded-full bg-amber-100 text-amber-700 flex items-center justify-center shrink-0">
                                <i class="ri-arrow-right-line text-sm"></i>
                            </div>
                            <div class="min-w-0 text-right">
                                <p class="text-[10px] font-bold text-primary uppercase">Supir Pengaju</p>
                                <p class="font-black text-gray-900 truncate">{{ item.to_driver_name }}</p>
                                <p class="text-[10px] text-gray-500 truncate">{{ item.to_vehicle_name }}</p>
                            </div>
                        </div>

                        <p v-if="item.reason" class="text-[11px] text-gray-700 bg-white/80 px-3 py-2 rounded-xl border border-gray-200/70">
                            <span class="font-bold text-gray-500">Alasan supir:</span> "{{ item.reason }}"
                        </p>

                        <p v-if="item.status !== 'PENDING' && item.reviewer_name" class="text-[10px] text-gray-500">
                            Diproses oleh <span class="font-bold text-gray-700">{{ item.reviewer_name }}</span> ({{ item.reviewed_at }})
                            <span v-if="item.rejection_reason"> — Alasan tolak: "{{ item.rejection_reason }}"</span>
                        </p>

                        <!-- Reject reason input -->
                        <div v-if="rejectTarget?.id === item.id" class="space-y-2 pt-1">
                            <input
                                type="text"
                                v-model="rejectReason"
                                placeholder="Alasan penolakan (opsional, misal: barang masih tanggung jawab supir awal)"
                                class="w-full px-3 py-2 rounded-xl border border-red-200 text-xs focus:ring-red-400 focus:border-red-400"
                            />
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    @click="rejectTarget = null; rejectReason = ''"
                                    class="flex-1 py-2 rounded-xl border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="button"
                                    @click="handleAction(item, 'REJECTED', rejectReason)"
                                    :disabled="processingId === item.id"
                                    class="flex-1 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-bold cursor-pointer disabled:opacity-50"
                                >
                                    {{ processingId === item.id ? 'Menolak...' : 'Konfirmasi Tolak' }}
                                </button>
                            </div>
                        </div>

                        <!-- Action buttons -->
                        <div v-else-if="item.status === 'PENDING'" class="flex gap-2 pt-1">
                            <button
                                type="button"
                                @click="rejectTarget = item; rejectReason = ''"
                                :disabled="processingId === item.id"
                                class="flex-1 py-2 rounded-xl border border-red-200 bg-red-50 hover:bg-red-100 text-red-700 text-xs font-bold transition cursor-pointer disabled:opacity-50"
                            >
                                Tolak
                            </button>
                            <button
                                type="button"
                                @click="handleAction(item, 'APPROVED')"
                                :disabled="processingId === item.id"
                                class="flex-1 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-sm transition cursor-pointer disabled:opacity-50 flex items-center justify-center gap-1"
                            >
                                <i v-if="processingId === item.id" class="ri-loader-4-line animate-spin"></i>
                                <span>Setujui &amp; Alihkan</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
