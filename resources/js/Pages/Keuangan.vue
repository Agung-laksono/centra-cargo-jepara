<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { router, useForm, usePage, Link } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { useEcho } from '@/Composables/useEcho';

const props = defineProps({
    summary: Object,
    shipments: Object,
    driverCollections: Array,
    pendingTransfers: Array,
    unpaidFreights: Array,
    senderPayables: Array,
    settlements: Array,
    disbursements: Array,
    senders: Array,
    filters: Object,
});

const page = usePage();
const activeTab = ref(props.filters?.tab || 'summary');
const showMobileFilters = ref(false);
const isRefreshing = ref(false);
const { getEcho, connectionState } = useEcho();

let searchDebounceTimer = null;
let realtimeReloadTimer = null;
let skipNextSearchWatch = false;
let subscribedChannels = [];
let visibilityHandler = null;

const filterForm = ref({
    search: props.filters?.search || '',
    cod_status: props.filters?.cod_status || 'ALL',
    freight_status: props.filters?.freight_status || 'ALL',
    disbursement_status: props.filters?.disbursement_status || 'ALL',
    sender_id: props.filters?.sender_id || '',
    date_from: props.filters?.date_from || '',
    date_to: props.filters?.date_to || '',
});

const activeFilterCount = computed(() => {
    let count = 0;
    if (filterForm.value.cod_status && filterForm.value.cod_status !== 'ALL') count++;
    if (filterForm.value.freight_status && filterForm.value.freight_status !== 'ALL') count++;
    if (filterForm.value.disbursement_status && filterForm.value.disbursement_status !== 'ALL') count++;
    if (filterForm.value.sender_id) count++;
    if (filterForm.value.date_from) count++;
    if (filterForm.value.date_to) count++;
    return count;
});

const hasAnyFilter = computed(() => activeFilterCount.value > 0 || Boolean(filterForm.value.search?.trim()));

const applyFilters = () => {
    clearTimeout(searchDebounceTimer);
    router.get(route('finance.index'), {
        tab: activeTab.value,
        ...filterForm.value,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
};

const resetFilters = () => {
    skipNextSearchWatch = true;
    filterForm.value = {
        search: '',
        cod_status: 'ALL',
        freight_status: 'ALL',
        disbursement_status: 'ALL',
        sender_id: '',
        date_from: '',
        date_to: '',
    };
    applyFilters();
};

const quickFilterAll = (overrides = {}) => {
    activeTab.value = 'all';
    skipNextSearchWatch = true;
    filterForm.value = {
        search: '',
        cod_status: 'ALL',
        freight_status: 'ALL',
        disbursement_status: 'ALL',
        sender_id: '',
        date_from: '',
        date_to: '',
        ...overrides,
    };
    applyFilters();
};

const clearSearch = () => {
    skipNextSearchWatch = true;
    filterForm.value.search = '';
    applyFilters();
};

watch(() => filterForm.value.search, () => {
    if (skipNextSearchWatch) {
        skipNextSearchWatch = false;
        return;
    }
    clearTimeout(searchDebounceTimer);
    searchDebounceTimer = setTimeout(() => {
        applyFilters();
    }, 350);
});

const triggerRealtimeReload = () => {
    if (verifyForm.processing || disburseForm.processing || bankForm.processing) {
        return;
    }
    isRefreshing.value = true;
    router.reload({
        preserveState: true,
        preserveScroll: true,
        onFinish: () => {
            isRefreshing.value = false;
        },
    });
};

const scheduleRealtimeReload = () => {
    clearTimeout(realtimeReloadTimer);
    realtimeReloadTimer = setTimeout(() => {
        triggerRealtimeReload();
    }, 300);
};

onMounted(() => {
    const echo = getEcho();
    if (echo) {
        const expId = page.props.auth?.user?.expedition_id;

        const financeChannel = echo.channel('finance');
        financeChannel.listen('.finance.updated', scheduleRealtimeReload);
        subscribedChannels.push('finance');

        const shipmentsChannel = echo.channel('shipments');
        shipmentsChannel
            .listen('.shipment.created', scheduleRealtimeReload)
            .listen('.shipment.delivered', scheduleRealtimeReload)
            .listen('.shipment.status_updated', scheduleRealtimeReload);
        subscribedChannels.push('shipments');

        if (expId) {
            const expChannelName = `expedition.${expId}`;
            const expChannel = echo.channel(expChannelName);
            expChannel
                .listen('.finance.updated', scheduleRealtimeReload)
                .listen('.shipment.created', scheduleRealtimeReload)
                .listen('.shipment.delivered', scheduleRealtimeReload)
                .listen('.shipment.status_updated', scheduleRealtimeReload);
            subscribedChannels.push(expChannelName);
        }
    }

    if (typeof document !== 'undefined') {
        visibilityHandler = () => {
            if (document.visibilityState === 'visible') {
                scheduleRealtimeReload();
            }
        };
        document.addEventListener('visibilitychange', visibilityHandler);
    }
});

onUnmounted(() => {
    clearTimeout(searchDebounceTimer);
    clearTimeout(realtimeReloadTimer);
    if (typeof document !== 'undefined' && visibilityHandler) {
        document.removeEventListener('visibilitychange', visibilityHandler);
        visibilityHandler = null;
    }
    try {
        const echo = getEcho();
        if (echo) {
            subscribedChannels.forEach((name) => {
                echo.leave(name);
            });
        }
    } catch (e) {}
    subscribedChannels = [];
});

const exportCsvUrl = computed(() => {
    const params = new URLSearchParams();
    Object.entries(filterForm.value).forEach(([k, v]) => {
        if (v && v !== 'ALL') params.append(k, v);
    });
    return route('finance.export') + (params.toString() ? '?' + params.toString() : '');
});

const inboundBadgeCount = computed(() => {
    return Number(props.summary?.cod_with_driver_count || 0) + Number(props.summary?.cod_pending_count || 0);
});

const disbursementBadgeCount = computed(() => {
    return Number(props.summary?.disbursement_pending_count || 0);
});

const financeTabs = computed(() => [
    {
        id: 'summary',
        label: 'Ringkasan',
        shortLabel: 'Ringkas',
        icon: 'ri-pie-chart-2-line',
        badge: 0,
        badgeClass: '',
    },
    {
        id: 'all',
        label: 'Semua Resi',
        shortLabel: 'Resi',
        icon: 'ri-file-list-3-line',
        badge: 0,
        badgeClass: '',
    },
    {
        id: 'inbound',
        label: 'Setoran & Mutasi',
        shortLabel: 'Setor',
        icon: 'ri-hand-coin-line',
        badge: inboundBadgeCount.value,
        badgeClass: 'bg-amber-500 text-white',
    },
    {
        id: 'disbursement',
        label: 'Cairkan Dana',
        shortLabel: 'Cairkan',
        icon: 'ri-send-plane-2-line',
        badge: disbursementBadgeCount.value,
        badgeClass: 'bg-purple-600 text-white',
    },
    {
        id: 'history',
        label: 'Riwayat',
        shortLabel: 'Riwayat',
        icon: 'ri-history-line',
        badge: 0,
        badgeClass: '',
    },
]);

const recentDisbursements = computed(() => (props.disbursements || []).slice(0, 5));
const recentSettlements = computed(() => (props.settlements || []).slice(0, 5));

const formatRupiah = (val) => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        minimumFractionDigits: 0,
    }).format(Number(val || 0));
};

const codStatusMeta = (status) => {
    switch (status) {
        case 'PAID':
            return { label: 'Diterima (Clear)', shortLabel: 'Clear', cls: 'bg-emerald-100 text-emerald-800 border-emerald-200' };
        case 'COLLECTED_BY_DRIVER':
            return { label: 'Tunai di Kurir', shortLabel: 'Di Kurir', cls: 'bg-amber-100 text-amber-800 border-amber-200' };
        case 'PENDING_VERIFICATION':
            return { label: 'Cek Mutasi', shortLabel: 'Cek Mutasi', cls: 'bg-sky-100 text-sky-800 border-sky-200' };
        case 'NOT_APPLICABLE':
            return { label: 'Non-COD', shortLabel: 'Non-COD', cls: 'bg-gray-100 text-gray-500 border-gray-200' };
        default:
            return { label: 'Belum Dibayar', shortLabel: 'Belum Bayar', cls: 'bg-red-100 text-red-700 border-red-200' };
    }
};

const freightStatusMeta = (status) => {
    switch (status) {
        case 'PAID':
            return { label: 'Ongkir Lunas', shortLabel: 'Lunas', cls: 'bg-emerald-100 text-emerald-800 border-emerald-200' };
        case 'PENDING_VERIFICATION':
            return { label: 'Cek Mutasi Ongkir', shortLabel: 'Cek Mutasi', cls: 'bg-sky-100 text-sky-800 border-sky-200' };
        default:
            return { label: 'Ongkir Belum Lunas', shortLabel: 'Belum Lunas', cls: 'bg-orange-100 text-orange-800 border-orange-200' };
    }
};

const disbursementStatusMeta = (status) => {
    switch (status) {
        case 'DISBURSED':
            return { label: 'Sudah Diteruskan', shortLabel: 'Diteruskan', cls: 'bg-emerald-100 text-emerald-800 border-emerald-200' };
        case 'UNPAID_TO_SENDER':
            return { label: 'Belum Diteruskan', shortLabel: 'Belum Cair', cls: 'bg-purple-100 text-purple-800 border-purple-200' };
        default:
            return { label: 'Tanpa Tagihan', shortLabel: 'Non-Tagihan', cls: 'bg-gray-100 text-gray-500 border-gray-200' };
    }
};

// =======================================
// MODAL PREVIEW BUKTI GAMBAR
// =======================================
const previewImageUrl = ref(null);

// =======================================
// MODAL VERIFIKASI PEMBAYARAN (COD & ONGKIR)
// =======================================
const verifyModal = ref({
    open: false,
    scope: 'COD', // 'COD' | 'FREIGHT'
    title: '',
    subtitle: '',
    totalAmount: 0,
});

const verifyForm = useForm({
    shipment_ids: [],
    method: 'CASH_DRIVER_SETTLEMENT',
    notes: '',
    proof: null,
});

const openVerifyCodModal = (shipmentsList, defaultMethod = 'CASH_DRIVER_SETTLEMENT', title = 'Verifikasi Uang Masuk COD') => {
    if (!shipmentsList || shipmentsList.length === 0) return;
    verifyModal.value = {
        open: true,
        scope: 'COD',
        title,
        subtitle: `${shipmentsList.length} Resi terpilih`,
        totalAmount: shipmentsList.reduce((sum, s) => sum + Number(s.total_cod || 0), 0),
    };
    verifyForm.reset();
    verifyForm.shipment_ids = shipmentsList.map(s => s.id);
    verifyForm.method = defaultMethod;
};

const openVerifyFreightModal = (shipmentsList, defaultMethod = 'TRANSFER_BOSS', title = 'Verifikasi Pelunasan Ongkos Kirim') => {
    if (!shipmentsList || shipmentsList.length === 0) return;
    verifyModal.value = {
        open: true,
        scope: 'FREIGHT',
        title,
        subtitle: `${shipmentsList.length} Resi terpilih`,
        totalAmount: shipmentsList.reduce((sum, s) => sum + Number(s.freight_fee || 0), 0),
    };
    verifyForm.reset();
    verifyForm.shipment_ids = shipmentsList.map(s => s.id);
    verifyForm.method = defaultMethod;
};

const submitVerification = () => {
    const targetRoute = verifyModal.value.scope === 'COD'
        ? route('finance.verify-cod')
        : route('finance.verify-freight');

    verifyForm.post(targetRoute, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            verifyModal.value.open = false;
            verifyForm.reset();
            selectedDriverShipments.value = {};
            selectedFreightIds.value = [];
        },
    });
};

