<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import ArmadaHeaderTabs from '@/Components/ArmadaHeaderTabs.vue';
import ExpeditionHandshakeModal from '@/Components/ExpeditionHandshakeModal.vue';
import { useEcho } from '@/Composables/useEcho';
import { usePageSwipe } from '@/Composables/usePageSwipe';

const props = defineProps({
    drivers: { type: Array, default: () => [] },
    isSuperAdmin: { type: Boolean, default: false },
});

const page = usePage();
const { getEcho, connectionState } = useEcho();
let echoChannel = null;
let fallbackPollTimer = null;

const statusFilter = ref('ALL'); // 'ALL', 'PENDING', 'ACTIVE', 'REJECTED', 'BLOCKED'
const scopeFilter = ref('ALL'); // 'ALL', 'INDEPENDENT', 'PARTNER'
const searchQuery = ref('');
const updatingKey = ref(null);
const feedbackMsg = ref(null);
const previewPhoto = ref(null);
const blockModalDriver = ref(null);
const blockReasonInput = ref('');
const isBlockingDriver = ref(false);
const isHandshakeModalOpen = ref(false);

const canSwipeToLocation = computed(() => !props.isSuperAdmin && !['DRIVER_PICKUP', 'DRIVER_LINTAS', 'GUDANG', 'KEUANGAN'].includes(page.props.auth?.user?.role));

const {
    onTouchStart: onArmadaTouchStart,
    onTouchMove: onArmadaTouchMove,
    onTouchEnd: onArmadaTouchEnd,
    pageSwipeStyle,
} = usePageSwipe({
    getPrevUrl: () => route('lokasi-supir'),
    isEnabled: () => canSwipeToLocation.value,
});

const isVerifiedOrActive = (drv) => {
    return drv.effective_status === 'VERIFIED' || drv.effective_status === 'ACTIVE';
};

const isPending = (drv) => {
    return drv.effective_status === 'PENDING';
};

const isRejectedOrInactive = (drv) => {
    return drv.effective_status === 'REJECTED' || drv.effective_status === 'INACTIVE';
};

const stats = computed(() => {
    const list = props.drivers || [];
    return {
        total: list.length,
        pending: list.filter((d) => !d.is_blocked && isPending(d)).length,
        verified: list.filter((d) => !d.is_blocked && isVerifiedOrActive(d)).length,
        rejected: list.filter((d) => !d.is_blocked && isRejectedOrInactive(d)).length,
        blocked: list.filter((d) => d.is_blocked).length,
        independentPending: list.filter((d) => !d.is_blocked && d.is_independent && isPending(d)).length,
    };
});

const filteredDrivers = computed(() => {
    let list = props.drivers || [];

    if (props.isSuperAdmin) {
        if (scopeFilter.value === 'INDEPENDENT') {
            list = list.filter((d) => d.is_independent);
        } else if (scopeFilter.value === 'PARTNER') {
            list = list.filter((d) => !d.is_independent);
        }
    }

    if (statusFilter.value === 'BLOCKED') {
        list = list.filter((d) => d.is_blocked);
    } else if (statusFilter.value === 'PENDING') {
        list = list.filter((d) => !d.is_blocked && isPending(d));
    } else if (statusFilter.value === 'ACTIVE') {
        list = list.filter((d) => !d.is_blocked && isVerifiedOrActive(d));
    } else if (statusFilter.value === 'REJECTED') {
        list = list.filter((d) => !d.is_blocked && isRejectedOrInactive(d));
    }

    if (searchQuery.value.trim()) {
        const q = searchQuery.value.toLowerCase().trim();
        list = list.filter((d) =>
            (d.name && d.name.toLowerCase().includes(q)) ||
            (d.phone && d.phone.toLowerCase().includes(q)) ||
            (d.nik && d.nik.toLowerCase().includes(q)) ||
            (d.vehicle_name && d.vehicle_name.toLowerCase().includes(q)) ||
            (d.expedition_name && d.expedition_name.toLowerCase().includes(q))
        );
    }

    return list;
});

