import { ref } from 'vue';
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
    const kycStatus = driverProfile?.kyc_status || null;
    const requiresKyc = Boolean(
        driverProfile && (driverProfile.nik || driverProfile.ktp_photo_url || (!user?.expedition_id && activePartnerships.length === 0))
    );

    if (kycStatus === 'REJECTED') {
        return {
            canScanManifest: false,
            tone: 'rejected',
            badgeText: 'Verifikasi akun ditolak',
            title: 'Verifikasi Identitas Ditolak',
            message: 'Data KTP/selfie Anda ditolak. Buka Profil untuk scan ulang QR ekspedisi atau hubungi admin.',
        };
    }

    if (requiresKyc && kycStatus === 'PENDING') {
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

        return {
            canScanManifest: false,
            tone: 'pending',
            badgeText: 'Menunggu verifikasi Super Admin',
            title: 'Menunggu Verifikasi Super Admin',
            message: 'Pendaftaran mandiri Anda sedang ditinjau oleh Super Admin. Anda juga bisa scan QR Ekspedisi lewat menu Profil.',
        };
    }

    if (kycStatus === 'VERIFIED' && !user?.expedition_id && activePartnerships.length === 0) {
        if (pendingPartnerships.length > 0) {
            const expName = pendingPartnerships[0].name || 'Ekspedisi';
            return {
                canScanManifest: false,
                tone: 'pending',
                badgeText: 'Menunggu persetujuan ekspedisi',
                title: `Menunggu Persetujuan ${expName}`,
                message: 'Identitas Anda sudah terverifikasi. Menunggu persetujuan kemitraan dari gudang ekspedisi.',
            };
        }

        return {
            canScanManifest: false,
            tone: 'needs_expedition',
            badgeText: 'Belum terhubung ke ekspedisi',
            title: 'Identitas Terverifikasi — Hubungkan Ekspedisi',
            message: 'Akun supir Anda sudah aktif! Buka Profil → Ekspedisi Mitra untuk scan QR gudang ekspedisi sebelum mengambil tugas.',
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

    let echoChannels = [];
    let pollTimer = null;
    let visibilityHandler = null;
    let appStateHandle = null;
    let modalOpenFlag = false;
    let pageStatusCallback = null;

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
                    if (pageStatusCallback) {
                        pageStatusCallback(eventPayload);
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
                    if (pageStatusCallback) {
                        pageStatusCallback(eventPayload);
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

                    if (prevStatus && prevStatus !== currentStatus && !wasRecentlyNotified(key, currentStatus)) {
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
                        if (pageStatusCallback) {
                            pageStatusCallback(eventPayload);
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

    const handleIncomingEchoEvent = (e) => {
        const pId = e?.partnershipId || e?.expeditionId;
        const status = e?.status || 'PENDING';
        if (wasRecentlyNotified(pId, status)) {
            return;
        }

        markNotified(pId, status);
        latestStatusEvent.value = { ...e, _ts: Date.now() };

        // Segarkan daftar lokal agar status di modal profil langsung ikut berubah
        fetchPartnerships({ detectChanges: false, silent: true });

        if (pageStatusCallback) {
            pageStatusCallback(e);
        }
    };

    const handleIncomingKycEchoEvent = (e) => {
        const dId = e?.driverId || driverProfile.value?.id;
        const kycStatus = e?.kycStatus || 'PENDING';
        if (wasRecentlyNotified(`kyc:${dId}`, kycStatus)) {
            return;
        }

        markNotified(`kyc:${dId}`, kycStatus);
        kycSnapshot = kycStatus;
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

        fetchPartnerships({ detectChanges: false, silent: true });

        if (pageStatusCallback) {
            pageStatusCallback(payload);
        }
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

        fetchPartnerships({ detectChanges: false, silent: true });

        if (pageStatusCallback) {
            pageStatusCallback(payload);
        }
    };

    const cleanupEchoListeners = () => {
        for (const entry of echoChannels) {
            try {
                entry.channel.stopListening('.partnership.status_updated', entry.handler);
                entry.channel.stopListening('partnership.status_updated', entry.handler);
                entry.channel.stopListening('.driver.kyc_updated', handleIncomingKycEchoEvent);
                entry.channel.stopListening('driver.kyc_updated', handleIncomingKycEchoEvent);
                entry.channel.stopListening('.driver.block_updated', handleIncomingBlockEchoEvent);
                entry.channel.stopListening('driver.block_updated', handleIncomingBlockEchoEvent);
            } catch (err) {}
        }
        echoChannels = [];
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
            echoChannels.push({ channel: ch, handler: handleIncomingEchoEvent });
        }
    };

    const scheduleNextPoll = () => {
        if (pollTimer) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }

        const hasPending = partnerships.value.some((p) => p.status === 'PENDING')
            || driverProfile.value?.kyc_status === 'PENDING'
            || Boolean(driverProfile.value?.is_blocked);
        const echoConnected = connectionState.value === 'connected';

        // Lebih cepat saat modal terbuka / masih menunggu persetujuan / Echo tidak terhubung
        let intervalMs = 20000;
        if (modalOpenFlag || hasPending) {
            intervalMs = 6000;
        } else if (!echoConnected) {
            intervalMs = 12000;
        }

        pollTimer = setTimeout(async () => {
            if (typeof document === 'undefined' || document.visibilityState === 'visible') {
                await fetchPartnerships({ detectChanges: true, silent: true });
            }
            scheduleNextPoll();
        }, intervalMs);
    };

    const setModalOpen = (isOpen) => {
        modalOpenFlag = Boolean(isOpen);
        if (isOpen) {
            fetchPartnerships({ detectChanges: true, silent: false });
        }
        scheduleNextPoll();
    };

    const startSync = async ({ onStatusChanged } = {}) => {
        pageStatusCallback = onStatusChanged || null;

        await fetchPartnerships({ detectChanges: false, silent: true });
        setupEchoListeners();
        scheduleNextPoll();

        if (typeof document !== 'undefined' && !visibilityHandler) {
            visibilityHandler = () => {
                if (document.visibilityState === 'visible') {
                    fetchPartnerships({ detectChanges: true, silent: true });
                }
            };
            document.addEventListener('visibilitychange', visibilityHandler);
        }

        try {
            if (!appStateHandle) {
                appStateHandle = await CapacitorApp.addListener('appStateChange', ({ isActive }) => {
                    if (isActive) {
                        fetchPartnerships({ detectChanges: true, silent: true });
                    }
                });
            }
        } catch (e) {}
    };

    const stopSync = () => {
        pageStatusCallback = null;
        cleanupEchoListeners();

        if (pollTimer) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }

        if (typeof document !== 'undefined' && visibilityHandler) {
            document.removeEventListener('visibilitychange', visibilityHandler);
            visibilityHandler = null;
        }

        if (appStateHandle && typeof appStateHandle.remove === 'function') {
            try {
                appStateHandle.remove();
            } catch (e) {}
            appStateHandle = null;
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

    const reloadDriverPageProps = () => {
        router.reload({ preserveScroll: true });
    };

    return {
        partnerships,
        vehicles,
        driverProfile,
        isLoadingPartnerships,
        latestStatusEvent,
        fetchPartnerships,
        syncVehiclesLocal,
        setModalOpen,
        startSync,
        stopSync,
        reloadDriverPageProps,
    };
}
