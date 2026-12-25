<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import ArmadaHeaderTabs from '@/Components/ArmadaHeaderTabs.vue';
import { router, usePage } from '@inertiajs/vue3';
import { usePageSwipe } from '@/Composables/usePageSwipe';
import axios from 'axios';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { useEcho } from '@/Composables/useEcho';
import DriverActiveManifestModal from '@/Components/DriverActiveManifestModal.vue';

import iconRetinaUrl from 'leaflet/dist/images/marker-icon-2x.png';
import iconUrl from 'leaflet/dist/images/marker-icon.png';
import shadowUrl from 'leaflet/dist/images/marker-shadow.png';
L.Icon.Default.mergeOptions({ iconRetinaUrl, iconUrl, shadowUrl });

const props = defineProps({
    drivers_location: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const isDriverUser = computed(() => ['DRIVER_PICKUP', 'DRIVER_LINTAS'].includes(page.props.auth?.user?.role));
const canSwipeToVerification = computed(() => !page.props.auth?.is_super_admin && !['DRIVER_PICKUP', 'DRIVER_LINTAS', 'GUDANG', 'KEUANGAN'].includes(page.props.auth?.user?.role));
const pageTitle = computed(() => (isDriverUser.value ? 'Peta GPS Armada' : 'Armada & Supir'));

const {
    onTouchStart: onArmadaTouchStart,
    onTouchMove: onArmadaTouchMove,
    onTouchEnd: onArmadaTouchEnd,
    pageSwipeStyle,
} = usePageSwipe({
    getNextUrl: () => route('drivers.verification'),
    isEnabled: () => canSwipeToVerification.value && !isMapFullscreen.value,
});
const { getEcho, connectionState } = useEcho();
let driverLocationsChannel = null;
const driverLocationsChannelName = page.props.auth?.user?.expedition_id
    ? `expedition.${page.props.auth.user.expedition_id}`
    : 'driver-locations';

const driversList = ref([...props.drivers_location]);
const searchQuery = ref('');
const activeFilter = ref('ALL'); // 'ALL' | 'PICKUP' | 'DELIVERY' | 'ISSUE'
const isMobileSheetOpen = ref(false);
const nowTick = ref(Date.now());

watch(() => props.drivers_location, (newVal) => {
    driversList.value = [...newVal];
    renderMarkers(false);
}, { deep: true });

let mapInstance = null;
let driverMarkersLayer = null;
let routeStopsLayer = null;
let trailLayer = null;
let playbackMarker = null;
let locationInterval = null;
let tickInterval = null;
let playbackTimer = null;
let streetLayer = null;
let satelliteLayer = null;

const isMapFullscreen = ref(false);
const isSatelliteView = ref(false);
const lastRefresh = ref(new Date());

const selectedDriverId = ref(null);
const currentZoomIndex = ref(0);
const zoomCycle = [11, 13, 15, 17, 13];
const failedAvatarIds = ref({});

const routeStops = ref([]);
const routeTrail = ref([]);
const isLoadingRouteContext = ref(false);
const isPlayingTrail = ref(false);
const playbackIndex = ref(0);

const selectedDriver = computed(() => {
    if (!selectedDriverId.value) return null;
    return driversList.value.find((d) => Number(d.id) === Number(selectedDriverId.value)) || null;
});

const currentPlaybackPoint = computed(() => {
    if (routeTrail.value.length === 0) return null;
    const idx = Math.min(playbackIndex.value, routeTrail.value.length - 1);
    return routeTrail.value[idx] || null;
});

const googleMapsRouteUrl = computed(() => {
    const validStops = routeStops.value.filter(
        (s) => typeof s.lat === 'number' && typeof s.lng === 'number'
    );
    if (validStops.length === 0) return null;

    const pendingStops = validStops.filter((s) => !s.completed);
    const targets = pendingStops.length > 0 ? pendingStops : validStops;

    const hasDriverPos =
        typeof selectedDriver.value?.last_lat === 'number' &&
        typeof selectedDriver.value?.last_lng === 'number';

    if (!hasDriverPos && targets.length === 1) {
        return `https://www.google.com/maps/search/?api=1&query=${targets[0].lat},${targets[0].lng}`;
    }

    const origin = hasDriverPos
        ? `${selectedDriver.value.last_lat},${selectedDriver.value.last_lng}`
        : `${targets[0].lat},${targets[0].lng}`;

    const routeTargets = hasDriverPos ? targets : targets.slice(1);
    if (routeTargets.length === 0) return null;

    const destinationStop = routeTargets[routeTargets.length - 1];
    const waypoints = routeTargets
        .slice(0, Math.max(0, routeTargets.length - 1))
        .slice(0, 9)
        .map((s) => `${s.lat},${s.lng}`);

    const params = new URLSearchParams({
        api: '1',
        origin,
        destination: `${destinationStop.lat},${destinationStop.lng}`,
        travelmode: 'driving',
    });
    if (waypoints.length > 0) {
        params.set('waypoints', waypoints.join('|'));
    }

    return `https://www.google.com/maps/dir/?${params.toString()}`;
});

const getGpsFreshness = (driver) => {
    if (!driver?.last_lat || !driver?.last_lng || !driver?.last_location_update) {
        return {
            state: 'offline',
            label: 'Offline',
            shortLabel: 'Offline',
            dotClass: 'bg-gray-300',
            textClass: 'text-gray-400',
            isIssue: true,
        };
    }

    const updatedMs = new Date(driver.last_location_update).getTime();
    if (Number.isNaN(updatedMs)) {
        return {
            state: 'offline',
            label: 'Offline',
            shortLabel: 'Offline',
            dotClass: 'bg-gray-300',
            textClass: 'text-gray-400',
            isIssue: true,
        };
    }

    const diffMins = Math.max(0, Math.floor((nowTick.value - updatedMs) / 60000));
    if (diffMins < 5) {
        return {
            state: 'fresh',
            label: diffMins === 0 ? 'Baru saja' : `${diffMins} mnt lalu`,
            shortLabel: diffMins === 0 ? 'Aktif' : `${diffMins}m`,
            dotClass: 'bg-emerald-500',
            textClass: 'text-emerald-700',
            isIssue: false,
        };
    }
    if (diffMins <= 30) {
        return {
            state: 'slow',
            label: `${diffMins} mnt lalu`,
            shortLabel: `${diffMins}m`,
            dotClass: 'bg-amber-500',
            textClass: 'text-amber-700',
            isIssue: false,
        };
    }

    const hours = Math.floor(diffMins / 60);
    const ageLabel = hours >= 1 ? `${hours}j ${diffMins % 60}m` : `${diffMins}m`;
    return {
        state: 'stale',
        label: `${ageLabel} · Terhenti`,
        shortLabel: `${ageLabel} · Diam`,
        dotClass: 'bg-rose-500',
        textClass: 'text-rose-700',
        isIssue: true,
    };
};

const issueDriversCount = computed(() => {
    return driversList.value.filter((d) => getGpsFreshness(d).isIssue).length;
});

const filteredDrivers = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();

    return driversList.value.filter((driver) => {
        if (activeFilter.value === 'PICKUP' && !(driver.task_types || []).includes('PICKUP')) {
            return false;
        }
        if (activeFilter.value === 'DELIVERY' && !(driver.task_types || []).includes('DELIVERY')) {
            return false;
        }
        if (activeFilter.value === 'ISSUE' && !getGpsFreshness(driver).isIssue) {
            return false;
        }
        if (q) {
            const haystack = [driver.name, driver.vehicle_name, driver.phone_number]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();
            if (!haystack.includes(q)) return false;
        }
        return true;
    });
});

