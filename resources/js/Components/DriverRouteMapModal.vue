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
const selectedStopKey = ref(null);
const mapLayerMode = ref(
    typeof window !== 'undefined' && localStorage.getItem('driver_map_layer_mode') === 'satellite'
        ? 'satellite'
        : 'street'
);

let mapInstance = null;
let streetTileLayer = null;
let satelliteTileLayer = null;
let satelliteLabelLayer = null;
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
        streetTileLayer = null;
        satelliteTileLayer = null;
        satelliteLabelLayer = null;
        layersGroup = null;
    }
};

const syncBaseTileLayer = () => {
    if (!mapInstance || !streetTileLayer || !satelliteTileLayer || !satelliteLabelLayer) return;

    if (mapLayerMode.value === 'satellite') {
        if (mapInstance.hasLayer(streetTileLayer)) mapInstance.removeLayer(streetTileLayer);
        if (!mapInstance.hasLayer(satelliteTileLayer)) satelliteTileLayer.addTo(mapInstance);
        if (!mapInstance.hasLayer(satelliteLabelLayer)) satelliteLabelLayer.addTo(mapInstance);
    } else {
        if (mapInstance.hasLayer(satelliteTileLayer)) mapInstance.removeLayer(satelliteTileLayer);
        if (mapInstance.hasLayer(satelliteLabelLayer)) mapInstance.removeLayer(satelliteLabelLayer);
        if (!mapInstance.hasLayer(streetTileLayer)) streetTileLayer.addTo(mapInstance);
    }
};

const setMapLayerMode = (mode) => {
    if (mapLayerMode.value === mode) return;
    mapLayerMode.value = mode;
    if (typeof window !== 'undefined') {
        localStorage.setItem('driver_map_layer_mode', mode);
    }
    syncBaseTileLayer();
    renderMapLayers(false);
};