// Multi-select state di Tab Inbound
const selectedDriverShipments = ref({});
const toggleDriverShipment = (collectorKey, shipmentId) => {
    const current = selectedDriverShipments.value[collectorKey] || [];
    if (current.includes(shipmentId)) {
        selectedDriverShipments.value[collectorKey] = current.filter(id => id !== shipmentId);
    } else {
        selectedDriverShipments.value[collectorKey] = [...current, shipmentId];
    }
};
const selectAllDriverShipments = (collector) => {
    const key = collector.collector_user_id || 'unknown';
    const allIds = collector.shipments.map(s => s.id);
    const current = selectedDriverShipments.value[key] || [];
    selectedDriverShipments.value[key] = current.length === allIds.length ? [] : allIds;
};
const selectedDriverSummary = (collector) => {
    const key = collector.collector_user_id || 'unknown';
    const ids = selectedDriverShipments.value[key] || [];
    const targets = ids.length > 0
        ? collector.shipments.filter(s => ids.includes(s.id))
        : collector.shipments;
    return {
        count: targets.length,
        total: targets.reduce((sum, s) => sum + Number(s.total_cod || 0), 0),
        allSelected: ids.length === collector.shipments.length && collector.shipments.length > 0,
    };
};
const settleDriverSelected = (collector) => {
    const key = collector.collector_user_id || 'unknown';
    const ids = selectedDriverShipments.value[key] || [];
    const targets = ids.length > 0
        ? collector.shipments.filter(s => ids.includes(s.id))
        : collector.shipments;
    openVerifyCodModal(targets, 'CASH_DRIVER_SETTLEMENT', `Terima Setoran ${collector.collector_name}`);
};

const selectedFreightIds = ref([]);
const selectedFreightTotal = computed(() => {
    return (props.unpaidFreights || [])
        .filter(s => selectedFreightIds.value.includes(s.id))
        .reduce((sum, s) => sum + Number(s.freight_fee || 0), 0);
});
const settleSelectedFreights = () => {
    const targets = (props.unpaidFreights || []).filter(s => selectedFreightIds.value.includes(s.id));
    if (targets.length === 0) return;
    openVerifyFreightModal(targets, 'TRANSFER_BOSS', 'Pelunasan Ongkos Kirim');
};

// =======================================
// TAB TERUSKAN KE PENGIRIM (DISBURSEMENT)
// =======================================
const selectedDisburseIdsBySender = ref({});
const activeSenderDisburse = ref(null);
const disburseForm = useForm({
    sender_id: '',
    shipment_ids: [],
    deduct_unpaid_freight: true,
    other_adjustment: 0,
    method: 'TRANSFER',
    notes: '',
    proof: null,
    allow_advance: false,
});

const toggleDisburseShipment = (senderId, shipmentId) => {
    const current = selectedDisburseIdsBySender.value[senderId] || [];
    if (current.includes(shipmentId)) {
        selectedDisburseIdsBySender.value[senderId] = current.filter(id => id !== shipmentId);
    } else {
        selectedDisburseIdsBySender.value[senderId] = [...current, shipmentId];
    }
};

const toggleAllDisburseForSender = (senderGroup) => {
    const allIds = senderGroup.shipments.map(s => s.id);
    const current = selectedDisburseIdsBySender.value[senderGroup.sender_id] || [];
    selectedDisburseIdsBySender.value[senderGroup.sender_id] = current.length === allIds.length ? [] : allIds;
};

const selectedDisburseSummary = (senderGroup) => {
    const pickedIds = selectedDisburseIdsBySender.value[senderGroup.sender_id] || [];
    const targets = pickedIds.length > 0
        ? senderGroup.shipments.filter(s => pickedIds.includes(s.id))
        : senderGroup.shipments;
    return {
        count: targets.length,
        total: targets.reduce((sum, s) => sum + Number(s.goods_value || 0), 0),
        allSelected: pickedIds.length === senderGroup.shipments.length && senderGroup.shipments.length > 0,
    };
};

const openDisburseModal = (senderGroup) => {
    const pickedIds = selectedDisburseIdsBySender.value[senderGroup.sender_id] || [];
    const chosenShipments = pickedIds.length > 0
        ? senderGroup.shipments.filter(s => pickedIds.includes(s.id))
        : senderGroup.shipments;

    activeSenderDisburse.value = {
        ...senderGroup,
        chosenShipments,
    };

    disburseForm.reset();
    disburseForm.sender_id = senderGroup.sender_id;
    disburseForm.shipment_ids = chosenShipments.map(s => s.id);
    disburseForm.deduct_unpaid_freight = true;
    disburseForm.other_adjustment = 0;
    disburseForm.method = 'TRANSFER';
    disburseForm.allow_advance = false;
};

const disbursePreview = computed(() => {
    if (!activeSenderDisburse.value) return null;
    const list = activeSenderDisburse.value.chosenShipments || [];
    const totalGoods = list.reduce((sum, s) => sum + Number(s.goods_value || 0), 0);
    const unpaidFreight = disburseForm.deduct_unpaid_freight
        ? list.filter(s => s.freight_status !== 'PAID').reduce((sum, s) => sum + Number(s.freight_fee || 0), 0)
        : 0;
    const otherAdj = Number(disburseForm.other_adjustment || 0);
    const net = Math.max(0, totalGoods - unpaidFreight - otherAdj);
    const unclearedShipments = list.filter(s => s.payment_status !== 'PAID' && s.payment_status !== 'NOT_APPLICABLE');
    return {
        totalGoods,
        unpaidFreight,
        otherAdj,
        net,
        unclearedCount: unclearedShipments.length,
    };
});

const submitDisbursement = () => {
    disburseForm.post(route('finance.disburse'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            activeSenderDisburse.value = null;
            selectedDisburseIdsBySender.value = {};
            disburseForm.reset();
        },
    });
};

// =======================================
// MODAL EDIT REKENING PENGIRIM
// =======================================
const bankModalOpen = ref(false);
const editingSenderName = ref('');
const editingSenderId = ref(null);
const bankForm = useForm({
    bank_name: '',
    bank_account_number: '',
    bank_account_name: '',
});

const openBankModal = (sender) => {
    editingSenderId.value = sender.sender_id || sender.id;
    editingSenderName.value = sender.business_name;
    bankForm.bank_name = sender.bank_name || '';
    bankForm.bank_account_number = sender.bank_account_number || '';
    bankForm.bank_account_name = sender.bank_account_name || '';
    bankModalOpen.value = true;
};

const saveSenderBank = () => {
    bankForm.put(route('senders.bank.update', editingSenderId.value), {
        preserveScroll: true,
        onSuccess: () => {
            bankModalOpen.value = false;
        },
    });
};

watch(activeTab, () => {
    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', activeTab.value);
        window.history.replaceState({}, '', url.toString());
    }
});
</script>