const formatCompactRupiah = (amount) => {
    const num = Number(amount || 0);
    if (num >= 1000000) {
        const jt = (num / 1000000).toFixed(1).replace(/\.0$/, '').replace('.', ',');
        return `Rp ${jt}jt`;
    }
    if (num >= 1000) {
        return `Rp ${Math.round(num / 1000)}rb`;
    }
    return `Rp ${num}`;
};

const resolveDriverAvatarUrl = (driver) => {
    if (!driver) return null;
    if (failedAvatarIds.value[driver.id]) return null;

    const raw = driver.avatar_url || driver.avatar_path || driver.selfie_photo_path;
    if (!raw) return null;
    const clean = String(raw).trim();
    if (!clean) return null;
    if (clean.startsWith('http://') || clean.startsWith('https://') || clean.startsWith('/storage/')) {
        return clean;
    }
    return `/storage/${clean.replace(/^\/+/, '')}`;
};

const markAvatarFailed = (driverId) => {
    failedAvatarIds.value = { ...failedAvatarIds.value, [driverId]: true };
};

const escapeHtml = (value) => {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
};

const isManifestModalOpen = ref(false);
const manifestModalDriver = ref(null);
const manifestModalItems = ref([]);
const isLoadingManifestModal = ref(false);
const manifestModalError = ref('');

const openDriverManifestModal = async (driver) => {
    if (!driver?.id) return;
    manifestModalDriver.value = driver;
    manifestModalItems.value = [];
    manifestModalError.value = '';
    isManifestModalOpen.value = true;
    isLoadingManifestModal.value = true;

    try {
        const res = await axios.get(`/api/lokasi-supir/drivers/${driver.id}/manifests`);
        manifestModalItems.value = Array.isArray(res.data?.manifests) ? res.data.manifests : [];
    } catch (error) {
        manifestModalError.value = error?.response?.data?.message || 'Gagal memuat informasi muatan supir.';
    } finally {
        isLoadingManifestModal.value = false;
    }
};

const closeDriverManifestModal = () => {
    isManifestModalOpen.value = false;
};

const stopTrailPlayback = () => {
    isPlayingTrail.value = false;
    if (playbackTimer) {
        clearInterval(playbackTimer);
        playbackTimer = null;
    }
};

const clearSelectedRouteLayers = () => {
    stopTrailPlayback();
    routeStops.value = [];
    routeTrail.value = [];
    playbackIndex.value = 0;
    if (routeStopsLayer) routeStopsLayer.clearLayers();
    if (trailLayer) trailLayer.clearLayers();
    if (playbackMarker && mapInstance) {
        mapInstance.removeLayer(playbackMarker);
        playbackMarker = null;
    }
};

const updatePlaybackMarker = () => {
    if (!mapInstance) return;
    const pt = currentPlaybackPoint.value;
    if (!pt) {
        if (playbackMarker) {
            mapInstance.removeLayer(playbackMarker);
            playbackMarker = null;
        }
        return;
    }

    const icon = L.divIcon({
        html: `
            <div style="background:#1d4ed8;width:24px;height:24px;border-radius:50%;border:2px solid #fff;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 8px rgba(29,78,216,0.5);">
                <i class="ri-navigation-fill" style="color:#fff;font-size:12px;"></i>
            </div>
        `,
        className: '',
        iconSize: [24, 24],
        iconAnchor: [12, 12],
    });

    if (!playbackMarker) {
        playbackMarker = L.marker([pt.lat, pt.lng], { icon, zIndexOffset: 1500 }).addTo(mapInstance);
    } else {
        playbackMarker.setLatLng([pt.lat, pt.lng]);
    }
    playbackMarker.bindTooltip(pt.time_label || '', { direction: 'top', offset: [0, -12] });
};

const toggleTrailPlayback = () => {
    if (routeTrail.value.length < 2) return;
    if (isPlayingTrail.value) {
        stopTrailPlayback();
        return;
    }

    if (playbackIndex.value >= routeTrail.value.length - 1) {
        playbackIndex.value = 0;
    }
    isPlayingTrail.value = true;
    updatePlaybackMarker();

    playbackTimer = setInterval(() => {
        if (playbackIndex.value >= routeTrail.value.length - 1) {
            stopTrailPlayback();
            return;
        }
        playbackIndex.value++;
        updatePlaybackMarker();
        const pt = currentPlaybackPoint.value;
        if (pt && mapInstance) {
            mapInstance.panTo([pt.lat, pt.lng], { animate: true, duration: 0.4 });
        }
    }, 650);
};

const onPlaybackScrub = () => {
    stopTrailPlayback();
    updatePlaybackMarker();
    const pt = currentPlaybackPoint.value;
    if (pt && mapInstance) {
        mapInstance.panTo([pt.lat, pt.lng], { animate: true, duration: 0.3 });
    }
};

