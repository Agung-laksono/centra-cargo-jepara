<script setup>
import { ref, computed, watch, nextTick, onUnmounted } from 'vue';
import axios from 'axios';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { useBackHandler } from '@/Composables/useDriverBackHandler';
import { useDriverTheme } from '@/Composables/useDriverTheme';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    stops: {
        type: Array,
        default: () => [],
    },
    driverLocation: {
        type: Object,
        default: null,
    },
    manifestToken: {
        type: String,
        default: '',
    },
    title: {
        type: String,
        default: 'Peta Rute',
    },
});

const emit = defineEmits(['close', 'select-action']);
const { isDark } = useDriverTheme();

useBackHandler(() => props.show, () => {
    emit('close');
});

const mapContainerRef = ref(null);
const isLoading = ref(false);
const loadError = ref('');
const resolvedStops = ref([]);
const routeSummary = ref(null);
const selectedStopKey = ref(null);

let mapInstance = null;
let layersGroup = null;

const mergedStops = computed(() => {
    const resolvedMap = new Map(resolvedStops.value.map((r) => [r.stopKey, r]));
    return props.stops.map((stop, idx) => {
        const res = resolvedMap.get(stop.stopKey);
        return {
            ...stop,
            order: stop.order ?? idx + 1,
            lat: res?.lat ?? stop.lat ?? null,
            lng: res?.lng ?? stop.lng ?? null,
            precision: res?.precision ?? (stop.lat && stop.lng ? 'exact' : 'unresolved'),
            precision_label: res?.precision_label ?? (stop.lat && stop.lng ? 'Pin Akurat' : 'Memuat...'),
        };
    });
});

const selectedStop = computed(() => {
    if (mergedStops.value.length === 0) return null;
    const found = mergedStops.value.find((s) => s.stopKey === selectedStopKey.value);
    if (found) return found;
    return mergedStops.value.find((s) => !s.completed) || mergedStops.value[0];
});

const selectedIndex = computed(() => {
    if (!selectedStop.value) return -1;
    return mergedStops.value.findIndex((s) => s.stopKey === selectedStop.value.stopKey);
});

const precisionStats = computed(() => {
    const exact = mergedStops.value.filter((s) => s.precision === 'exact').length;
    const area = mergedStops.value.filter((s) => s.precision === 'area').length;
    const unresolved = mergedStops.value.filter((s) => s.precision === 'unresolved').length;
    return { exact, area, unresolved };
});

const formattedRouteMetrics = computed(() => {
    if (!routeSummary.value) return null;
    const km = routeSummary.value.distance_meters
        ? (routeSummary.value.distance_meters / 1000).toFixed(1)
        : null;
    const mins = routeSummary.value.duration_seconds
        ? Math.max(1, Math.round(routeSummary.value.duration_seconds / 60))
        : null;
    if (!km && !mins) return null;
    const parts = [];
    if (km) parts.push(`${km} km`);
    if (mins) {
        if (mins >= 60) {
            const h = Math.floor(mins / 60);
            const m = mins % 60;
            parts.push(m > 0 ? `${h}j ${m}m` : `${h} jam`);
        } else {
            parts.push(`${mins} mnt`);
        }
    }
    return parts.join(' · ');
});

const externalMapsUrl = (stop) => {
    if (!stop) return '#';
    if (stop.maps_url && String(stop.maps_url).startsWith('http')) {
        return stop.maps_url;
    }
    if (stop.lat !== null && stop.lng !== null) {
        return `https://www.google.com/maps/search/?api=1&query=${stop.lat},${stop.lng}`;
    }
    const q = encodeURIComponent([stop.subtitle, 'Indonesia'].filter(Boolean).join(', '));
    return `https://www.google.com/maps/search/?api=1&query=${q}`;
};

const destroyMap = () => {
    if (mapInstance) {
        try {
            mapInstance.remove();
        } catch (e) {}
        mapInstance = null;
        layersGroup = null;
    }
};

