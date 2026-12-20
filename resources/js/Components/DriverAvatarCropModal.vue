<script setup>
import { ref, computed, watch, onUnmounted } from 'vue';
import { compressCanvasToAvatarFile } from '@/Utils/imageCompression';
import { useBackHandler } from '@/Composables/useDriverBackHandler';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    source: {
        type: [File, Blob, String],
        default: null,
    },
    isUploading: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['close', 'confirm']);
useBackHandler(() => props.show, () => {
    if (!isProcessing.value && !props.isUploading) emit('close');
});

const VIEWPORT_SIZE = 264;
const OUTPUT_SIZE = 400;

const previewUrl = ref('');
let createdObjectUrl = null;

const naturalW = ref(0);
const naturalH = ref(0);
const rotation = ref(0); // 0, 90, 180, 270
const zoom = ref(1);
const offsetX = ref(0);
const offsetY = ref(0);
const isDragging = ref(false);
const dragStart = ref({ x: 0, y: 0, baseX: 0, baseY: 0 });
const isProcessing = ref(false);
const imgEl = ref(null);

const revokePreview = () => {
    if (createdObjectUrl) {
        URL.revokeObjectURL(createdObjectUrl);
        createdObjectUrl = null;
    }
};

const rotatedDims = computed(() => {
    const isSwapped = rotation.value % 180 !== 0;
    return {
        w: isSwapped ? naturalH.value : naturalW.value,
        h: isSwapped ? naturalW.value : naturalH.value,
    };
});

// Skala dasar agar sisi terpendek tepat mengisi kotak VIEWPORT_SIZE pada zoom = 1
const baseScale = computed(() => {
    const { w, h } = rotatedDims.value;
    if (!w || !h) return 1;
    return VIEWPORT_SIZE / Math.min(w, h);
});

const totalScale = computed(() => baseScale.value * zoom.value);

const maxOffsets = computed(() => {
    const { w, h } = rotatedDims.value;
    if (!w || !h) return { x: 0, y: 0 };
    const renderedW = w * totalScale.value;
    const renderedH = h * totalScale.value;
    return {
        x: Math.max(0, (renderedW - VIEWPORT_SIZE) / 2),
        y: Math.max(0, (renderedH - VIEWPORT_SIZE) / 2),
    };
});

const clampOffsets = () => {
    const max = maxOffsets.value;
    offsetX.value = Math.min(max.x, Math.max(-max.x, offsetX.value));
    offsetY.value = Math.min(max.y, Math.max(-max.y, offsetY.value));
};

watch(zoom, () => {
    clampOffsets();
});

watch(
    () => [props.show, props.source],
    ([isOpen, src]) => {
        revokePreview();
        previewUrl.value = '';
        naturalW.value = 0;
        naturalH.value = 0;
        rotation.value = 0;
        zoom.value = 1;
        offsetX.value = 0;
        offsetY.value = 0;

        if (!isOpen || !src) return;

        if (typeof src === 'string') {
            previewUrl.value = src;
        } else if (src instanceof Blob) {
            createdObjectUrl = URL.createObjectURL(src);
            previewUrl.value = createdObjectUrl;
        }
    },
    { immediate: true }
);

onUnmounted(() => {
    revokePreview();
});

const onImageLoaded = (e) => {
    const target = e.target;
    naturalW.value = target.naturalWidth || target.width || 0;
    naturalH.value = target.naturalHeight || target.height || 0;
    offsetX.value = 0;
    offsetY.value = 0;
};

const onPointerDown = (e) => {
    if (!naturalW.value) return;
    isDragging.value = true;
    const clientX = e.touches ? e.touches[0].clientX : e.clientX;
    const clientY = e.touches ? e.touches[0].clientY : e.clientY;
    dragStart.value = {
        x: clientX,
        y: clientY,
        baseX: offsetX.value,
        baseY: offsetY.value,
    };
};

const onPointerMove = (e) => {
    if (!isDragging.value) return;
    const clientX = e.touches ? e.touches[0].clientX : e.clientX;
    const clientY = e.touches ? e.touches[0].clientY : e.clientY;
    offsetX.value = dragStart.value.baseX + (clientX - dragStart.value.x);
    offsetY.value = dragStart.value.baseY + (clientY - dragStart.value.y);
    clampOffsets();
};

const onPointerUp = () => {
    isDragging.value = false;
};

const rotateRight = () => {
    rotation.value = (rotation.value + 90) % 360;
    offsetX.value = 0;
    offsetY.value = 0;
    clampOffsets();
};

const imageStyle = computed(() => {
    if (!naturalW.value || !naturalH.value) return {};
    return {
        width: `${naturalW.value}px`,
        height: `${naturalH.value}px`,
        maxWidth: 'none',
        maxHeight: 'none',
        transform: `translate(-50%, -50%) translate(${offsetX.value}px, ${offsetY.value}px) scale(${totalScale.value}) rotate(${rotation.value}deg)`,
    };
});