const renderRouteOverlays = (fitToContext = true) => {
    if (!mapInstance || !routeStopsLayer || !trailLayer) return;

    routeStopsLayer.clearLayers();
    trailLayer.clearLayers();

    const boundsPoints = [];
    if (selectedDriver.value?.last_lat && selectedDriver.value?.last_lng) {
        boundsPoints.push([selectedDriver.value.last_lat, selectedDriver.value.last_lng]);
    }

    if (routeTrail.value.length >= 2) {
        const latLngs = routeTrail.value.map((p) => [p.lat, p.lng]);
        L.polyline(latLngs, {
            color: '#2563eb',
            weight: 3.5,
            opacity: 0.85,
        }).addTo(trailLayer);

        // Start point marker
        const start = routeTrail.value[0];
        L.circleMarker([start.lat, start.lng], {
            radius: 5,
            color: '#1e40af',
            fillColor: '#93c5fd',
            fillOpacity: 1,
            weight: 2,
        })
            .bindTooltip(`Mulai · ${start.time_label || ''}`, { direction: 'top' })
            .addTo(trailLayer);

        latLngs.forEach((pt) => boundsPoints.push(pt));
    }

    // Garis lurus rute dari posisi supir ke titik tujuan (tidak mengikuti jalan)
    const validStops = routeStops.value.filter(
        (stop) => typeof stop.lat === 'number' && typeof stop.lng === 'number'
    );
    const pendingStops = validStops.filter((stop) => !stop.completed);
    const lineTargets = pendingStops.length > 0 ? pendingStops : validStops;

    const plannedLinePoints = [];
    if (
        typeof selectedDriver.value?.last_lat === 'number' &&
        typeof selectedDriver.value?.last_lng === 'number'
    ) {
        plannedLinePoints.push([selectedDriver.value.last_lat, selectedDriver.value.last_lng]);
    }
    lineTargets.forEach((stop) => {
        plannedLinePoints.push([stop.lat, stop.lng]);
    });

    if (plannedLinePoints.length >= 2) {
        L.polyline(plannedLinePoints, {
            color: '#ea580c',
            weight: 3,
            opacity: 0.9,
            dashArray: '7, 6',
        }).addTo(trailLayer);
    }

    routeStops.value.forEach((stop) => {
        if (typeof stop.lat !== 'number' || typeof stop.lng !== 'number') return;

        const isDone = Boolean(stop.completed);
        const color = isDone
            ? '#10b981'
            : stop.kind === 'warehouse_drop'
                ? '#d97706'
                : stop.kind === 'pickup'
                    ? '#ea580c'
                    : '#4f46e5';

        const iconClass = isDone
            ? 'ri-check-line'
            : stop.kind === 'warehouse_drop'
                ? 'ri-building-2-fill'
                : stop.kind === 'pickup'
                    ? 'ri-store-2-fill'
                    : 'ri-map-pin-user-fill';

        const stopIcon = L.divIcon({
            html: `
                <div style="background:${color};width:26px;height:26px;border-radius:50%;border:2px solid #fff;display:flex;align-items:center;justify-content:center;box-shadow:0 3px 8px rgba(0,0,0,0.28);">
                    <i class="${iconClass}" style="color:#fff;font-size:13px;"></i>
                </div>
            `,
            className: '',
            iconSize: [26, 26],
            iconAnchor: [13, 13],
            popupAnchor: [0, -14],
        });

        const statusBadge = isDone
            ? '<span style="color:#059669;font-weight:700;">Selesai</span>'
            : '<span style="color:#d97706;font-weight:700;">Menuju / Proses</span>';

        L.marker([stop.lat, stop.lng], { icon: stopIcon, zIndexOffset: 500 })
            .bindPopup(`
                <div style="min-width:155px;">
                    <b style="font-size:12px;color:#111827;">${escapeHtml(stop.title)}</b><br>
                    <span style="font-size:11px;color:#4b5563;">${escapeHtml(stop.subtitle || '')}</span><br>
                    <span style="font-size:10px;color:#6b7280;">${Number(stop.koli_count || 0)} Koli · ${statusBadge}</span>
                </div>
            `)
            .addTo(routeStopsLayer);

        boundsPoints.push([stop.lat, stop.lng]);
    });

    if (fitToContext && boundsPoints.length >= 2) {
        mapInstance.fitBounds(L.latLngBounds(boundsPoints), { padding: [55, 55], maxZoom: 14 });
    }
};

const fetchDriverRouteContext = async (driverId, fitToContext = true) => {
    isLoadingRouteContext.value = true;
    try {
        const res = await axios.get(`/api/lokasi-supir/drivers/${driverId}/route-context`);
        if (Number(selectedDriverId.value) !== Number(driverId)) return;
        routeStops.value = Array.isArray(res.data?.stops) ? res.data.stops : [];
        routeTrail.value = Array.isArray(res.data?.trail) ? res.data.trail : [];
        playbackIndex.value = Math.max(0, routeTrail.value.length - 1);
        renderRouteOverlays(fitToContext);
    } catch (error) {
        console.error('Gagal memuat rute & jejak supir', error);
    } finally {
        isLoadingRouteContext.value = false;
    }
};

const clearDriverSelection = () => {
    selectedDriverId.value = null;
    clearSelectedRouteLayers();
    renderMarkers(false);
    if (mapInstance) {
        mapInstance.flyTo([-2.5489, 118.0149], 5, { animate: true, duration: 1.0 });
    }
};

const handleDriverClick = (driverId, lat, lng, options = {}) => {
    if (!mapInstance) return;
    const { closeSheet = true } = options;
    if (closeSheet) {
        isMobileSheetOpen.value = false;
    }

    if (Number(selectedDriverId.value) === Number(driverId)) {
        if (lat && lng) {
            currentZoomIndex.value = (currentZoomIndex.value + 1) % zoomCycle.length;
            mapInstance.flyTo([lat, lng], zoomCycle[currentZoomIndex.value], { animate: true, duration: 1.0 });
        }
        return;
    }

    selectedDriverId.value = driverId;
    currentZoomIndex.value = 0;
    clearSelectedRouteLayers();
    renderMarkers(false);

    if (lat && lng) {
        mapInstance.flyTo([lat, lng], 12, { animate: true, duration: 1.0 });
    }
    fetchDriverRouteContext(driverId, true);
};