const createStopIcon = (stop, isSelected) => {
    let bg = '#8B5A2B';
    if (stop.completed) {
        bg = '#10B981';
    } else if (stop.kind === 'warehouse_drop') {
        bg = '#D97706';
    }

    const scale = isSelected ? 'transform: scale(1.18); box-shadow: 0 0 0 3px #ffffff, 0 6px 14px rgba(0,0,0,0.45);' : 'box-shadow: 0 0 0 2px #ffffff, 0 3px 8px rgba(0,0,0,0.35);';
    const dashed = stop.precision === 'area' ? 'border: 2px dashed rgba(255,255,255,0.9);' : '';

    return L.divIcon({
        className: 'driver-route-pin',
        html: `
            <div style="width: 30px; height: 30px; border-radius: 9999px; background: ${bg}; color: #ffffff; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 12px; font-family: inherit; transition: transform 0.15s ease; ${scale} ${dashed}">
                ${stop.completed ? '✓' : stop.order}
            </div>
        `,
        iconSize: [30, 30],
        iconAnchor: [15, 15],
    });
};

const createDriverIcon = () => {
    return L.divIcon({
        className: 'driver-gps-pin',
        html: `
            <div style="position: relative; width: 22px; height: 22px; display: flex; align-items: center; justify-content: center;">
                <span style="position: absolute; inset: 0; border-radius: 9999px; background: rgba(37, 99, 235, 0.28);"></span>
                <span style="width: 12px; height: 12px; border-radius: 9999px; background: #2563EB; border: 2.5px solid #ffffff; box-shadow: 0 2px 6px rgba(0,0,0,0.35);"></span>
            </div>
        `,
        iconSize: [22, 22],
        iconAnchor: [11, 11],
    });
};

const renderMapLayers = (shouldFitBounds = false) => {
    if (!mapInstance || !layersGroup) return;
    layersGroup.clearLayers();

    const boundsPoints = [];
    const fallbackLinePoints = [];

    if (props.driverLocation?.lat && props.driverLocation?.lng) {
        const drvLatLng = [Number(props.driverLocation.lat), Number(props.driverLocation.lng)];
        L.marker(drvLatLng, { icon: createDriverIcon(), zIndexOffset: 900 })
            .addTo(layersGroup)
            .bindTooltip('Posisi Anda', { direction: 'top', offset: [0, -8] });
        boundsPoints.push(drvLatLng);
        fallbackLinePoints.push(drvLatLng);
    }

    if (routeSummary.value?.coordinates && Array.isArray(routeSummary.value.coordinates) && routeSummary.value.coordinates.length > 1) {
        L.polyline(routeSummary.value.coordinates, {
            color: isDark.value ? '#60A5FA' : '#2563EB',
            weight: 4,
            opacity: 0.85,
            lineJoin: 'round',
        }).addTo(layersGroup);
    }

    mergedStops.value.forEach((stop) => {
        if (stop.lat === null || stop.lng === null) return;
        const latLng = [Number(stop.lat), Number(stop.lng)];
        boundsPoints.push(latLng);
        fallbackLinePoints.push(latLng);

        const isSelected = selectedStop.value?.stopKey === stop.stopKey;
        const marker = L.marker(latLng, {
            icon: createStopIcon(stop, isSelected),
            zIndexOffset: isSelected ? 800 : 400 - stop.order,
        }).addTo(layersGroup);

        marker.on('click', () => {
            selectedStopKey.value = stop.stopKey;
            renderMapLayers(false);
            mapInstance?.panTo(latLng, { animate: true, duration: 0.4 });
        });
    });

    if ((!routeSummary.value?.coordinates || routeSummary.value.coordinates.length < 2) && fallbackLinePoints.length > 1) {
        L.polyline(fallbackLinePoints, {
            color: isDark.value ? '#9CA3AF' : '#4B5563',
            weight: 3,
            opacity: 0.75,
            dashArray: '6, 8',
        }).addTo(layersGroup);
    }

    if (shouldFitBounds && boundsPoints.length > 0) {
        if (boundsPoints.length === 1) {
            mapInstance.setView(boundsPoints[0], 14);
        } else {
            mapInstance.fitBounds(L.latLngBounds(boundsPoints), {
                paddingTopLeft: [36, 70],
                paddingBottomRight: [36, 175],
                maxZoom: 15,
            });
        }
    }
};

