<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    src: {
        type: String,
        default: '',
    },
    name: {
        type: String,
        default: 'Supir',
    },
    variant: {
        type: String,
        default: 'header', // 'header' | 'modal'
    },
});

const hasError = ref(false);

watch(
    () => props.src,
    () => {
        hasError.value = false;
    }
);

const initials = () => {
    const clean = (props.name || 'S').trim();
    return clean.substring(0, 2).toUpperCase();
};
</script>

<template>
    <img
        v-if="src && !hasError"
        :src="src"
        :alt="name"
        @error="hasError = true"
        :class="variant === 'modal'
            ? 'w-12 h-12 rounded-xl object-cover border border-gray-200 shrink-0 bg-gray-100'
            : 'w-6 h-6 rounded-full object-cover border border-white/25 shrink-0 bg-gray-800'"
    />
    <div
        v-else-if="variant === 'modal'"
        class="w-12 h-12 rounded-xl bg-primary text-white font-bold text-lg flex items-center justify-center shrink-0"
    >
        {{ initials() }}
    </div>
    <i v-else class="ri-user-line text-gray-300 shrink-0 text-sm"></i>
</template>
