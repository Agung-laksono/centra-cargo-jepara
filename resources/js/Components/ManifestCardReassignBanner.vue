<script setup>
import { ref } from 'vue';
import axios from 'axios';

const props = defineProps({
    manifest: { type: Object, required: true },
});

const emit = defineEmits(['updated']);

const processingId = ref(null);
const rejectTargetId = ref(null);
const rejectReason = ref('');
const errorMsg = ref('');

const handleDecision = async (reqItem, status) => {
    if (processingId.value) return;
    processingId.value = reqItem.id;
    errorMsg.value = '';
    try {
        const res = await axios.post(`/api/expedition/manifest-reassign-requests/${reqItem.id}/status`, {
            status,
            rejection_reason: status === 'REJECTED' ? (rejectReason.value.trim() || null) : null,
        });
        rejectTargetId.value = null;
        rejectReason.value = '';
        emit('updated', res.data?.request);
    } catch (e) {
        errorMsg.value = e.response?.data?.message || 'Gagal memproses pengajuan pengalihan.';
    } finally {
        processingId.value = null;
    }
};
</script>

<template>
    <div v-if="manifest.pending_reassign_requests && manifest.pending_reassign_requests.length > 0" class="space-y-2">
        <div
            v-if="errorMsg"
            class="px-3 py-2 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-[11px] font-semibold"
        >
            {{ errorMsg }}
        </div>

        <div
            v-for="reqItem in manifest.pending_reassign_requests"
            :key="reqItem.id"
            class="rounded-xl bg-amber-50/90 border border-amber-200 px-3 py-2.5 space-y-2"
        >
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <p class="text-[11px] font-extrabold text-amber-900 flex items-center gap-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500 animate-pulse shrink-0"></span>
                        <span class="truncate">Pengajuan Alih Tugas: {{ reqItem.to_driver_name }}</span>
                    </p>
                    <p class="text-[10px] text-amber-800/80 mt-0.5 truncate">
                        Armada: {{ reqItem.to_vehicle_name || '-' }}
                        <span v-if="reqItem.created_human"> · {{ reqItem.created_human }}</span>
                    </p>
                    <p v-if="reqItem.reason" class="text-[11px] text-amber-950/90 mt-1 italic">
                        "{{ reqItem.reason }}"
                    </p>
                </div>
            </div>

            <div v-if="rejectTargetId === reqItem.id" class="space-y-2 pt-1">
                <input
                    v-model="rejectReason"
                    type="text"
                    placeholder="Alasan penolakan (opsional)..."
                    class="w-full px-2.5 py-1.5 text-xs bg-white border border-amber-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-rose-200"
                >
                <div class="flex items-center justify-end gap-1.5">
                    <button
                        type="button"
                        @click="rejectTargetId = null; rejectReason = ''"
                        class="px-2.5 py-1 rounded-lg bg-white border border-gray-200 text-gray-600 text-[11px] font-bold cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        :disabled="processingId === reqItem.id"
                        @click="handleDecision(reqItem, 'REJECTED')"
                        class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-[11px] font-bold disabled:opacity-50 cursor-pointer"
                    >
                        {{ processingId === reqItem.id ? 'Menolak...' : 'Konfirmasi Tolak' }}
                    </button>
                </div>
            </div>

            <div v-else class="flex items-center justify-end gap-1.5">
                <button
                    type="button"
                    :disabled="processingId === reqItem.id"
                    @click="rejectTargetId = reqItem.id"
                    class="px-2.5 py-1 rounded-lg bg-white hover:bg-rose-50 text-rose-600 border border-rose-200 text-[11px] font-bold transition-colors disabled:opacity-50 cursor-pointer"
                >
                    Tolak
                </button>
                <button
                    type="button"
                    :disabled="processingId === reqItem.id"
                    @click="handleDecision(reqItem, 'APPROVED')"
                    class="px-3 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-bold transition-colors flex items-center gap-1 shadow-2xs disabled:opacity-50 cursor-pointer"
                >
                    <i class="ri-check-line"></i>
                    <span>{{ processingId === reqItem.id ? 'Memproses...' : 'Setujui' }}</span>
                </button>
            </div>
        </div>
    </div>
</template>