const fitAllMarkers = () => {
    renderMapLayers(true);
};

const focusStop = (stop) => {
    if (!stop) return;
    selectedStopKey.value = stop.stopKey;
    renderMapLayers(false);
    if (stop.lat !== null && stop.lng !== null && mapInstance) {
        mapInstance.flyTo([Number(stop.lat), Number(stop.lng)], Math.max(mapInstance.getZoom(), 14), {
            animate: true,
            duration: 0.5,
        });
    }
};

const stepSelectedStop = (delta) => {
    if (mergedStops.value.length === 0) return;
    const nextIdx = (selectedIndex.value + delta + mergedStops.value.length) % mergedStops.value.length;
    focusStop(mergedStops.value[nextIdx]);
};

const initAndLoadMap = async () => {
    await nextTick();
    if (!mapContainerRef.value) return;

    if (!mapInstance) {
        mapInstance = L.map(mapContainerRef.value, {
            zoomControl: false,
            attributionControl: false,
        }).setView([-6.5888, 110.6684], 11);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
        }).addTo(mapInstance);

        layersGroup = L.layerGroup().addTo(mapInstance);
    }

    if (!props.stops || props.stops.length === 0) {
        resolvedStops.value = [];
        routeSummary.value = null;
        return;
    }

    const firstPending = props.stops.find((s) => !s.completed) || props.stops[0];
    selectedStopKey.value = firstPending?.stopKey || null;

    isLoading.value = true;
    loadError.value = '';

    try {
        const res = await axios.post('/api/driver/route-map', {
            token: props.manifestToken || undefined,
            driver_location: props.driverLocation || undefined,
            stops: props.stops.map((s) => ({
                stopKey: s.stopKey,
                kind: s.kind,
                entity_id: s.entity_id,
                lat: s.lat ?? null,
                lng: s.lng ?? null,
                maps_url: s.maps_url ?? null,
                village: s.village ?? null,
                district: s.district ?? null,
                city: s.city ?? null,
                province: s.province ?? null,
                address: s.subtitle ?? null,
            })),
        });

        resolvedStops.value = Array.isArray(res.data?.stops) ? res.data.stops : [];
        routeSummary.value = res.data?.route || null;
        renderMapLayers(true);
    } catch (e) {
        loadError.value = 'Gagal memuat koordinat peta. Periksa koneksi internet Anda.';
        renderMapLayers(true);
    } finally {
        isLoading.value = false;
        setTimeout(() => mapInstance?.invalidateSize(), 120);
    }
};

watch(() => props.show, (visible) => {
    if (visible) {
        initAndLoadMap();
    } else {
        destroyMap();
    }
});