<template>
    <AdminLayout title="Keuangan & Rekonsiliasi">
        <!-- STICKY HEADER TABS (Mobile + Desktop) -->
        <template #header_tabs>
            <nav class="flex bg-gray-100/90 p-0.5 xl:p-1 rounded-lg xl:rounded-xl border border-gray-200/60 items-center overflow-x-auto no-scrollbar max-w-full" aria-label="Tab Keuangan">
                <button
                    v-for="tab in financeTabs"
                    :key="tab.id"
                    type="button"
                    @click="activeTab = tab.id"
                    class="px-2 sm:px-2.5 md:px-3 xl:px-3.5 py-1 xl:py-1.5 rounded-md xl:rounded-lg font-bold text-[10px] sm:text-xs xl:text-sm transition-all flex items-center gap-1 shrink-0 whitespace-nowrap"
                    :class="activeTab === tab.id ? 'bg-primary text-white shadow-sm shadow-primary/30' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-200/50'"
                >
                    <i :class="tab.icon" class="text-xs xl:text-sm"></i>
                    <span class="hidden sm:inline">{{ tab.label }}</span>
                    <span class="sm:hidden">{{ tab.shortLabel }}</span>
                    <span
                        v-if="tab.badge > 0"
                        class="px-1.5 py-0.2 rounded-full text-[9px] sm:text-[10px] font-black leading-tight"
                        :class="activeTab === tab.id ? 'bg-white text-primary' : tab.badgeClass"
                    >
                        {{ tab.badge }}
                    </span>
                </button>
            </nav>
        </template>

        <!-- HEADER QUICK ACTIONS (Live Status + Refresh + Export CSV) -->
        <template #header_actions>
            <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                <button
                    type="button"
                    @click="triggerRealtimeReload"
                    class="inline-flex items-center gap-1.5 px-2 sm:px-2.5 py-1 xl:py-1.5 rounded-full sm:rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-[10px] sm:text-xs font-bold text-gray-700 transition shrink-0"
                    :title="connectionState === 'connected' ? 'Realtime aktif · Klik untuk muat ulang' : 'Klik untuk muat ulang data'"
                >
                    <span
                        class="w-2 h-2 rounded-full shrink-0"
                        :class="connectionState === 'connected' ? 'bg-emerald-500 animate-pulse' : 'bg-gray-300'"
                    ></span>
                    <span class="hidden md:inline">{{ connectionState === 'connected' ? 'Live' : 'Muat Ulang' }}</span>
                    <i class="ri-refresh-line text-xs" :class="{ 'animate-spin text-primary': isRefreshing }"></i>
                </button>
                <a
                    :href="exportCsvUrl"
                    class="inline-flex items-center justify-center gap-1.5 w-7 h-7 sm:w-auto sm:h-auto sm:px-2.5 sm:py-1 xl:px-3 xl:py-1.5 rounded-full sm:rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-sm transition shrink-0"
                    title="Export Laporan CSV"
                >
                    <i class="ri-file-excel-2-line text-sm sm:text-base"></i>
                    <span class="hidden sm:inline">Export CSV</span>
                </a>
            </div>
        </template>

        <div class="space-y-3.5 sm:space-y-5 pb-20 lg:pb-6">
            <!-- Flash Success + Quick WA / Print Buttons -->
            <div v-if="page.props.flash?.success" class="p-3 sm:p-4 rounded-xl sm:rounded-2xl bg-emerald-50 border border-emerald-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5">
                <div class="flex items-start gap-2 text-emerald-900">
                    <i class="ri-checkbox-circle-fill text-lg sm:text-xl text-emerald-600 shrink-0 mt-0.5"></i>
                    <p class="text-xs sm:text-sm font-bold leading-snug">{{ page.props.flash.success }}</p>
                </div>
                <div v-if="page.props.flash?.wa_link || page.props.flash?.print_url" class="grid grid-cols-2 sm:flex items-center gap-2 shrink-0">
                    <a
                        v-if="page.props.flash?.wa_link"
                        :href="page.props.flash.wa_link"
                        target="_blank"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl bg-green-600 hover:bg-green-700 text-white text-xs font-bold shadow-sm transition"
                    >
                        <i class="ri-whatsapp-line text-base"></i>
                        <span>Kirim WA</span>
                    </a>
                    <a
                        v-if="page.props.flash?.print_url"
                        :href="page.props.flash.print_url"
                        target="_blank"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl bg-gray-900 hover:bg-gray-800 text-white text-xs font-bold shadow-sm transition"
                    >
                        <i class="ri-printer-line text-base"></i>
                        <span>Cetak Slip</span>
                    </a>
                </div>
            </div>

            <!-- ========================================================= -->
            <!-- TAB 0: RINGKASAN LENGKAP                                  -->
            <!-- ========================================================= -->
            <div v-if="activeTab === 'summary'" class="space-y-4 sm:space-y-5">
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <div class="inline-flex items-center gap-1.5 text-[11px] sm:text-xs font-bold text-primary bg-primary/10 px-2.5 py-1 rounded-full">
                            <i class="ri-wallet-3-fill"></i>
                            <span>Ringkasan Keuangan &amp; Rekonsiliasi</span>
                        </div>
                        <p class="text-[11px] sm:text-xs text-gray-500 mt-1">
                            Ketuk kartu ringkasan untuk langsung membuka daftar resi atau proses terkait.
                        </p>
                    </div>
                </div>

                <!-- 6 Summary Cards Lengkap -->
                <div class="grid grid-cols-2 xl:grid-cols-3 gap-2.5 sm:gap-4">
                    <button
                        type="button"
                        @click="quickFilterAll({ cod_status: 'UNPAID' })"
                        class="text-left bg-white rounded-xl sm:rounded-2xl border border-gray-200/90 p-3 sm:p-4 shadow-sm hover:border-red-300 active:scale-[0.99] transition flex flex-col justify-between"
                    >
                        <div class="flex items-start justify-between gap-2 w-full">
                            <p class="text-[10px] sm:text-xs font-bold text-gray-500 uppercase tracking-wide leading-tight">Piutang COD Belum Bayar</p>
                            <div class="w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
                                <i class="ri-time-line text-sm sm:text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-1.5 sm:mt-2">
                            <p class="text-[15px] sm:text-2xl font-black text-red-600 tabular-nums leading-tight break-words">{{ formatRupiah(summary.cod_unpaid_amount) }}</p>
                            <p class="text-[10px] sm:text-xs text-gray-500 mt-0.5 truncate">{{ summary.cod_unpaid_count }} resi belum bayar / tempo</p>
                        </div>
                    </button>

                    <button
                        type="button"
                        @click="activeTab = 'inbound'"
                        class="text-left bg-white rounded-xl sm:rounded-2xl border border-amber-200 p-3 sm:p-4 shadow-sm hover:border-amber-400 active:scale-[0.99] transition flex flex-col justify-between"
                    >
                        <div class="flex items-start justify-between gap-2 w-full">
                            <p class="text-[10px] sm:text-xs font-bold text-amber-700 uppercase tracking-wide leading-tight">Tunai di Kurir (Belum Setor)</p>
                            <div class="w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
                                <i class="ri-hand-coin-line text-sm sm:text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-1.5 sm:mt-2">
                            <p class="text-[15px] sm:text-2xl font-black text-amber-700 tabular-nums leading-tight break-words">{{ formatRupiah(summary.cod_with_driver_amount) }}</p>
                            <p class="text-[10px] sm:text-xs text-gray-500 mt-0.5 truncate">{{ summary.cod_with_driver_count }} resi menunggu setoran kurir</p>
                        </div>
                    </button>

                    <button
                        type="button"
                        @click="activeTab = 'inbound'"
                        class="text-left bg-white rounded-xl sm:rounded-2xl border border-sky-200 p-3 sm:p-4 shadow-sm hover:border-sky-400 active:scale-[0.99] transition flex flex-col justify-between"
                    >
                        <div class="flex items-start justify-between gap-2 w-full">
                            <p class="text-[10px] sm:text-xs font-bold text-sky-700 uppercase tracking-wide leading-tight">Menunggu Cek Mutasi</p>
                            <div class="w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center shrink-0">
                                <i class="ri-bank-card-line text-sm sm:text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-1.5 sm:mt-2">
                            <p class="text-[15px] sm:text-2xl font-black text-sky-700 tabular-nums leading-tight break-words">{{ formatRupiah(summary.cod_pending_amount) }}</p>
                            <p class="text-[10px] sm:text-xs text-gray-500 mt-0.5 truncate">{{ summary.cod_pending_count }} resi klaim transfer ke Bos</p>
                        </div>
                    </button>

                    <button
                        type="button"
                        @click="quickFilterAll({ cod_status: 'PAID' })"
                        class="text-left bg-white rounded-xl sm:rounded-2xl border border-emerald-200 p-3 sm:p-4 shadow-sm hover:border-emerald-400 active:scale-[0.99] transition flex flex-col justify-between"
                    >
                        <div class="flex items-start justify-between gap-2 w-full">
                            <p class="text-[10px] sm:text-xs font-bold text-emerald-700 uppercase tracking-wide leading-tight">COD Diterima Bos (Clear)</p>
                            <div class="w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
                                <i class="ri-checkbox-circle-fill text-sm sm:text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-1.5 sm:mt-2">
                            <p class="text-[15px] sm:text-2xl font-black text-emerald-700 tabular-nums leading-tight break-words">{{ formatRupiah(summary.cod_cleared_amount) }}</p>
                            <p class="text-[10px] sm:text-xs text-gray-500 mt-0.5 truncate">{{ summary.cod_cleared_count }} resi sudah masuk kas</p>
                        </div>
                    </button>

                    <button
                        type="button"
                        @click="activeTab = 'inbound'"
                        class="text-left bg-white rounded-xl sm:rounded-2xl border border-orange-200 p-3 sm:p-4 shadow-sm hover:border-orange-400 active:scale-[0.99] transition flex flex-col justify-between"
                    >
                        <div class="flex items-start justify-between gap-2 w-full">
                            <p class="text-[10px] sm:text-xs font-bold text-orange-700 uppercase tracking-wide leading-tight">Ongkos Kirim Belum Lunas</p>
                            <div class="w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl bg-orange-50 text-orange-600 flex items-center justify-center shrink-0">
                                <i class="ri-truck-line text-sm sm:text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-1.5 sm:mt-2">
                            <p class="text-[15px] sm:text-2xl font-black text-orange-700 tabular-nums leading-tight break-words">{{ formatRupiah(summary.freight_unpaid_amount) }}</p>
                            <p class="text-[10px] sm:text-xs text-gray-500 mt-0.5 truncate">{{ summary.freight_unpaid_count }} resi · Lunas: {{ formatRupiah(summary.freight_cleared_amount) }}</p>
                        </div>
                    </button>

                    <button
                        type="button"
                        @click="activeTab = 'disbursement'"
                        class="text-left bg-white rounded-xl sm:rounded-2xl border border-purple-200 p-3 sm:p-4 shadow-sm hover:border-purple-400 active:scale-[0.99] transition flex flex-col justify-between"
                    >
                        <div class="flex items-start justify-between gap-2 w-full">
                            <p class="text-[10px] sm:text-xs font-bold text-purple-700 uppercase tracking-wide leading-tight">Belum Diteruskan ke Pengirim</p>
                            <div class="w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl bg-purple-50 text-purple-600 flex items-center justify-center shrink-0">
                                <i class="ri-send-plane-fill text-sm sm:text-lg"></i>
                            </div>
                        </div>
                        <div class="mt-1.5 sm:mt-2">
                            <p class="text-[15px] sm:text-2xl font-black text-purple-700 tabular-nums leading-tight break-words">{{ formatRupiah(summary.disbursement_pending_amount) }}</p>
                            <p class="text-[10px] sm:text-xs text-gray-500 mt-0.5 truncate">{{ summary.disbursement_pending_count }} resi · Cair: {{ formatRupiah(summary.disbursement_done_amount) }}</p>
                        </div>
                    </button>
                </div>

                <!-- Riwayat Terbaru -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-3.5 sm:gap-4">
                    <!-- Riwayat Verifikasi Uang Masuk Terbaru -->
                    <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 p-3.5 sm:p-4 shadow-sm space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="text-sm sm:text-base font-black text-gray-900 flex items-center gap-1.5">
                                <i class="ri-wallet-line text-emerald-600"></i>
                                <span>Riwayat Uang Masuk Terbaru</span>
                            </h2>
                            <button
                                type="button"
                                @click="activeTab = 'history'"
                                class="text-[11px] sm:text-xs font-bold text-primary hover:underline inline-flex items-center gap-0.5 shrink-0"
                            >
                                <span>Lihat Semua</span>
                                <i class="ri-arrow-right-s-line"></i>
                            </button>
                        </div>

                        <div v-if="recentSettlements.length === 0" class="p-4 text-center bg-gray-50 rounded-xl text-xs text-gray-500">
                            Belum ada riwayat verifikasi uang masuk.
                        </div>

                        <div v-else class="divide-y divide-gray-100">
                            <div
                                v-for="st in recentSettlements"
                                :key="`sum-st-${st.id}`"
                                class="py-2.5 first:pt-0 last:pb-0 flex items-start justify-between gap-2.5"
                            >
                                <div class="min-w-0">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="font-mono font-bold text-xs text-gray-900">{{ st.tracking_number }}</span>
                                        <span
                                            class="px-1.5 py-0.5 rounded text-[10px] font-bold"
                                            :class="st.settlement_scope === 'COD' ? 'bg-emerald-100 text-emerald-800' : 'bg-orange-100 text-orange-800'"
                                        >
                                            {{ st.settlement_scope === 'COD' ? 'COD' : 'Ongkir' }}
                                        </span>
                                    </div>
                                    <div class="text-[11px] font-semibold text-gray-700 truncate mt-0.5">{{ st.sender_name || '-' }}</div>
                                    <div class="text-[10px] text-gray-400 truncate">
                                        {{ st.settled_at }} · {{ st.method }} · {{ st.verifier_name || '-' }}
                                    </div>
                                </div>
                                <div class="text-right shrink-0 space-y-1">
                                    <div class="font-black text-xs sm:text-sm text-gray-900 tabular-nums">{{ formatRupiah(st.amount) }}</div>
                                    <button
                                        v-if="st.proof_url"
                                        type="button"
                                        @click="previewImageUrl = st.proof_url"
                                        class="text-[10px] font-bold text-sky-700 hover:underline inline-flex items-center gap-0.5"
                                    >
                                        <i class="ri-image-line"></i> Bukti
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Riwayat Penerusan Dana ke Pengirim Terbaru -->
                    <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 p-3.5 sm:p-4 shadow-sm space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h2 class="text-sm sm:text-base font-black text-gray-900 flex items-center gap-1.5">
                                <i class="ri-send-plane-2-line text-purple-600"></i>
                                <span>Riwayat Pencairan Terbaru</span>
                            </h2>
                            <button
                                type="button"
                                @click="activeTab = 'history'"
                                class="text-[11px] sm:text-xs font-bold text-primary hover:underline inline-flex items-center gap-0.5 shrink-0"
                            >
                                <span>Lihat Semua</span>
                                <i class="ri-arrow-right-s-line"></i>
                            </button>
                        </div>

                        <div v-if="recentDisbursements.length === 0" class="p-4 text-center bg-gray-50 rounded-xl text-xs text-gray-500">
                            Belum ada riwayat pencairan ke pengirim.
                        </div>

                        <div v-else class="divide-y divide-gray-100">
                            <div
                                v-for="d in recentDisbursements"
                                :key="`sum-d-${d.id}`"
                                class="py-2.5 first:pt-0 last:pb-0 flex items-start justify-between gap-2.5"
                            >
                                <div class="min-w-0">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="font-mono font-bold text-xs text-gray-900">{{ d.reference_number }}</span>
                                        <span v-if="d.is_advance" class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold">Talangan</span>
                                    </div>
                                    <div class="text-[11px] font-semibold text-gray-700 truncate mt-0.5">{{ d.sender_name }}</div>
                                    <div class="text-[10px] text-gray-400 truncate">
                                        {{ d.disbursed_at }} · {{ d.items_count }} resi · {{ d.method === 'CASH' ? 'Tunai' : 'Transfer' }}
                                    </div>
                                </div>
                                <div class="text-right shrink-0 space-y-1">
                                    <div class="font-black text-xs sm:text-sm text-emerald-700 tabular-nums">{{ formatRupiah(d.net_amount) }}</div>
                                    <div class="flex items-center justify-end gap-1.5">
                                        <button
                                            v-if="d.proof_url"
                                            type="button"
                                            @click="previewImageUrl = d.proof_url"
                                            class="text-[10px] font-bold text-gray-600 hover:underline"
                                        >
                                            Bukti
                                        </button>
                                        <a
                                            :href="d.print_url"
                                            target="_blank"
                                            class="text-[10px] font-bold text-gray-800 hover:underline inline-flex items-center gap-0.5"
                                        >
                                            <i class="ri-printer-line"></i> Cetak
                                        </a>
                                        <a
                                            v-if="d.wa_url"
                                            :href="d.wa_url"
                                            target="_blank"
                                            class="text-[10px] font-bold text-green-700 hover:underline inline-flex items-center gap-0.5"
                                        >
                                            <i class="ri-whatsapp-line"></i> WA
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ========================================================= -->
            <!-- TAB 1: MONITORING SEMUA RESI                              -->
            <!-- ========================================================= -->
            <div v-if="activeTab === 'all'" class="space-y-3 sm:space-y-4">
                <!-- Filter Bar (Live Search + Clean Responsive Layout) -->
                <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200/90 p-3 sm:p-4 shadow-sm space-y-2.5">
                    <!-- Top Row: Live Search + Actions -->
                    <div class="flex items-center gap-2">
                        <div class="relative flex-1 min-w-0">
                            <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                            <input
                                type="text"
                                v-model="filterForm.search"
                                @keyup.enter="applyFilters"
                                placeholder="Cari no. resi, pengirim, atau penerima..."
                                class="w-full rounded-xl border border-gray-200 bg-gray-50 pl-9 pr-8 py-2 text-xs sm:text-sm focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary/30 outline-none transition"
                            />
                            <button
                                v-if="filterForm.search"
                                type="button"
                                @click="clearSearch"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-700 w-5 h-5 rounded-full flex items-center justify-center"
                                title="Hapus pencarian"
                            >
                                <i class="ri-close-circle-fill text-sm"></i>
                            </button>
                        </div>

                        <button
                            type="button"
                            @click="showMobileFilters = !showMobileFilters"
                            class="md:hidden inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border text-xs font-bold shrink-0 transition"
                            :class="showMobileFilters || activeFilterCount > 0 ? 'bg-primary/10 border-primary/30 text-primary' : 'bg-white border-gray-200 text-gray-700'"
                        >
                            <i class="ri-filter-3-line"></i>
                            <span>Filter</span>
                            <span v-if="activeFilterCount > 0" class="px-1.5 rounded-full bg-primary text-white text-[10px] font-black">
                                {{ activeFilterCount }}
                            </span>
                        </button>

                        <button
                            v-if="hasAnyFilter"
                            type="button"
                            @click="resetFilters"
                            class="hidden md:inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-gray-200 bg-gray-50 hover:bg-gray-100 text-gray-700 font-bold text-xs transition shrink-0"
                        >
                            <i class="ri-restart-line text-sm"></i>
                            <span>Reset</span>
                        </button>
                    </div>

                    <!-- Quick Filter Chips + Total Counter -->
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar pb-0.5 flex-1">
                            <button
                                type="button"
                                @click="quickFilterAll()"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold border whitespace-nowrap transition shrink-0"
                                :class="!hasAnyFilter ? 'bg-gray-900 text-white border-gray-900' : 'bg-gray-50 text-gray-600 border-gray-200 hover:bg-gray-100'"
                            >
                                Semua
                            </button>
                            <button
                                type="button"
                                @click="quickFilterAll({ cod_status: 'COLLECTED_BY_DRIVER' })"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold border whitespace-nowrap transition shrink-0"
                                :class="filterForm.cod_status === 'COLLECTED_BY_DRIVER' ? 'bg-amber-500 text-white border-amber-500' : 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100/70'"
                            >
                                Di Kurir
                            </button>
                            <button
                                type="button"
                                @click="quickFilterAll({ cod_status: 'PENDING_VERIFICATION' })"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold border whitespace-nowrap transition shrink-0"
                                :class="filterForm.cod_status === 'PENDING_VERIFICATION' ? 'bg-sky-600 text-white border-sky-600' : 'bg-sky-50 text-sky-800 border-sky-200 hover:bg-sky-100/70'"
                            >
                                Cek Mutasi
                            </button>
                            <button
                                type="button"
                                @click="quickFilterAll({ freight_status: 'UNPAID' })"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold border whitespace-nowrap transition shrink-0"
                                :class="filterForm.freight_status === 'UNPAID' ? 'bg-orange-500 text-white border-orange-500' : 'bg-orange-50 text-orange-800 border-orange-200 hover:bg-orange-100/70'"
                            >
                                Ongkir Belum Lunas
                            </button>
                            <button
                                type="button"
                                @click="quickFilterAll({ disbursement_status: 'UNPAID_TO_SENDER' })"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold border whitespace-nowrap transition shrink-0"
                                :class="filterForm.disbursement_status === 'UNPAID_TO_SENDER' ? 'bg-purple-600 text-white border-purple-600' : 'bg-purple-50 text-purple-800 border-purple-200 hover:bg-purple-100/70'"
                            >
                                Belum Cair
                            </button>
                        </div>
                        <span class="hidden sm:inline text-[11px] font-semibold text-gray-400 shrink-0 tabular-nums">
                            {{ shipments?.total || 0 }} resi
                        </span>
                    </div>

                    <!-- Detailed Filters (Always shown on md+, collapsible on mobile) -->
                    <div :class="showMobileFilters ? 'block' : 'hidden md:block'" class="space-y-2 pt-2 border-t border-gray-100">
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2">
                            <select v-model="filterForm.cod_status" @change="applyFilters" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-xs font-medium text-gray-700 focus:bg-white focus:border-primary outline-none">
                                <option value="ALL">COD: Semua Status</option>
                                <option value="UNPAID">COD: Belum Dibayar / Tempo</option>
                                <option value="COLLECTED_BY_DRIVER">COD: Tunai di Kurir</option>
                                <option value="PENDING_VERIFICATION">COD: Menunggu Cek Mutasi</option>
                                <option value="PAID">COD: Diterima (Clear)</option>
                                <option value="NOT_APPLICABLE">Non-COD</option>
                            </select>
                            <select v-model="filterForm.freight_status" @change="applyFilters" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-xs font-medium text-gray-700 focus:bg-white focus:border-primary outline-none">
                                <option value="ALL">Ongkir: Semua Status</option>
                                <option value="UNPAID">Ongkir: Belum Lunas</option>
                                <option value="PENDING_VERIFICATION">Ongkir: Cek Mutasi</option>
                                <option value="PAID">Ongkir: Lunas</option>
                            </select>
                            <select v-model="filterForm.disbursement_status" @change="applyFilters" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-xs font-medium text-gray-700 focus:bg-white focus:border-primary outline-none">
                                <option value="ALL">Pencairan: Semua</option>
                                <option value="UNPAID_TO_SENDER">Pencairan: Belum Diteruskan</option>
                                <option value="DISBURSED">Pencairan: Sudah Diteruskan</option>
                                <option value="NOT_APPLICABLE">Pencairan: Tanpa Tagihan</option>
                            </select>
                            <select v-model="filterForm.sender_id" @change="applyFilters" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-xs font-medium text-gray-700 focus:bg-white focus:border-primary outline-none">
                                <option value="">Pengirim: Semua</option>
                                <option v-for="s in senders" :key="s.id" :value="s.id">{{ s.business_name }}</option>
                            </select>
                            <div class="flex items-center gap-1.5 rounded-xl border border-gray-200 bg-gray-50 px-2.5 py-1.5 focus-within:bg-white focus-within:border-primary">
                                <span class="text-[10px] font-bold text-gray-400 uppercase shrink-0">Dari</span>
                                <input type="date" v-model="filterForm.date_from" @change="applyFilters" class="w-full bg-transparent border-0 p-0 text-xs font-medium text-gray-700 focus:ring-0 outline-none" />
                            </div>
                            <div class="flex items-center gap-1.5 rounded-xl border border-gray-200 bg-gray-50 px-2.5 py-1.5 focus-within:bg-white focus-within:border-primary">
                                <span class="text-[10px] font-bold text-gray-400 uppercase shrink-0">S/d</span>
                                <input type="date" v-model="filterForm.date_to" @change="applyFilters" class="w-full bg-transparent border-0 p-0 text-xs font-medium text-gray-700 focus:ring-0 outline-none" />
                            </div>
                        </div>

                        <div v-if="hasAnyFilter" class="flex md:hidden justify-end">
                            <button @click="resetFilters" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-100 font-bold text-xs transition">
                                <i class="ri-restart-line"></i> Reset Filter
                            </button>
                        </div>
                    </div>
                </div>

                <!-- MOBILE CARD LIST (Khusus HP < md) -->
                <div class="md:hidden space-y-2.5">
                    <div v-if="!shipments?.data?.length" class="bg-white rounded-xl border border-gray-200 p-8 text-center text-gray-400 text-sm font-medium">
                        Belum ada data resi yang cocok dengan filter.
                    </div>

                    <div
                        v-for="s in shipments.data"
                        :key="`mob-${s.id}`"
                        class="bg-white rounded-xl border border-gray-200/90 shadow-sm p-3.5 space-y-2.5"
                    >
                        <!-- Card Top: Tracking + Status + Time -->
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5 flex-wrap">
                                    <span class="font-mono font-black text-sm text-gray-900">{{ s.tracking_number }}</span>
                                    <span class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-700 text-[10px] font-bold">{{ s.current_status }}</span>
                                </div>
                                <div class="text-xs font-bold text-primary mt-0.5 truncate">{{ s.sender?.business_name || '-' }}</div>
                                <div class="text-[11px] text-gray-500 truncate">Penerima: {{ s.recipient_name }}</div>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="text-[10px] text-gray-400">{{ s.created_at }}</div>
                                <button
                                    v-if="s.pod_photo_url"
                                    @click="previewImageUrl = s.pod_photo_url"
                                    class="mt-1 text-emerald-700 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded-md font-bold text-[10px] inline-flex items-center gap-1"
                                >
                                    <i class="ri-camera-fill"></i> Bukti Terima
                                </button>
                            </div>
                        </div>

                        <div v-if="s.received_by_name" class="text-[11px] text-emerald-700 bg-emerald-50/70 px-2.5 py-1 rounded-lg font-medium">
                            Diterima: {{ s.received_by_name }} <span v-if="s.delivered_at">({{ s.delivered_at }})</span>
                        </div>

                        <!-- Financial 2x2 Summary Grid -->
                        <div class="grid grid-cols-2 gap-2 bg-gray-50 rounded-xl p-2.5 border border-gray-100">
                            <div>
                                <div class="text-[10px] font-bold text-gray-400 uppercase">Tagihan di Resi</div>
                                <template v-if="s.payment_type === 'COD'">
                                    <div class="font-black text-sm text-gray-900 tabular-nums">{{ formatRupiah(s.total_cod) }}</div>
                                    <div class="text-[10px] text-gray-500">
                                        Barang: {{ formatRupiah(s.goods_value) }}
                                        <span v-if="s.freight_payer === 'RECIPIENT'"> (+Ongkir)</span>
                                    </div>
                                </template>
                                <template v-else>
                                    <div class="font-black text-sm text-gray-900 tabular-nums">{{ formatRupiah(s.freight_fee) }}</div>
                                    <div class="text-[10px] text-gray-500">Non-COD (Ongkir)</div>
                                </template>
                            </div>

                            <div>
                                <div class="text-[10px] font-bold text-gray-400 uppercase">Uang Masuk COD</div>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold border mt-0.5" :class="codStatusMeta(s.payment_status).cls">
                                    {{ codStatusMeta(s.payment_status).shortLabel }}
                                </span>
                                <div v-if="s.driver_collector_name && s.payment_status === 'COLLECTED_BY_DRIVER'" class="text-[10px] text-amber-700 font-semibold mt-0.5 truncate">
                                    Kurir: {{ s.driver_collector_name }}
                                </div>
                                <div v-else-if="s.payment_verifier_name && s.payment_status === 'PAID'" class="text-[10px] text-emerald-700 mt-0.5 truncate">
                                    Oleh {{ s.payment_verifier_name }}
                                </div>
                            </div>

                            <div>
                                <div class="text-[10px] font-bold text-gray-400 uppercase">Ongkos Kirim</div>
                                <div class="font-bold text-xs text-gray-900 tabular-nums">{{ formatRupiah(s.freight_fee) }}</div>
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold border mt-0.5" :class="freightStatusMeta(s.freight_status).cls">
                                    {{ freightStatusMeta(s.freight_status).shortLabel }}
                                </span>
                                <span class="text-[10px] text-gray-500 ml-1">({{ s.freight_payer === 'RECIPIENT' ? 'Penerima' : 'Pengirim' }})</span>
                            </div>

                            <div>
                                <div class="text-[10px] font-bold text-gray-400 uppercase">Pencairan Pengirim</div>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold border mt-0.5" :class="disbursementStatusMeta(s.disbursement_status).cls">
                                    {{ disbursementStatusMeta(s.disbursement_status).shortLabel }}
                                </span>
                                <div v-if="s.disbursement_reference" class="text-[10px] font-mono text-gray-500 mt-0.5 truncate">
                                    {{ s.disbursement_reference }}
                                </div>
                            </div>
                        </div>

                        <div v-if="s.payment_notes" class="text-[11px] text-gray-500 italic px-1">
                            "{{ s.payment_notes }}"
                        </div>

                        <!-- Touch-friendly Action Buttons -->
                        <div class="flex flex-wrap gap-1.5 pt-0.5">
                            <button
                                v-if="s.payment_type === 'COD' && s.total_cod > 0 && s.payment_status !== 'PAID'"
                                @click="openVerifyCodModal([s], s.payment_status === 'COLLECTED_BY_DRIVER' ? 'CASH_DRIVER_SETTLEMENT' : 'TRANSFER_BOSS')"
                                class="flex-1 min-w-[120px] px-3 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition text-center"
                            >
                                Verifikasi COD
                            </button>
                            <button
                                v-if="s.freight_fee > 0 && s.freight_status !== 'PAID'"
                                @click="openVerifyFreightModal([s])"
                                class="flex-1 min-w-[110px] px-3 py-2 rounded-lg bg-orange-500 hover:bg-orange-600 text-white text-xs font-bold transition text-center"
                            >
                                Lunaskan Ongkir
                            </button>
                            <button
                                v-if="s.disbursement_status === 'UNPAID_TO_SENDER'"
                                @click="activeTab = 'disbursement'"
                                class="flex-1 min-w-[110px] px-3 py-2 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-xs font-bold transition text-center"
                            >
                                Teruskan Dana
                            </button>
                            <button
                                v-if="s.payment_proof_url"
                                @click="previewImageUrl = s.payment_proof_url"
                                class="px-3 py-2 rounded-lg bg-sky-50 border border-sky-200 text-sky-700 text-xs font-bold inline-flex items-center gap-1"
                            >
                                <i class="ri-image-line"></i> Bukti
                            </button>
                            <a
                                v-if="s.disbursement_id"
                                :href="route('finance.disbursements.print', s.disbursement_id)"
                                target="_blank"
                                class="px-3 py-2 rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-100 text-xs font-bold inline-flex items-center gap-1"
                            >
                                <i class="ri-printer-line"></i> Slip
                            </a>
                        </div>
                    </div>
                </div>

                <!-- DESKTOP TABLE (md+) -->
                <div class="hidden md:block bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse text-sm">
                            <thead>
                                <tr class="bg-gray-50/90 border-b border-gray-200 text-[11px] uppercase tracking-wider text-gray-500 font-bold">
                                    <th class="px-3.5 py-3 whitespace-nowrap">Resi &amp; Pengirim</th>
                                    <th class="px-3.5 py-3 whitespace-nowrap">Tagihan Pengirim (Resi)</th>
                                    <th class="px-3.5 py-3 whitespace-nowrap">Uang Masuk (COD)</th>
                                    <th class="px-3.5 py-3 whitespace-nowrap">Ongkos Kirim</th>
                                    <th class="px-3.5 py-3 whitespace-nowrap">Pencairan Pengirim</th>
                                    <th class="px-3.5 py-3 text-right whitespace-nowrap">Aksi Cepat</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-if="!shipments?.data?.length">
                                    <td colspan="6" class="p-8 text-center text-gray-400 font-medium">
                                        Belum ada data resi yang cocok dengan filter.
                                    </td>
                                </tr>
                                <tr v-for="s in shipments.data" :key="s.id" class="hover:bg-gray-50/70 transition">
                                    <td class="px-3.5 py-3 align-top min-w-[200px]">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="font-mono font-black text-gray-900">{{ s.tracking_number }}</span>
                                            <span class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-700 text-[10px] font-semibold whitespace-nowrap">{{ s.current_status }}</span>
                                        </div>
                                        <div class="text-xs font-bold text-primary mt-0.5">{{ s.sender?.business_name || '-' }}</div>
                                        <div class="text-xs text-gray-500 mt-0.5">Penerima: {{ s.recipient_name }}</div>
                                        <div class="text-[11px] text-gray-400 mt-1 flex items-center gap-2">
                                            <span>{{ s.created_at }}</span>
                                            <button
                                                v-if="s.pod_photo_url"
                                                @click="previewImageUrl = s.pod_photo_url"
                                                class="text-emerald-700 hover:underline font-bold inline-flex items-center gap-1 whitespace-nowrap"
                                            >
                                                <i class="ri-camera-fill"></i> Bukti Terima
                                            </button>
                                        </div>
                                        <div v-if="s.received_by_name" class="text-[11px] text-emerald-700 font-medium mt-0.5">
                                            Diterima: {{ s.received_by_name }} <span v-if="s.delivered_at">({{ s.delivered_at }})</span>
                                        </div>
                                    </td>

                                    <td class="px-3.5 py-3 align-top whitespace-nowrap">
                                        <template v-if="s.payment_type === 'COD'">
                                            <div class="font-black text-gray-900 tabular-nums">{{ formatRupiah(s.total_cod) }}</div>
                                            <div class="flex items-center gap-1.5 mt-1">
                                                <span class="px-1.5 py-0.5 rounded bg-emerald-50 border border-emerald-200 text-emerald-700 text-[10px] font-bold">COD Resi</span>
                                                <span class="text-[11px] text-gray-500">
                                                    Barang: {{ formatRupiah(s.goods_value) }}
                                                </span>
                                            </div>
                                            <div v-if="s.freight_payer === 'RECIPIENT'" class="text-[10px] text-amber-700 font-semibold mt-0.5">
                                                Termasuk ongkir {{ formatRupiah(s.freight_fee) }}
                                            </div>
                                        </template>
                                        <template v-else>
                                            <div class="font-black text-gray-900 tabular-nums">{{ formatRupiah(s.freight_fee) }}</div>
                                            <div class="flex items-center gap-1.5 mt-1">
                                                <span class="px-1.5 py-0.5 rounded bg-gray-100 border border-gray-200 text-gray-600 text-[10px] font-bold">Non-COD</span>
                                                <span class="text-[11px] text-gray-400">Tanpa tagihan barang</span>
                                            </div>
                                        </template>
                                    </td>

                                    <td class="px-3.5 py-3 align-top space-y-1 min-w-[175px]">
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-bold border whitespace-nowrap" :class="codStatusMeta(s.payment_status).cls">
                                            {{ codStatusMeta(s.payment_status).label }}
                                        </span>
                                        <div v-if="s.driver_collector_name && s.payment_status === 'COLLECTED_BY_DRIVER'" class="text-[11px] text-amber-700 font-medium">
                                            Kurir: {{ s.driver_collector_name }}
                                        </div>
                                        <div v-if="s.payment_verifier_name && s.payment_status === 'PAID'" class="text-[11px] text-emerald-700 leading-snug">
                                            <div>Oleh {{ s.payment_verifier_name }}</div>
                                            <div v-if="s.payment_verified_at" class="text-[10px] text-emerald-600/80">{{ s.payment_verified_at }}</div>
                                        </div>
                                        <div v-if="s.payment_notes" class="text-[11px] text-gray-500 italic">
                                            "{{ s.payment_notes }}"
                                        </div>
                                        <button
                                            v-if="s.payment_proof_url"
                                            @click="previewImageUrl = s.payment_proof_url"
                                            class="text-[11px] font-bold text-sky-700 hover:underline inline-flex items-center gap-1 whitespace-nowrap"
                                        >
                                            <i class="ri-image-line"></i> Lihat Bukti Bayar
                                        </button>
                                    </td>

                                    <td class="px-3.5 py-3 align-top space-y-1 whitespace-nowrap">
                                        <div class="font-bold text-gray-900 tabular-nums">{{ formatRupiah(s.freight_fee) }}</div>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-bold border whitespace-nowrap" :class="freightStatusMeta(s.freight_status).cls">
                                            {{ freightStatusMeta(s.freight_status).shortLabel }}
                                        </span>
                                        <div class="text-[11px] text-gray-500">
                                            {{ s.freight_payer === 'RECIPIENT' ? 'Ikut COD Penerima' : 'Urusan Pengirim' }}
                                        </div>
                                    </td>

                                    <td class="px-3.5 py-3 align-top space-y-1 whitespace-nowrap">
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-bold border whitespace-nowrap" :class="disbursementStatusMeta(s.disbursement_status).cls">
                                            {{ disbursementStatusMeta(s.disbursement_status).label }}
                                        </span>
                                        <div v-if="s.disbursement_reference" class="text-[11px] font-mono text-gray-600">
                                            <div>{{ s.disbursement_reference }}</div>
                                            <div v-if="s.disbursed_at" class="text-[10px] text-gray-400">{{ s.disbursed_at }}</div>
                                        </div>
                                    </td>

                                    <td class="px-3.5 py-3 align-top text-right whitespace-nowrap">
                                        <div class="inline-flex flex-col items-stretch gap-1.5 min-w-[128px]">
                                            <button
                                                v-if="s.payment_type === 'COD' && s.total_cod > 0 && s.payment_status !== 'PAID'"
                                                @click="openVerifyCodModal([s], s.payment_status === 'COLLECTED_BY_DRIVER' ? 'CASH_DRIVER_SETTLEMENT' : 'TRANSFER_BOSS')"
                                                class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition text-center"
                                            >
                                                Verifikasi COD
                                            </button>
                                            <button
                                                v-if="s.freight_fee > 0 && s.freight_status !== 'PAID'"
                                                @click="openVerifyFreightModal([s])"
                                                class="px-3 py-1.5 rounded-lg bg-orange-500 hover:bg-orange-600 text-white text-xs font-bold transition text-center"
                                            >
                                                Lunaskan Ongkir
                                            </button>
                                            <button
                                                v-if="s.disbursement_status === 'UNPAID_TO_SENDER'"
                                                @click="activeTab = 'disbursement'"
                                                class="px-3 py-1.5 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-xs font-bold transition text-center"
                                            >
                                                Teruskan Dana
                                            </button>
                                            <a
                                                v-if="s.disbursement_id"
                                                :href="route('finance.disbursements.print', s.disbursement_id)"
                                                target="_blank"
                                                class="inline-flex items-center justify-center gap-1 px-3 py-1.5 rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-100 text-xs font-bold transition"
                                            >
                                                <i class="ri-printer-line"></i> Slip Pencairan
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Pagination (Shared Mobile + Desktop) -->
                <div v-if="shipments.links && shipments.links.length > 3" class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 px-3 py-2.5 sm:px-4 sm:py-3 flex flex-wrap gap-1.5 justify-center sm:justify-end shadow-sm">
                    <template v-for="(link, idx) in shipments.links" :key="idx">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            preserve-scroll
                            preserve-state
                            class="px-3 py-1.5 rounded-lg text-xs font-bold border transition"
                            :class="link.active ? 'bg-primary text-white border-primary' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50'"
                            v-html="link.label"
                        />
                        <span v-else class="px-2.5 py-1.5 rounded-lg text-xs text-gray-400 border border-gray-100" v-html="link.label" />
                    </template>
                </div>
            </div>

            <!-- ========================================================= -->
            <!-- TAB 2: SETORAN KURIR, CEK MUTASI & PELUNASAN ONGKIR       -->
            <!-- ========================================================= -->
            <div v-if="activeTab === 'inbound'" class="space-y-4 sm:space-y-6">
                <!-- A. Setoran Tunai per Kurir -->
                <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 shadow-sm p-3.5 sm:p-5 space-y-3 sm:space-y-4">
                    <div>
                        <h2 class="text-base sm:text-lg font-black text-gray-900 flex items-center gap-2">
                            <i class="ri-hand-coin-fill text-amber-500"></i>
                            <span>Setoran Tunai Kurir</span>
                        </h2>
                        <p class="text-[11px] sm:text-xs text-gray-500 mt-0.5">Centang resi yang disetor kurir lalu tekan Terima Setoran agar resmi Clear.</p>
                    </div>

                    <div v-if="!driverCollections || driverCollections.length === 0" class="p-5 text-center bg-gray-50 rounded-xl text-xs sm:text-sm text-gray-500">
                        Tidak ada uang tunai COD yang tertahan di kurir saat ini.
                    </div>

                    <div v-for="col in driverCollections" :key="col.collector_user_id || 'unknown'" class="border border-amber-200 rounded-xl overflow-hidden">
                        <div class="bg-amber-50 px-3.5 py-3 sm:px-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5 border-b border-amber-200">
                            <div>
                                <div class="font-black text-sm sm:text-base text-gray-900">{{ col.collector_name }}</div>
                                <div class="text-xs text-amber-800">
                                    {{ col.count }} resi · Total Tunai: <strong class="tabular-nums">{{ formatRupiah(col.total_amount) }}</strong>
                                </div>
                            </div>
                            <div class="grid grid-cols-3 sm:flex items-center gap-2">
                                <button
                                    type="button"
                                    @click="selectAllDriverShipments(col)"
                                    class="col-span-1 px-2.5 py-2 sm:py-1.5 rounded-lg border border-amber-300 bg-white text-amber-900 text-xs font-bold hover:bg-amber-100 transition text-center"
                                >
                                    {{ selectedDriverSummary(col).allSelected ? 'Batal' : 'Pilih Semua' }}
                                </button>
                                <button
                                    type="button"
                                    @click="settleDriverSelected(col)"
                                    class="col-span-2 px-3 sm:px-4 py-2 sm:py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-sm transition text-center"
                                >
                                    Terima ({{ selectedDriverSummary(col).count }} · {{ formatRupiah(selectedDriverSummary(col).total) }})
                                </button>
                            </div>
                        </div>

                        <div class="divide-y divide-gray-100">
                            <label
                                v-for="s in col.shipments"
                                :key="s.id"
                                class="flex items-start sm:items-center justify-between gap-2.5 px-3.5 py-3 sm:px-4 hover:bg-gray-50 cursor-pointer"
                            >
                                <div class="flex items-start sm:items-center gap-2.5 min-w-0 flex-1">
                                    <input
                                        type="checkbox"
                                        :checked="(selectedDriverShipments[col.collector_user_id || 'unknown'] || []).includes(s.id)"
                                        @change="toggleDriverShipment(col.collector_user_id || 'unknown', s.id)"
                                        class="w-4 h-4 mt-0.5 sm:mt-0 rounded text-primary focus:ring-primary shrink-0"
                                    />
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-mono font-bold text-xs sm:text-sm text-gray-900 truncate">{{ s.tracking_number }}</span>
                                            <span class="sm:hidden font-black text-xs text-gray-900 tabular-nums shrink-0">{{ formatRupiah(s.total_cod) }}</span>
                                        </div>
                                        <div class="text-[11px] sm:text-xs text-gray-500 truncate mt-0.5">
                                            {{ s.sender?.business_name }} → {{ s.recipient_name }}
                                        </div>
                                        <div v-if="s.driver_collected_at" class="text-[10px] text-gray-400">
                                            Diambil: {{ s.driver_collected_at }}
                                        </div>
                                    </div>
                                </div>
                                <div class="hidden sm:block font-black text-sm text-gray-900 tabular-nums shrink-0">{{ formatRupiah(s.total_cod) }}</div>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- B. Menunggu Cek Mutasi Transfer -->
                <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 shadow-sm p-3.5 sm:p-5 space-y-3 sm:space-y-4">
                    <div>
                        <h2 class="text-base sm:text-lg font-black text-gray-900 flex items-center gap-2">
                            <i class="ri-bank-card-fill text-sky-600"></i>
                            <span>Verifikasi Mutasi Transfer ke Bos</span>
                        </h2>
                        <p class="text-[11px] sm:text-xs text-gray-500 mt-0.5">Daftar pengiriman dengan klaim transfer yang menunggu konfirmasi mutasi rekening.</p>
                    </div>

                    <div v-if="!pendingTransfers || pendingTransfers.length === 0" class="p-5 text-center bg-gray-50 rounded-xl text-xs sm:text-sm text-gray-500">
                        Tidak ada klaim transfer yang menunggu pengecekan mutasi.
                    </div>

                    <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-2.5 sm:gap-3">
                        <div v-for="s in pendingTransfers" :key="s.id" class="border border-sky-200 bg-sky-50/40 rounded-xl p-3.5 sm:p-4 flex flex-col justify-between gap-3">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="font-mono font-black text-sm text-gray-900">{{ s.tracking_number }}</div>
                                    <div class="text-xs font-bold text-primary truncate">{{ s.sender?.business_name }}</div>
                                    <div class="text-[11px] sm:text-xs text-gray-600 mt-0.5 truncate">Penerima: {{ s.recipient_name }}</div>
                                    <div class="text-sm font-black text-sky-800 mt-1.5 tabular-nums">Nominal COD: {{ formatRupiah(s.total_cod) }}</div>
                                    <button
                                        v-if="s.pod_photo_url"
                                        @click="previewImageUrl = s.pod_photo_url"
                                        class="mt-1 text-[11px] font-bold text-emerald-700 hover:underline inline-flex items-center gap-1"
                                    >
                                        <i class="ri-camera-fill"></i> Foto Bukti Terima
                                    </button>
                                </div>
                                <button
                                    v-if="s.payment_proof_url"
                                    @click="previewImageUrl = s.payment_proof_url"
                                    class="shrink-0 group relative"
                                    title="Perbesar Bukti Transfer"
                                >
                                    <img :src="s.payment_proof_url" class="w-16 h-16 object-cover rounded-lg border border-sky-200" />
                                </button>
                            </div>
                            <button
                                @click="openVerifyCodModal([s], 'TRANSFER_BOSS', `Verifikasi Mutasi ${s.tracking_number}`)"
                                class="w-full py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs font-bold transition"
                            >
                                Konfirmasi Mutasi Sudah Masuk
                            </button>
                        </div>
                    </div>
                </div>

                <!-- C. Ongkos Kirim Belum Lunas (Urusan Ekspedisi & Pengirim) -->
                <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 shadow-sm p-3.5 sm:p-5 space-y-3 sm:space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                        <div>
                            <h2 class="text-base sm:text-lg font-black text-gray-900 flex items-center gap-2">
                                <i class="ri-truck-fill text-orange-500"></i>
                                <span>Ongkos Kirim Belum Lunas</span>
                            </h2>
                            <p class="text-[11px] sm:text-xs text-gray-500 mt-0.5">Ongkir yang dibayar langsung (di luar pemotongan pencairan COD).</p>
                        </div>
                        <button
                            v-if="selectedFreightIds.length > 0"
                            @click="settleSelectedFreights"
                            class="w-full sm:w-auto px-4 py-2.5 sm:py-2 rounded-xl bg-orange-500 hover:bg-orange-600 text-white text-xs font-bold shadow-sm transition"
                        >
                            Lunaskan Terpilih ({{ selectedFreightIds.length }} · {{ formatRupiah(selectedFreightTotal) }})
                        </button>
                    </div>

                    <div v-if="!unpaidFreights || unpaidFreights.length === 0" class="p-5 text-center bg-gray-50 rounded-xl text-xs sm:text-sm text-gray-500">
                        Semua ongkos kirim sudah lunas!
                    </div>

                    <div v-else class="divide-y divide-gray-100 border border-gray-200 rounded-xl max-h-[65vh] sm:max-h-[420px] overflow-y-auto">
                        <label v-for="s in unpaidFreights" :key="s.id" class="flex items-center justify-between gap-2.5 px-3 py-3 sm:px-4 hover:bg-gray-50 cursor-pointer">
                            <div class="flex items-start sm:items-center gap-2.5 min-w-0 flex-1">
                                <input type="checkbox" :value="s.id" v-model="selectedFreightIds" class="w-4 h-4 mt-0.5 sm:mt-0 rounded text-orange-500 focus:ring-orange-500 shrink-0" />
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="font-mono font-bold text-xs sm:text-sm text-gray-900">{{ s.tracking_number }}</span>
                                        <span class="text-[10px] sm:text-[11px] px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 font-semibold">
                                            {{ s.freight_payer === 'RECIPIENT' ? 'Penerima' : 'Pengirim' }}
                                        </span>
                                    </div>
                                    <div class="text-[11px] sm:text-xs text-gray-500 truncate mt-0.5">{{ s.sender?.business_name }} · {{ s.created_at }}</div>
                                </div>
                            </div>
                            <div class="flex flex-col sm:flex-row items-end sm:items-center gap-1 sm:gap-3 shrink-0">
                                <span class="font-black text-xs sm:text-sm text-gray-900 tabular-nums">{{ formatRupiah(s.freight_fee) }}</span>
                                <button
                                    type="button"
                                    @click.prevent="openVerifyFreightModal([s])"
                                    class="px-2.5 py-1 sm:px-3 sm:py-1.5 rounded-lg bg-orange-50 text-orange-700 hover:bg-orange-100 border border-orange-200 text-[11px] sm:text-xs font-bold"
                                >
                                    Lunaskan
                                </button>
                            </div>
                        </label>
                    </div>
                </div>
            </div>

            <!-- ========================================================= -->
            <!-- TAB 3: TERUSKAN KE PENGIRIM (PENCAIRAN TAGIHAN COD)       -->
            <!-- ========================================================= -->
            <div v-if="activeTab === 'disbursement'" class="space-y-4 sm:space-y-5">
                <div v-if="!senderPayables || senderPayables.length === 0" class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 p-8 sm:p-10 text-center text-gray-500">
                    <i class="ri-checkbox-circle-line text-4xl text-emerald-500 mb-2 block"></i>
                    <p class="font-bold text-gray-800">Semua tagihan pengirim sudah diteruskan!</p>
                    <p class="text-xs mt-1">Tidak ada sisa tagihan pengirim yang belum dicairkan.</p>
                </div>

                <div v-for="group in senderPayables" :key="group.sender_id" class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                    <div class="p-3.5 sm:p-5 bg-purple-50/70 border-b border-purple-100 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 sm:gap-4">
                        <div class="space-y-1.5">
                            <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
                                <h3 class="text-base sm:text-lg font-black text-gray-900">{{ group.business_name }}</h3>
                                <span v-if="group.owner_name" class="text-xs text-gray-500">({{ group.owner_name }})</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] sm:text-[11px] font-bold bg-emerald-100 text-emerald-800">
                                    {{ group.cleared_count }} Clear
                                </span>
                                <span v-if="group.uncleared_count > 0" class="px-2 py-0.5 rounded-full text-[10px] sm:text-[11px] font-bold bg-amber-100 text-amber-800">
                                    {{ group.uncleared_count }} Belum Clear
                                </span>
                            </div>
                            <div class="text-[11px] sm:text-xs text-gray-600 flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span v-if="group.phone"><i class="ri-phone-line"></i> {{ group.phone }}</span>
                                <span v-if="group.bank_account_number" class="font-semibold text-gray-800">
                                    <i class="ri-bank-line"></i> {{ group.bank_name }} {{ group.bank_account_number }} (a.n. {{ group.bank_account_name }})
                                </span>
                                <button @click="openBankModal(group)" class="text-primary font-bold hover:underline">
                                    {{ group.bank_account_number ? 'Ubah Rekening' : '+ Tambah Rekening' }}
                                </button>
                            </div>
                        </div>

                        <div class="flex flex-col sm:flex-row sm:items-center gap-2.5 lg:gap-3">
                            <div class="bg-white/90 lg:bg-transparent rounded-xl p-2.5 lg:p-0 border border-purple-200/70 lg:border-0 flex items-center justify-between lg:block lg:text-right">
                                <div class="text-[10px] sm:text-[11px] uppercase font-bold text-gray-500">Total Belum Cair</div>
                                <div class="text-base sm:text-xl font-black text-purple-700 tabular-nums">{{ formatRupiah(group.total_goods_value) }}</div>
                            </div>
                            <div class="grid grid-cols-3 sm:flex items-center gap-2">
                                <button
                                    type="button"
                                    @click="toggleAllDisburseForSender(group)"
                                    class="col-span-1 px-2.5 py-2.5 sm:px-3 sm:py-2 rounded-xl border border-purple-200 bg-white text-purple-800 text-xs font-bold hover:bg-purple-50 transition text-center"
                                >
                                    {{ selectedDisburseSummary(group).allSelected ? 'Batal' : 'Pilih Semua' }}
                                </button>
                                <button
                                    type="button"
                                    @click="openDisburseModal(group)"
                                    class="col-span-2 px-3 sm:px-4 py-2.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white text-xs font-bold shadow-sm transition text-center"
                                >
                                    Cairkan ({{ selectedDisburseSummary(group).count }} · {{ formatRupiah(selectedDisburseSummary(group).total) }})
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="divide-y divide-gray-100">
                        <label
                            v-for="s in group.shipments"
                            :key="s.id"
                            class="flex items-start sm:items-center justify-between gap-2.5 px-3.5 sm:px-5 py-3 hover:bg-gray-50 cursor-pointer"
                        >
                            <div class="flex items-start sm:items-center gap-2.5 min-w-0 flex-1">
                                <input
                                    type="checkbox"
                                    :checked="(selectedDisburseIdsBySender[group.sender_id] || []).includes(s.id)"
                                    @change="toggleDisburseShipment(group.sender_id, s.id)"
                                    class="w-4 h-4 mt-0.5 sm:mt-0 rounded text-purple-600 focus:ring-purple-600 shrink-0"
                                />
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-mono font-bold text-xs sm:text-sm text-gray-900">{{ s.tracking_number }}</span>
                                        <span class="sm:hidden font-black text-xs text-gray-900 tabular-nums shrink-0">{{ formatRupiah(s.goods_value) }}</span>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                        <span class="px-1.5 py-0.5 rounded text-[10px] font-bold border" :class="codStatusMeta(s.payment_status).cls">
                                            {{ codStatusMeta(s.payment_status).shortLabel }}
                                        </span>
                                        <span class="px-1.5 py-0.5 rounded text-[10px] font-bold border" :class="freightStatusMeta(s.freight_status).cls">
                                            Ongkir: {{ formatRupiah(s.freight_fee) }} ({{ s.freight_status === 'PAID' ? 'Lunas' : 'Belum' }})
                                        </span>
                                    </div>
                                    <div class="text-[11px] text-gray-500 mt-1 truncate">
                                        Penerima: {{ s.recipient_name }} · {{ s.current_status }} · {{ s.created_at }}
                                    </div>
                                </div>
                            </div>
                            <div class="hidden sm:block font-black text-sm text-gray-900 text-right tabular-nums shrink-0">
                                {{ formatRupiah(s.goods_value) }}
                            </div>
                        </label>
                    </div>
                </div>
            </div>

            <!-- ========================================================= -->
            <!-- TAB 4: RIWAYAT SETORAN & PENCAIRAN                        -->
            <!-- ========================================================= -->
            <div v-if="activeTab === 'history'" class="space-y-4 sm:space-y-6">
                <!-- Riwayat Pencairan ke Pengirim -->
                <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 shadow-sm p-3.5 sm:p-5 space-y-3 sm:space-y-4">
                    <h2 class="text-base sm:text-lg font-black text-gray-900">Riwayat Penerusan Dana ke Pengirim</h2>
                    <div v-if="!disbursements || disbursements.length === 0" class="p-5 text-center bg-gray-50 rounded-xl text-xs sm:text-sm text-gray-500">
                        Belum ada riwayat pencairan ke pengirim.
                    </div>
                    <template v-else>
                        <!-- Mobile Cards (< md) -->
                        <div class="md:hidden space-y-2.5">
                            <div v-for="d in disbursements" :key="`mob-d-${d.id}`" class="border border-gray-200 rounded-xl p-3 space-y-2">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span class="font-mono font-bold text-xs text-gray-900">{{ d.reference_number }}</span>
                                            <span v-if="d.is_advance" class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold">Talangan</span>
                                        </div>
                                        <div class="text-xs font-bold text-gray-800 mt-0.5 truncate">{{ d.sender_name }}</div>
                                        <div class="text-[11px] text-gray-500">{{ d.disbursed_at }} · {{ d.method === 'CASH' ? 'Tunai' : 'Transfer' }}</div>
                                    </div>
                                    <div class="text-right shrink-0">
                                        <div class="text-[10px] text-gray-400 uppercase font-bold">Netto</div>
                                        <div class="font-black text-sm text-emerald-700 tabular-nums">{{ formatRupiah(d.net_amount) }}</div>
                                    </div>
                                </div>

                                <div class="bg-gray-50 rounded-lg p-2 text-[11px] space-y-1">
                                    <div class="font-mono text-gray-700 break-all">{{ d.tracking_numbers.join(', ') }} ({{ d.items_count }} resi)</div>
                                    <div class="flex items-center justify-between text-gray-600 pt-0.5 border-t border-gray-200/70">
                                        <span>Tagihan: <strong>{{ formatRupiah(d.total_goods_value) }}</strong></span>
                                        <span class="text-red-600">Potong: -{{ formatRupiah(d.freight_deduction + d.other_adjustment) }}</span>
                                    </div>
                                </div>

                                <div class="flex items-center gap-1.5">
                                    <button v-if="d.proof_url" @click="previewImageUrl = d.proof_url" class="flex-1 py-2 rounded-lg bg-gray-100 hover:bg-gray-200 text-xs font-bold text-gray-700 text-center">
                                        Bukti
                                    </button>
                                    <a :href="d.print_url" target="_blank" class="flex-1 inline-flex items-center justify-center gap-1 py-2 rounded-lg bg-gray-900 hover:bg-gray-800 text-white text-xs font-bold">
                                        <i class="ri-printer-line"></i> Cetak
                                    </a>
                                    <a v-if="d.wa_url" :href="d.wa_url" target="_blank" class="flex-1 inline-flex items-center justify-center gap-1 py-2 rounded-lg bg-green-600 hover:bg-green-700 text-white text-xs font-bold">
                                        <i class="ri-whatsapp-line"></i> WA
                                    </a>
                                </div>
                            </div>
                        </div>

                        <!-- Desktop Table (md+) -->
                        <div class="hidden md:block overflow-x-auto">
                            <table class="w-full text-left border-collapse text-sm">
                                <thead>
                                    <tr class="bg-gray-50 border-b border-gray-200 text-[11px] uppercase tracking-wider text-gray-500 font-bold">
                                        <th class="p-3">Referensi &amp; Tanggal</th>
                                        <th class="p-3">Pengirim</th>
                                        <th class="p-3">Resi</th>
                                        <th class="p-3 text-right">Tagihan</th>
                                        <th class="p-3 text-right">Potong Ongkir / Lain</th>
                                        <th class="p-3 text-right">Netto Diteruskan</th>
                                        <th class="p-3 text-right">Bukti &amp; Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="d in disbursements" :key="d.id" class="hover:bg-gray-50">
                                        <td class="p-3 align-top">
                                            <div class="font-mono font-bold text-gray-900">{{ d.reference_number }}</div>
                                            <div class="text-xs text-gray-500">{{ d.disbursed_at }}</div>
                                            <span v-if="d.is_advance" class="inline-block mt-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold">Talangan</span>
                                        </td>
                                        <td class="p-3 align-top">
                                            <div class="font-bold text-gray-800">{{ d.sender_name }}</div>
                                            <div class="text-xs text-gray-500">{{ d.method === 'CASH' ? 'Tunai' : 'Transfer Bank' }} · Oleh {{ d.disburser_name || '-' }}</div>
                                        </td>
                                        <td class="p-3 align-top">
                                            <div class="text-xs font-mono text-gray-700">{{ d.tracking_numbers.join(', ') }}</div>
                                            <div class="text-[11px] text-gray-400">{{ d.items_count }} resi</div>
                                        </td>
                                        <td class="p-3 align-top text-right font-semibold">{{ formatRupiah(d.total_goods_value) }}</td>
                                        <td class="p-3 align-top text-right text-xs text-red-600">
                                            -{{ formatRupiah(d.freight_deduction + d.other_adjustment) }}
                                        </td>
                                        <td class="p-3 align-top text-right font-black text-emerald-700">{{ formatRupiah(d.net_amount) }}</td>
                                        <td class="p-3 align-top text-right space-x-1.5 whitespace-nowrap">
                                            <button v-if="d.proof_url" @click="previewImageUrl = d.proof_url" class="px-2.5 py-1.5 rounded-lg bg-gray-100 hover:bg-gray-200 text-xs font-bold text-gray-700">
                                                Bukti
                                            </button>
                                            <a :href="d.print_url" target="_blank" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-gray-900 hover:bg-gray-800 text-white text-xs font-bold">
                                                <i class="ri-printer-line"></i> Cetak
                                            </a>
                                            <a v-if="d.wa_url" :href="d.wa_url" target="_blank" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-green-600 hover:bg-green-700 text-white text-xs font-bold">
                                                <i class="ri-whatsapp-line"></i> WA
                                            </a>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>

                <!-- Riwayat Verifikasi Uang Masuk -->
                <div class="bg-white rounded-xl sm:rounded-2xl border border-gray-200 shadow-sm p-3.5 sm:p-5 space-y-3 sm:space-y-4">
                    <h2 class="text-base sm:text-lg font-black text-gray-900">Riwayat Verifikasi Uang Masuk (COD &amp; Ongkir)</h2>
                    <div v-if="!settlements || settlements.length === 0" class="p-5 text-center bg-gray-50 rounded-xl text-xs sm:text-sm text-gray-500">
                        Belum ada riwayat verifikasi uang masuk.
                    </div>
                    <template v-else>
                        <!-- Mobile Cards (< md) -->
                        <div class="md:hidden space-y-2.5">
                            <div v-for="st in settlements" :key="`mob-st-${st.id}`" class="border border-gray-200 rounded-xl p-3 space-y-1.5">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span class="font-mono font-bold text-xs text-gray-900">{{ st.tracking_number }}</span>
                                            <span class="px-1.5 py-0.5 rounded text-[10px] font-bold" :class="st.settlement_scope === 'COD' ? 'bg-emerald-100 text-emerald-800' : 'bg-orange-100 text-orange-800'">
                                                {{ st.settlement_scope === 'COD' ? 'Tagihan COD' : 'Ongkos Kirim' }}
                                            </span>
                                        </div>
                                        <div class="text-xs font-semibold text-gray-700 truncate mt-0.5">{{ st.sender_name || '-' }}</div>
                                    </div>
                                    <div class="font-black text-sm text-gray-900 tabular-nums shrink-0">{{ formatRupiah(st.amount) }}</div>
                                </div>

                                <div class="flex items-center justify-between text-[11px] text-gray-500 pt-1 border-t border-gray-100">
                                    <span class="truncate">{{ st.settled_at }} · {{ st.method }}</span>
                                    <span class="shrink-0 font-medium text-gray-700">{{ st.verifier_name || '-' }}</span>
                                </div>

                                <div v-if="st.notes || st.proof_url" class="flex items-center justify-between gap-2 pt-0.5">
                                    <span v-if="st.notes" class="text-[11px] italic text-gray-400 truncate">"{{ st.notes }}"</span>
                                    <button v-if="st.proof_url" @click="previewImageUrl = st.proof_url" class="text-xs text-sky-700 font-bold hover:underline shrink-0 ml-auto">
                                        Lihat Bukti
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Desktop Table (md+) -->
                        <div class="hidden md:block overflow-x-auto">
                            <table class="w-full text-left border-collapse text-sm">
                                <thead>
                                    <tr class="bg-gray-50 border-b border-gray-200 text-[11px] uppercase tracking-wider text-gray-500 font-bold">
                                        <th class="p-3">Tanggal</th>
                                        <th class="p-3">Resi &amp; Pengirim</th>
                                        <th class="p-3">Jenis</th>
                                        <th class="p-3">Metode</th>
                                        <th class="p-3 text-right">Nominal</th>
                                        <th class="p-3">Verifikator &amp; Catatan</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="st in settlements" :key="st.id" class="hover:bg-gray-50">
                                        <td class="p-3 text-xs text-gray-600">{{ st.settled_at }}</td>
                                        <td class="p-3">
                                            <div class="font-mono font-bold text-gray-900">{{ st.tracking_number }}</div>
                                            <div class="text-xs text-gray-500">{{ st.sender_name || '-' }}</div>
                                        </td>
                                        <td class="p-3">
                                            <span class="px-2 py-0.5 rounded text-xs font-bold" :class="st.settlement_scope === 'COD' ? 'bg-emerald-100 text-emerald-800' : 'bg-orange-100 text-orange-800'">
                                                {{ st.settlement_scope === 'COD' ? 'Tagihan COD' : 'Ongkos Kirim' }}
                                            </span>
                                        </td>
                                        <td class="p-3 text-xs font-semibold text-gray-700">{{ st.method }}</td>
                                        <td class="p-3 text-right font-black text-gray-900">{{ formatRupiah(st.amount) }}</td>
                                        <td class="p-3 text-xs text-gray-600">
                                            <div>{{ st.verifier_name || '-' }}</div>
                                            <div v-if="st.notes" class="italic text-gray-400">"{{ st.notes }}"</div>
                                            <button v-if="st.proof_url" @click="previewImageUrl = st.proof_url" class="text-sky-700 font-bold hover:underline mt-0.5">Lihat Bukti</button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <!-- ========================================================= -->
        <!-- MODAL VERIFIKASI UANG MASUK (COD / ONGKIR)                -->
        <!-- ========================================================= -->
        <Teleport to="body">
            <div v-if="verifyModal.open" class="fixed inset-0 z-[80] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-black/50 backdrop-blur-sm">
                <div class="bg-white rounded-t-3xl sm:rounded-2xl shadow-2xl w-full max-w-md max-h-[92vh] flex flex-col overflow-hidden">
                    <div class="px-4 sm:px-5 py-3.5 sm:py-4 border-b border-gray-100 flex items-center justify-between bg-gray-50 shrink-0">
                        <div class="min-w-0 pr-2">
                            <h3 class="font-black text-sm sm:text-base text-gray-900 truncate">{{ verifyModal.title }}</h3>
                            <p class="text-xs text-gray-500">{{ verifyModal.subtitle }} · Total {{ formatRupiah(verifyModal.totalAmount) }}</p>
                        </div>
                        <button @click="verifyModal.open = false" class="w-8 h-8 rounded-full bg-gray-200/70 text-gray-600 flex items-center justify-center hover:bg-gray-200 shrink-0">
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>

                    <form @submit.prevent="submitVerification" class="p-4 sm:p-5 space-y-3.5 sm:space-y-4 overflow-y-auto">
                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-500 mb-1.5">Metode Penerimaan Dana</label>
                            <select v-model="verifyForm.method" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm font-semibold">
                                <option v-if="verifyModal.scope === 'COD'" value="CASH_DRIVER_SETTLEMENT">Setoran Tunai dari Kurir</option>
                                <option value="TRANSFER_BOSS">Transfer ke Rekening Bos / Ekspedisi</option>
                                <option value="CASH_OFFICE">Bayar Tunai Langsung di Kantor</option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-500 mb-1.5">Upload Bukti Transfer / Setoran (Opsional)</label>
                            <input type="file" accept="image/*" @change="e => verifyForm.proof = e.target.files[0]" class="w-full text-xs border border-gray-200 rounded-xl p-2 bg-gray-50" />
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-500 mb-1.5">Catatan</label>
                            <textarea v-model="verifyForm.notes" rows="2" placeholder="Misal: Sudah cek mutasi BCA tgl 20/12" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2 text-sm"></textarea>
                        </div>

                        <div class="grid grid-cols-2 sm:flex sm:justify-end gap-2 pt-2 pb-2 sm:pb-0">
                            <button type="button" @click="verifyModal.open = false" class="px-4 py-2.5 sm:py-2 rounded-xl border border-gray-200 text-gray-600 font-bold text-sm">Batal</button>
                            <button type="submit" :disabled="verifyForm.processing" class="px-4 sm:px-5 py-2.5 sm:py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-sm disabled:opacity-50">
                                {{ verifyForm.processing ? 'Menyimpan...' : 'Konfirmasi Clear' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- ========================================================= -->
        <!-- MODAL TERUSKAN DANA KE PENGIRIM (DISBURSEMENT)            -->
        <!-- ========================================================= -->
        <Teleport to="body">
            <div v-if="activeSenderDisburse" class="fixed inset-0 z-[80] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-black/50 backdrop-blur-sm">
                <div class="bg-white rounded-t-3xl sm:rounded-2xl shadow-2xl w-full max-w-lg max-h-[92vh] flex flex-col overflow-hidden">
                    <div class="px-4 sm:px-5 py-3.5 sm:py-4 border-b border-gray-100 flex items-center justify-between bg-purple-50 shrink-0">
                        <div class="min-w-0 pr-2">
                            <h3 class="font-black text-sm sm:text-base text-gray-900 truncate">Teruskan Tagihan ke {{ activeSenderDisburse.business_name }}</h3>
                            <p class="text-xs text-purple-800">{{ disburseForm.shipment_ids.length }} resi terpilih</p>
                        </div>
                        <button @click="activeSenderDisburse = null" class="w-8 h-8 rounded-full bg-white text-gray-600 flex items-center justify-center hover:bg-gray-100 shrink-0">
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>

                    <form @submit.prevent="submitDisbursement" class="p-4 sm:p-5 space-y-3.5 sm:space-y-4 overflow-y-auto">
                        <div v-if="activeSenderDisburse.bank_account_number" class="p-3 rounded-xl bg-gray-50 border border-gray-200 text-xs">
                            <span class="font-bold text-gray-500 uppercase block text-[10px]">Rekening Tujuan Pengirim</span>
                            <span class="font-black text-gray-900 text-sm">{{ activeSenderDisburse.bank_name }} · {{ activeSenderDisburse.bank_account_number }}</span>
                            <span class="block text-gray-600">a.n. {{ activeSenderDisburse.bank_account_name }}</span>
                        </div>

                        <div v-if="disbursePreview?.unclearedCount > 0" class="p-3 sm:p-3.5 rounded-xl bg-amber-50 border border-amber-300 space-y-2">
                            <div class="flex items-start gap-2 text-amber-900 text-xs font-bold">
                                <i class="ri-error-warning-fill text-lg text-amber-600 shrink-0"></i>
                                <span>Perhatian: Ada {{ disbursePreview.unclearedCount }} resi yang uang COD-nya belum Clear masuk ke Bos/Keuangan!</span>
                            </div>
                            <label class="flex items-center gap-2 text-xs font-bold text-amber-900 cursor-pointer">
                                <input type="checkbox" v-model="disburseForm.allow_advance" class="rounded text-amber-600 focus:ring-amber-600" />
                                <span>Talangi / Cairkan Duluan (tetap lanjutkan pencairan)</span>
                            </label>
                            <p v-if="disburseForm.errors.allow_advance" class="text-xs text-red-600 font-bold">{{ disburseForm.errors.allow_advance }}</p>
                        </div>

                        <div class="p-3.5 sm:p-4 rounded-xl bg-purple-50/70 border border-purple-200 space-y-2.5 text-sm">
                            <div class="flex justify-between">
                                <span class="text-gray-600 text-xs sm:text-sm">Total Tagihan Pengirim</span>
                                <span class="font-bold text-gray-900 tabular-nums">{{ formatRupiah(disbursePreview?.totalGoods) }}</span>
                            </div>
                            <label class="flex items-center justify-between gap-2 cursor-pointer">
                                <span class="flex items-center gap-2 text-gray-700 text-xs font-semibold">
                                    <input type="checkbox" v-model="disburseForm.deduct_unpaid_freight" class="rounded text-purple-600 focus:ring-purple-600" />
                                    <span>Potong Ongkir Belum Lunas</span>
                                </span>
                                <span class="font-bold text-red-600 text-xs sm:text-sm tabular-nums">- {{ formatRupiah(disbursePreview?.unpaidFreight) }}</span>
                            </label>
                            <div class="flex items-center justify-between gap-3">
                                <span class="text-xs text-gray-600 font-semibold">Potongan Lain (Rp)</span>
                                <input type="number" min="0" v-model="disburseForm.other_adjustment" class="w-32 sm:w-36 text-right rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-sm font-bold" />
                            </div>
                            <div class="border-t border-purple-200 pt-2 flex justify-between items-center">
                                <span class="font-black text-gray-900">Netto Diteruskan</span>
                                <span class="text-lg sm:text-xl font-black text-purple-700 tabular-nums">{{ formatRupiah(disbursePreview?.net) }}</span>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-bold uppercase text-gray-500 mb-1">Metode Pencairan</label>
                                <select v-model="disburseForm.method" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3 py-2.5 text-sm font-semibold">
                                    <option value="TRANSFER">Transfer Bank</option>
                                    <option value="CASH">Tunai / Cash</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-bold uppercase text-gray-500 mb-1">Bukti Transfer (Opsional)</label>
                                <input type="file" accept="image/*" @change="e => disburseForm.proof = e.target.files[0]" class="w-full text-xs border border-gray-200 rounded-xl p-2 bg-gray-50" />
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-500 mb-1">Catatan Pencairan</label>
                            <textarea v-model="disburseForm.notes" rows="2" placeholder="Opsional..." class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-sm"></textarea>
                        </div>

                        <p v-if="disburseForm.errors.shipment_ids" class="text-xs text-red-600 font-bold">{{ disburseForm.errors.shipment_ids }}</p>

                        <div class="grid grid-cols-2 sm:flex sm:justify-end gap-2 pt-2 pb-2 sm:pb-0">
                            <button type="button" @click="activeSenderDisburse = null" class="px-4 py-2.5 sm:py-2 rounded-xl border border-gray-200 text-gray-600 font-bold text-sm">Batal</button>
                            <button type="submit" :disabled="disburseForm.processing" class="px-4 sm:px-5 py-2.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white font-bold text-sm disabled:opacity-50">
                                {{ disburseForm.processing ? 'Memproses...' : 'Simpan Pencairan' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- ========================================================= -->
        <!-- MODAL EDIT REKENING PENGIRIM                              -->
        <!-- ========================================================= -->
        <Teleport to="body">
            <div v-if="bankModalOpen" class="fixed inset-0 z-[80] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-black/50 backdrop-blur-sm">
                <div class="bg-white rounded-t-3xl sm:rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
                    <div class="px-4 sm:px-5 py-3.5 sm:py-4 border-b border-gray-100 flex items-center justify-between bg-gray-50">
                        <div>
                            <h3 class="font-black text-gray-900">Rekening Pengirim</h3>
                            <p class="text-xs text-gray-500">{{ editingSenderName }}</p>
                        </div>
                        <button @click="bankModalOpen = false" class="w-8 h-8 rounded-full bg-gray-200/70 text-gray-600 flex items-center justify-center">
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>
                    <form @submit.prevent="saveSenderBank" class="p-4 sm:p-5 space-y-3">
                        <div>
                            <label class="block text-xs font-bold text-gray-600 mb-1">Nama Bank</label>
                            <input type="text" v-model="bankForm.bank_name" placeholder="BCA / BRI / Mandiri" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm" />
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-600 mb-1">Nomor Rekening</label>
                            <input type="text" v-model="bankForm.bank_account_number" placeholder="1234567890" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm" />
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-600 mb-1">Atas Nama</label>
                            <input type="text" v-model="bankForm.bank_account_name" placeholder="Nama pemilik rekening" class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm" />
                        </div>
                        <div class="grid grid-cols-2 sm:flex sm:justify-end gap-2 pt-2 pb-2 sm:pb-0">
                            <button type="button" @click="bankModalOpen = false" class="px-4 py-2.5 sm:py-2 rounded-xl border border-gray-200 text-gray-600 font-bold text-sm">Batal</button>
                            <button type="submit" :disabled="bankForm.processing" class="px-4 py-2.5 sm:py-2 rounded-xl bg-primary text-white font-bold text-sm">Simpan Rekening</button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- ========================================================= -->
        <!-- LIGHTBOX PREVIEW BUKTI GAMBAR                             -->
        <!-- ========================================================= -->
        <Teleport to="body">
            <div v-if="previewImageUrl" @click="previewImageUrl = null" class="fixed inset-0 z-[90] bg-black/80 backdrop-blur-sm flex items-center justify-center p-4">
                <div class="relative max-w-2xl w-full" @click.stop>
                    <button @click="previewImageUrl = null" class="absolute top-2 right-2 z-10 text-white bg-black/60 hover:bg-black/80 w-9 h-9 rounded-full flex items-center justify-center shadow-lg">
                        <i class="ri-close-line text-xl"></i>
                    </button>
                    <img :src="previewImageUrl" class="w-full max-h-[82vh] object-contain rounded-xl shadow-2xl bg-white" />
                </div>
            </div>
        </Teleport>
    </AdminLayout>
</template>

<style scoped>
.no-scrollbar::-webkit-scrollbar {
    display: none;
}
.no-scrollbar {
    -ms-overflow-style: none;
    scrollbar-width: none;
}
</style>
