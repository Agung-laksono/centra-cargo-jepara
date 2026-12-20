import { ref, watch } from 'vue';
import axios from 'axios';
import { router, usePage } from '@inertiajs/vue3';
import { App as CapacitorApp } from '@capacitor/app';
import { useEcho } from '@/Composables/useEcho';

const partnerships = ref([]);
const vehicles = ref([]);
const driverProfile = ref(null);
const isLoadingPartnerships = ref(false);
const latestStatusEvent = ref(null);

let snapshotInitialized = false;
let statusSnapshot = new Map();
let kycSnapshot = null;
let blockSnapshot = null;
let lastNotifiedKey = '';
let lastNotifiedAt = 0;

// Singleton coordinator state so modals & main page share one timer and one Echo subscription set
let activeEchoChannels = [];
let sharedPollTimer = null;
let sharedVisibilityHandler = null;
let sharedAppStateHandle = null;
let sharedConnectionStopWatch = null;
let openModalsCount = 0;
let activeSyncCount = 0;
let sharedPageStatusCallback = null;

const STATUS_META = {
    ACTIVE: {
        title: 'Kemitraan Disetujui! 🎉',
        buildMessage: (name) => `Selamat! Armada Anda aktif bermitra dengan ${name}.`,
    },
    INACTIVE: {
        title: 'Kemitraan Dinonaktifkan',
        buildMessage: (name) => `Status kemitraan Anda di ${name} sementara dinonaktifkan oleh admin gudang.`,
    },
    REJECTED: {
        title: 'Permohonan Kemitraan Ditolak',
        buildMessage: (name) => `Permohonan kemitraan Anda di ${name} ditolak.`,
    },
    PENDING: {
        title: 'Status Kemitraan Diperbarui',
        buildMessage: (name) => `Kemitraan Anda di ${name} sedang menunggu verifikasi gudang.`,
    },
};

export function getPartnershipStatusMeta(status) {
    return STATUS_META[status] || STATUS_META.PENDING;
}