const handleMapContainerClick = (event) => {
    const manifestBtn = event.target?.closest?.('[data-manifest-driver-id]');
    if (manifestBtn) {
        const driverId = Number(manifestBtn.getAttribute('data-manifest-driver-id'));
        const driver = driversList.value.find((item) => Number(item.id) === driverId);
        if (driver) openDriverManifestModal(driver);
        return;
    }

    const trailBtn = event.target?.closest?.('[data-route-driver-id]');
    if (trailBtn) {
        const driverId = Number(trailBtn.getAttribute('data-route-driver-id'));
        const driver = driversList.value.find((item) => Number(item.id) === driverId);
        if (driver) {
            selectedDriverId.value = driver.id;
            fetchDriverRouteContext(driver.id, true);
        }
    }
};

const trackingDistance = ref(10);
const isLoadingDistance = ref(true);

const fetchTrackingDistance = async () => {
    try {
        const res = await axios.get('/api/settings/tracking-distance');
        if (res.data && res.data.distance) {
            trackingDistance.value = parseInt(res.data.distance, 10);
        }
    } catch (error) {
        console.error('Gagal mengambil pengaturan jarak GPS', error);
    } finally {
        isLoadingDistance.value = false;
    }
};

const saveTrackingDistance = async () => {
    try {
        await axios.post('/api/settings/tracking-distance', { distance: trackingDistance.value });
    } catch (error) {
        console.error('Gagal menyimpan pengaturan jarak GPS', error);
        alert('Gagal menyimpan pengaturan GPS');
    }
};

const activeDrivers = () => driversList.value.filter((d) => d.last_lat && d.last_lng);

const toggleSatellite = () => {
    if (!mapInstance) return;
    isSatelliteView.value = !isSatelliteView.value;
    if (isSatelliteView.value) {
        streetLayer.remove();
        satelliteLayer.addTo(mapInstance);
    } else {
        satelliteLayer.remove();
        streetLayer.addTo(mapInstance);
    }
};

const toggleMapFullscreen = async () => {
    isMapFullscreen.value = !isMapFullscreen.value;
    await nextTick();
    if (mapInstance) mapInstance.invalidateSize();
};

const zoomInMap = () => {
    if (mapInstance) mapInstance.zoomIn();
};

const zoomOutMap = () => {
    if (mapInstance) mapInstance.zoomOut();
};

const refreshLocation = () => {
    router.reload({ only: ['drivers_location'], preserveScroll: true, preserveState: true });
    lastRefresh.value = new Date();
    if (selectedDriverId.value) {
        fetchDriverRouteContext(selectedDriverId.value, false);
    }
};

const renderMarkers = (forceFitBounds = false) => {
    if (!mapInstance || !driverMarkersLayer) return;
    driverMarkersLayer.clearLayers();

    const active = activeDrivers();
    active.forEach((driver) => {
        const isSelected = Number(selectedDriverId.value) === Number(driver.id);
        const freshness = getGpsFreshness(driver);
        const bgColor = isSelected
            ? '#2563eb'
            : freshness.state === 'stale'
                ? '#e11d48'
                : freshness.state === 'slow'
                    ? '#d97706'
                    : '#10b981';
        const zIndex = isSelected ? 1000 : 100;

        const customIcon = L.divIcon({
            html: `
                <div style="background-color:${bgColor};width:36px;height:36px;border-radius:50%;border:2.5px solid white;display:flex;align-items:center;justify-content:center;box-shadow:${isSelected ? '0 0 0 4px rgba(37,99,235,0.28),' : ''}0 6px 12px rgba(0,0,0,0.28);transform:scale(${isSelected ? 1.12 : 1});transition:all 0.25s ease;">
                    <i class="ri-truck-fill" style="color:white;font-size:17px;"></i>
                </div>
                <div style="background:${isSelected ? '#1e40af' : 'white'};color:${isSelected ? 'white' : '#1f2937'};padding:1px 6px;border-radius:4px;font-size:10px;font-weight:800;margin-top:3px;text-align:center;white-space:nowrap;box-shadow:0 2px 5px rgba(0,0,0,0.14);position:absolute;left:50%;transform:translateX(-50%);">
                    ${escapeHtml(driver.name)}
                </div>
            `,
            className: '',
            iconSize: [36, 36],
            iconAnchor: [18, 18],
            popupAnchor: [0, -20],
        });

        const marker = L.marker([driver.last_lat, driver.last_lng], { icon: customIcon, zIndexOffset: zIndex }).addTo(driverMarkersLayer);
        const time = driver.last_location_update
            ? new Date(driver.last_location_update).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
            : '-';
        const manifestCount = Number(driver.active_manifests_count || 0);
        const manifestBtnLabel = manifestCount > 1 ? `Muatan (${manifestCount})` : 'Muatan';
        const progressHtml = Number(driver.progress_total || 0) > 0
            ? `<span style="font-size:10px;color:#374151;font-weight:700;">${Number(driver.progress_completed || 0)}/${Number(driver.progress_total || 0)} resi</span>`
            : '';
        const codHtml = Number(driver.total_cod_active || 0) > 0
            ? `<span style="font-size:10px;color:#be123c;font-weight:700;"> · COD ${escapeHtml(formatCompactRupiah(driver.total_cod_active))}</span>`
            : '';

        const waBtn = driver.wa_url
            ? `<a href="${escapeHtml(driver.wa_url)}" target="_blank" rel="noopener noreferrer" style="padding:4px 7px;border-radius:6px;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;font-size:11px;font-weight:700;text-decoration:none;">WA</a>`
            : '';
        const telBtn = driver.tel_url
            ? `<a href="${escapeHtml(driver.tel_url)}" style="padding:4px 7px;border-radius:6px;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;font-size:11px;font-weight:700;text-decoration:none;">Telp</a>`
            : '';

        marker.bindPopup(`
            <div style="min-width:180px;line-height:1.35;">
                <b style="font-size:12px;color:#111827;">${escapeHtml(driver.name)}</b><br>
                <span style="font-size:11px;color:#4b5563;">${escapeHtml(driver.vehicle_name || '-')}</span><br>
                <span style="font-size:10px;color:#6b7280;">${escapeHtml(freshness.label)} (${escapeHtml(time)})</span>
                ${(progressHtml || codHtml) ? `<div style="margin-top:3px;">${progressHtml}${codHtml}</div>` : ''}
                <div style="margin-top:7px;display:flex;align-items:center;gap:4px;">
                    <button type="button" data-manifest-driver-id="${Number(driver.id)}" style="flex:1;padding:4px 8px;border-radius:6px;border:none;background:#111827;color:#fff;font-size:10px;font-weight:700;cursor:pointer;">
                        ${escapeHtml(manifestBtnLabel)}
                    </button>
                    <button type="button" data-route-driver-id="${Number(driver.id)}" style="padding:4px 7px;border-radius:6px;border:1px solid #d1d5db;background:#fff;color:#111827;font-size:10px;font-weight:700;cursor:pointer;">
                        Rute
                    </button>
                    ${waBtn}${telBtn}
                </div>
            </div>
        `);

        if (isSelected) {
            setTimeout(() => marker.openPopup(), 350);
        }
    });

    if (forceFitBounds && active.length > 0) {
        const bounds = L.latLngBounds(active.map((d) => [d.last_lat, d.last_lng]));
        mapInstance.fitBounds(bounds, { padding: [45, 45], maxZoom: 13 });
    }
};

