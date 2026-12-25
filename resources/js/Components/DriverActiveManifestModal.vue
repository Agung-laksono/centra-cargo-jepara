<script setup>
import { onMounted, onUnmounted } from 'vue';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    driver: {
        type: Object,
        default: null,
    },
    manifests: {
        type: Array,
        default: () => [],
    },
    loading: {
        type: Boolean,
        default: false,
    },
    error: {
        type: String,
        default: '',
    },
    avatarUrl: {
        type: String,
        default: null,
    },
});

const emit = defineEmits(['close', 'retry']);

const formatRupiah = (value) => {
    const num = Number(value || 0);
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(num);
};

const handleKeydown = (e) => {
    if (e.key === 'Escape' && props.show) {
        emit('close');
    }
};

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="show"
            class="fixed inset-0 z-[10050] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-gray-900/60 backdrop-blur-sm"
            @click.self="emit('close')"
        >
            <div class="w-full sm:max-w-2xl bg-white rounded-t-3xl sm:rounded-3xl shadow-2xl border border-gray-100 overflow-hidden max-h-[88vh] flex flex-col">
                <!-- Header -->
                <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3 bg-gray-50/70">
                    <div class="flex items-center gap-3 min-w-0">
                        <img
                            v-if="avatarUrl"
                            :src="avatarUrl"
                            :alt="driver?.name || 'Supir'"
                            class="w-11 h-11 rounded-full object-cover border-2 border-white shadow-sm shrink-0 bg-gray-100"
                        />
                        <div
                            v-else
                            class="w-11 h-11 rounded-full bg-primary/10 text-primary flex items-center justify-center text-xl shrink-0"
                        >
                            <i class="ri-steering-2-fill"></i>
                        </div>
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <h3 class="text-base font-extrabold text-gray-900 truncate">
                                    {{ driver?.name || 'Supir' }}
                                </h3>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700 shrink-0">
                                    Sedang Jalan
                                </span>
                            </div>
                            <p class="text-xs text-gray-500 truncate mt-0.5">
                                {{ driver?.vehicle_name || 'Armada belum diisi' }}
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <a
                            v-if="driver?.wa_url"
                            :href="driver.wa_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="w-8 h-8 rounded-lg bg-emerald-50 hover:bg-emerald-600 text-emerald-700 hover:text-white border border-emerald-200 flex items-center justify-center transition"
                            title="Chat WhatsApp Supir"
                        >
                            <i class="ri-whatsapp-line text-base"></i>
                        </a>
                        <a
                            v-if="driver?.tel_url"
                            :href="driver.tel_url"
                            class="w-8 h-8 rounded-lg bg-blue-50 hover:bg-blue-600 text-blue-700 hover:text-white border border-blue-200 flex items-center justify-center transition"
                            title="Telepon Supir"
                        >
                            <i class="ri-phone-line text-base"></i>
                        </a>
                        <button
                            type="button"
                            @click="emit('close')"
                            class="w-8 h-8 rounded-lg bg-white border border-gray-200 text-gray-500 hover:text-gray-800 hover:bg-gray-100 flex items-center justify-center transition shrink-0"
                            aria-label="Tutup detail muatan"
                        >
                            <i class="ri-close-line text-lg"></i>
                        </button>
                    </div>
                </div>

                <!-- Content -->
                <div class="p-4 sm:p-5 overflow-y-auto space-y-4 flex-1">
                    <!-- Loading -->
                    <div v-if="loading" class="py-12 text-center space-y-2.5">
                        <div class="w-8 h-8 border-2 border-primary border-t-transparent rounded-full animate-spin mx-auto"></div>
                        <p class="text-xs font-semibold text-gray-500">Memuat informasi surat jalan &amp; muatan...</p>
                    </div>

                    <!-- Error -->
                    <div v-else-if="error" class="p-4 rounded-2xl bg-red-50 border border-red-200 text-center space-y-3">
                        <div class="text-red-500 text-2xl">
                            <i class="ri-error-warning-line"></i>
                        </div>
                        <p class="text-xs font-semibold text-red-700">{{ error }}</p>
                        <button
                            type="button"
                            @click="emit('retry')"
                            class="px-4 py-2 rounded-xl bg-red-600 text-white text-xs font-bold hover:bg-red-700 transition"
                        >
                            Coba Lagi
                        </button>
                    </div>

                    <!-- Empty -->
                    <div v-else-if="manifests.length === 0" class="py-10 text-center space-y-2">
                        <div class="w-12 h-12 rounded-2xl bg-gray-100 text-gray-400 flex items-center justify-center text-2xl mx-auto">
                            <i class="ri-file-list-3-line"></i>
                        </div>
                        <p class="text-sm font-bold text-gray-700">Belum ada tugas aktif saat ini</p>
                        <p class="text-xs text-gray-400">Supir ini belum memiliki surat jalan atau sudah menyelesaikan pengirimannya.</p>
                    </div>

                    <!-- Manifest List -->
                    <div v-else class="space-y-4">
                        <div
                            v-for="manifest in manifests"
                            :key="manifest.id"
                            class="rounded-2xl border border-gray-200 bg-white overflow-hidden shadow-sm"
                        >
                            <!-- Manifest Card Header -->
                            <div class="p-4 bg-gray-50/90 border-b border-gray-100 flex flex-wrap items-start justify-between gap-3">
                                <div class="space-y-1 min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-black text-gray-900 font-mono">
                                            {{ manifest.manifest_type === 'PICKUP' ? 'Surat Tugas' : 'Surat Jalan' }} #{{ manifest.id }}
                                        </span>
                                        <span
                                            class="px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wide"
                                            :class="manifest.manifest_type === 'PICKUP'
                                                ? 'bg-amber-100 text-amber-800'
                                                : 'bg-blue-100 text-blue-800'"
                                        >
                                            {{ manifest.manifest_type_label }}
                                        </span>
                                        <span class="text-[11px] font-semibold text-gray-500">
                                            {{ manifest.expedition_name }}
                                        </span>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600">
                                        <span class="inline-flex items-center gap-1 font-semibold text-gray-700">
                                            <i class="ri-archive-line text-primary"></i>
                                            {{ manifest.total_shipments }} Resi · {{ manifest.total_kolis }} Koli
                                        </span>
                                        <span v-if="manifest.total_cod > 0" class="inline-flex items-center gap-1 font-bold text-rose-600">
                                            <i class="ri-money-dollar-circle-line"></i>
                                            COD {{ formatRupiah(manifest.total_cod) }}
                                        </span>
                                        <span v-if="manifest.origin_name || manifest.destination_name" class="inline-flex items-center gap-1 text-gray-500">
                                            <i class="ri-route-line"></i>
                                            {{ manifest.origin_name || 'Gudang Asal' }} → {{ manifest.destination_name || 'Konsumen' }}
                                        </span>
                                    </div>

                                    <p v-if="manifest.updated_at || manifest.created_at" class="text-[11px] text-gray-400">
                                        Diperbarui: {{ manifest.updated_at || manifest.created_at }}
                                    </p>
                                </div>

                                <a
                                    v-if="manifest.print_url"
                                    :href="manifest.print_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-gray-900 hover:bg-gray-800 text-white text-xs font-bold shadow-sm transition shrink-0"
                                >
                                    <i class="ri-printer-line text-sm"></i>
                                    <span>Print Surat Jalan</span>
                                </a>
                            </div>

                            <!-- Shipments List -->
                            <div class="divide-y divide-gray-100 max-h-64 overflow-y-auto">
                                <div
                                    v-for="shipment in manifest.shipments"
                                    :key="shipment.id"
                                    class="px-4 py-3 flex items-start justify-between gap-3 hover:bg-gray-50/70 transition"
                                >
                                    <div class="min-w-0 space-y-0.5">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="text-xs font-extrabold font-mono text-gray-900">
                                                {{ shipment.tracking_number }}
                                            </span>
                                            <span class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 text-[10px] font-bold">
                                                {{ shipment.koli_count }} Koli
                                            </span>
                                            <span class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 text-[10px] font-bold">
                                                {{ shipment.status }}
                                            </span>
                                        </div>
                                        <p class="text-xs font-semibold text-gray-700 truncate">
                                            {{ shipment.party_name }}
                                        </p>
                                        <p class="text-[11px] text-gray-500 truncate">
                                            Tujuan: {{ shipment.destination }}
                                        </p>
                                    </div>

                                    <div v-if="shipment.payment_type === 'COD' && shipment.total_cod > 0" class="text-right shrink-0">
                                        <span class="inline-block px-2 py-0.5 rounded-lg bg-rose-50 border border-rose-100 text-rose-700 text-[11px] font-bold">
                                            COD {{ formatRupiah(shipment.total_cod) }}
                                        </span>
                                    </div>
                                </div>

                                <div v-if="manifest.shipments.length === 0" class="px-4 py-5 text-center text-xs text-gray-400">
                                    Belum ada resi terdaftar di surat jalan ini.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
