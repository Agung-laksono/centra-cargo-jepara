<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();

const canShowArmadaTabs = computed(() => {
    if (page.props.auth?.is_super_admin) {
        return false;
    }
    const role = page.props.auth?.user?.role;
    return !['DRIVER_PICKUP', 'DRIVER_LINTAS', 'GUDANG', 'KEUANGAN'].includes(role);
});

const pendingDriversCount = computed(() => page.props.auth?.pending_driver_verifications_count || 0);

const setSlideDirection = (dir) => {
    if (typeof sessionStorage !== 'undefined') {
        sessionStorage.setItem('page_slide_dir', dir);
    }
};
</script>

<template>
    <nav
        v-if="canShowArmadaTabs"
        class="flex bg-gray-100/80 p-0.5 xl:p-1 rounded-lg xl:rounded-xl border border-gray-200/50 items-center shrink-0"
        aria-label="Submenu Armada &amp; Supir"
    >
        <Link
            :href="route('lokasi-supir')"
            @click="setSlideDirection('prev')"
            :class="route().current('lokasi-supir') ? 'bg-primary text-white shadow-md shadow-primary/30 pointer-events-none' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'"
            class="px-2 sm:px-2.5 md:px-3 xl:px-4 py-1 xl:py-1.5 rounded-md xl:rounded-lg font-bold text-[10px] sm:text-[11px] md:text-xs transition-all flex items-center gap-1"
        >
            <i class="ri-map-pin-user-line text-xs xl:text-sm"></i>
            <span class="hidden sm:inline">Lokasi Supir</span>
            <span class="sm:hidden">Lokasi</span>
        </Link>

        <Link
            :href="route('drivers.verification')"
            @click="setSlideDirection('next')"
            :class="route().current('drivers.verification') ? 'bg-primary text-white shadow-md shadow-primary/30 pointer-events-none' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'"
            class="px-2 sm:px-2.5 md:px-3 xl:px-4 py-1 xl:py-1.5 rounded-md xl:rounded-lg font-bold text-[10px] sm:text-[11px] md:text-xs transition-all flex items-center gap-1.5"
        >
            <i class="ri-shield-user-line text-xs xl:text-sm"></i>
            <span class="hidden sm:inline">Verifikasi Supir</span>
            <span class="sm:hidden">Verifikasi</span>
            <span
                v-if="pendingDriversCount > 0"
                class="px-1.5 py-0.2 rounded-full text-[9px] font-black leading-tight"
                :class="route().current('drivers.verification') ? 'bg-white text-primary' : 'bg-amber-500 text-white'"
            >
                {{ pendingDriversCount }}
            </span>
        </Link>
    </nav>
</template>