onMounted(async () => {
    await fetchTrackingDistance();
    await nextTick();

    if (document.getElementById('driverMap')) {
        mapInstance = L.map('driverMap', { preferCanvas: true, zoomControl: false }).setView([-2.5489, 118.0149], 5);

        streetLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; OpenStreetMap contributors',
            maxZoom: 19,
            keepBuffer: 8,
            updateWhenZooming: false,
            updateWhenIdle: true,
        });

        satelliteLayer = L.tileLayer(
            'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            {
                attribution: 'Tiles &copy; Esri',
                maxZoom: 19,
            }
        );

        streetLayer.addTo(mapInstance);
        trailLayer = L.layerGroup().addTo(mapInstance);
        routeStopsLayer = L.layerGroup().addTo(mapInstance);
        driverMarkersLayer = L.layerGroup().addTo(mapInstance);
        renderMarkers(activeDrivers().length > 0);

        const mapEl = document.getElementById('driverMap');
        if (mapEl) {
            mapEl.addEventListener('click', handleMapContainerClick);
        }
    }

    const echo = getEcho();
    if (echo) {
        driverLocationsChannel = echo.channel(driverLocationsChannelName);
        driverLocationsChannel.listen('.driver.location.updated', (event) => {
            const found = driversList.value.find((d) => Number(d.id) === Number(event.driverId));
            if (found) {
                found.last_lat = event.lat;
                found.last_lng = event.lng;
                found.last_location_update = event.timestamp;
                if (event.avatarUrl) {
                    found.avatar_url = event.avatarUrl;
                }
            } else {
                driversList.value.push({
                    id: event.driverId,
                    name: event.driverName,
                    vehicle_name: event.vehicleName,
                    avatar_url: event.avatarUrl || null,
                    last_lat: event.lat,
                    last_lng: event.lng,
                    last_location_update: event.timestamp,
                });
            }

            if (Number(selectedDriverId.value) === Number(event.driverId)) {
                routeTrail.value.push({
                    lat: event.lat,
                    lng: event.lng,
                    recorded_at: event.timestamp,
                    time_label: new Date(event.timestamp).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }),
                });
                if (!isPlayingTrail.value) {
                    playbackIndex.value = Math.max(0, routeTrail.value.length - 1);
                }
                renderRouteOverlays(false);
                if (mapInstance) {
                    mapInstance.panTo([event.lat, event.lng], { animate: true, duration: 0.8 });
                }
            }

            lastRefresh.value = new Date();
            renderMarkers(false);
        });
    }

    locationInterval = setInterval(refreshLocation, 30000);
    tickInterval = setInterval(() => {
        nowTick.value = Date.now();
    }, 30000);
});

onUnmounted(() => {
    stopTrailPlayback();
    if (locationInterval) clearInterval(locationInterval);
    if (tickInterval) clearInterval(tickInterval);
    const mapEl = document.getElementById('driverMap');
    if (mapEl) {
        mapEl.removeEventListener('click', handleMapContainerClick);
    }
    if (driverLocationsChannel) {
        try {
            getEcho()?.leave(driverLocationsChannelName);
        } catch (e) {}
    }
    if (mapInstance) {
        mapInstance.remove();
        mapInstance = null;
    }
});
</script>