export function getDriverOnboardingState({ driverProfile, partnerships, user }) {
    const list = Array.isArray(partnerships) ? partnerships : [];
    const activePartnerships = list.filter((p) => p.status === 'ACTIVE');
    const pendingPartnerships = list.filter((p) => p.status === 'PENDING');
    const inactivePartnerships = list.filter((p) => p.status === 'INACTIVE');
    const rejectedPartnerships = list.filter((p) => p.status === 'REJECTED');
    const kycStatus = driverProfile?.kyc_status || null;
    const effectiveExpeditionId = driverProfile
        ? (driverProfile.expedition_id ?? null)
        : (user?.expedition_id ?? null);

    const requiresKyc = Boolean(
        driverProfile && (driverProfile.nik || driverProfile.ktp_photo_url || (!effectiveExpeditionId && activePartnerships.length === 0))
    );

    if (kycStatus === 'REJECTED' && activePartnerships.length === 0) {
        return {
            canScanManifest: false,
            tone: 'rejected',
            badgeText: 'Verifikasi akun ditolak',
            title: 'Verifikasi Identitas Ditolak',
            message: 'Data KTP/selfie Anda ditolak. Buka Profil untuk scan ulang QR ekspedisi atau hubungi admin.',
        };
    }

    // Jika supir sudah tergabung dalam sistem kemitraan, wajib punya minimal 1 mitra ACTIVE untuk bisa scan
    if (list.length > 0 && activePartnerships.length === 0) {
        if (pendingPartnerships.length > 0) {
            const expName = pendingPartnerships[0].name || 'Ekspedisi';
            return {
                canScanManifest: false,
                tone: 'pending',
                badgeText: 'Menunggu persetujuan ekspedisi',
                title: `Menunggu Persetujuan ${expName}`,
                message: 'Data KTP & armada Anda sedang diperiksa oleh admin ekspedisi. Notifikasi akan muncul otomatis saat disetujui.',
            };
        }

        if (inactivePartnerships.length > 0) {
            const expName = inactivePartnerships[0].name || 'Ekspedisi';
            return {
                canScanManifest: false,
                tone: 'inactive',
                badgeText: 'Tidak ada mitra aktif',
                title: 'Kemitraan Dinonaktifkan',
                message: `Kemitraan Anda dengan ${expName} sedang dinonaktifkan. Hubungi admin gudang atau scan QR ekspedisi lain di menu Mitra.`,
            };
        }

        if (rejectedPartnerships.length > 0) {
            const expName = rejectedPartnerships[0].name || 'Ekspedisi';
            return {
                canScanManifest: false,
                tone: 'rejected',
                badgeText: 'Kemitraan ditolak',
                title: 'Permohonan Kemitraan Ditolak',
                message: `Permohonan kemitraan Anda di ${expName} ditolak. Scan ulang QR ekspedisi atau hubungi admin gudang.`,
            };
        }
    }

    // Saat profil belum selesai dimuat dan user tidak terikat ekspedisi, tahan tampilan scan agar tidak berkedip
    if (!driverProfile && !user?.expedition_id) {
        return {
            canScanManifest: false,
            tone: 'pending',
            badgeText: 'Memeriksa status kemitraan...',
            title: 'Memeriksa Status Akun',
            message: 'Sedang menyinkronkan status kemitraan armada Anda...',
        };
    }

    if (requiresKyc && kycStatus === 'PENDING') {
        return {
            canScanManifest: false,
            tone: 'pending',
            badgeText: 'Menunggu verifikasi Super Admin',
            title: 'Menunggu Verifikasi Super Admin',
            message: 'Pendaftaran mandiri Anda sedang ditinjau oleh Super Admin. Anda juga bisa scan QR Ekspedisi lewat menu Profil.',
        };
    }

    if (!effectiveExpeditionId && activePartnerships.length === 0) {
        return {
            canScanManifest: false,
            tone: 'needs_expedition',
            badgeText: 'Belum terhubung ke ekspedisi',
            title: kycStatus === 'VERIFIED'
                ? 'Identitas Terverifikasi — Hubungkan Ekspedisi'
                : 'Belum Ada Ekspedisi Mitra',
            message: 'Akun supir Anda belum memiliki mitra aktif. Buka menu Mitra untuk scan QR gudang ekspedisi sebelum mengambil tugas.',
        };
    }

    return {
        canScanManifest: true,
        tone: 'ready',
        badgeText: null,
        title: null,
        message: null,
    };
}

export function formatShortDriverName(name) {
    const raw = (name || '').trim();
    if (!raw) return 'Profil Supir';

    const clean = raw.split('(')[0].trim();
    if (!clean) return 'Profil Supir';

    const genericPlaceholders = ['supir', 'driver', 'supir cargo', 'supir pickup', 'supir pengantaran', 'supir lintas'];
    if (genericPlaceholders.includes(clean.toLowerCase())) {
        return 'Profil Supir';
    }

    const words = clean.split(/\s+/).filter(Boolean);
    if (words.length === 0) return 'Profil Supir';

    return words.slice(0, 2).join(' ');
}

function buildSnapshotKey(item) {
    return item.partnership_id || item.id;
}

function syncSnapshotFromList(list) {
    const next = new Map();
    for (const item of list) {
        next.set(buildSnapshotKey(item), item.status || 'ACTIVE');
    }
    statusSnapshot = next;
    snapshotInitialized = true;
}

function markNotified(partnershipId, status) {
    lastNotifiedKey = `${partnershipId || 'x'}:${status || 'x'}`;
    lastNotifiedAt = Date.now();
}

function wasRecentlyNotified(partnershipId, status) {
    const key = `${partnershipId || 'x'}:${status || 'x'}`;
    return key === lastNotifiedKey && (Date.now() - lastNotifiedAt) < 10000;
}

/**
 * Sinkronisasi real-time + fallback polling status kemitraan supir & ekspedisi.
 * Memastikan persetujuan, aktivasi, maupun penonaktifan langsung terupdate
 * baik lewat WebSocket (Echo) maupun saat WebSocket tidak tersedia / sempat terputus.
 */
