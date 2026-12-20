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
const activeTab = ref('unsettled'); // 'unsettled' | 'settled'
const summary = ref({
    cash_on_hand: 0,
    cash_on_hand_count: 0,
    pending_verification: 0,
    pending_verification_count: 0,
    total_settled: 0,
    total_settled_count: 0,
    today_collected: 0,
});
const unsettledCod = ref([]);
const settlements = ref([]);

const fetchFinance = async () => {
    try {
        isLoading.value = true;
        const res = await axios.get('/api/driver/finance');
        summary.value = res.data?.summary || summary.value;
        unsettledCod.value = Array.isArray(res.data?.unsettled_cod) ? res.data.unsettled_cod : [];
        settlements.value = Array.isArray(res.data?.settlements) ? res.data.settlements : [];
    } catch (e) {
        console.warn('Gagal memuat keuangan supir:', e);
    } finally {
        isLoading.value = false;
    }
};

watch(() => props.show, (isOpen) => {
    if (isOpen) {
        fetchFinance();
    }
});

const formatRp = (val) => {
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
                            <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight truncate">Keuangan COD &amp; Setoran</h3>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Uang COD di tangan &amp; riwayat setoran tunai</p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="fetchFinance"
                        class="w-9 h-9 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-600 dark:text-gray-300 flex items-center justify-center transition"
                        title="Segarkan"
                    >
                        <i class="ri-refresh-line text-lg" :class="{ 'animate-spin': isLoading }"></i>
                    </button>
                </header>

                <div class="p-4 pb-8 space-y-4 overflow-y-auto flex-1">
                    <!-- Kartu Ringkasan Utama COD di Tangan -->
                    <div class="rounded-2xl p-4 bg-gradient-to-br from-amber-500 to-orange-600 text-white shadow-md space-y-1.5">
                        <div class="flex items-center justify-between">
                            <span class="text-[11px] font-semibold text-amber-100">COD Tunai Belum Disetor</span>
                            <span class="px-2 py-0.5 rounded-full bg-white/20 text-[10px] font-bold">
                                {{ summary.cash_on_hand_count }} Resi
                            </span>
                        </div>
                        <p class="text-2xl font-black font-mono tracking-tight">
                            {{ formatRp(summary.cash_on_hand) }}
                        </p>
                        <p class="text-[11px] text-amber-100/90">
                            Serahkan ke admin/kasir ekspedisi terkait agar status setoran menjadi lunas.
                        </p>
                    </div>

                    <!-- Statistik Sekunder -->
                    <div class="grid grid-cols-2 gap-2.5">
                        <div class="bg-white dark:bg-[#1A1D22] p-3.5 rounded-xl border border-gray-200 dark:border-[#2A3039]">
                            <p class="text-[10px] text-gray-500 dark:text-gray-400 font-medium">Sudah Disetor Lunas</p>
                            <p class="text-sm font-extrabold font-mono text-emerald-600 dark:text-emerald-400 mt-1">
                                {{ formatRp(summary.total_settled) }}
                            </p>
                            <p class="text-[10px] text-gray-400 dark:text-gray-500 mt-0.5">{{ summary.total_settled_count }} transaksi</p>
                        </div>

                        <div class="bg-white dark:bg-[#1A1D22] p-3.5 rounded-xl border border-gray-200 dark:border-[#2A3039]">
                            <p class="text-[10px] text-gray-500 dark:text-gray-400 font-medium">COD Ditagih Hari Ini</p>
                            <p class="text-sm font-extrabold font-mono text-gray-900 dark:text-white mt-1">
                                {{ formatRp(summary.today_collected) }}
                            </p>
                            <p class="text-[10px] text-gray-400 dark:text-gray-500 mt-0.5">
                                {{ summary.pending_verification_count > 0 ? `${summary.pending_verification_count} transfer dicek` : 'Rekap hari ini' }}
                            </p>
                        </div>
                    </div>

                    <!-- Tab Rincian -->
                    <div class="flex gap-1.5 bg-white dark:bg-[#1A1D22] p-1 rounded-xl border border-gray-200 dark:border-[#2A3039]">
                        <button
                            type="button"
                            @click="activeTab = 'unsettled'"
                            class="flex-1 py-2 rounded-lg text-xs font-semibold transition"
                            :class="activeTab === 'unsettled'
                                ? 'bg-primary text-white shadow-sm'
                                : 'text-gray-600 dark:text-gray-300'"
                        >
                            Belum Disetor ({{ unsettledCod.length }})
                        </button>
                        <button
                            type="button"
                            @click="activeTab = 'settled'"
                            class="flex-1 py-2 rounded-lg text-xs font-semibold transition"
                            :class="activeTab === 'settled'
                                ? 'bg-primary text-white shadow-sm'
                                : 'text-gray-600 dark:text-gray-300'"
                        >
                            Riwayat Setoran ({{ settlements.length }})
                        </button>
                    </div>

                    <!-- Loading -->
                    <div v-if="isLoading && unsettledCod.length === 0 && settlements.length === 0" class="py-10 text-center text-gray-400 text-xs">
                        <i class="ri-loader-4-line animate-spin text-2xl block mb-2"></i>
                        Memuat data keuangan...
                    </div>

                    <!-- Tab 1: Belum Disetor -->
                    <div v-else-if="activeTab === 'unsettled'" class="space-y-2.5">
                        <div v-if="unsettledCod.length === 0" class="py-10 text-center bg-white dark:bg-[#1A1D22] rounded-2xl border border-dashed border-gray-200 dark:border-[#2A3039] px-4">
                            <i class="ri-checkbox-circle-line text-3xl text-emerald-500 block mb-1.5"></i>
                            <p class="text-xs font-semibold text-gray-700 dark:text-gray-200">Tidak ada tanggungan setoran COD</p>
                            <p class="text-[11px] text-gray-400 mt-0.5">Semua uang COD yang Anda tagih sudah beres.</p>
                        </div>

                        <div
                            v-else
                            v-for="item in unsettledCod"
                            :key="item.id"
                            class="bg-white dark:bg-[#1A1D22] p-3.5 rounded-xl border border-gray-200 dark:border-[#2A3039] flex items-start justify-between gap-3"
                        >
                            <div class="min-w-0 space-y-0.5">
                                <div class="flex items-center gap-2">
                                    <span class="text-xs font-mono font-bold text-gray-900 dark:text-white">{{ item.tracking_number }}</span>
                                    <span
                                        class="px-1.5 py-0.5 rounded text-[10px] font-semibold"
                                        :class="item.payment_status === 'PENDING_VERIFICATION'
                                            ? 'bg-blue-50 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300'
                                            : 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'"
                                    >
                                        {{ item.payment_status === 'PENDING_VERIFICATION' ? 'Cek Transfer' : 'Pegang Tunai' }}
                                    </span>
                                </div>
                                <p class="text-[11px] text-gray-600 dark:text-gray-300 truncate">
                                    {{ item.expedition_name }} · {{ item.recipient_name }}
                                </p>
                                <p class="text-[10px] text-gray-400 dark:text-gray-500 font-mono">
                                    Ditagih: {{ item.driver_collected_at || '-' }}
                                </p>
                            </div>

                            <span class="text-xs font-extrabold font-mono text-amber-700 dark:text-amber-300 shrink-0">
                                {{ formatRp(item.total_cod) }}
                            </span>
                        </div>
                    </div>

                    <!-- Tab 2: Riwayat Setoran -->
                    <div v-else class="space-y-2.5">
                        <div v-if="settlements.length === 0" class="py-10 text-center bg-white dark:bg-[#1A1D22] rounded-2xl border border-dashed border-gray-200 dark:border-[#2A3039] px-4">
                            <i class="ri-wallet-3-line text-3xl text-gray-400 block mb-1.5"></i>
                            <p class="text-xs font-semibold text-gray-700 dark:text-gray-200">Belum ada riwayat setoran</p>
                            <p class="text-[11px] text-gray-400 mt-0.5">Setoran COD yang sudah diverifikasi kasir akan muncul di sini.</p>
                        </div>

                        <div
                            v-else
                            v-for="st in settlements"
                            :key="st.id"
                            class="bg-white dark:bg-[#1A1D22] p-3.5 rounded-xl border border-gray-200 dark:border-[#2A3039] flex items-start justify-between gap-3"
                        >
                            <div class="min-w-0 space-y-0.5">
                                <div class="flex items-center gap-2">
                                    <span class="text-xs font-mono font-bold text-gray-900 dark:text-white">{{ st.tracking_number }}</span>
                                    <span class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300 text-[10px] font-semibold">
                                        Lunas
                                    </span>
                                </div>
                                <p class="text-[11px] text-gray-600 dark:text-gray-300 truncate">
                                    {{ st.expedition_name }} · {{ st.method_label }}
                                </p>
                                <p class="text-[10px] text-gray-400 dark:text-gray-500">
                                    {{ st.settled_at || '-' }} · Verifikasi: {{ st.verifier_name }}
                                </p>
                            </div>

                            <span class="text-xs font-extrabold font-mono text-emerald-600 dark:text-emerald-400 shrink-0">
                                {{ formatRp(st.amount) }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