const handleUpdateDriver = async (drv, actionStatus) => {
    const key = `${drv.is_independent ? 'ind' : 'prt'}-${drv.id}`;
    try {
        updatingKey.value = key;
        feedbackMsg.value = null;

        let res;
        if (drv.is_independent) {
            res = await axios.post(`/api/super-admin/independent-drivers/${drv.driver_id}/status`, {
                status: actionStatus,
            });
        } else {
            const partnershipId = drv.partnership_id || drv.partnerships?.[0]?.id;
            res = await axios.post(`/api/expedition/partner-requests/${partnershipId}/status`, {
                status: actionStatus,
            });
        }

        feedbackMsg.value = {
            type: 'success',
            text: res.data?.message || 'Status supir berhasil diperbarui.',
        };

        router.reload({ preserveScroll: true });
        setTimeout(() => {
            feedbackMsg.value = null;
        }, 4500);
    } catch (e) {
        feedbackMsg.value = {
            type: 'error',
            text: e.response?.data?.message || 'Gagal memperbarui status supir.',
        };
    } finally {
        updatingKey.value = null;
    }
};

const openBlockModal = (drv) => {
    blockModalDriver.value = drv;
    blockReasonInput.value = drv.blocked_reason || '';
};

const submitToggleDriverBlock = async (drv, shouldBlock, reason = '') => {
    if (!drv) return;
    const key = `blk-${drv.driver_id}`;
    try {
        isBlockingDriver.value = true;
        updatingKey.value = key;
        feedbackMsg.value = null;

        const res = await axios.post(`/api/super-admin/drivers/${drv.driver_id}/block`, {
            is_blocked: shouldBlock,
            reason: shouldBlock ? reason.trim() : null,
        });

        feedbackMsg.value = {
            type: 'success',
            text: res.data?.message || (shouldBlock ? 'Supir berhasil diblokir.' : 'Pemblokiran supir berhasil dibuka.'),
        };

        blockModalDriver.value = null;
        blockReasonInput.value = '';
        router.reload({ preserveScroll: true });
        setTimeout(() => {
            feedbackMsg.value = null;
        }, 4500);
    } catch (e) {
        feedbackMsg.value = {
            type: 'error',
            text: e.response?.data?.message || 'Gagal memperbarui status blokir supir.',
        };
    } finally {
        isBlockingDriver.value = false;
        updatingKey.value = null;
    }
};

let reloadTimer = null;
let visibilitySyncHandler = null;

const triggerRealtimeReload = () => {
    clearTimeout(reloadTimer);
    reloadTimer = setTimeout(() => {
        router.reload({ preserveScroll: true, preserveState: true });
    }, 200);
};

const scheduleVerificationPoll = () => {
    clearTimeout(fallbackPollTimer);
    if (connectionState.value === 'connected') return;

    fallbackPollTimer = setTimeout(() => {
        if (typeof document === 'undefined' || document.visibilityState === 'visible') {
            router.reload({ preserveScroll: true, preserveState: true });
        }
        scheduleVerificationPoll();
    }, 6000);
};

watch(connectionState, (next, prev) => {
    if (next === 'connected' && prev !== 'connected') {
        clearTimeout(fallbackPollTimer);
        triggerRealtimeReload();
    } else if (next !== 'connected') {
        scheduleVerificationPoll();
    }
});

onMounted(() => {
    const echo = getEcho();
    if (echo) {
        const userExpId = page.props.auth?.user?.expedition_id;
        const channelName = userExpId ? `expedition.${userExpId}` : 'expeditions';
        echoChannel = echo.channel(channelName);

        echoChannel.listen('.partnership.requested', triggerRealtimeReload);
        echoChannel.listen('partnership.requested', triggerRealtimeReload);
        echoChannel.listen('.partnership.status_updated', triggerRealtimeReload);
        echoChannel.listen('partnership.status_updated', triggerRealtimeReload);
        echoChannel.listen('.driver.kyc_updated', triggerRealtimeReload);
        echoChannel.listen('driver.kyc_updated', triggerRealtimeReload);
        echoChannel.listen('.driver.block_updated', triggerRealtimeReload);
        echoChannel.listen('driver.block_updated', triggerRealtimeReload);
        if (props.isSuperAdmin) {
            echoChannel.listen('.independent_driver.registered', triggerRealtimeReload);
            echoChannel.listen('independent_driver.registered', triggerRealtimeReload);
        }
    }

    if (typeof document !== 'undefined') {
        visibilitySyncHandler = () => {
            if (document.visibilityState === 'visible') {
                triggerRealtimeReload();
            }
        };
        document.addEventListener('visibilitychange', visibilitySyncHandler);
    }

    scheduleVerificationPoll();
});