export function useDriverPartnershipSync() {
    const page = usePage();
    const { getEcho, connectionState } = useEcho();

    const fetchPartnerships = async ({ detectChanges = false, silent = false } = {}) => {
        const user = page.props.auth?.user;
        if (!user) return [];

        try {
            if (!silent) {
                isLoadingPartnerships.value = true;
            }

            const res = await axios.get('/api/driver/partnerships');
            const list = Array.isArray(res.data?.partnerships) ? res.data.partnerships : [];

            if (res.data?.driver) {
                const nextDriver = res.data.driver;
                const nextKyc = nextDriver.kyc_status || 'PENDING';
                if (detectChanges && kycSnapshot && kycSnapshot !== nextKyc && !wasRecentlyNotified(`kyc:${nextDriver.id}`, nextKyc)) {
                    const mappedStatus = nextKyc === 'VERIFIED' ? 'ACTIVE' : nextKyc;
                    const eventPayload = {
                        type: 'kyc',
                        driverId: nextDriver.id,
                        kycStatus: nextKyc,
                        status: mappedStatus,
                        title: nextKyc === 'VERIFIED'
                            ? 'Identitas Terverifikasi! 🎉'
                            : (nextKyc === 'REJECTED' ? 'Verifikasi Identitas Ditolak' : 'Status Verifikasi Diperbarui'),
                        message: nextKyc === 'VERIFIED'
                            ? 'Selamat! Akun supir Anda telah diverifikasi oleh Super Admin.'
                            : (nextKyc === 'REJECTED'
                                ? 'Verifikasi identitas (KYC) Anda ditolak oleh Super Admin.'
                                : 'Status verifikasi identitas Anda sedang menunggu pemeriksaan.'),
                    };
                    markNotified(`kyc:${nextDriver.id}`, nextKyc);
                    latestStatusEvent.value = { ...eventPayload, _ts: Date.now() };
                    if (sharedPageStatusCallback) {
                        sharedPageStatusCallback(eventPayload);
                    }
                }
                if (detectChanges && blockSnapshot !== null && blockSnapshot !== Boolean(nextDriver.is_blocked) && !wasRecentlyNotified(`blk:${nextDriver.id}`, String(Boolean(nextDriver.is_blocked)))) {
                    const isBlk = Boolean(nextDriver.is_blocked);
                    const eventPayload = {
                        type: 'block',
                        driverId: nextDriver.id,
                        isBlocked: isBlk,
                        status: isBlk ? 'REJECTED' : 'ACTIVE',
                        title: isBlk ? 'Akun Supir Diblokir' : 'Pemblokiran Akun Dibuka',
                        message: isBlk
                            ? (nextDriver.blocked_reason
                                ? `Akun supir Anda diblokir: ${nextDriver.blocked_reason}`
                                : 'Akun supir Anda telah diblokir oleh pengelola platform.')
                            : 'Pemblokiran akun Anda telah dibuka. Anda dapat kembali bertugas.',
                    };
                    markNotified(`blk:${nextDriver.id}`, String(isBlk));
                    latestStatusEvent.value = { ...eventPayload, _ts: Date.now() };
                    if (sharedPageStatusCallback) {
                        sharedPageStatusCallback(eventPayload);
                    }
                }
                kycSnapshot = nextKyc;
                blockSnapshot = Boolean(nextDriver.is_blocked);
                driverProfile.value = nextDriver;
            }
            if (Array.isArray(res.data?.vehicles)) {
                vehicles.value = res.data.vehicles;
            }

            if (detectChanges && snapshotInitialized) {
                for (const item of list) {
                    const key = buildSnapshotKey(item);
                    const prevStatus = statusSnapshot.get(key);
                    const currentStatus = item.status || 'ACTIVE';

                    if (((prevStatus && prevStatus !== currentStatus) || (!prevStatus && currentStatus === 'ACTIVE'))
                        && !wasRecentlyNotified(key, currentStatus)) {
                        const expName = item.name || 'Ekspedisi';
                        const meta = getPartnershipStatusMeta(currentStatus);
                        const eventPayload = {
                            partnershipId: key,
                            expeditionId: item.id,
                            expeditionName: expName,
                            status: currentStatus,
                            message: meta.buildMessage(expName),
                        };

                        markNotified(key, currentStatus);
                        latestStatusEvent.value = { ...eventPayload, _ts: Date.now() };
                        if (sharedPageStatusCallback) {
                            sharedPageStatusCallback(eventPayload);
                        }
                    }
                }
            }

            partnerships.value = list;
            syncSnapshotFromList(list);
            return list;
        } catch (e) {
            console.warn('Gagal menyinkronkan kemitraan supir:', e);
            return partnerships.value;
        } finally {
            if (!silent) {
                isLoadingPartnerships.value = false;
            }
        }
    };

    const applyOptimisticPartnershipUpdate = (e) => {
        const nextStatus = e?.status || 'PENDING';
        const targetPartnershipId = e?.partnershipId ? Number(e.partnershipId) : null;
        const targetExpeditionId = e?.expeditionId ? Number(e.expeditionId) : null;

        let matched = false;
        const updatedList = partnerships.value.map((item) => {
            const matchesByPartnership = targetPartnershipId && Number(item.partnership_id) === targetPartnershipId;
            const matchesByExpedition = targetExpeditionId && Number(item.id) === targetExpeditionId;
            if (matchesByPartnership || matchesByExpedition) {
                matched = true;
                return {
                    ...item,
                    status: nextStatus,
                    partnered_at: nextStatus === 'ACTIVE' ? (e?.partneredAt || item.partnered_at) : item.partnered_at,
                };
            }
            return item;
        });

        if (!matched && targetExpeditionId) {
            updatedList.push({
                id: targetExpeditionId,
                partnership_id: targetPartnershipId || targetExpeditionId,
                name: e?.expeditionName || 'Ekspedisi',
                status: nextStatus,
                partnered_at: e?.partneredAt || null,
            });
        }

        partnerships.value = updatedList;
        syncSnapshotFromList(updatedList);

        if (driverProfile.value) {
            const nextActive = updatedList.find((p) => p.status === 'ACTIVE');
            driverProfile.value = {
                ...driverProfile.value,
                kyc_status: nextStatus === 'ACTIVE' ? 'VERIFIED' : driverProfile.value.kyc_status,
                expedition_id: nextActive ? nextActive.id : null,
            };
        }
    };

    const handleIncomingEchoEvent = (e) => {
        const pId = e?.partnershipId || e?.expeditionId;
        const status = e?.status || 'PENDING';
        if (wasRecentlyNotified(pId, status)) {
            return;
        }

        markNotified(pId, status);
        applyOptimisticPartnershipUpdate(e);
        latestStatusEvent.value = { ...e, _ts: Date.now() };

        if (sharedPageStatusCallback) {
            sharedPageStatusCallback(e);
        }

        // Segarkan daftar lengkap dari server di latar belakang
        fetchPartnerships({ detectChanges: false, silent: true });
        scheduleNextPoll();
    };

    const handleIncomingKycEchoEvent = (e) => {
        const dId = e?.driverId || driverProfile.value?.id;
        const kycStatus = e?.kycStatus || 'PENDING';
        if (wasRecentlyNotified(`kyc:${dId}`, kycStatus)) {
            return;
        }

        markNotified(`kyc:${dId}`, kycStatus);
        kycSnapshot = kycStatus;
        if (driverProfile.value) {
            driverProfile.value = {
                ...driverProfile.value,
                kyc_status: kycStatus,
            };
        }

        const mappedStatus = kycStatus === 'VERIFIED' ? 'ACTIVE' : kycStatus;
        const payload = {
            ...e,
            type: 'kyc',
            status: mappedStatus,
            title: kycStatus === 'VERIFIED'
                ? 'Identitas Terverifikasi! 🎉'
                : (kycStatus === 'REJECTED' ? 'Verifikasi Identitas Ditolak' : 'Status Verifikasi Diperbarui'),
            _ts: Date.now(),
        };
        latestStatusEvent.value = payload;

        if (sharedPageStatusCallback) {
            sharedPageStatusCallback(payload);
        }

        fetchPartnerships({ detectChanges: false, silent: true });
        scheduleNextPoll();
    };

    const handleIncomingBlockEchoEvent = (e) => {
        const dId = e?.driverId || driverProfile.value?.id;
        const isBlk = Boolean(e?.isBlocked);
        if (wasRecentlyNotified(`blk:${dId}`, String(isBlk))) {
            return;
        }

        markNotified(`blk:${dId}`, String(isBlk));
        blockSnapshot = isBlk;
        if (driverProfile.value) {
            driverProfile.value = {
                ...driverProfile.value,
                is_blocked: isBlk,
                blocked_reason: e?.blockedReason || null,
                blocked_at: e?.blockedAt || null,
            };
        }

        const payload = {
            ...e,
            type: 'block',
            status: isBlk ? 'REJECTED' : 'ACTIVE',
            title: isBlk ? 'Akun Supir Diblokir' : 'Pemblokiran Akun Dibuka',
            _ts: Date.now(),
        };
        latestStatusEvent.value = payload;

        if (sharedPageStatusCallback) {
            sharedPageStatusCallback(payload);
        }

        fetchPartnerships({ detectChanges: false, silent: true });
        scheduleNextPoll();
    };

    const cleanupEchoListeners = () => {
        for (const entry of activeEchoChannels) {
            try {
                entry.channel.stopListening('.partnership.status_updated', entry.handler);
                entry.channel.stopListening('partnership.status_updated', entry.handler);
                entry.channel.stopListening('.driver.kyc_updated', handleIncomingKycEchoEvent);
                entry.channel.stopListening('driver.kyc_updated', handleIncomingKycEchoEvent);
                entry.channel.stopListening('.driver.block_updated', handleIncomingBlockEchoEvent);
                entry.channel.stopListening('driver.block_updated', handleIncomingBlockEchoEvent);
            } catch (err) {}
        }
        activeEchoChannels = [];
    };

    const setupEchoListeners = () => {
        cleanupEchoListeners();
        const echo = getEcho();
        const user = page.props.auth?.user;
        if (!echo || !user) return;

        const channelNames = [`user.${user.id}`];
        const driverId = driverProfile.value?.id || user.driver?.id;
        if (driverId) {
            channelNames.push(`driver.${driverId}`);
        }

        for (const name of channelNames) {
            const ch = echo.channel(name);
            ch.listen('.partnership.status_updated', handleIncomingEchoEvent);
            ch.listen('partnership.status_updated', handleIncomingEchoEvent);
            ch.listen('.driver.kyc_updated', handleIncomingKycEchoEvent);
            ch.listen('driver.kyc_updated', handleIncomingKycEchoEvent);
            ch.listen('.driver.block_updated', handleIncomingBlockEchoEvent);
            ch.listen('driver.block_updated', handleIncomingBlockEchoEvent);
            activeEchoChannels.push({ channel: ch, handler: handleIncomingEchoEvent });
        }
    };

    const scheduleNextPoll = () => {
        if (sharedPollTimer) {
            clearTimeout(sharedPollTimer);
            sharedPollTimer = null;
        }

        if (activeSyncCount <= 0 && openModalsCount <= 0) {
            return;
        }

        const hasPending = partnerships.value.some((p) => p.status === 'PENDING')
            || driverProfile.value?.kyc_status === 'PENDING'
            || Boolean(driverProfile.value?.is_blocked);
        const echoConnected = connectionState.value === 'connected';

        // Lebih cepat saat modal terbuka / masih menunggu persetujuan / Echo tidak terhubung
        let intervalMs = 20000;
        if (openModalsCount > 0 || hasPending) {
            intervalMs = 5000;
        } else if (!echoConnected) {
            intervalMs = 8000;
        }

        sharedPollTimer = setTimeout(async () => {
            if (typeof document === 'undefined' || document.visibilityState === 'visible') {
                await fetchPartnerships({ detectChanges: true, silent: true });
            }
            scheduleNextPoll();
        }, intervalMs);
    };

    const setModalOpen = (isOpen) => {
        if (isOpen) {
            openModalsCount += 1;
            fetchPartnerships({ detectChanges: true, silent: false });
        } else if (openModalsCount > 0) {
            openModalsCount -= 1;
        }
        scheduleNextPoll();
    };

    const startSync = async ({ onStatusChanged } = {}) => {
        activeSyncCount += 1;
        if (onStatusChanged) {
            sharedPageStatusCallback = onStatusChanged;
        }

        await fetchPartnerships({ detectChanges: false, silent: true });
        setupEchoListeners();
        scheduleNextPoll();

        if (!sharedConnectionStopWatch) {
            sharedConnectionStopWatch = watch(connectionState, (next, prev) => {
                if (next === 'connected' && prev !== 'connected') {
                    fetchPartnerships({ detectChanges: true, silent: true });
                }
                scheduleNextPoll();
            });
        }

        if (typeof document !== 'undefined' && !sharedVisibilityHandler) {
            sharedVisibilityHandler = () => {
                if (document.visibilityState === 'visible') {
                    fetchPartnerships({ detectChanges: true, silent: true });
                }
            };
            document.addEventListener('visibilitychange', sharedVisibilityHandler);
        }

        try {
            if (!sharedAppStateHandle) {
                sharedAppStateHandle = await CapacitorApp.addListener('appStateChange', ({ isActive }) => {
                    if (isActive) {
                        fetchPartnerships({ detectChanges: true, silent: true });
                    }
                });
            }
        } catch (e) {}
    };

    const stopSync = () => {
        if (activeSyncCount > 0) {
            activeSyncCount -= 1;
        }
        if (activeSyncCount > 0) {
            return;
        }

        sharedPageStatusCallback = null;
        cleanupEchoListeners();

        if (sharedPollTimer) {
            clearTimeout(sharedPollTimer);
            sharedPollTimer = null;
        }

        if (sharedConnectionStopWatch) {
            sharedConnectionStopWatch();
            sharedConnectionStopWatch = null;
        }

        if (typeof document !== 'undefined' && sharedVisibilityHandler) {
            document.removeEventListener('visibilitychange', sharedVisibilityHandler);
            sharedVisibilityHandler = null;
        }

        if (sharedAppStateHandle && typeof sharedAppStateHandle.remove === 'function') {
            try {
                sharedAppStateHandle.remove();
            } catch (e) {}
            sharedAppStateHandle = null;
        }
    };

    const syncVehiclesLocal = (nextVehicles, activeVehicleName) => {
        if (Array.isArray(nextVehicles)) {
            vehicles.value = nextVehicles;
        }
        if (activeVehicleName && driverProfile.value) {
            driverProfile.value = {
                ...driverProfile.value,
                vehicle_name: activeVehicleName,
            };
        }
    };

    const syncAvatarLocal = (avatarUrl) => {
        if (!avatarUrl) return;
        const cacheBusted = `${avatarUrl}${avatarUrl.includes('?') ? '&' : '?'}v=${Date.now()}`;
        if (driverProfile.value) {
            driverProfile.value = {
                ...driverProfile.value,
                avatar_url: cacheBusted,
                selfie_photo_url: cacheBusted,
            };
        } else {
            driverProfile.value = {
                avatar_url: cacheBusted,
                selfie_photo_url: cacheBusted,
            };
        }
    };

    const reloadDriverPageProps = () => {
        router.reload({
            only: ['auth', 'manifest'],
            preserveScroll: true,
            preserveState: true,
        });
    };

    return {
        partnerships,
        vehicles,
        driverProfile,
        isLoadingPartnerships,
        latestStatusEvent,
        fetchPartnerships,
        syncVehiclesLocal,
        syncAvatarLocal,
        setModalOpen,
        startSync,
        stopSync,
        reloadDriverPageProps,
    };
}