const createStopIcon = (stop, isSelected) => {
    let fill = '#EA4335';
    let innerBg = '#B31412';
    if (stop.completed) {
        fill = '#10B981';
        innerBg = '#047857';
    } else if (stop.kind === 'warehouse_drop') {
        fill = '#D97706';
        innerBg = '#92400E';
    }

    const label = stop.completed ? '✓' : String(stop.order);
    const scale = isSelected ? 'transform: scale(1.18);' : 'transform: scale(1);';
    const shadow = isSelected
        ? 'filter: drop-shadow(0 5px 10px rgba(0,0,0,0.48));'
        : 'filter: drop-shadow(0 3px 5px rgba(0,0,0,0.35));';
    const strokeDash = stop.precision === 'area' ? 'stroke-dasharray="3,2"' : '';

    return L.divIcon({
        className: 'driver-route-pin',
        html: `
            <div style="width: 34px; height: 44px; display: flex; align-items: flex-end; justify-content: center; transform-origin: bottom center; transition: transform 0.15s ease; ${scale} ${shadow}">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 46" width="34" height="44" style="overflow: visible;">
                    <path
                        d="M18 2C9.716 2 3 8.716 3 17c0 10.5 13.3 25.1 14.3 26.2a1 1 0 0 0 1.4 0C19.7 42.1 33 27.5 33 17 33 8.716 26.284 2 18 2z"
                        fill="${fill}"
                        stroke="#ffffff"
                        stroke-width="2.4"
                        ${strokeDash}
                    />
                    <circle cx="18" cy="16.5" r="9.5" fill="${innerBg}" fill-opacity="0.32" />
                    <text
                        x="18"
                        y="20.5"
                        text-anchor="middle"
                        fill="#ffffff"
                        font-size="11.5"
                        font-weight="800"
                        font-family="Plus Jakarta Sans, system-ui, sans-serif"
                    >${label}</text>
                </svg>
            </div>
        `,
        iconSize: [34, 44],
        iconAnchor: [17, 43],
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
    const stopCoords = [];

    if (props.driverLocation?.lat && props.driverLocation?.lng) {
        const drvLatLng = [Number(props.driverLocation.lat), Number(props.driverLocation.lng)];
        L.marker(drvLatLng, { icon: createDriverIcon(), zIndexOffset: 900 })
            .addTo(layersGroup)
            .bindTooltip('Posisi Anda', { direction: 'top', offset: [0, -8] });
        boundsPoints.push(drvLatLng);
    }

    mergedStops.value.forEach((stop) => {
        if (stop.lat === null || stop.lng === null) return;
        const latLng = [Number(stop.lat), Number(stop.lng)];
        boundsPoints.push(latLng);
        stopCoords.push({ latLng, completed: Boolean(stop.completed) });
    });

    // Garis lurus antar titik (Titik 1 -> 2 -> 3 ...) tanpa ditarik dari posisi GPS supir
    for (let i = 0; i < stopCoords.length - 1; i++) {
        const from = stopCoords[i];
        const to = stopCoords[i + 1];
        const bothDone = from.completed && to.completed;
        const isSat = mapLayerMode.value === 'satellite';

        L.polyline([from.latLng, to.latLng], {
            color: isSat ? '#FBBF24' : (isDark.value ? '#60A5FA' : '#2563EB'),
            weight: bothDone ? 2.5 : 3.5,
            opacity: bothDone ? 0.45 : 0.9,
            dashArray: '7, 7',
            lineCap: 'round',
        }).addTo(layersGroup);
    }

    mergedStops.value.forEach((stop) => {
        if (stop.lat === null || stop.lng === null) return;
        const latLng = [Number(stop.lat), Number(stop.lng)];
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

        streetTileLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
        });

        satelliteTileLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
            maxZoom: 19,
        });

        satelliteLabelLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', {
            maxZoom: 19,
        });

        syncBaseTileLayer();
        layersGroup = L.layerGroup().addTo(mapInstance);
    }

    if (!props.stops || props.stops.length === 0) {
        resolvedStops.value = [];
        return;
    }

    const firstPending = props.stops.find((s) => !s.completed) || props.stops[0];
    selectedStopKey.value = firstPending?.stopKey || null;

    isLoading.value = true;
    loadError.value = '';

    try {
        const res = await axios.post('/api/driver/route-map', {
            token: props.manifestToken || undefined,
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
                                {{ mergedStops.length }} titik berurutan
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <!-- Switcher Mode Peta: Standar vs Satelit -->
                        <div class="flex items-center p-0.5 rounded-xl bg-gray-100 dark:bg-[#23272F] border border-gray-200 dark:border-[#323844]">
                            <button
                                type="button"
                                @click="setMapLayerMode('street')"
                                class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition flex items-center gap-1"
                                :class="mapLayerMode === 'street'
                                    ? 'bg-white dark:bg-[#1A1D22] text-gray-900 dark:text-white shadow-xs'
                                    : 'text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200'"
                            >
                                <i class="ri-map-2-line text-xs"></i>
                                <span>Peta</span>
                            </button>
                            <button
                                type="button"
                                @click="setMapLayerMode('satellite')"
                                class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition flex items-center gap-1"
                                :class="mapLayerMode === 'satellite'
                                    ? 'bg-white dark:bg-[#1A1D22] text-gray-900 dark:text-white shadow-xs'
                                    : 'text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200'"
                            >
                                <i class="ri-earth-line text-xs"></i>
                                <span>Satelit</span>
                            </button>
                        </div>

                        <button
                            type="button"
                            @click="fitAllMarkers"
                            class="w-8 h-8 rounded-xl bg-gray-100 dark:bg-[#23272F] hover:bg-gray-200 dark:hover:bg-[#2D333E] text-gray-700 dark:text-gray-200 border border-gray-200 dark:border-[#323844] text-xs font-bold flex items-center justify-center shrink-0 active:scale-95 transition"
                            title="Tampilkan Semua Titik"
                        >
                            <i class="ri-focus-3-line text-sm text-primary"></i>
                        </button>
                    </div>
                </header>

                <!-- Area Peta -->
                <div class="relative flex-1 w-full bg-gray-200 dark:bg-[#121417]">
                    <div
                        ref="mapContainerRef"
                        class="w-full h-full z-0"
                        :class="{ 'driver-map-dark-tiles': isDark && mapLayerMode === 'street' }"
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