onUnmounted(() => {
    clearTimeout(reloadTimer);
    clearTimeout(fallbackPollTimer);
    if (typeof document !== 'undefined' && visibilitySyncHandler) {
        document.removeEventListener('visibilitychange', visibilitySyncHandler);
        visibilitySyncHandler = null;
    }
    if (echoChannel) {
        try {
            echoChannel.stopListening('.partnership.requested', triggerRealtimeReload);
            echoChannel.stopListening('partnership.requested', triggerRealtimeReload);
            echoChannel.stopListening('.partnership.status_updated', triggerRealtimeReload);
            echoChannel.stopListening('partnership.status_updated', triggerRealtimeReload);
            echoChannel.stopListening('.driver.kyc_updated', triggerRealtimeReload);
            echoChannel.stopListening('driver.kyc_updated', triggerRealtimeReload);
            echoChannel.stopListening('.driver.block_updated', triggerRealtimeReload);
            echoChannel.stopListening('driver.block_updated', triggerRealtimeReload);
            echoChannel.stopListening('.independent_driver.registered', triggerRealtimeReload);
            echoChannel.stopListening('independent_driver.registered', triggerRealtimeReload);
        } catch (e) {}
        echoChannel = null;
    }
});
</script>

<template>
    <div>
        <Head :title="isSuperAdmin ? 'Verifikasi Pendaftar Supir' : 'Armada & Supir - Verifikasi'" />

        <AdminLayout :title="isSuperAdmin ? 'Verifikasi Pendaftar Supir' : 'Armada & Supir'">
            <template #header_tabs>
                <ArmadaHeaderTabs />
            </template>
            <div
                class="p-4 sm:p-6 max-w-7xl mx-auto space-y-6"
                :style="pageSwipeStyle"
                @touchstart="onArmadaTouchStart"
                @touchmove="onArmadaTouchMove"
                @touchend="onArmadaTouchEnd"
            >
                <!-- Header -->
                <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2.5 flex-wrap">
                            <h1 class="text-xl sm:text-2xl font-extrabold text-gray-900">Verifikasi &amp; Data Pendaftar Supir</h1>
                            <span
                                v-if="stats.pending > 0"
                                class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-300 text-xs font-extrabold"
                            >
                                {{ stats.pending }} Menunggu Verifikasi
                            </span>
                        </div>
                        <p class="text-xs sm:text-sm text-gray-500 mt-1">
                            {{
                                isSuperAdmin
                                    ? 'Periksa identitas lengkap, NIK, armada, foto KTP, dan foto selfie pendaftar supir independen maupun mitra ekspedisi.'
                                    : 'Periksa identitas lengkap, NIK, armada, foto KTP, dan foto selfie supir yang mengajukan kemitraan ke ekspedisi Anda.'
                            }}
                        </p>
                    </div>

                    <div class="flex items-center gap-2 flex-wrap shrink-0 text-xs">
                        <button
                            v-if="!isSuperAdmin && page.props.auth?.user?.expedition_id"
                            type="button"
                            @click="isHandshakeModalOpen = true"
                            class="px-3 py-2 rounded-xl bg-blue-50 hover:bg-blue-100 border border-blue-200 text-blue-700 font-bold flex items-center gap-1.5 transition"
                        >
                            <i class="ri-qr-code-line text-sm"></i>
                            <span>QR Kemitraan Supir</span>
                        </button>
                        <div class="px-3 py-2 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 font-bold">
                            Menunggu: {{ stats.pending }}
                        </div>
                        <div class="px-3 py-2 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 font-bold">
                            Aktif / Terverifikasi: {{ stats.verified }}
                        </div>
                    </div>
                </div>

                <!-- Feedback -->
                <div
                    v-if="feedbackMsg"
                    class="p-3.5 rounded-2xl text-xs sm:text-sm font-semibold flex items-center justify-between border"
                    :class="feedbackMsg.type === 'success' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-red-50 text-red-800 border-red-200'"
                >
                    <div class="flex items-center gap-2">
                        <i :class="feedbackMsg.type === 'success' ? 'ri-checkbox-circle-fill text-emerald-600 text-lg' : 'ri-error-warning-fill text-red-600 text-lg'"></i>
                        <span>{{ feedbackMsg.text }}</span>
                    </div>
                    <button type="button" @click="feedbackMsg = null" class="text-gray-400 hover:text-gray-700">
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>

                <!-- Filter & Search -->
                <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 space-y-3">
                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
                        <div class="relative flex-1 max-w-md">
                            <i class="ri-search-line absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                            <input
                                type="text"
                                v-model="searchQuery"
                                placeholder="Cari nama supir, NIK, No. WhatsApp, plat armada..."
                                class="w-full pl-9 pr-4 py-2 text-xs sm:text-sm rounded-xl border border-gray-200 text-gray-800 focus:border-primary focus:ring-1 focus:ring-primary"
                            />
                        </div>

                        <div v-if="isSuperAdmin" class="flex items-center gap-1.5 flex-wrap text-xs">
                            <button
                                type="button"
                                @click="scopeFilter = 'ALL'"
                                class="px-3 py-1.5 rounded-xl font-bold transition"
                                :class="scopeFilter === 'ALL' ? 'bg-slate-900 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
                            >
                                Semua Sumber
                            </button>
                            <button
                                type="button"
                                @click="scopeFilter = 'INDEPENDENT'"
                                class="px-3 py-1.5 rounded-xl font-bold transition flex items-center gap-1.5"
                                :class="scopeFilter === 'INDEPENDENT' ? 'bg-primary text-white' : 'bg-primary/10 text-primary hover:bg-primary/20'"
                            >
                                <span>Supir Independen (Super Admin)</span>
                                <span v-if="stats.independentPending > 0" class="px-1.5 py-0.2 rounded-full bg-amber-400 text-black text-[10px] font-black">
                                    {{ stats.independentPending }}
                                </span>
                            </button>
                            <button
                                type="button"
                                @click="scopeFilter = 'PARTNER'"
                                class="px-3 py-1.5 rounded-xl font-bold transition"
                                :class="scopeFilter === 'PARTNER' ? 'bg-blue-600 text-white' : 'bg-blue-50 text-blue-700 hover:bg-blue-100'"
                            >
                                Mitra Ekspedisi
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 flex-wrap text-xs pt-1 border-t border-gray-100">
                        <button
                            type="button"
                            @click="statusFilter = 'ALL'"
                            class="px-3 py-1.5 rounded-lg font-bold transition"
                            :class="statusFilter === 'ALL' ? 'bg-slate-900 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
                        >
                            Semua ({{ stats.total }})
                        </button>
                        <button
                            type="button"
                            @click="statusFilter = 'PENDING'"
                            class="px-3 py-1.5 rounded-lg font-bold transition"
                            :class="statusFilter === 'PENDING' ? 'bg-amber-500 text-white' : 'bg-amber-50 text-amber-800 hover:bg-amber-100'"
                        >
                            Menunggu ({{ stats.pending }})
                        </button>
                        <button
                            type="button"
                            @click="statusFilter = 'ACTIVE'"
                            class="px-3 py-1.5 rounded-lg font-bold transition"
                            :class="statusFilter === 'ACTIVE' ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
                        >
                            Terverifikasi / Aktif ({{ stats.verified }})
                        </button>
                        <button
                            type="button"
                            @click="statusFilter = 'REJECTED'"
                            class="px-3 py-1.5 rounded-lg font-bold transition"
                            :class="statusFilter === 'REJECTED' ? 'bg-red-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
                        >
                            Ditolak / Nonaktif ({{ stats.rejected }})
                        </button>
                        <button
                            v-if="isSuperAdmin"
                            type="button"
                            @click="statusFilter = 'BLOCKED'"
                            class="px-3 py-1.5 rounded-lg font-bold transition flex items-center gap-1"
                            :class="statusFilter === 'BLOCKED' ? 'bg-rose-700 text-white' : 'bg-rose-50 text-rose-700 hover:bg-rose-100'"
                        >
                            <i class="ri-forbid-2-line"></i>
                            <span>Diblokir ({{ stats.blocked }})</span>
                        </button>
                    </div>
                </div>

                <!-- Grid Kartu Pendaftar -->
                <div v-if="filteredDrivers.length > 0" class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                    <div
                        v-for="drv in filteredDrivers"
                        :key="`${drv.is_independent ? 'ind' : 'prt'}-${drv.id}`"
                        class="bg-white rounded-2xl border shadow-sm overflow-hidden flex flex-col justify-between"
                        :class="drv.is_blocked ? 'border-rose-300 ring-1 ring-rose-100 bg-rose-50/10' : (isPending(drv) ? 'border-amber-300 ring-1 ring-amber-100' : 'border-gray-100')"
                    >
                        <div class="p-5 space-y-4">
                            <!-- Top Info -->
                            <div class="flex items-start justify-between gap-3">
                                <div class="flex items-start gap-3 min-w-0">
                                    <div
                                        class="w-11 h-11 rounded-xl flex items-center justify-center font-extrabold text-sm text-white shrink-0"
                                        :class="drv.is_blocked ? 'bg-rose-700' : (isVerifiedOrActive(drv) ? 'bg-emerald-600' : (isPending(drv) ? 'bg-amber-500' : 'bg-red-500'))"
                                    >
                                        {{ (drv.name || 'S').substring(0, 2).toUpperCase() }}
                                    </div>
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <h3 class="font-extrabold text-base text-gray-900 truncate">{{ drv.name }}</h3>
                                            <span
                                                v-if="drv.is_blocked"
                                                class="text-[10px] font-extrabold px-2 py-0.5 rounded-full uppercase bg-rose-100 text-rose-800 border border-rose-300 inline-flex items-center gap-1"
                                            >
                                                <i class="ri-forbid-2-line"></i> Diblokir
                                            </span>
                                            <span
                                                v-else
                                                class="text-[10px] font-extrabold px-2 py-0.5 rounded-full uppercase"
                                                :class="isVerifiedOrActive(drv) ? 'bg-emerald-100 text-emerald-800' : (isPending(drv) ? 'bg-amber-100 text-amber-800 border border-amber-300' : 'bg-red-100 text-red-700')"
                                            >
                                                {{ isVerifiedOrActive(drv) ? 'Terverifikasi / Aktif' : (isPending(drv) ? 'Menunggu Verifikasi' : drv.effective_status) }}
                                            </span>
                                        </div>
                                        <p class="text-xs text-gray-500 mt-0.5">{{ drv.role_label }}</p>
                                    </div>
                                </div>

                                <span
                                    class="text-[11px] font-bold px-2.5 py-1 rounded-lg shrink-0"
                                    :class="drv.is_independent ? 'bg-purple-50 text-purple-700 border border-purple-200' : 'bg-blue-50 text-blue-700 border border-blue-200'"
                                >
                                    {{ drv.expedition_name }}
                                </span>
                            </div>

                            <!-- Detail Identitas & Armada -->
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs bg-gray-50 rounded-xl p-3.5 border border-gray-100">
                                <div>
                                    <span class="text-[10px] font-bold text-gray-400 uppercase block">NIK / No. SIM</span>
                                    <span class="font-mono font-bold text-gray-900">{{ drv.nik || '-' }}</span>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold text-gray-400 uppercase block">No. WhatsApp</span>
                                    <a
                                        v-if="drv.wa_url"
                                        :href="drv.wa_url"
                                        target="_blank"
                                        class="font-bold text-emerald-600 hover:underline inline-flex items-center gap-1"
                                    >
                                        <i class="ri-whatsapp-line"></i> {{ drv.phone }}
                                    </a>
                                    <span v-else class="font-semibold text-gray-800">{{ drv.phone }}</span>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold text-gray-400 uppercase block">Armada Utama</span>
                                    <span class="font-semibold text-gray-900">{{ drv.vehicle_name }}</span>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold text-gray-400 uppercase block">Waktu Daftar</span>
                                    <span class="font-medium text-gray-700">{{ drv.created_at }} ({{ drv.created_at_human }})</span>
                                </div>
                                <div v-if="drv.vehicles && drv.vehicles.length > 1" class="sm:col-span-2 pt-1 border-t border-gray-200/70">
                                    <span class="text-[10px] font-bold text-gray-400 uppercase block mb-1">Semua Armada Terdaftar</span>
                                    <div class="flex flex-wrap gap-1.5">
                                        <span
                                            v-for="(v, idx) in drv.vehicles"
                                            :key="idx"
                                            class="px-2 py-0.5 rounded bg-white border border-gray-200 text-[11px] font-semibold text-gray-700"
                                        >
                                            {{ v }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- Info Blokir (Jika Diblokir) -->
                            <div v-if="drv.is_blocked" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-800 flex items-start gap-2">
                                <i class="ri-forbid-2-fill text-rose-600 text-base shrink-0 mt-0.5"></i>
                                <div class="min-w-0">
                                    <p class="font-bold">Akun Supir Diblokir {{ drv.blocked_at ? `(${drv.blocked_at})` : '' }}</p>
                                    <p class="text-[11px] text-rose-700 mt-0.5">
                                        {{ drv.blocked_reason ? `Alasan: ${drv.blocked_reason}` : 'Tidak ada alasan tertulis.' }}
                                    </p>
                                </div>
                            </div>

                            <!-- Foto KTP & Selfie Pegang KTP -->
                            <div class="grid grid-cols-2 gap-3">
                                <div class="space-y-1">
                                    <span class="text-[11px] font-bold text-gray-600 flex items-center gap-1">
                                        <i class="ri-bank-card-line text-primary"></i> Foto KTP / SIM
                                    </span>
                                    <button
                                        v-if="drv.ktp_photo_url"
                                        type="button"
                                        @click="previewPhoto = { title: `Foto KTP / SIM - ${drv.name}`, url: drv.ktp_photo_url }"
                                        class="group relative w-full h-40 rounded-xl overflow-hidden border border-gray-200 bg-gray-100 block"
                                    >
                                        <img :src="drv.ktp_photo_url" alt="Foto KTP" class="w-full h-full object-cover group-hover:scale-105 transition" />
                                        <span class="absolute bottom-2 right-2 px-2 py-0.5 rounded-md bg-black/75 text-[10px] font-bold text-white flex items-center gap-1">
                                            <i class="ri-zoom-in-line"></i> Perbesar
                                        </span>
                                    </button>
                                    <div v-else class="h-40 rounded-xl border border-dashed border-gray-200 bg-gray-50 flex flex-col items-center justify-center text-gray-400 text-xs">
                                        <i class="ri-image-line text-2xl mb-1"></i>
                                        <span>Belum ada foto KTP</span>
                                    </div>
                                </div>

                                <div class="space-y-1">
                                    <span class="text-[11px] font-bold text-gray-600 flex items-center gap-1">
                                        <i class="ri-user-smile-line text-primary"></i> Foto Diri (Selfie Pegang KTP)
                                    </span>
                                    <button
                                        v-if="drv.selfie_photo_url"
                                        type="button"
                                        @click="previewPhoto = { title: `Foto Diri & KTP - ${drv.name}`, url: drv.selfie_photo_url }"
                                        class="group relative w-full h-40 rounded-xl overflow-hidden border border-gray-200 bg-gray-100 block"
                                    >
                                        <img :src="drv.selfie_photo_url" alt="Foto Diri Pegang KTP" class="w-full h-full object-cover group-hover:scale-105 transition" />
                                        <span class="absolute bottom-2 right-2 px-2 py-0.5 rounded-md bg-black/75 text-[10px] font-bold text-white flex items-center gap-1">
                                            <i class="ri-zoom-in-line"></i> Perbesar
                                        </span>
                                    </button>
                                    <div v-else class="h-40 rounded-xl border border-dashed border-gray-200 bg-gray-50 flex flex-col items-center justify-center text-gray-400 text-xs">
                                        <i class="ri-user-line text-2xl mb-1"></i>
                                        <span>Belum ada foto selfie</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Action Footer -->
                        <div class="px-5 py-3.5 bg-gray-50 border-t border-gray-100 flex items-center justify-between gap-2 flex-wrap">
                            <span class="text-[11px] text-gray-500">
                                {{ drv.is_independent ? 'Hak Verifikasi: Super Admin' : `Mitra: ${drv.expedition_name}` }}
                            </span>

                            <div class="flex items-center gap-2 flex-wrap justify-end">
                                <template v-if="drv.is_blocked && isSuperAdmin">
                                    <button
                                        type="button"
                                        @click="submitToggleDriverBlock(drv, false)"
                                        :disabled="updatingKey === `blk-${drv.driver_id}`"
                                        class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs flex items-center gap-1.5 shadow-sm transition disabled:opacity-50"
                                    >
                                        <i v-if="updatingKey === `blk-${drv.driver_id}`" class="ri-loader-4-line animate-spin"></i>
                                        <i v-else class="ri-lock-unlock-line"></i>
                                        <span>Buka Blokir</span>
                                    </button>
                                </template>

                                <template v-else-if="!drv.is_blocked">
                                    <template v-if="isPending(drv)">
                                        <button
                                            type="button"
                                            @click="handleUpdateDriver(drv, 'REJECTED')"
                                            :disabled="updatingKey === `${drv.is_independent ? 'ind' : 'prt'}-${drv.id}`"
                                            class="px-3.5 py-2 rounded-xl border border-gray-300 bg-white hover:bg-red-50 hover:text-red-600 hover:border-red-200 text-gray-700 font-bold text-xs transition disabled:opacity-50"
                                        >
                                            Tolak
                                        </button>
                                        <button
                                            type="button"
                                            @click="handleUpdateDriver(drv, drv.is_independent ? 'VERIFIED' : 'ACTIVE')"
                                            :disabled="updatingKey === `${drv.is_independent ? 'ind' : 'prt'}-${drv.id}`"
                                            class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs flex items-center gap-1.5 shadow-sm transition disabled:opacity-50"
                                        >
                                            <i v-if="updatingKey === `${drv.is_independent ? 'ind' : 'prt'}-${drv.id}`" class="ri-loader-4-line animate-spin"></i>
                                            <i v-else class="ri-check-line font-bold"></i>
                                            <span>Setujui &amp; Verifikasi</span>
                                        </button>
                                    </template>

                                    <template v-else-if="isVerifiedOrActive(drv)">
                                        <button
                                            type="button"
                                            @click="handleUpdateDriver(drv, drv.is_independent ? 'REJECTED' : 'INACTIVE')"
                                            :disabled="updatingKey === `${drv.is_independent ? 'ind' : 'prt'}-${drv.id}`"
                                            class="px-3.5 py-2 rounded-xl bg-white border border-gray-200 hover:bg-red-50 hover:text-red-600 hover:border-red-200 text-gray-600 font-semibold text-xs transition disabled:opacity-50"
                                        >
                                            {{ drv.is_independent ? 'Cabut Verifikasi' : 'Nonaktifkan' }}
                                        </button>
                                    </template>

                                    <template v-else>
                                        <button
                                            type="button"
                                            @click="handleUpdateDriver(drv, drv.is_independent ? 'VERIFIED' : 'ACTIVE')"
                                            :disabled="updatingKey === `${drv.is_independent ? 'ind' : 'prt'}-${drv.id}`"
                                            class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs transition disabled:opacity-50"
                                        >
                                            {{ drv.is_independent ? 'Verifikasi Kembali' : 'Aktifkan Kembali' }}
                                        </button>
                                    </template>

                                    <button
                                        v-if="isSuperAdmin"
                                        type="button"
                                        @click="openBlockModal(drv)"
                                        :disabled="updatingKey === `blk-${drv.driver_id}`"
                                        class="px-3.5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs flex items-center gap-1 transition disabled:opacity-50"
                                    >
                                        <i class="ri-forbid-2-line"></i>
                                        <span>Blokir</span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Empty State -->
                <div v-else class="bg-white rounded-2xl border border-dashed border-gray-200 py-14 px-6 text-center">
                    <i class="ri-shield-user-line text-4xl text-gray-300 block mb-2"></i>
                    <h3 class="text-sm font-bold text-gray-700">Belum ada pendaftar supir yang sesuai filter</h3>
                    <p class="text-xs text-gray-400 mt-1">
                        Supir baru yang mendaftar lewat formulir aplikasi beserta foto KTP dan selfie akan muncul di sini.
                    </p>
                </div>
            </div>

            <!-- Modal Konfirmasi Blokir Supir -->
            <div
                v-if="blockModalDriver"
                class="fixed inset-0 z-[260] bg-black/70 backdrop-blur-sm flex items-center justify-center p-4"
                @click.self="!isBlockingDriver && (blockModalDriver = null)"
            >
                <div class="bg-white rounded-2xl max-w-md w-full p-5 space-y-4 shadow-2xl border border-gray-100">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-rose-100 text-rose-600 flex items-center justify-center text-xl shrink-0">
                                <i class="ri-forbid-2-fill"></i>
                            </div>
                            <div>
                                <h4 class="text-sm font-extrabold text-gray-900">Blokir Akun Supir</h4>
                                <p class="text-xs text-gray-500">{{ blockModalDriver.name }} ({{ blockModalDriver.phone }})</p>
                            </div>
                        </div>
                        <button
                            type="button"
                            @click="blockModalDriver = null"
                            :disabled="isBlockingDriver"
                            class="w-8 h-8 rounded-lg hover:bg-gray-100 text-gray-400 flex items-center justify-center"
                        >
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>

                    <p class="text-xs text-gray-600 leading-relaxed bg-rose-50 border border-rose-200 rounded-xl p-3">
                        Supir yang diblokir tidak dapat mengambil tugas, bermitra dengan ekspedisi mana pun, atau mendaftar ulang menggunakan NIK/No. HP ini. Aplikasi supir akan langsung terkunci pada layar pemberitahuan blokir.
                    </p>

                    <div class="space-y-1.5">
                        <label class="block text-xs font-bold text-gray-700">Alasan Blokir (Opsional)</label>
                        <textarea
                            v-model="blockReasonInput"
                            rows="3"
                            maxlength="500"
                            placeholder="Contoh: Pelanggaran SOP pengiriman / data identitas tidak sesuai..."
                            class="w-full px-3 py-2 text-xs rounded-xl border border-gray-300 text-gray-800 focus:border-rose-500 focus:ring-1 focus:ring-rose-500"
                        ></textarea>
                    </div>

                    <div class="flex items-center justify-end gap-2 pt-1">
                        <button
                            type="button"
                            @click="blockModalDriver = null"
                            :disabled="isBlockingDriver"
                            class="px-4 py-2 rounded-xl border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            @click="submitToggleDriverBlock(blockModalDriver, true, blockReasonInput)"
                            :disabled="isBlockingDriver"
                            class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold flex items-center gap-1.5 disabled:opacity-50"
                        >
                            <i v-if="isBlockingDriver" class="ri-loader-4-line animate-spin"></i>
                            <i v-else class="ri-forbid-2-line"></i>
                            <span>{{ isBlockingDriver ? 'Memproses...' : 'Ya, Blokir Supir' }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Lightbox Preview Foto KTP / Selfie -->
            <div
                v-if="previewPhoto"
                class="fixed inset-0 z-[250] bg-black/85 backdrop-blur-sm flex items-center justify-center p-4"
                @click.self="previewPhoto = null"
            >
                <div class="bg-white rounded-2xl max-w-2xl w-full overflow-hidden shadow-2xl">
                    <div class="px-4 py-3 bg-gray-900 text-white flex items-center justify-between">
                        <span class="text-xs font-bold">{{ previewPhoto.title }}</span>
                        <button type="button" @click="previewPhoto = null" class="w-8 h-8 rounded-lg bg-white/10 hover:bg-white/20 flex items-center justify-center">
                            <i class="ri-close-line"></i>
                        </button>
                    </div>
                    <div class="bg-black flex items-center justify-center max-h-[80vh] overflow-hidden">
                        <img :src="previewPhoto.url" :alt="previewPhoto.title" class="max-w-full max-h-[80vh] object-contain" />
                    </div>
                </div>
            </div>

            <ExpeditionHandshakeModal
                v-if="!isSuperAdmin && page.props.auth?.user?.expedition_id"
                :show="isHandshakeModalOpen"
                :expedition-id="page.props.auth?.user?.expedition_id"
                @close="isHandshakeModalOpen = false"
            />
        </AdminLayout>
    </div>
</template>
