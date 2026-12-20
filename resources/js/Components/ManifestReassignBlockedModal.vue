<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';

const props = defineProps({
    show: { type: Boolean, default: false },
    manifestId: { type: [Number, String], default: '' },
    manifestType: { type: String, default: 'DELIVERY' },
    manifestToken: { type: String, default: '' },
    isInTransit: { type: Boolean, default: true },
    driverName: { type: String, default: '' },
    vehicleName: { type: String, default: '' },
    message: { type: String, default: '' },
    pendingRequest: { type: Object, default: null },
});

const emit = defineEmits(['close', 'submitted']);

const reasonInput = ref('');
const isSubmitting = ref(false);
const submitError = ref('');
const submittedRequest = ref(props.pendingRequest || null);

watch(
    () => [props.show, props.pendingRequest, props.manifestId],
    () => {
        if (props.show) {
            submittedRequest.value = props.pendingRequest || null;
            submitError.value = '';
            if (!props.pendingRequest) {
                reasonInput.value = '';
            }
        }
    }
);

const submitRequest = async () => {
    try {
        isSubmitting.value = true;
        submitError.value = '';

        const res = await axios.post('/api/driver/request-manifest-reassign', {
            manifest_id: props.manifestId || undefined,
            token: props.manifestToken || undefined,
            reason: reasonInput.value.trim() || null,
        });

        submittedRequest.value = res.data?.request || {
            status: 'PENDING',
            reason: reasonInput.value.trim() || null,
            created_at: 'Baru saja',
        };
        if (navigator.vibrate) navigator.vibrate([80, 40, 80]);
        emit('submitted', res.data);
    } catch (err) {
        submitError.value = err.response?.data?.message || err.message || 'Gagal mengirim permintaan pengalihan ke admin.';
        if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<template>
    <Teleport to="body">
        <div
            v-if="show"
            class="fixed inset-0 z-[250] bg-black/60 backdrop-blur-sm flex items-center justify-center p-4 animate-fadeIn"
            @click.self="emit('close')"
        >
            <div class="bg-white dark:bg-[#1B1E24] w-full max-w-sm rounded-3xl p-5 shadow-2xl border border-gray-100 dark:border-white/10 space-y-3.5">
                <div class="w-12 h-12 rounded-2xl bg-rose-100 dark:bg-rose-500/15 text-rose-600 dark:text-rose-400 flex items-center justify-center text-2xl mx-auto shadow-inner">
                    <i class="ri-shield-keyhole-fill"></i>
                </div>

                <div class="text-center space-y-1">
                    <span
                        class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wide"
                        :class="isInTransit ? 'bg-rose-100 text-rose-700 dark:bg-rose-500/20 dark:text-rose-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-300'"
                    >
                        <i class="ri-lock-2-fill"></i>
                        {{ isInTransit ? 'Sedang Aktif Diantar (Diblokir)' : 'Sudah Terjadwal ke Supir Lain' }}
                    </span>
                    <h4 class="font-black text-base text-gray-900 dark:text-white leading-tight pt-1">
                        Tidak Dapat Ambil Alih Langsung
                    </h4>
                    <p class="text-[11px] text-gray-500 dark:text-gray-400 leading-relaxed">
                        {{ manifestType === 'PICKUP' ? 'Surat tugas penjemputan' : 'Surat jalan' }} ini sedang dipegang oleh:
                    </p>
                </div>

                <div class="p-3 rounded-2xl bg-gray-50 dark:bg-[#121417] border border-gray-200 dark:border-white/10 text-center">
                    <p class="text-xs font-black text-gray-900 dark:text-white">{{ driverName || 'Supir Lain' }}</p>
                    <p class="text-[11px] font-semibold text-gray-500 dark:text-gray-400 mt-0.5">
                        <i class="ri-truck-line text-gray-400"></i> {{ vehicleName || 'Armada Terdaftar' }}
                    </p>
                </div>

                <p class="text-[11px] text-rose-800 dark:text-rose-200 bg-rose-50 dark:bg-rose-500/15 p-2.5 rounded-xl border border-rose-200 dark:border-rose-500/30 leading-snug font-medium">
                    {{ message || 'Pengambilan alih sepihak tidak diizinkan. Pengalihan surat jalan harus disetujui oleh Admin Ekspedisi.' }}
                </p>

                <!-- State setelah pengajuan terkirim / sudah pending -->
                <div
                    v-if="submittedRequest"
                    class="p-3 rounded-2xl bg-amber-50 dark:bg-amber-500/15 border border-amber-200 dark:border-amber-500/30 space-y-1 text-center"
                >
                    <p class="text-xs font-black text-amber-800 dark:text-amber-300 flex items-center justify-center gap-1.5">
                        <i class="ri-time-line"></i>
                        Menunggu Persetujuan Admin
                    </p>
                    <p class="text-[11px] text-amber-700 dark:text-amber-200 leading-snug">
                        Permintaan pengalihan sudah dikirim ke Admin Ekspedisi. Layar akan diperbarui otomatis jika Admin menyetujui.
                    </p>
                    <p v-if="submittedRequest.reason" class="text-[10px] text-amber-700/80 dark:text-amber-300/80 italic pt-0.5">
                        Alasan: "{{ submittedRequest.reason }}"
                    </p>
                </div>

                <!-- Form ajukan pengalihan ke admin (Opsi 2) -->
                <div v-else class="space-y-2">
                    <label class="block text-[11px] font-bold text-gray-700 dark:text-gray-300">
                        Alasan Pengalihan ke Admin <span class="text-gray-400 font-normal">(opsional)</span>
                    </label>
                    <textarea
                        v-model="reasonInput"
                        rows="2"
                        maxlength="500"
                        placeholder="Misal: Estafet ganti supir / armada sebelumnya terkendala"
                        class="w-full rounded-xl border border-gray-200 dark:border-white/15 bg-gray-50 dark:bg-[#121417] text-xs text-gray-900 dark:text-white px-3 py-2 focus:border-primary focus:ring-1 focus:ring-primary"
                    ></textarea>
                </div>

                <div v-if="submitError" class="p-2.5 rounded-xl bg-red-50 dark:bg-red-950/60 text-red-700 dark:text-red-300 border border-red-200 dark:border-red-800/60 text-[11px] font-semibold flex items-center gap-1.5">
                    <i class="ri-error-warning-line shrink-0"></i>
                    <span>{{ submitError }}</span>
                </div>

                <div class="flex gap-2 pt-1">
                    <button
                        type="button"
                        @click="emit('close')"
                        class="py-2.5 rounded-xl border border-gray-200 dark:border-white/15 text-xs font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5 active:scale-95 transition cursor-pointer"
                        :class="submittedRequest ? 'w-full' : 'flex-1'"
                    >
                        Tutup
                    </button>
                    <button
                        v-if="!submittedRequest"
                        type="button"
                        @click="submitRequest"
                        :disabled="isSubmitting"
                        class="flex-[1.5] py-2.5 px-3 rounded-xl bg-primary hover:bg-primaryDark text-white text-xs font-bold shadow-md shadow-primary/20 active:scale-95 transition flex items-center justify-center gap-1.5 cursor-pointer disabled:opacity-50"
                    >
                        <i v-if="isSubmitting" class="ri-loader-4-line animate-spin"></i>
                        <i v-else class="ri-send-plane-fill"></i>
                        <span>{{ isSubmitting ? 'Mengirim...' : 'Ajukan ke Admin' }}</span>
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
