<script setup>
import { ref, computed, watch } from 'vue';
import axios from 'axios';

const props = defineProps({
    show: { type: Boolean, default: false },
    manifest: { type: Object, default: null },
    drivers: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'reassigned']);

const selectedDriverId = ref('');
const reason = ref('');
const isSubmitting = ref(false);
const errorMsg = ref('');

const currentDriverName = computed(() => {
    if (!props.manifest) return '-';
    return typeof props.manifest.driver === 'object'
        ? (props.manifest.driver?.name || 'Supir')
        : (props.manifest.driver || 'Supir');
});

const manifestCode = computed(() => {
    if (!props.manifest) return '';
    const prefix = props.manifest.type === 'PICKUP' ? 'PICKUP-' : 'MANIFEST-';
    return prefix + String(props.manifest.id).padStart(4, '0');
});

const availableDrivers = computed(() => {
    const currentId = props.manifest?.driver_id ? Number(props.manifest.driver_id) : null;
    return (props.drivers || []).filter((d) => !currentId || Number(d.id) !== currentId);
});

watch(() => props.show, (open) => {
    if (open) {
        selectedDriverId.value = '';
        reason.value = '';
        errorMsg.value = '';
    }
});

const submitReassign = async () => {
    if (!props.manifest || !selectedDriverId.value || isSubmitting.value) return;

    isSubmitting.value = true;
    errorMsg.value = '';
    try {
        const res = await axios.post(`/api/expedition/manifests/${props.manifest.id}/reassign`, {
            driver_id: Number(selectedDriverId.value),
            reason: reason.value.trim() || null,
        });
        emit('reassigned', res.data?.manifest);
        emit('close');
    } catch (e) {
        errorMsg.value = e.response?.data?.message || 'Gagal mengalihkan tugas supir.';
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<template>
    <Teleport to="body">
        <div
            v-if="show && manifest"
            class="fixed inset-0 z-[260] bg-black/60 backdrop-blur-xs flex items-end sm:items-center justify-center p-0 sm:p-4"
            @click.self="emit('close')"
        >
            <div class="bg-white w-full max-w-md rounded-t-3xl sm:rounded-3xl shadow-2xl border border-gray-100 overflow-hidden">
                <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3 bg-gradient-to-r from-amber-50/70 to-white">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-9 h-9 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center text-lg shrink-0">
                            <i class="ri-arrow-left-right-line"></i>
                        </div>
                        <div class="min-w-0">
                            <h3 class="font-black text-gray-900 text-sm truncate">Alihkan Tugas Supir</h3>
                            <p class="text-[11px] text-gray-500 truncate">{{ manifestCode }} · Supir saat ini: <strong>{{ currentDriverName }}</strong></p>
                        </div>
                    </div>
                    <button
                        type="button"
                        @click="emit('close')"
                        class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-600 flex items-center justify-center cursor-pointer shrink-0"
                    >
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>

                <form @submit.prevent="submitReassign" class="p-5 space-y-4">
                    <div v-if="errorMsg" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-semibold flex items-center gap-2">
                        <i class="ri-error-warning-fill text-base shrink-0"></i>
                        <span>{{ errorMsg }}</span>
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-gray-700">Pilih Supir Pengganti <span class="text-rose-500">*</span></label>
                        <select
                            v-model="selectedDriverId"
                            required
                            class="w-full px-3.5 py-2.5 text-sm bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                        >
                            <option value="" disabled>-- Pilih supir aktif --</option>
                            <option v-for="driver in availableDrivers" :key="driver.id" :value="driver.id">
                                {{ driver.name }}{{ driver.vehicle_name ? ` (${driver.vehicle_name})` : '' }}
                            </option>
                        </select>
                        <p v-if="availableDrivers.length === 0" class="text-[11px] text-amber-700 font-medium">
                            Tidak ada supir aktif lain yang tersedia untuk dialihkan.
                        </p>
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-xs font-bold text-gray-700">Catatan / Alasan Pengalihan (Opsional)</label>
                        <input
                            v-model="reason"
                            type="text"
                            maxlength="500"
                            placeholder="Misal: Estafet armada atau supir berhalangan"
                            class="w-full px-3.5 py-2.5 text-sm bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                        >
                    </div>

                    <div class="pt-2 flex items-center justify-end gap-2">
                        <button
                            type="button"
                            @click="emit('close')"
                            class="px-4 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-bold cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="!selectedDriverId || isSubmitting"
                            class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer"
                        >
                            <i class="ri-check-line"></i>
                            <span>{{ isSubmitting ? 'Mengalihkan...' : 'Alihkan Tugas' }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </Teleport>
</template>