const handleConfirm = async () => {
    if (!imgEl.value || !naturalW.value || isProcessing.value || props.isUploading) return;

    try {
        isProcessing.value = true;
        const canvas = document.createElement('canvas');
        canvas.width = OUTPUT_SIZE;
        canvas.height = OUTPUT_SIZE;
        const ctx = canvas.getContext('2d');

        const ratio = OUTPUT_SIZE / VIEWPORT_SIZE;
        ctx.save();
        ctx.translate(OUTPUT_SIZE / 2 + offsetX.value * ratio, OUTPUT_SIZE / 2 + offsetY.value * ratio);
        ctx.scale(totalScale.value * ratio, totalScale.value * ratio);
        ctx.rotate((rotation.value * Math.PI) / 180);
        ctx.drawImage(imgEl.value, -naturalW.value / 2, -naturalH.value / 2, naturalW.value, naturalH.value);
        ctx.restore();

        const compressed = await compressCanvasToAvatarFile(canvas, { maxBytes: 65 * 1024 });
        emit('confirm', compressed);
    } catch (err) {
        console.warn('Gagal memproses crop avatar:', err);
    } finally {
        isProcessing.value = false;
    }
};
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="show"
                class="fixed inset-0 z-[270] flex flex-col bg-[#121417] text-white w-full h-full overflow-hidden select-none"
            >
                <!-- Header -->
                <header
                    class="px-4 pb-3 border-b border-white/10 flex items-center justify-between gap-3 shrink-0"
                    style="padding-top: calc(35px + 0.65rem);"
                >
                    <button
                        type="button"
                        @click="emit('close')"
                        :disabled="isProcessing || isUploading"
                        class="w-9 h-9 -ml-1 rounded-lg hover:bg-white/10 text-gray-200 flex items-center justify-center transition disabled:opacity-50"
                    >
                        <i class="ri-close-line text-xl"></i>
                    </button>
                    <h3 class="font-bold text-sm text-white">Sesuaikan Foto Profil</h3>
                    <button
                        type="button"
                        @click="rotateRight"
                        :disabled="isProcessing || isUploading"
                        class="px-2.5 py-1.5 rounded-lg bg-white/10 hover:bg-white/15 text-xs font-semibold flex items-center gap-1 transition disabled:opacity-50"
                        title="Putar 90°"
                    >
                        <i class="ri-clockwise-line text-sm"></i>
                        <span>Putar</span>
                    </button>
                </header>

                <!-- Area Crop Interaktif -->
                <div class="flex-1 flex flex-col items-center justify-center px-5 gap-5">
                    <div
                        class="relative rounded-2xl overflow-hidden bg-black border-2 border-white/20 shadow-2xl touch-none cursor-grab active:cursor-grabbing"
                        :style="{ width: `${VIEWPORT_SIZE}px`, height: `${VIEWPORT_SIZE}px` }"
                        @mousedown="onPointerDown"
                        @mousemove="onPointerMove"
                        @mouseup="onPointerUp"
                        @mouseleave="onPointerUp"
                        @touchstart.prevent="onPointerDown"
                        @touchmove.prevent="onPointerMove"
                        @touchend="onPointerUp"
                    >
                        <img
                            v-if="previewUrl"
                            ref="imgEl"
                            :src="previewUrl"
                            alt="Crop preview"
                            draggable="false"
                            @load="onImageLoaded"
                            class="absolute top-1/2 left-1/2 pointer-events-none select-none"
                            :style="imageStyle"
                        />

                        <!-- Garis Panduan Grid & Bingkai Avatar -->
                        <div class="absolute inset-0 pointer-events-none">
                            <div class="w-full h-full rounded-2xl ring-1 ring-white/40"></div>
                            <div class="absolute inset-x-0 top-1/3 h-px bg-white/20"></div>
                            <div class="absolute inset-x-0 top-2/3 h-px bg-white/20"></div>
                            <div class="absolute inset-y-0 left-1/3 w-px bg-white/20"></div>
                            <div class="absolute inset-y-0 left-2/3 w-px bg-white/20"></div>
                        </div>
                    </div>

                    <p class="text-[11px] text-gray-400 text-center">
                        Geser foto untuk mengatur posisi, lalu atur perbesaran di bawah
                    </p>

                    <!-- Kontrol Zoom -->
                    <div class="w-full max-w-[264px] flex items-center gap-3">
                        <i class="ri-zoom-out-line text-gray-400 text-base"></i>
                        <input
                            type="range"
                            v-model.number="zoom"
                            min="1"
                            max="3"
                            step="0.05"
                            class="flex-1 accent-primary cursor-pointer"
                        />
                        <i class="ri-zoom-in-line text-gray-400 text-base"></i>
                    </div>
                </div>

                <!-- Footer Tombol Simpan -->
                <div class="p-4 pb-7 border-t border-white/10 flex gap-2.5 shrink-0 bg-[#181B20]">
                    <button
                        type="button"
                        @click="emit('close')"
                        :disabled="isProcessing || isUploading"
                        class="flex-1 py-3 rounded-xl bg-white/10 hover:bg-white/15 text-gray-200 font-bold text-xs transition disabled:opacity-50"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        @click="handleConfirm"
                        :disabled="!naturalW || isProcessing || isUploading"
                        class="flex-1 py-3 rounded-xl bg-primary hover:bg-primaryDark text-white font-bold text-xs flex items-center justify-center gap-2 shadow-lg shadow-primary/25 transition disabled:opacity-50"
                    >
                        <i v-if="isProcessing || isUploading" class="ri-loader-4-line animate-spin"></i>
                        <i v-else class="ri-check-line text-sm"></i>
                        <span>{{ isUploading ? 'Mengunggah...' : 'Simpan Foto' }}</span>
                    </button>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