onUnmounted(() => {
    destroyMap();
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-250 ease-out"
            enter-from-class="opacity-0 translate-y-4"
            enter-to-class="opacity-100 translate-y-0"
            leave-active-class="transition duration-200 ease-in"
            leave-from-class="opacity-100 translate-y-0"
            leave-to-class="opacity-0 translate-y-4"
        >
            <div
                v-if="show"
                class="fixed inset-0 z-[230] flex flex-col bg-[#F5F6F8] dark:bg-[#121417] text-gray-900 dark:text-white overflow-hidden"
            >
                <!-- Header -->
                <header
                    class="px-4 pb-3 bg-white dark:bg-[#1A1D22] border-b border-gray-200 dark:border-[#2A3039] flex items-center justify-between gap-2 shrink-0 z-20"
                    style="padding-top: calc(35px + 0.65rem);"
                >
                    <div class="flex items-center gap-2.5 min-w-0">
                        <button
                            type="button"
                            @click="emit('close')"
                            class="w-9 h-9 -ml-1 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center active:scale-95 transition shrink-0"
                            aria-label="Kembali"
                        >
                            <i class="ri-arrow-left-line text-xl"></i>
                        </button>
                        <div class="min-w-0">
                            <h3 class="font-bold text-base leading-tight truncate">{{ title }}</h3>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">
                                {{ mergedStops.length }} titik<template v-if="formattedRouteMetrics"> · {{ formattedRouteMetrics }}</template>
                            </p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="fitAllMarkers"
                        class="px-3 py-1.5 rounded-xl bg-gray-100 dark:bg-[#23272F] hover:bg-gray-200 dark:hover:bg-[#2D333E] text-gray-700 dark:text-gray-200 border border-gray-200 dark:border-[#323844] text-xs font-bold flex items-center gap-1.5 shrink-0 active:scale-95 transition"
                        title="Tampilkan Semua Titik"
                    >
                        <i class="ri-focus-3-line text-sm text-primary"></i>
                        <span>Semua</span>
                    </button>
                </header>

                <!-- Area Peta -->
                <div class="relative flex-1 w-full bg-gray-200 dark:bg-[#121417]">
                    <div
                        ref="mapContainerRef"
                        class="w-full h-full z-0"
                        :class="{ 'driver-map-dark-tiles': isDark }"
                    ></div>

                    <!-- Chip Info Akurasi di Atas Peta -->
                    <div class="absolute top-3 left-3 right-3 z-10 flex flex-wrap items-center justify-between gap-2 pointer-events-none">
                        <div class="flex flex-wrap items-center gap-1.5 pointer-events-auto">
                            <span
                                v-if="precisionStats.exact > 0"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-white/95 dark:bg-[#1A1D22]/95 text-emerald-700 dark:text-emerald-300 border border-gray-200 dark:border-[#2E343D] shadow-sm flex items-center gap-1"
                            >
                                <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                                {{ precisionStats.exact }} Akurat
                            </span>
                            <span
                                v-if="precisionStats.area > 0"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-white/95 dark:bg-[#1A1D22]/95 text-amber-700 dark:text-amber-300 border border-gray-200 dark:border-[#2E343D] shadow-sm flex items-center gap-1"
                            >
                                <span class="w-2 h-2 rounded-full border border-dashed border-amber-500 bg-amber-400/50"></span>
                                {{ precisionStats.area }} Area Wilayah
                            </span>
                            <span
                                v-if="precisionStats.unresolved > 0 && !isLoading"
                                class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-white/95 dark:bg-[#1A1D22]/95 text-gray-600 dark:text-gray-300 border border-gray-200 dark:border-[#2E343D] shadow-sm"
                            >
                                {{ precisionStats.unresolved }} Tanpa Pin
                            </span>
                        </div>

                        <div
                            v-if="isLoading"
                            class="px-3 py-1 rounded-full bg-white/95 dark:bg-[#1A1D22]/95 text-gray-700 dark:text-gray-200 border border-gray-200 dark:border-[#2E343D] shadow-sm text-[11px] font-bold flex items-center gap-1.5"
                        >
                            <i class="ri-loader-4-line animate-spin text-primary"></i>
                            <span>Memuat rute...</span>
                        </div>
                    </div>

                    <!-- Error Banner -->
                    <div
                        v-if="loadError"
                        class="absolute top-14 left-3 right-3 z-10 p-2.5 rounded-xl bg-red-50 dark:bg-red-950/90 border border-red-200 dark:border-red-700/60 text-red-700 dark:text-red-200 text-xs font-semibold flex items-center justify-between gap-2 shadow-sm"
                    >
                        <span>{{ loadError }}</span>
                        <button type="button" @click="initAndLoadMap" class="underline font-bold shrink-0">Coba lagi</button>
                    </div>

                    <!-- Kartu Detail Titik Terpilih di Bawah Peta -->
                    <div
                        v-if="selectedStop"
                        class="absolute bottom-3 left-3 right-3 z-10 max-w-md mx-auto"
                        style="padding-bottom: env(safe-area-inset-bottom);"
                    >
                        <div class="bg-white dark:bg-[#1B1E24] rounded-2xl border border-gray-200 dark:border-[#2E343D] shadow-xl p-3.5 space-y-2.5">
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex items-start gap-2.5 min-w-0">
                                    <span
                                        class="w-7 h-7 rounded-xl text-xs font-black text-white flex items-center justify-center shrink-0 mt-0.5"
                                        :class="selectedStop.completed ? 'bg-emerald-500' : (selectedStop.kind === 'warehouse_drop' ? 'bg-amber-600' : 'bg-primary')"
                                    >
                                        <i v-if="selectedStop.completed" class="ri-check-line"></i>
                                        <template v-else>{{ selectedStop.order }}</template>
                                    </span>
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span
                                                class="text-[10px] font-bold px-1.5 py-0.5 rounded-md"
                                                :class="selectedStop.precision === 'exact'
                                                    ? 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                                    : (selectedStop.precision === 'area'
                                                        ? 'bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300'
                                                        : 'bg-gray-100 dark:bg-white/10 text-gray-500 dark:text-gray-400')"
                                            >
                                                {{ selectedStop.precision_label }}
                                            </span>
                                            <span v-if="selectedStop.koliLabel" class="text-[10px] font-bold text-gray-500 dark:text-gray-400">
                                                {{ selectedStop.koliLabel }}
                                            </span>
                                        </div>
                                        <h4 class="font-extrabold text-sm text-gray-900 dark:text-white leading-snug truncate mt-0.5">
                                            {{ selectedStop.title }}
                                        </h4>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 line-clamp-2 leading-snug mt-0.5">
                                            {{ selectedStop.subtitle }}
                                        </p>
                                    </div>
                                </div>

                                <div v-if="mergedStops.length > 1" class="flex items-center gap-1 shrink-0">
                                    <button
                                        type="button"
                                        @click="stepSelectedStop(-1)"
                                        class="w-7 h-7 rounded-lg bg-gray-100 dark:bg-[#23272F] text-gray-600 dark:text-gray-300 flex items-center justify-center active:scale-95 transition"
                                        title="Titik Sebelumnya"
                                    >
                                        <i class="ri-arrow-left-s-line text-base"></i>
                                    </button>
                                    <button
                                        type="button"
                                        @click="stepSelectedStop(1)"
                                        class="w-7 h-7 rounded-lg bg-gray-100 dark:bg-[#23272F] text-gray-600 dark:text-gray-300 flex items-center justify-center active:scale-95 transition"
                                        title="Titik Berikutnya"
                                    >
                                        <i class="ri-arrow-right-s-line text-base"></i>
                                    </button>
                                </div>
                            </div>

                            <div class="flex items-center gap-2">
                                <a
                                    :href="externalMapsUrl(selectedStop)"
                                    target="_blank"
                                    class="px-3.5 h-9 rounded-xl bg-gray-100 dark:bg-[#23272F] hover:bg-gray-200 dark:hover:bg-[#2D333E] text-gray-800 dark:text-gray-200 border border-gray-200 dark:border-[#323844] text-xs font-bold flex items-center justify-center gap-1.5 transition active:scale-95 shrink-0"
                                >
                                    <i class="ri-navigation-fill text-primary text-sm"></i>
                                    <span>Maps</span>
                                </a>

                                <button
                                    type="button"
                                    :disabled="selectedStop.completed && selectedStop.kind !== 'warehouse_drop'"
                                    @click="emit('select-action', selectedStop)"
                                    class="flex-1 h-9 rounded-xl text-xs font-bold flex items-center justify-center gap-1.5 transition active:scale-[0.98]"
                                    :class="(selectedStop.completed && selectedStop.kind !== 'warehouse_drop')
                                        ? 'bg-gray-100 dark:bg-white/5 text-gray-400 dark:text-gray-500 border border-gray-200 dark:border-[#2A3039] cursor-not-allowed'
                                        : 'bg-primary hover:bg-primaryDark text-white shadow-sm'"
                                >
                                    <i :class="selectedStop.completed ? 'ri-checkbox-circle-fill' : 'ri-qr-scan-2-line'" class="text-sm"></i>
                                    <span>{{ selectedStop.actionLabel }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
:deep(.driver-map-dark-tiles .leaflet-tile-pane) {
    filter: invert(100%) hue-rotate(180deg) brightness(94%) contrast(90%);
}
</style>