<template>
    <AdminLayout :title="pageTitle" :noPaddingTop="true">
        <template #header_tabs>
            <ArmadaHeaderTabs />
        </template>
        <template #header_actions>
            <div class="flex items-center gap-1.5">
                <div v-if="!isLoadingDistance" class="hidden md:flex items-center gap-1 px-2 py-1 rounded-lg border border-emerald-200 bg-emerald-50/80" title="Jarak lapor GPS supir">
                    <i class="ri-radar-line text-emerald-600 text-xs"></i>
                    <select v-model="trackingDistance" @change="saveTrackingDistance" class="text-[11px] font-bold text-emerald-800 bg-transparent border-none focus:ring-0 py-0 pl-0 pr-4 cursor-pointer">
                        <option :value="10">10m</option>
                        <option :value="50">50m</option>
                        <option :value="100">100m</option>
                        <option :value="500">500m</option>
                    </select>
                </div>

                <div v-if="connectionState === 'connected'" class="hidden sm:inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10px] font-bold" title="Pembaruan lokasi otomatis aktif">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-ping"></span>
                    <span>Live</span>
                </div>

                <span class="hidden xl:inline-block text-[11px] text-gray-500 font-medium px-1.5">
                    <b class="text-gray-800">{{ activeDrivers().length }}</b>/{{ driversList.length }} aktif · {{ lastRefresh.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) }}
                </span>
            </div>
        </template>

        <div
            class="absolute inset-x-0 bottom-0 top-[44px] md:top-[48px] xl:top-[56px] flex pb-16 lg:pb-0 z-10"
            :style="pageSwipeStyle"
            @touchstart="onArmadaTouchStart"
            @touchmove="onArmadaTouchMove"
            @touchend="onArmadaTouchEnd"
        >
            <div class="flex flex-1 overflow-hidden relative border-t border-gray-200">
                <!-- Area Peta (data-no-swipe & data-no-ptr agar geser peta tetap responsif) -->
                <div :class="isMapFullscreen ? 'fixed inset-0 z-[9999]' : 'flex-1 relative z-0'" data-no-swipe data-no-ptr>
                    <div id="driverMap" class="w-full h-full"></div>

                    <!-- Kontrol Peta: Zoom (+ / -), Layar Penuh & Satelit -->
                    <div class="absolute top-2.5 left-2.5 z-[500] flex flex-col gap-1.5">
                        <div class="flex flex-col bg-white/95 backdrop-blur-md rounded-xl border border-gray-200 shadow-md overflow-hidden">
                            <button
                                type="button"
                                @click="zoomInMap"
                                class="w-7 h-7 flex items-center justify-center text-gray-700 hover:bg-gray-100 active:bg-gray-200 transition border-b border-gray-200"
                                title="Perbesar peta (+)"
                                aria-label="Perbesar peta"
                            >
                                <i class="ri-add-line text-sm font-bold"></i>
                            </button>
                            <button
                                type="button"
                                @click="zoomOutMap"
                                class="w-7 h-7 flex items-center justify-center text-gray-700 hover:bg-gray-100 active:bg-gray-200 transition"
                                title="Perkecil peta (-)"
                                aria-label="Perkecil peta"
                            >
                                <i class="ri-subtract-line text-sm font-bold"></i>
                            </button>
                        </div>

                        <button
                            type="button"
                            @click="toggleMapFullscreen"
                            class="w-7 h-7 flex items-center justify-center bg-white/95 backdrop-blur-md rounded-xl border border-gray-200 shadow-md text-gray-700 hover:bg-gray-100 active:scale-95 transition"
                            :title="isMapFullscreen ? 'Keluar Layar Penuh Peta' : 'Layar Penuh Peta'"
                            :aria-label="isMapFullscreen ? 'Keluar Layar Penuh Peta' : 'Layar Penuh Peta'"
                        >
                            <i :class="isMapFullscreen ? 'ri-fullscreen-exit-line' : 'ri-fullscreen-line'" class="text-sm"></i>
                        </button>

                        <button
                            type="button"
                            @click="toggleSatellite"
                            class="w-7 h-7 flex items-center justify-center backdrop-blur-md rounded-xl border shadow-md active:scale-95 transition focus:outline-none"
                            :class="isSatelliteView ? 'bg-blue-50/95 text-blue-600 border-blue-200' : 'bg-white/95 text-gray-700 border-gray-200 hover:bg-gray-100'"
                            :title="isSatelliteView ? 'Tampilan Peta' : 'Tampilan Satelit'"
                            :aria-label="isSatelliteView ? 'Tampilan Peta' : 'Tampilan Satelit'"
                        >
                            <i :class="isSatelliteView ? 'ri-map-2-line' : 'ri-earth-line'" class="text-sm leading-none"></i>
                        </button>
                    </div>

                    <!-- Tombol Ringkas Daftar Armada (Khusus HP & Tablet Portrait) -->
                    <button
                        v-if="!isMapFullscreen && !isMobileSheetOpen"
                        type="button"
                        @click="isMobileSheetOpen = true"
                        class="lg:hidden absolute top-2.5 right-2.5 z-[500] h-8 px-2.5 rounded-xl bg-white/95 backdrop-blur-md border border-gray-200 shadow-md text-xs font-bold text-gray-800 flex items-center gap-1.5 active:scale-95 transition"
                    >
                        <i class="ri-steering-2-fill text-primary text-sm"></i>
                        <span>Armada ({{ driversList.length }})</span>
                        <span v-if="issueDriversCount > 0" class="px-1.5 py-0.2 rounded-full bg-rose-500 text-white text-[10px] font-black">{{ issueDriversCount }}</span>
                    </button>

                    <!-- Bar Ringkas Supir Terpilih & Putar Ulang Rute -->
                    <div
                        v-if="selectedDriver"
                        class="absolute left-2.5 right-2.5 sm:right-auto sm:max-w-md z-[600] pointer-events-none"
                        :class="isMapFullscreen ? 'bottom-16' : 'bottom-2.5'"
                    >
                        <div class="bg-white/95 backdrop-blur-md rounded-xl border border-gray-200 shadow-lg px-2.5 py-2 pointer-events-auto space-y-1.5">
                            <div class="flex items-center justify-between gap-2">
                                <div class="min-w-0 flex items-center gap-1.5">
                                    <span class="w-2 h-2 rounded-full shrink-0" :class="getGpsFreshness(selectedDriver).dotClass"></span>
                                    <span class="text-xs font-extrabold text-gray-900 truncate">{{ selectedDriver.name }}</span>
                                    <span class="text-[10px] font-semibold text-gray-500 shrink-0">
                                        · {{ isLoadingRouteContext ? 'Memuat rute...' : `${routeStops.length} tujuan` }}
                                    </span>
                                </div>
                                <div class="flex items-center gap-1 shrink-0">
                                    <a
                                        v-if="googleMapsRouteUrl"
                                        :href="googleMapsRouteUrl"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="h-6 px-2 rounded-md bg-emerald-600 text-white text-[10px] font-bold hover:bg-emerald-700 transition inline-flex items-center gap-1"
                                        title="Buka rute tujuan di Google Maps"
                                    >
                                        <i class="ri-map-2-line text-[11px]"></i>
                                        <span>Maps</span>
                                    </a>
                                    <button
                                        type="button"
                                        @click="openDriverManifestModal(selectedDriver)"
                                        class="h-6 px-2 rounded-md bg-gray-900 text-white text-[10px] font-bold hover:bg-gray-800 transition"
                                    >
                                        Muatan
                                    </button>
                                    <button
                                        type="button"
                                        @click="clearDriverSelection"
                                        class="w-6 h-6 rounded-md bg-gray-100 hover:bg-gray-200 text-gray-600 flex items-center justify-center transition"
                                        title="Tampilkan semua supir"
                                    >
                                        <i class="ri-close-line text-sm"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Kontrol Putar Ulang Jejak Rute (jika titik trail >= 2) -->
                            <div v-if="routeTrail.length >= 2" class="flex items-center gap-2 pt-1 border-t border-gray-100">
                                <button
                                    type="button"
                                    @click="toggleTrailPlayback"
                                    class="w-6 h-6 rounded-md bg-primary text-white flex items-center justify-center shrink-0 hover:bg-primary/90 transition"
                                    :title="isPlayingTrail ? 'Jeda putar ulang' : 'Putar ulang rute'"
                                >
                                    <i :class="isPlayingTrail ? 'ri-pause-fill' : 'ri-play-fill'" class="text-xs"></i>
                                </button>
                                <input
                                    v-model.number="playbackIndex"
                                    @input="onPlaybackScrub"
                                    type="range"
                                    :min="0"
                                    :max="routeTrail.length - 1"
                                    class="flex-1 h-1.5 accent-primary cursor-pointer"
                                />
                                <span class="text-[10px] font-mono font-bold text-gray-600 shrink-0">
                                    {{ currentPlaybackPoint?.time_label || '-' }} ({{ playbackIndex + 1 }}/{{ routeTrail.length }})
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Overlay Fullscreen: Bar Supir Horizontal Ringkas -->
                    <div v-if="isMapFullscreen" class="absolute bottom-2.5 left-2.5 right-2.5 z-[10000] pointer-events-none">
                        <div class="bg-white/95 backdrop-blur-md rounded-xl p-1.5 shadow-xl border border-gray-200 pointer-events-auto flex items-center gap-2">
                            <span class="text-[10px] font-extrabold text-gray-500 px-2 border-r border-gray-200 shrink-0">
                                {{ activeDrivers().length }} Aktif
                            </span>

                            <div class="flex items-center gap-1.5 overflow-x-auto flex-1 py-0.5">
                                <button
                                    v-for="d in activeDrivers()"
                                    :key="d.id"
                                    type="button"
                                    @click="handleDriverClick(d.id, d.last_lat, d.last_lng)"
                                    class="flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-bold border shrink-0 transition active:scale-95"
                                    :class="Number(selectedDriverId) === Number(d.id) ? 'bg-blue-50 border-blue-300 text-blue-800' : 'bg-gray-50 border-gray-200 text-gray-700 hover:bg-gray-100'"
                                >
                                    <span class="w-1.5 h-1.5 rounded-full" :class="getGpsFreshness(d).dotClass"></span>
                                    <span>{{ d.name }}</span>
                                </button>
                                <span v-if="activeDrivers().length === 0" class="text-[11px] text-gray-400 px-1">
                                    Belum ada supir aktif
                                </span>
                            </div>

                            <button
                                type="button"
                                @click="toggleMapFullscreen"
                                class="h-7 px-2.5 rounded-lg bg-gray-900 text-white text-[11px] font-bold shrink-0 hover:bg-gray-800 transition flex items-center gap-1"
                            >
                                <i class="ri-fullscreen-exit-line text-xs"></i>
                                <span class="hidden sm:inline">Keluar</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Backdrop Sheet Mobile/Tablet -->
                <div
                    v-if="isMobileSheetOpen"
                    @click="isMobileSheetOpen = false"
                    class="lg:hidden fixed inset-0 bg-gray-900/40 z-[650]"
                ></div>

                <!-- Panel Daftar Supir (Sidebar di Desktop/Tablet Landscape, Bottom Sheet di HP/Tablet Portrait) -->
                <aside
                    class="bg-white border-gray-200 flex flex-col overflow-hidden transition-transform duration-200"
                    :class="[
                        'lg:static lg:w-72 xl:w-80 lg:border-l lg:translate-y-0 lg:z-auto lg:max-h-none lg:rounded-none lg:shadow-none',
                        isMobileSheetOpen
                            ? 'fixed inset-x-0 bottom-16 z-[700] max-h-[70vh] rounded-t-2xl border-t shadow-2xl translate-y-0'
                            : 'hidden lg:flex'
                    ]"
                >
                    <!-- Header Panel + Pencarian + Filter -->
                    <div class="p-2.5 border-b border-gray-100 space-y-2 shrink-0 bg-white">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5">
                                <h3 class="text-[11px] font-black text-gray-600 uppercase tracking-wider">
                                    Daftar Supir ({{ filteredDrivers.length }})
                                </h3>
                                <span v-if="issueDriversCount > 0" class="px-1.5 py-0.2 rounded-full bg-rose-100 text-rose-700 text-[10px] font-bold">
                                    {{ issueDriversCount }} kendala
                                </span>
                            </div>
                            <button
                                type="button"
                                @click="isMobileSheetOpen = false"
                                class="lg:hidden w-6 h-6 rounded-md bg-gray-100 text-gray-500 flex items-center justify-center"
                                aria-label="Tutup daftar supir"
                            >
                                <i class="ri-close-line text-sm"></i>
                            </button>
                        </div>

                        <!-- Cari cepat -->
                        <div class="relative">
                            <i class="ri-search-line absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                            <input
                                v-model="searchQuery"
                                type="text"
                                placeholder="Cari nama / plat..."
                                class="w-full h-7 pl-7 pr-6 rounded-lg border border-gray-200 bg-gray-50 text-xs focus:bg-white focus:ring-1 focus:ring-primary focus:border-primary"
                            />
                            <button
                                v-if="searchQuery"
                                type="button"
                                @click="searchQuery = ''"
                                class="absolute right-1.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
                            >
                                <i class="ri-close-circle-fill text-xs"></i>
                            </button>
                        </div>

                        <!-- Filter Tab Ringkas -->
                        <div class="flex items-center gap-1 overflow-x-auto pb-0.5">
                            <button
                                v-for="tab in [
                                    { id: 'ALL', label: 'Semua' },
                                    { id: 'PICKUP', label: 'Jemput' },
                                    { id: 'DELIVERY', label: 'Antar' },
                                    { id: 'ISSUE', label: issueDriversCount > 0 ? `Kendala (${issueDriversCount})` : 'Kendala' },
                                ]"
                                :key="tab.id"
                                type="button"
                                @click="activeFilter = tab.id"
                                class="px-2 py-0.5 rounded-md text-[10px] font-bold whitespace-nowrap transition border"
                                :class="activeFilter === tab.id
                                    ? 'bg-gray-900 text-white border-gray-900'
                                    : 'bg-gray-50 text-gray-600 border-gray-200 hover:bg-gray-100'"
                            >
                                {{ tab.label }}
                            </button>
                        </div>
                    </div>

                    <!-- List Supir Ringkas -->
                    <div class="p-2 space-y-1.5 overflow-y-auto flex-1">
                        <div
                            v-for="driver in filteredDrivers"
                            :key="driver.id"
                            @click="handleDriverClick(driver.id, driver.last_lat, driver.last_lng)"
                            class="p-2.5 rounded-xl border transition cursor-pointer"
                            :class="[
                                Number(selectedDriverId) === Number(driver.id)
                                    ? 'bg-blue-50/90 border-blue-400 ring-1 ring-blue-200'
                                    : getGpsFreshness(driver).state === 'stale'
                                        ? 'bg-rose-50/50 border-rose-200/80 hover:bg-rose-50'
                                        : driver.last_lat
                                            ? 'bg-white border-gray-200/80 hover:border-gray-300'
                                            : 'bg-gray-50/70 border-gray-100 opacity-75'
                            ]"
                        >
                            <div class="flex items-start gap-2.5">
                                <!-- Foto Profil / Fallback Icon -->
                                <img
                                    v-if="resolveDriverAvatarUrl(driver)"
                                    :src="resolveDriverAvatarUrl(driver)"
                                    :alt="driver.name"
                                    @error="markAvatarFailed(driver.id)"
                                    class="w-9 h-9 rounded-full object-cover shrink-0 border bg-gray-100"
                                    :class="Number(selectedDriverId) === Number(driver.id) ? 'border-blue-500 ring-2 ring-blue-100' : 'border-gray-200'"
                                />
                                <div
                                    v-else
                                    class="w-9 h-9 rounded-full flex items-center justify-center shrink-0 text-base"
                                    :class="Number(selectedDriverId) === Number(driver.id) ? 'bg-blue-600 text-white' : 'bg-primary/10 text-primary'"
                                >
                                    <i class="ri-steering-2-fill"></i>
                                </div>

                                <!-- Info Inti Ringkas -->
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center justify-between gap-1.5">
                                        <p class="font-bold text-gray-900 text-xs truncate">{{ driver.name }}</p>
                                        <span class="inline-flex items-center gap-1 text-[10px] font-bold shrink-0" :class="getGpsFreshness(driver).textClass">
                                            <span class="w-1.5 h-1.5 rounded-full" :class="getGpsFreshness(driver).dotClass"></span>
                                            <span>{{ getGpsFreshness(driver).shortLabel }}</span>
                                        </span>
                                    </div>

                                    <p class="text-[11px] text-gray-500 truncate">{{ driver.vehicle_name || '-' }}</p>

                                    <!-- Progres Tugas & COD Ringkas -->
                                    <div class="flex flex-wrap items-center gap-1 mt-1">
                                        <span
                                            v-if="(driver.task_types || []).includes('PICKUP')"
                                            class="px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 text-[9px] font-extrabold"
                                        >
                                            Jemput
                                        </span>
                                        <span
                                            v-if="(driver.task_types || []).includes('DELIVERY')"
                                            class="px-1.5 py-0.2 rounded bg-sky-100 text-sky-800 text-[9px] font-extrabold"
                                        >
                                            Antar
                                        </span>
                                        <span v-if="Number(driver.progress_total || 0) > 0" class="px-1.5 py-0.2 rounded bg-gray-100 text-gray-700 text-[9px] font-bold">
                                            {{ driver.progress_completed || 0 }}/{{ driver.progress_total }} resi
                                        </span>
                                        <span v-if="Number(driver.total_cod_active || 0) > 0" class="px-1.5 py-0.2 rounded bg-rose-50 text-rose-700 border border-rose-200/70 text-[9px] font-bold">
                                            COD {{ formatCompactRupiah(driver.total_cod_active) }}
                                        </span>
                                    </div>

                                    <!-- Bar Aksi Ringkas -->
                                    <div class="flex items-center gap-1 mt-1.5">
                                        <button
                                            type="button"
                                            @click.stop="openDriverManifestModal(driver)"
                                            class="h-6 px-2 rounded-md bg-white hover:bg-gray-900 text-gray-700 hover:text-white border border-gray-200 hover:border-gray-900 text-[10px] font-bold inline-flex items-center gap-1 transition"
                                        >
                                            <i class="ri-file-list-3-line text-[11px]"></i>
                                            <span>{{ Number(driver.active_manifests_count || 0) > 1 ? `Muatan (${driver.active_manifests_count})` : 'Muatan' }}</span>
                                        </button>

                                        <button
                                            type="button"
                                            @click.stop="handleDriverClick(driver.id, driver.last_lat, driver.last_lng)"
                                            class="h-6 px-2 rounded-md bg-white hover:bg-blue-600 text-gray-700 hover:text-white border border-gray-200 hover:border-blue-600 text-[10px] font-bold inline-flex items-center gap-1 transition"
                                            title="Lihat rute & jejak perjalanan"
                                        >
                                            <i class="ri-route-line text-[11px]"></i>
                                            <span>Rute</span>
                                        </button>

                                        <a
                                            v-if="driver.wa_url"
                                            :href="driver.wa_url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            @click.stop
                                            class="ml-auto w-6 h-6 rounded-md bg-emerald-50 hover:bg-emerald-600 text-emerald-700 hover:text-white border border-emerald-200 flex items-center justify-center transition"
                                            title="Chat WhatsApp Supir"
                                        >
                                            <i class="ri-whatsapp-line text-xs"></i>
                                        </a>
                                        <a
                                            v-if="driver.tel_url"
                                            :href="driver.tel_url"
                                            @click.stop
                                            class="w-6 h-6 rounded-md bg-blue-50 hover:bg-blue-600 text-blue-700 hover:text-white border border-blue-200 flex items-center justify-center transition"
                                            title="Telepon Supir"
                                        >
                                            <i class="ri-phone-line text-xs"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="filteredDrivers.length === 0" class="text-center py-8">
                            <i class="ri-map-pin-user-line text-2xl text-gray-300"></i>
                            <p class="text-xs text-gray-400 mt-1.5 font-medium">
                                {{ driversList.length === 0 ? 'Belum ada supir yang sedang jalan' : 'Tidak ada supir sesuai filter' }}
                            </p>
                        </div>
                    </div>
                </aside>
            </div>
        </div>

        <DriverActiveManifestModal
            :show="isManifestModalOpen"
            :driver="manifestModalDriver"
            :avatar-url="resolveDriverAvatarUrl(manifestModalDriver)"
            :manifests="manifestModalItems"
            :loading="isLoadingManifestModal"
            :error="manifestModalError"
            @close="closeDriverManifestModal"
            @retry="openDriverManifestModal(manifestModalDriver)"
        />
    </AdminLayout>
</template>
