<script setup>
import { ref, computed, watch, onUnmounted } from 'vue';
import { useForm, router, Link } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import SwipeableTabs from '@/Components/SwipeableTabs.vue';
import { useTabCache } from '@/Composables/useTabCache';

const props = defineProps({
    app: Object,
    apkInfo: { type: Object, default: () => ({}) },
    company: Object,
    users: Array,
    expeditions: { type: Array, default: () => [] },
    roles: Array,
    warehouses: Array,
    github: { type: Object, default: () => ({ repo: '', branch: 'main', current_sha: null, has_token: false, is_saved: false, detected_repo: null }) },
    integration: { type: Object, default: () => null },
    ai: { type: Object, default: () => null },
    fcm: { type: Object, default: () => null },
    backups: { type: Array, default: () => [] },
});

// -- TAB STATE --
import { usePage } from '@inertiajs/vue3';
const page = usePage();
const isSuperAdmin = computed(() => page.props.auth?.is_super_admin);

const topTabs = computed(() => {
    if (isSuperAdmin.value) {
        return [
            { id: 'tabApp', label: 'Informasi Aplikasi', shortLabel: 'Aplikasi', icon: 'ri-global-line' },
            { id: 'tabUsers', label: 'Pengguna Sistem', shortLabel: 'Pengguna', icon: 'ri-user-settings-line' },
            { id: 'tabIntegrasi', label: 'Integrasi & AI', shortLabel: 'Integrasi', icon: 'ri-broadcast-line' },
            { id: 'tabBackup', label: 'Cadangan & Pemulihan', shortLabel: 'Backup', icon: 'ri-database-2-line' },
            { id: 'tabUpdate', label: 'Pembaruan Sistem', shortLabel: 'Update', icon: 'ri-refresh-line' },
        ];
    }
    return [
        { id: 'tabCompany', label: 'Informasi Perusahaan', shortLabel: 'Perusahaan', icon: 'ri-building-4-line' },
        { id: 'tabUsers', label: 'Staf & Supir', shortLabel: 'Staf', icon: 'ri-team-line' },
        { id: 'tabWarehouses', label: 'Gudang Cabang', shortLabel: 'Gudang', icon: 'ri-store-2-line' },
    ];
});

const defaultTab = computed(() => isSuperAdmin.value ? 'tabApp' : 'tabCompany');
const { activeTab: currentTopTab } = useTabCache('settings-top-tab', defaultTab.value);

// =======================
// APP (PLATFORM OWNER) LOGIC
// =======================
const appForm = useForm({
    name: props.app?.name || '',
    tagline: props.app?.tagline || '',
    contact: props.app?.contact || '',
    description: props.app?.description || '',
    theme: props.app?.theme || '#8B5A2B',
    apk_url: props.app?.apk_url || '',
});

const submitApp = () => {
    appForm.post(route('settings.app.update'), {
        preserveScroll: true,
        onSuccess: () => {
            window.location.reload();
        },
    });
};

// =======================
// APK UPLOAD & STATUS (PLATFORM OWNER)
// =======================
const apkStatus = ref({ ...(props.apkInfo || {}) });
const apkFileInput = ref(null);
const isUploadingApk = ref(false);
const apkUploadProgress = ref(0);
const isDeletingApk = ref(false);
const apkNotice = ref(null);

const apkSourceLabel = computed(() => {
    const source = apkStatus.value?.active_source;
    if (source === 'custom_url') return 'URL Eksternal / Kustom';
    if (source === 'uploaded_file') return 'File APK Upload Server (Direct Download)';
    if (source === 'builtin_file') return 'File APK Bawaan Repo (Direct Download)';
    return 'Link Bawaan Sistem';
});

const showApkNotice = (message, type = 'success') => {
    apkNotice.value = { message, type };
    setTimeout(() => {
        apkNotice.value = null;
    }, 5000);
};

const triggerApkPicker = () => {
    apkFileInput.value?.click();
};

const handleApkUpload = async (event) => {
    const file = event.target.files?.[0];
    if (!file) return;

    if (!file.name.toLowerCase().endsWith('.apk')) {
        showApkNotice('Pilih berkas dengan ekstensi .apk.', 'error');
        event.target.value = '';
        return;
    }

    if (file.size > 200 * 1024 * 1024) {
        showApkNotice('Ukuran file APK maksimal 200 MB.', 'error');
        event.target.value = '';
        return;
    }

    const formData = new FormData();
    formData.append('apk_file', file);

    isUploadingApk.value = true;
    apkUploadProgress.value = 0;

    try {
        const res = await window.axios.post(route('settings.app.apk.upload'), formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
            onUploadProgress: (progressEvent) => {
                if (progressEvent.total) {
                    apkUploadProgress.value = Math.round((progressEvent.loaded * 100) / progressEvent.total);
                }
            },
        });

        if (res.data.status === 'success') {
            apkStatus.value = res.data.apk_info || {};
            appForm.apk_url = '';
            showApkNotice(res.data.message || 'File APK berhasil diunggah!');
        }
    } catch (err) {
        const msg = err.response?.data?.errors?.apk_file?.[0]
            || err.response?.data?.message
            || err.message
            || 'Gagal mengunggah file APK.';
        showApkNotice(msg, 'error');
    } finally {
        isUploadingApk.value = false;
        apkUploadProgress.value = 0;
        if (apkFileInput.value) {
            apkFileInput.value.value = '';
        }
    }
};

const deleteUploadedApk = async () => {
    if (!confirm('Hapus file APK yang diunggah dari server?')) return;
    isDeletingApk.value = true;
    try {
        const res = await window.axios.delete(route('settings.app.apk.delete'));
        if (res.data.status === 'success') {
            apkStatus.value = res.data.apk_info || {};
            showApkNotice(res.data.message || 'File APK berhasil dihapus.');
        }
    } catch (err) {
        showApkNotice(err.response?.data?.message || err.message || 'Gagal menghapus file APK.', 'error');
    } finally {
        isDeletingApk.value = false;
    }
};

// =======================
// COMPANY (TENANT) LOGIC
// =======================
const companyForm = useForm({
    name: props.company.name || '',
    contact: props.company.contact || '',
    receipt_code: props.company.receipt_code || '',
    address: props.company.address || '',
    tagline: props.company.tagline || '',
    theme: props.company.theme || '#8B5A2B',
});

const companyInnerTabs = [
    { id: 'data', label: 'Data Perusahaan', shortLabel: 'Data', icon: 'ri-building-4-line' },
    { id: 'style', label: 'Style & Tema', shortLabel: 'Style', icon: 'ri-palette-line' },
];
const { activeTab: activeCompanyTab } = useTabCache('settings-company-inner-tab', 'data');

const submitCompany = () => {
    companyForm.post(route('settings.company.update'), {
        preserveScroll: true,
        onSuccess: () => {
            window.location.reload();
        },
    });
};

// =======================
// USERS LOGIC
// =======================
const isUserModalOpen = ref(false);
const editingUser = ref(null);
const selectedExpeditionFilter = ref('ALL');

const availableRoles = computed(() => {
    if (isSuperAdmin.value) {
        return [
            { id: 'SUPER_ADMIN', name: 'Super Admin (Pusat)', desc: 'Akses penuh seluruh sistem & ekspedisi' },
            { id: 'ADMIN', name: 'Admin Ekspedisi', desc: 'Kelola operasional ekspedisi tertentu' },
            { id: 'KEUANGAN', name: 'Staff Keuangan', desc: 'Verifikasi setoran kurir, mutasi, tagihan & pencairan ke pengirim' },
            { id: 'DRIVER_PICKUP', name: 'Supir Jemput (Dalam Kota)', desc: 'Ambil & jemput koli dari pengrajin/toko' },
            { id: 'DRIVER_LINTAS', name: 'Supir Pengantaran', desc: 'Antar ke gudang tujuan atau langsung ke konsumen' },
            { id: 'GUDANG', name: 'Staff Gudang', desc: 'Barang masuk gudang, muat surat jalan & cek koli' },
        ];
    }
    return [
        { id: 'ADMIN', name: 'Admin Ekspedisi', desc: 'Kelola operasional ekspedisi' },
        { id: 'KEUANGAN', name: 'Staff Keuangan', desc: 'Verifikasi setoran kurir, mutasi, tagihan & pencairan ke pengirim' },
        { id: 'DRIVER_PICKUP', name: 'Supir Jemput (Dalam Kota)', desc: 'Ambil & jemput koli dari pengrajin/toko' },
        { id: 'DRIVER_LINTAS', name: 'Supir Pengantaran', desc: 'Antar ke gudang tujuan atau langsung ke konsumen' },
        { id: 'GUDANG', name: 'Staff Gudang', desc: 'Barang masuk gudang, muat surat jalan & cek koli' },
    ];
});

const filteredUsers = computed(() => {
    if (!isSuperAdmin.value || selectedExpeditionFilter.value === 'ALL') {
        return props.users;
    }
    if (selectedExpeditionFilter.value === 'PLATFORM') {
        return props.users.filter(u => !u.expedition_id);
    }
    return props.users.filter(u => u.expedition_id === Number(selectedExpeditionFilter.value));
});

const userForm = useForm({
    name: '',
    email: '',
    phone: '',
    password: '',
    role: 'ADMIN',
    expedition_id: '',
    warehouse_id: '',
});

const openUserModal = (user = null) => {
    editingUser.value = user;
    if (user) {
        userForm.name = user.name;
        userForm.email = user.email;
        userForm.phone = user.phone || '';
        userForm.password = '';
        
        // Cek apakah akun Super Admin
        if (!user.expedition_id && user.role === 'ADMIN') {
            userForm.role = 'SUPER_ADMIN';
        } else {
            userForm.role = user.role || 'ADMIN';
        }

        userForm.expedition_id = user.expedition_id || '';
        userForm.warehouse_id = user.warehouse_id || '';
    } else {
        userForm.reset();
        userForm.role = isSuperAdmin.value ? 'ADMIN' : 'DRIVER_PICKUP';
        userForm.expedition_id = isSuperAdmin.value ? (props.expeditions[0]?.id || '') : '';
    }
    isUserModalOpen.value = true;
};

const closeUserModal = () => {
    isUserModalOpen.value = false;
    userForm.reset();
    userForm.clearErrors();
};

const saveUser = () => {
    if (editingUser.value) {
        userForm.put(route('settings.users.update', editingUser.value.id), {
            onSuccess: () => closeUserModal(),
        });
    } else {
        userForm.post(route('settings.users.store'), {
            onSuccess: () => closeUserModal(),
        });
    }
};

const deleteUser = (user) => {
    if (confirm(`Apakah Anda yakin ingin menghapus pengguna ${user.name}?`)) {
        router.delete(route('settings.users.destroy', user.id));
    }
};

// =======================
// WAREHOUSES LOGIC
// =======================
const isWarehouseModalOpen = ref(false);
const editingWarehouse = ref(null);

const warehouseForm = useForm({
    name: '',
    type: 'DROP',
    city: '',
    address: '',
    phone: '',
    maps_url: '',
});

const openWarehouseModal = (warehouse = null) => {
    editingWarehouse.value = warehouse;
    if (warehouse) {
        warehouseForm.name = warehouse.name;
        warehouseForm.type = warehouse.type || 'DROP';
        warehouseForm.city = warehouse.city;
        warehouseForm.address = warehouse.address || '';
        warehouseForm.phone = warehouse.phone || '';
        warehouseForm.maps_url = warehouse.maps_url || '';
    } else {
        warehouseForm.reset();
        warehouseForm.type = (props.warehouses || []).some(w => w.type === 'MAIN') ? 'DROP' : 'MAIN';
    }
    isWarehouseModalOpen.value = true;
};

const closeWarehouseModal = () => {
    isWarehouseModalOpen.value = false;
    warehouseForm.reset();
    warehouseForm.clearErrors();
};

const saveWarehouse = () => {
    if (editingWarehouse.value) {
        warehouseForm.put(route('settings.warehouses.update', editingWarehouse.value.id), {
            onSuccess: () => closeWarehouseModal(),
        });
    } else {
        warehouseForm.post(route('settings.warehouses.store'), {
            onSuccess: () => closeWarehouseModal(),
        });
    }
};

const deleteWarehouse = (warehouse) => {
    if (confirm(`Apakah Anda yakin ingin menghapus gudang ${warehouse.name}?`)) {
        router.delete(route('settings.warehouses.destroy', warehouse.id));
    }
};

// ==========================================
// PEMBARUAN SISTEM DARI GITHUB (MANUAL SYNC)
// ==========================================
const githubConfig = ref({
    repo: props.github?.repo || props.github?.detected_repo || '',
    branch: props.github?.branch || 'main',
    token: '',
});
const hasSavedToken = ref(Boolean(props.github?.has_token));
const isRepoSaved = ref(Boolean(props.github?.is_saved));

watch(() => props.github, (nextGithub) => {
    if (!nextGithub) return;
    if (nextGithub.repo && !githubConfig.value.repo) {
        githubConfig.value.repo = nextGithub.repo;
    }
    if (nextGithub.branch && !githubConfig.value.branch) {
        githubConfig.value.branch = nextGithub.branch;
    }
    hasSavedToken.value = Boolean(nextGithub.has_token);
    isRepoSaved.value = Boolean(nextGithub.is_saved);
}, { deep: true });

const isSavingConfig = ref(false);
const saveConfigSuccess = ref(false);

const isCheckingUpdate = ref(false);
const updateCheckResult = ref(null);
const checkError = ref(null);

const isUpdating = ref(false);
const isUpdateModalOpen = ref(false);
const currentStep = ref(0);
const updateProgress = ref(0);
const updateStatusText = ref('');
const updateError = ref(null);
const updateLogs = ref([]);

const formatCommitDate = (dateStr) => {
    if (!dateStr) return '-';
    const parsed = new Date(dateStr);
    if (Number.isNaN(parsed.getTime())) return '-';
    return parsed.toLocaleString('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
};

const saveGithubConfig = async () => {
    if (!githubConfig.value.repo) {
        alert('Silakan masukkan nama repository GitHub (contoh: username/jepara-cargo-app).');
        return;
    }
    isSavingConfig.value = true;
    saveConfigSuccess.value = false;
    try {
        const res = await window.axios.post(route('settings.update.config'), githubConfig.value);
        if (res.data?.repo) {
            githubConfig.value.repo = res.data.repo;
        }
        if (res.data?.branch) {
            githubConfig.value.branch = res.data.branch;
        }
        if (typeof res.data?.has_token === 'boolean') {
            hasSavedToken.value = res.data.has_token;
        }
        isRepoSaved.value = true;
        githubConfig.value.token = '';
        saveConfigSuccess.value = true;
        setTimeout(() => { saveConfigSuccess.value = false; }, 3000);
    } catch (err) {
        alert(err.response?.data?.message || 'Gagal menyimpan konfigurasi.');
    } finally {
        isSavingConfig.value = false;
    }
};

const checkUpdate = async () => {
    if (!githubConfig.value.repo) {
        alert('Silakan masukkan nama repository GitHub terlebih dahulu.');
        return;
    }
    isCheckingUpdate.value = true;
    checkError.value = null;
    updateCheckResult.value = null;
    try {
        const response = await window.axios.post(route('settings.update.check'), {
            repo: githubConfig.value.repo,
            branch: githubConfig.value.branch,
            token: githubConfig.value.token || null,
        });
        if (response.data?.status !== 'success') {
            checkError.value = response.data?.message || 'Gagal memeriksa pembaruan dari GitHub.';
            return;
        }
        if (response.data?.repo) {
            githubConfig.value.repo = response.data.repo;
        }
        if (response.data?.is_saved) {
            isRepoSaved.value = true;
        }
        if (typeof response.data?.has_token === 'boolean') {
            hasSavedToken.value = response.data.has_token;
            if (githubConfig.value.token) {
                githubConfig.value.token = '';
            }
        }
        updateCheckResult.value = response.data;
    } catch (err) {
        checkError.value = err.response?.data?.message || 'Gagal terhubung ke GitHub.';
    } finally {
        isCheckingUpdate.value = false;
    }
};

// Pengunci Navigasi Browser & Tombol Back saat Pembaruan Berlangsung
const handleBeforeUnload = (e) => {
    if (isUpdating.value) {
        e.preventDefault();
        e.returnValue = 'Pembaruan sistem sedang berlangsung. Jangan tinggalkan halaman ini!';
        return e.returnValue;
    }
};

const handlePopState = () => {
    if (isUpdating.value) {
        window.history.pushState(null, '', window.location.href);
        alert('PERINGATAN KRITIS: Pembaruan sistem sedang berlangsung. Navigasi dan tombol back dikunci sementara demi keamanan data.');
    }
};

const lockBrowserNavigation = () => {
    window.addEventListener('beforeunload', handleBeforeUnload);
    window.history.pushState(null, '', window.location.href);
    window.addEventListener('popstate', handlePopState);
};

const unlockBrowserNavigation = () => {
    window.removeEventListener('beforeunload', handleBeforeUnload);
    window.removeEventListener('popstate', handlePopState);
};

const closeUpdateModal = async () => {
    if (isUpdating.value && !updateError.value) return;
    isUpdateModalOpen.value = false;
    isUpdating.value = false;
    updateError.value = null;
    unlockBrowserNavigation();
    try {
        await window.axios.post(route('settings.update.emergency-up'));
    } catch (e) {
        // ignore
    }
};

onUnmounted(() => {
    unlockBrowserNavigation();
});

const runManualUpdate = async (targetCommit = null) => {
    const targetSha = targetCommit?.sha || updateCheckResult.value?.commit_sha || null;
    const targetShortSha = targetCommit?.short_sha || updateCheckResult.value?.short_sha || (targetSha ? targetSha.substring(0, 7) : githubConfig.value.branch);
    const targetTitle = targetCommit?.title || updateCheckResult.value?.commit_message || '';
    const isRollback = Boolean(targetCommit && !targetCommit.is_latest);

    const confirmMessage = isRollback
        ? `Apakah Anda yakin ingin ROLLBACK aplikasi ke commit ${targetShortSha}?\n\n"${targetTitle}"\n\nSistem akan mencadangkan database & media secara otomatis sebelum menimpa kode. Catatan: perubahan skema database dari migrasi sebelumnya tidak di-rollback otomatis.`
        : `Apakah Anda yakin ingin memperbarui aplikasi ke versi ${targetShortSha} dari GitHub sekarang?\n\nSistem akan otomatis mencadangkan database & media lalu menimpa berkas aplikasi secara aman.`;

    if (!confirm(confirmMessage)) {
        return;
    }

    isUpdating.value = true;
    isUpdateModalOpen.value = true;
    updateError.value = null;
    updateLogs.value = [];
    lockBrowserNavigation();

    try {
        // Fase 1: Backup
        currentStep.value = 1;
        updateProgress.value = 25;
        updateStatusText.value = 'Fase 1/4: Mengamankan database & file penting...';
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] Fase 1: Mencadangkan database & media...`);
        const resStep1 = await window.axios.post(route('settings.update.step'), { step: 1 });
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] ${resStep1.data.message}`);

        // Fase 2: Download ZIP dari GitHub (target SHA tertentu atau branch)
        currentStep.value = 2;
        updateProgress.value = 50;
        updateStatusText.value = isRollback
            ? `Fase 2/4: Mengunduh paket kode commit ${targetShortSha}...`
            : `Fase 2/4: Mengunduh paket kode terbaru (${targetShortSha}) dari branch '${githubConfig.value.branch}'...`;
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] Fase 2: Mengunduh arsip ZIP (${targetShortSha}) dari GitHub...`);
        const resStep2 = await window.axios.post(route('settings.update.step'), {
            step: 2,
            repo: githubConfig.value.repo,
            branch: githubConfig.value.branch,
            token: githubConfig.value.token || null,
            commit_sha: targetSha,
        });
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] ${resStep2.data.message}`);

        // Fase 3: Ekstrak & Timpa File Kode
        currentStep.value = 3;
        updateProgress.value = 75;
        updateStatusText.value = 'Fase 3/4: Mengekstrak paket dan menimpa berkas sistem (Mode Pemeliharaan aktif)...';
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] Fase 3: Mengekstrak file dan menimpa sistem...`);
        const resStep3 = await window.axios.post(route('settings.update.step'), { step: 3 });
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] ${resStep3.data.message}`);

        // Fase 4: Migrasi & Reset Cache
        currentStep.value = 4;
        updateProgress.value = 100;
        updateStatusText.value = 'Fase 4/4: Menjalankan migrasi database & mereset cache...';
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] Fase 4: Menjalankan artisan migrate & optimize:clear...`);
        const resStep4 = await window.axios.post(route('settings.update.step'), {
            step: 4,
            commit_sha: targetSha,
        });
        updateLogs.value.push(`[${new Date().toLocaleTimeString()}] ${resStep4.data.message}`);
        updateStatusText.value = isRollback
            ? `Rollback ke ${targetShortSha} Berhasil 100%! Memuat ulang aplikasi...`
            : 'Pembaruan Berhasil 100%! Memuat ulang aplikasi...';

        setTimeout(() => {
            unlockBrowserNavigation();
            window.location.reload();
        }, 2200);

    } catch (err) {
        isUpdating.value = false;
        unlockBrowserNavigation();
        updateError.value = err.response?.data?.message || err.message || 'Terjadi kesalahan pada proses pembaruan.';
        updateLogs.value.push(`[ERROR] ${updateError.value}`);
        try {
            await window.axios.post(route('settings.update.emergency-up'));
        } catch (e) {
            // ignore
        }
    }
};

// =======================
// OFFLINE CACHE MANAGEMENT (PWA)
// =======================
const isOfflineCacheEnabled = ref(
    typeof window !== 'undefined' ? localStorage.getItem('pwa_offline_cache_enabled') !== 'false' : true
);
const isPurgingCache = ref(false);
const cacheToastMessage = ref('');

const toggleOfflineCache = async () => {
    isOfflineCacheEnabled.value = !isOfflineCacheEnabled.value;
    localStorage.setItem('pwa_offline_cache_enabled', isOfflineCacheEnabled.value ? 'true' : 'false');
    
    if (!isOfflineCacheEnabled.value) {
        if ('serviceWorker' in navigator) {
            const registrations = await navigator.serviceWorker.getRegistrations();
            for (let reg of registrations) {
                await reg.unregister();
            }
        }
        if ('caches' in window) {
            const keys = await caches.keys();
            await Promise.all(keys.map(k => caches.delete(k)));
        }
        cacheToastMessage.value = 'Mode Selalu Online diaktifkan! Data tersimpan di HP dinonaktifkan. Memuat ulang...';
    } else {
        cacheToastMessage.value = 'Mode Offline diaktifkan! Aplikasi akan menyimpan data di HP untuk supir & gudang. Memuat ulang...';
    }

    setTimeout(() => {
        window.location.reload();
    }, 1000);
};

const purgeAllCache = async () => {
    isPurgingCache.value = true;
    cacheToastMessage.value = 'Sedang menghapus seluruh data tersimpan...';
    try {
        if ('serviceWorker' in navigator) {
            const registrations = await navigator.serviceWorker.getRegistrations();
            for (let reg of registrations) {
                await reg.unregister();
            }
        }
        if ('caches' in window) {
            const keys = await caches.keys();
            await Promise.all(keys.map(k => caches.delete(k)));
        }
        cacheToastMessage.value = 'Seluruh data tersimpan berhasil dihapus! Halaman akan dimuat ulang...';
        setTimeout(() => {
            window.location.reload();
        }, 800);
    } catch (e) {
        isPurgingCache.value = false;
        cacheToastMessage.value = 'Gagal menghapus data tersimpan: ' + (e.message || e);
    }
};

// =======================
// BACKUP & RESTORE LOGIC (SUPER ADMIN)
// =======================
const backupList = ref(props.backups || []);
const isCreatingBackup = ref(false);
const isUploadingBackup = ref(false);
const uploadProgress = ref(0);
const backupFileInput = ref(null);
const backupToast = ref(null);

const isRestoreModalOpen = ref(false);
const selectedBackupForRestore = ref(null);
const restoreAgreed = ref(false);
const isRestoring = ref(false);
const restoreStatusMessage = ref('');

const isDeleteModalOpen = ref(false);
const selectedBackupForDelete = ref(null);
const isDeleting = ref(false);

const totalStorageSizeFormatted = computed(() => {
    let totalBytes = 0;
    for (const b of backupList.value) {
        totalBytes += (b.size_bytes || 0);
    }
    if (totalBytes >= 1048576) {
        return (totalBytes / 1048576).toFixed(2) + ' MB';
    }
    return (totalBytes / 1024).toFixed(2) + ' KB';
});

const latestBackupFormatted = computed(() => {
    return backupList.value.length > 0 ? backupList.value[0].human_date : 'Belum Ada';
});

const showBackupToast = (msg, type = 'success') => {
    backupToast.value = { message: msg, type };
    setTimeout(() => {
        backupToast.value = null;
    }, 4500);
};

const createManualBackup = async () => {
    isCreatingBackup.value = true;
    try {
        const res = await window.axios.post(route('settings.backups.create'));
        if (res.data.status === 'success') {
            backupList.value = res.data.backups;
            showBackupToast(res.data.message || 'Cadangan sistem berhasil dibuat!');
        }
    } catch (err) {
        alert(err.response?.data?.message || err.message || 'Gagal membuat cadangan sistem.');
    } finally {
        isCreatingBackup.value = false;
    }
};

const triggerUploadPicker = () => {
    backupFileInput.value?.click();
};

const handleFileUpload = async (event) => {
    const file = event.target.files?.[0];
    if (!file) return;

    if (file.size > 200 * 1024 * 1024) {
        alert('Ukuran file melebihi batas 200MB!');
        event.target.value = '';
        return;
    }

    const formData = new FormData();
    formData.append('backup_file', file);

    isUploadingBackup.value = true;
    uploadProgress.value = 0;

    try {
        const res = await window.axios.post(route('settings.backups.upload'), formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
            onUploadProgress: (progressEvent) => {
                if (progressEvent.total) {
                    uploadProgress.value = Math.round((progressEvent.loaded * 100) / progressEvent.total);
                }
            },
        });

        if (res.data.status === 'success') {
            backupList.value = res.data.backups;
            showBackupToast(res.data.message || 'Berkas cadangan berhasil diunggah!');
        }
    } catch (err) {
        alert(err.response?.data?.message || err.message || 'Gagal mengunggah berkas cadangan.');
    } finally {
        isUploadingBackup.value = false;
        uploadProgress.value = 0;
        if (backupFileInput.value) {
            backupFileInput.value.value = '';
        }
    }
};

const downloadBackup = (backup) => {
    window.location.href = route('settings.backups.download', { name: backup.name });
};

const openRestoreModal = (backup) => {
    selectedBackupForRestore.value = backup;
    restoreAgreed.value = false;
    restoreStatusMessage.value = '';
    isRestoreModalOpen.value = true;
};

const closeRestoreModal = () => {
    if (isRestoring.value) return;
    isRestoreModalOpen.value = false;
    selectedBackupForRestore.value = null;
    restoreAgreed.value = false;
};

const confirmRestore = async () => {
    if (!restoreAgreed.value || !selectedBackupForRestore.value) return;

    isRestoring.value = true;
    restoreStatusMessage.value = 'Mengunci sistem (Mode Pemeliharaan) & membuat Safety Snapshot...';

    try {
        const res = await window.axios.post(route('settings.backups.restore'), {
            name: selectedBackupForRestore.value.name,
        });

        if (res.data.status === 'success') {
            restoreStatusMessage.value = 'Pemulihan data berhasil! Memuat ulang sistem...';
            setTimeout(() => {
                window.location.reload();
            }, 1800);
        }
    } catch (err) {
        isRestoring.value = false;
        alert(err.response?.data?.message || err.message || 'Gagal memulihkan cadangan sistem.');
    }
};

const openDeleteModal = (backup) => {
    selectedBackupForDelete.value = backup;
    isDeleteModalOpen.value = true;
};

const closeDeleteModal = () => {
    if (isDeleting.value) return;
    isDeleteModalOpen.value = false;
    selectedBackupForDelete.value = null;
};

const confirmDelete = async () => {
    if (!selectedBackupForDelete.value) return;
    isDeleting.value = true;
    try {
        const res = await window.axios.delete(route('settings.backups.destroy', { name: selectedBackupForDelete.value.name }));
        if (res.data.status === 'success') {
            backupList.value = res.data.backups;
            showBackupToast(res.data.message || 'Berkas cadangan berhasil dihapus.');
            isDeleteModalOpen.value = false;
            selectedBackupForDelete.value = null;
        }
    } catch (err) {
        alert(err.response?.data?.message || err.message || 'Gagal menghapus berkas cadangan.');
    } finally {
        isDeleting.value = false;
    }
};

// =======================
// INTEGRASI REAL-TIME (PUSHER / REVERB) LOGIC
// =======================
import { useEcho } from '@/Composables/useEcho';
const { initEcho, connectionState } = useEcho();

const integrationForm = useForm({
    driver: props.integration?.driver || 'pusher',
    pusher_app_id: props.integration?.pusher_app_id || '',
    pusher_app_key: props.integration?.pusher_app_key || '',
    pusher_app_secret: props.integration?.pusher_app_secret || '',
    pusher_app_cluster: props.integration?.pusher_app_cluster || 'ap1',
    pusher_scheme: props.integration?.pusher_scheme || 'https',
    reverb_app_id: props.integration?.reverb_app_id || '',
    reverb_app_key: props.integration?.reverb_app_key || '',
    reverb_app_secret: props.integration?.reverb_app_secret || '',
    reverb_host: props.integration?.reverb_host || 'localhost',
    reverb_port: props.integration?.reverb_port || '8080',
    reverb_scheme: props.integration?.reverb_scheme || 'https',
});

const isTestingBroadcast = ref(false);
const broadcastTestResult = ref(null);
const integrationToast = ref(null);

const showIntegrationToast = (msg, type = 'success') => {
    integrationToast.value = { message: msg, type };
    setTimeout(() => {
        integrationToast.value = null;
    }, 4500);
};

const submitIntegration = () => {
    integrationForm.post(route('settings.integration.update'), {
        preserveScroll: true,
        onSuccess: () => {
            showIntegrationToast('Konfigurasi Integrasi Real-time berhasil diperbarui!');
            initEcho({
                driver: integrationForm.driver,
                key: integrationForm.driver === 'reverb' ? integrationForm.reverb_app_key : integrationForm.pusher_app_key,
                cluster: integrationForm.pusher_app_cluster,
                host: integrationForm.reverb_host,
                port: integrationForm.reverb_port,
                scheme: integrationForm.driver === 'reverb' ? integrationForm.reverb_scheme : integrationForm.pusher_scheme,
            });
        },
    });
};

const testBroadcastConnection = async () => {
    isTestingBroadcast.value = true;
    broadcastTestResult.value = {
        status: 'testing',
        message: 'Mengirim broadcast event ke server...',
    };

    try {
        const echo = initEcho({
            driver: integrationForm.driver,
            key: integrationForm.driver === 'reverb' ? integrationForm.reverb_app_key : integrationForm.pusher_app_key,
            cluster: integrationForm.pusher_app_cluster,
            host: integrationForm.reverb_host,
            port: integrationForm.reverb_port,
            scheme: integrationForm.driver === 'reverb' ? integrationForm.reverb_scheme : integrationForm.pusher_scheme,
        });

        if (echo) {
            const handleSuccess = (e) => {
                broadcastTestResult.value = {
                    status: 'success',
                    message: (e && e.message) || 'Koneksi real-time berhasil diverifikasi! Browser & Pusher terhubung aktif.',
                    receivedAt: (e && e.timestamp) || new Date().toLocaleTimeString(),
                    driver: (e && e.driver) || integrationForm.driver,
                };
                isTestingBroadcast.value = false;
            };

            const channel = echo.channel('test-channel');
            channel.listen('.test.connection', handleSuccess);
            channel.listen('test.connection', handleSuccess);

            if (echo.connector && echo.connector.pusher) {
                try {
                    const rawChan = echo.connector.pusher.subscribe('test-channel');
                    rawChan.bind('test.connection', handleSuccess);
                } catch (e) {}
            }
        }

        // Beri jeda 500ms agar browser selesai handshake websocket dengan Pusher sebelum server kirim broadcast
        await new Promise((r) => setTimeout(r, 500));

        const res = await window.axios.post(route('settings.integration.test'), integrationForm.data());
        if (res.data.status === 'success') {
            broadcastTestResult.value = {
                status: 'success',
                message: `Koneksi Berhasil! Event sukses dikirim ke Pusher (Cluster: ${integrationForm.pusher_app_cluster || 'ap2'}). Saluran WebSocket aktif.`,
                receivedAt: new Date().toLocaleTimeString(),
                driver: integrationForm.driver,
            };
            isTestingBroadcast.value = false;
        } else {
            broadcastTestResult.value = {
                status: res.data.status || 'warning',
                message: res.data.message || 'Periksa kembali konfigurasi kredensial.',
            };
            isTestingBroadcast.value = false;
        }
    } catch (err) {
        broadcastTestResult.value = {
            status: 'error',
            message: err.response?.data?.message || err.message || 'Gagal mengetes koneksi broadcast.',
        };
        isTestingBroadcast.value = false;
    }
};

// =======================
// INTEGRASI AI (UNIVERSAL PROVIDER) LOGIC
// =======================
const AI_PRESETS = {
    deepseek: { label: 'DeepSeek (Murah & Akurat)', adapter: 'openai_compatible', base_url: 'https://api.deepseek.com/v1', model: 'deepseek-chat' },
    qwen: { label: 'Qwen / Alibaba DashScope', adapter: 'openai_compatible', base_url: 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1', model: 'qwen-plus' },
    glm: { label: 'Zhipu GLM (BigModel)', adapter: 'openai_compatible', base_url: 'https://open.bigmodel.cn/api/paas/v4', model: 'glm-4-flash' },
    kimi: { label: 'Moonshot Kimi', adapter: 'openai_compatible', base_url: 'https://api.moonshot.cn/v1', model: 'moonshot-v1-8k' },
    gemini: { label: 'Google Gemini', adapter: 'gemini', base_url: 'https://generativelanguage.googleapis.com/v1beta', model: 'gemini-2.5-flash' },
    openrouter: { label: 'OpenRouter (Multi-Model)', adapter: 'openai_compatible', base_url: 'https://openrouter.ai/api/v1', model: 'deepseek/deepseek-chat' },
    groq: { label: 'Groq (Super Cepat)', adapter: 'openai_compatible', base_url: 'https://api.groq.com/openai/v1', model: 'llama-3.3-70b-versatile' },
    openai: { label: 'OpenAI (GPT)', adapter: 'openai_compatible', base_url: 'https://api.openai.com/v1', model: 'gpt-4o-mini' },
    anthropic: { label: 'Anthropic Claude', adapter: 'anthropic', base_url: 'https://api.anthropic.com/v1', model: 'claude-3-5-haiku-latest' },
    ollama: { label: 'Ollama (Server Lokal)', adapter: 'openai_compatible', base_url: 'http://127.0.0.1:11434/v1', model: 'qwen2.5:7b' },
    custom: { label: 'Custom OpenAI-Compatible', adapter: 'openai_compatible', base_url: '', model: '' },
};

const aiForm = useForm({
    ai_adapter: props.ai?.adapter || 'openai_compatible',
    ai_preset: props.ai?.preset || 'deepseek',
    ai_base_url: props.ai?.base_url ?? 'https://api.deepseek.com/v1',
    ai_api_key: '',
    ai_model: props.ai?.model || 'deepseek-chat',
});

const hasSavedAiKey = ref(!!props.ai?.has_api_key);
const isTestingAi = ref(false);
const aiTestResult = ref(null);

const applyAiPreset = (presetKey) => {
    const preset = AI_PRESETS[presetKey];
    if (!preset) return;
    aiForm.ai_preset = presetKey;
    aiForm.ai_adapter = preset.adapter;
    if (preset.base_url !== '' || presetKey === 'custom') {
        aiForm.ai_base_url = preset.base_url;
    }
    if (preset.model !== '') {
        aiForm.ai_model = preset.model;
    }
};

const submitAiIntegration = () => {
    aiForm.post(route('settings.ai.update'), {
        preserveScroll: true,
        onSuccess: () => {
            if (aiForm.ai_api_key.trim() !== '') {
                hasSavedAiKey.value = true;
                aiForm.ai_api_key = '';
            }
            showIntegrationToast('Konfigurasi AI Autofill berhasil disimpan!');
        },
    });
};

const testAiConnection = async () => {
    isTestingAi.value = true;
    aiTestResult.value = {
        status: 'testing',
        message: 'Menghubungi endpoint AI...',
    };
    try {
        const res = await window.axios.post(route('settings.ai.test'), aiForm.data());
        aiTestResult.value = {
            status: 'success',
            message: res.data?.message || 'Koneksi AI berhasil!',
        };
    } catch (err) {
        aiTestResult.value = {
            status: 'error',
            message: err.response?.data?.message || err.message || 'Gagal menghubungi provider AI.',
        };
    } finally {
        isTestingAi.value = false;
    }
};

// =======================
// INTEGRASI FIREBASE CLOUD MESSAGING (FCM) LOGIC
// =======================
const fcmForm = useForm({
    fcm_service_account_file: null,
    fcm_service_account_json: '',
    fcm_project_id: props.fcm?.project_id || '',
    fcm_api_key: props.fcm?.api_key || '',
    fcm_auth_domain: props.fcm?.auth_domain || '',
    fcm_storage_bucket: props.fcm?.storage_bucket || '',
    fcm_messaging_sender_id: props.fcm?.messaging_sender_id || '',
    fcm_app_id: props.fcm?.app_id || '',
    fcm_vapid_key: props.fcm?.vapid_key || '',
});

const hasSavedFcmSa = ref(!!props.fcm?.has_service_account);
const savedFcmSaEmail = ref(props.fcm?.service_account_email || '');
const savedFcmSaProjectId = ref(props.fcm?.service_account_project_id || '');
const selectedFcmFileName = ref('');
const selectedFcmSaPreview = ref('');
const isTestingFcm = ref(false);
const fcmTestResult = ref(null);
const showFcmGuide = ref(!props.fcm?.has_service_account || !props.fcm?.api_key || !props.fcm?.app_id || !props.fcm?.vapid_key);
const fcmConfigSnippet = ref('');
const fcmSnippetNotice = ref('');

watch(
    () => props.fcm,
    (next) => {
        if (!next) return;
        hasSavedFcmSa.value = !!next.has_service_account;
        savedFcmSaEmail.value = next.service_account_email || '';
        savedFcmSaProjectId.value = next.service_account_project_id || '';
    },
    { deep: true }
);

const handleFcmFileChange = async (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    fcmForm.fcm_service_account_file = file;
    selectedFcmFileName.value = file.name;
    selectedFcmSaPreview.value = '';

    try {
        const text = await file.text();
        const parsed = JSON.parse(text);
        if (parsed?.project_id && !fcmForm.fcm_project_id) {
            fcmForm.fcm_project_id = String(parsed.project_id).trim();
        }
        if (parsed?.client_email) {
            selectedFcmSaPreview.value = String(parsed.client_email).trim();
        }
    } catch {
        // Validasi detail dilakukan di server saat disimpan
    }
};

const applyFirebaseConfigSnippet = () => {
    const raw = fcmConfigSnippet.value.trim();
    if (!raw) {
        fcmSnippetNotice.value = 'Tempel dulu isi const firebaseConfig = { ... } dari Firebase Console.';
        return;
    }

    const extract = (key) => {
        const match = raw.match(new RegExp(`["']?${key}["']?\\s*:\\s*["']([^"']+)["']`));
        return match ? match[1].trim() : '';
    };

    const mapping = [
        ['projectId', 'fcm_project_id'],
        ['messagingSenderId', 'fcm_messaging_sender_id'],
        ['apiKey', 'fcm_api_key'],
        ['appId', 'fcm_app_id'],
        ['authDomain', 'fcm_auth_domain'],
        ['storageBucket', 'fcm_storage_bucket'],
    ];

    let filled = 0;
    for (const [sourceKey, targetField] of mapping) {
        const value = extract(sourceKey);
        if (value) {
            fcmForm[targetField] = value;
            filled++;
        }
    }

    if (filled === 0) {
        fcmSnippetNotice.value = 'Tidak ditemukan properti firebaseConfig (apiKey, projectId, appId, dll.).';
        return;
    }

    fcmSnippetNotice.value = `${filled} field Web Config berhasil diisi otomatis. Tinggal lengkapi VAPID Key lalu simpan.`;
    fcmConfigSnippet.value = '';
};

const submitFcmIntegration = () => {
    fcmForm.post(route('settings.fcm.update'), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            if (fcmForm.fcm_service_account_file || fcmForm.fcm_service_account_json.trim() !== '') {
                hasSavedFcmSa.value = true;
                if (selectedFcmSaPreview.value) {
                    savedFcmSaEmail.value = selectedFcmSaPreview.value;
                }
                fcmForm.fcm_service_account_file = null;
                fcmForm.fcm_service_account_json = '';
                selectedFcmFileName.value = '';
                selectedFcmSaPreview.value = '';
            }
            showIntegrationToast('Konfigurasi Firebase Cloud Messaging (FCM) berhasil disimpan!');
        },
        onError: (errors) => {
            fcmTestResult.value = {
                status: 'error',
                message: Object.values(errors).join(' '),
            };
        },
    });
};

const testFcmConnection = async () => {
    isTestingFcm.value = true;
    fcmTestResult.value = {
        status: 'testing',
        message: 'Memverifikasi kredensial Service Account & mengirim tes push...',
    };
    try {
        const res = await window.axios.post(route('settings.fcm.test'), {
            fcm_service_account_json: fcmForm.fcm_service_account_json,
        });
        fcmTestResult.value = {
            status: 'success',
            message: res.data?.message || 'Koneksi FCM berhasil!',
        };
    } catch (err) {
        fcmTestResult.value = {
            status: 'error',
            message: err.response?.data?.message || err.message || 'Gagal mengetes koneksi FCM.',
        };
    } finally {
        isTestingFcm.value = false;
    }
};
</script>

<template>
    <AdminLayout title="Pengaturan">
        <template #header_tabs>
            <nav class="flex bg-gray-100/80 p-0.5 xl:p-1 rounded-lg xl:rounded-xl border border-gray-200/50 items-center shrink-0" aria-label="Tabs">
                <button 
                    v-for="tab in topTabs"
                    :key="tab.id"
                    @click="currentTopTab = tab.id" 
                    type="button"
                    class="px-2 sm:px-2.5 md:px-3 xl:px-4 py-1 xl:py-1.5 rounded-md xl:rounded-lg font-bold text-[10px] sm:text-[11px] md:text-xs xl:text-sm transition-all flex items-center gap-1"
                    :class="currentTopTab === tab.id ? 'bg-primary text-white shadow-md shadow-primary/30' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50 font-medium'"
                >
                    <i :class="tab.icon" class="text-xs xl:text-base"></i>
                    <span class="hidden sm:inline">{{ tab.label }}</span>
                    <span class="sm:hidden">{{ tab.shortLabel }}</span>
                </button>
            </nav>
        </template>

        <!-- Flash Message -->
        <div v-if="$page.props.flash && $page.props.flash.success" class="max-w-5xl mx-auto bg-green-50 text-green-700 p-4 rounded-xl border border-green-100 flex items-start gap-3 mb-6">
            <i class="ri-checkbox-circle-fill text-xl shrink-0"></i>
            <div>
                <h4 class="font-bold">Berhasil</h4>
                <p class="text-sm mt-0.5">{{ $page.props.flash.success }}</p>
            </div>
        </div>

        <SwipeableTabs v-model="currentTopTab" :tabs="topTabs">
            <!-- TAB: APP (OWNER / PLATFORM UTAMA) -->
            <template v-if="isSuperAdmin" #tabApp>
                <div class="max-w-3xl mx-auto">
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div class="p-5 border-b border-gray-100 bg-gray-50 flex items-center justify-between gap-3">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
                                    <i class="ri-global-line text-xl"></i>
                                </div>
                                <div>
                                    <div class="flex items-center gap-2">
                                        <h3 class="font-bold text-dark text-lg leading-tight">Informasi Aplikasi Utama</h3>
                                        <span class="px-2 py-0.5 text-[11px] font-bold bg-primary/10 text-primary rounded-md">Owner / Agregator</span>
                                    </div>
                                    <p class="text-xs text-gray-500 mt-0.5">Atur nama aplikasi, tagline, dan tema warna utama yang tampil di Beranda/Welcome dan Halaman Login.</p>
                                </div>
                            </div>
                        </div>

                        <form @submit.prevent="submitApp" class="p-5 md:p-6 space-y-6">
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Nama Aplikasi Utama <span class="text-red-500">*</span></label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-apps-2-line"></i>
                                        </span>
                                        <input v-model="appForm.name" type="text" class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm font-semibold" placeholder="Contoh: Jepara Cargo Network" required>
                                    </div>
                                    <p class="text-xs text-gray-500">Nama ini akan menjadi judul utama aplikasi di halaman Welcome dan Login.</p>
                                    <InputError class="mt-1" :message="appForm.errors.name" />
                                </div>

                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Tagline / Slogan Utama</label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-chat-quote-line"></i>
                                        </span>
                                        <input v-model="appForm.tagline" type="text" class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Contoh: Sistem Ekspedisi & Logistik Terpadu">
                                    </div>
                                    <InputError class="mt-1" :message="appForm.errors.tagline" />
                                </div>

                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Kontak Resmi Platform (CS / WhatsApp)</label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-whatsapp-line"></i>
                                        </span>
                                        <input v-model="appForm.contact" type="text" class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Contoh: 081234567890">
                                    </div>
                                    <InputError class="mt-1" :message="appForm.errors.contact" />
                                </div>

                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Deskripsi Singkat Platform</label>
                                    <textarea v-model="appForm.description" rows="2" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Penjelasan singkat mengenai platform agregator..."></textarea>
                                    <InputError class="mt-1" :message="appForm.errors.description" />
                                </div>

                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Warna Aksen Platform <span class="text-red-500">*</span></label>
                                    <div class="flex items-center gap-4">
                                        <input type="color" v-model="appForm.theme" class="w-12 h-12 rounded cursor-pointer border-0 p-0 bg-transparent">
                                        <input v-model="appForm.theme" type="text" class="flex-1 px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl font-mono text-sm" placeholder="#8B5A2B" required>
                                    </div>
                                    <InputError class="mt-1" :message="appForm.errors.theme" />
                                </div>

                                <div class="space-y-3 md:col-span-2 pt-2 border-t border-gray-100">
                                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                        <div>
                                            <label class="text-sm font-bold text-gray-700 flex items-center gap-2">
                                                <i class="ri-android-fill text-emerald-600"></i>
                                                Distribusi File APK Android
                                            </label>
                                            <p class="text-xs text-gray-500 mt-0.5">Unggah file <code>.apk</code> ke server agar saat tombol <strong>Download APK</strong> diklik, unduhan langsung berjalan dan user tetap di halaman yang sama.</p>
                                        </div>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold shrink-0 self-start sm:self-center"
                                            :class="apkStatus.active_source === 'uploaded_file' || apkStatus.active_source === 'builtin_file' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-amber-50 text-amber-700 border border-amber-200'">
                                            <span class="w-1.5 h-1.5 rounded-full" :class="apkStatus.active_source === 'uploaded_file' || apkStatus.active_source === 'builtin_file' ? 'bg-emerald-500' : 'bg-amber-500'"></span>
                                            {{ apkSourceLabel }}
                                        </span>
                                    </div>

                                    <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 space-y-3">
                                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                            <div class="text-xs text-gray-600 space-y-1">
                                                <div v-if="apkStatus.file_size_label" class="font-semibold text-gray-800 flex items-center gap-1.5">
                                                    <i class="ri-file-zip-line text-primary"></i>
                                                    <span>{{ apkStatus.has_uploaded_apk ? 'File APK Upload Server' : 'File APK Bawaan Repo' }}</span>
                                                    <span class="text-gray-400">•</span>
                                                    <span>{{ apkStatus.file_size_label }}</span>
                                                </div>
                                                <div v-if="apkStatus.updated_at" class="text-[11px] text-gray-500">
                                                    Terakhir diperbarui: {{ apkStatus.updated_at }}
                                                </div>
                                                <div v-if="!apkStatus.file_size_label" class="text-gray-500">
                                                    Belum ada file APK lokal di server. Unggah file <code>.apk</code> di sini.
                                                </div>
                                            </div>

                                            <div class="flex flex-wrap items-center gap-2">
                                                <input ref="apkFileInput" type="file" accept=".apk,application/vnd.android.package-archive" class="hidden" @change="handleApkUpload">
                                                <button type="button" @click="triggerApkPicker" :disabled="isUploadingApk" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition-all flex items-center gap-1.5 disabled:opacity-60">
                                                    <i class="ri-upload-cloud-2-line"></i>
                                                    {{ isUploadingApk ? `Mengunggah ${apkUploadProgress}%...` : (apkStatus.has_uploaded_apk ? 'Ganti File APK' : 'Upload File APK (.apk)') }}
                                                </button>
                                                <button v-if="apkStatus.has_uploaded_apk" type="button" @click="deleteUploadedApk" :disabled="isDeletingApk || isUploadingApk" class="px-3 py-2 rounded-xl bg-red-50 hover:bg-red-100 text-red-600 border border-red-200 text-xs font-bold transition-all flex items-center gap-1 disabled:opacity-60">
                                                    <i class="ri-delete-bin-line"></i>
                                                    Hapus
                                                </button>
                                                <a :href="route('download.apk')" download="JeparaCargo-Driver.apk" class="px-3 py-2 rounded-xl bg-white hover:bg-gray-100 text-gray-700 border border-gray-200 text-xs font-bold transition-all flex items-center gap-1">
                                                    <i class="ri-download-2-line"></i>
                                                    Tes Download
                                                </a>
                                            </div>
                                        </div>

                                        <div v-if="isUploadingApk" class="w-full bg-gray-200 rounded-full h-2 overflow-hidden">
                                            <div class="bg-emerald-600 h-2 transition-all duration-200" :style="{ width: `${apkUploadProgress}%` }"></div>
                                        </div>

                                        <div v-if="apkNotice" class="p-2.5 rounded-lg text-xs font-semibold flex items-center gap-2" :class="apkNotice.type === 'error' ? 'bg-red-50 text-red-700 border border-red-200' : 'bg-emerald-50 text-emerald-700 border border-emerald-200'">
                                            <i :class="apkNotice.type === 'error' ? 'ri-error-warning-fill' : 'ri-checkbox-circle-fill'"></i>
                                            <span>{{ apkNotice.message }}</span>
                                        </div>
                                    </div>

                                    <div class="space-y-1.5">
                                        <label class="text-xs font-bold text-gray-600">Atau Link Eksternal / Kustom Download APK (Opsional)</label>
                                        <div class="relative">
                                            <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                                <i class="ri-link"></i>
                                            </span>
                                            <input v-model="appForm.apk_url" type="text" class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Kosongkan untuk memakai file APK yang diunggah ke server">
                                        </div>
                                        <p class="text-xs text-gray-500">Isi hanya jika ingin mengarahkan tombol ke URL luar (misalnya GitHub Releases atau S3/R2). Jika dikosongkan, tombol memakai file APK dari server (<code>/download-apk</code>).</p>
                                        <InputError class="mt-1" :message="appForm.errors.apk_url" />
                                    </div>
                                </div>
                            </div>

                            <div class="pt-6 border-t border-gray-100 flex justify-end">
                                <button type="submit" class="px-6 py-2.5 bg-primary text-white font-bold rounded-xl hover:bg-primary/90 hover:shadow-lg hover:shadow-primary/20 transition-all flex items-center gap-2" :disabled="appForm.processing">
                                    <i class="ri-save-3-line"></i>
                                    {{ appForm.processing ? 'Menyimpan...' : 'Simpan Informasi Aplikasi' }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </template>

            <!-- TAB: COMPANY (KHUSUS ADMIN EKSPEDISI) -->
            <template v-if="!isSuperAdmin" #tabCompany>
                <div class="max-w-3xl mx-auto">
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div class="p-5 border-b border-gray-100 bg-gray-50 flex flex-col md:flex-row items-start md:items-center justify-between gap-3 flex-wrap">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
                                    <i class="ri-building-4-fill text-xl"></i>
                                </div>
                                <div>
                                    <div class="flex items-center gap-2">
                                        <h3 class="font-bold text-dark text-lg leading-tight">Informasi Perusahaan</h3>
                                        <span v-if="$page.props.auth?.is_super_admin" class="px-2 py-0.5 text-[11px] font-bold bg-slate-800 text-white rounded-md">
                                            Admin Pusat
                                        </span>
                                        <span v-else-if="$page.props.auth?.user?.expedition" class="px-2 py-0.5 text-[11px] font-bold bg-primary/10 text-primary rounded-md">
                                            {{ $page.props.auth.user.expedition.name }}
                                        </span>
                                    </div>
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        {{ $page.props.auth?.is_super_admin ? 'Atur nama dan identitas utama aplikasi pusat.' : 'Atur identitas, nama, resi, dan tema khusus ekspedisi Anda.' }}
                                    </p>
                                </div>
                            </div>
                            
                            <!-- Internal Company Tabs -->
                            <nav class="flex bg-gray-200/50 p-1 rounded-xl items-center shrink-0" aria-label="Tabs">
                                <button 
                                    v-for="tab in companyInnerTabs"
                                    :key="tab.id"
                                    @click="activeCompanyTab = tab.id" 
                                    type="button"
                                    class="px-4 py-2 rounded-lg font-bold text-sm transition-all flex items-center gap-1.5"
                                    :class="activeCompanyTab === tab.id ? 'bg-white text-primary shadow-sm' : 'text-gray-500 hover:text-gray-700'"
                                >
                                    <i :class="tab.icon"></i>
                                    <span>{{ tab.label }}</span>
                                </button>
                            </nav>
                        </div>
                        
                        <form @submit.prevent="submitCompany" class="p-5 md:p-6 space-y-6">
                            <!-- Inner Tabs Content for Company -->
                            <div v-show="activeCompanyTab === 'data'" class="grid grid-cols-1 md:grid-cols-2 gap-6 mt-4">
                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Nama Perusahaan <span class="text-red-500">*</span></label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-store-2-line"></i>
                                        </span>
                                        <input v-model="companyForm.name" type="text" class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Contoh: Galang Furniture Cargo" required>
                                    </div>
                                    <InputError class="mt-1" :message="companyForm.errors.name" />
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-sm font-bold text-gray-700">Nomor Kontak / WA <span class="text-red-500">*</span></label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-whatsapp-line"></i>
                                        </span>
                                        <input v-model="companyForm.contact" type="text" class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Contoh: 08123456789" required>
                                    </div>
                                    <InputError class="mt-1" :message="companyForm.errors.contact" />
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-sm font-bold text-gray-700">Kode Resi 3 Huruf <span class="text-red-500">*</span></label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-barcode-box-line"></i>
                                        </span>
                                        <input v-model="companyForm.receipt_code" type="text" maxlength="4" class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm uppercase" placeholder="Contoh: GLG" required>
                                    </div>
                                    <p class="text-xs text-gray-500">Awalan untuk nomor resi (Contoh: GLG001).</p>
                                    <InputError class="mt-1" :message="companyForm.errors.receipt_code" />
                                </div>

                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Slogan / Tagline (Opsional)</label>
                                    <input v-model="companyForm.tagline" type="text" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Contoh: Solusi Pengiriman Furniture Terbaik">
                                    <InputError class="mt-1" :message="companyForm.errors.tagline" />
                                </div>

                                <div class="space-y-1.5 md:col-span-2">
                                    <label class="text-sm font-bold text-gray-700">Alamat Kantor <span class="text-red-500">*</span></label>
                                    <textarea v-model="companyForm.address" rows="3" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm" placeholder="Masukkan alamat lengkap kantor operasional" required></textarea>
                                    <InputError class="mt-1" :message="companyForm.errors.address" />
                                </div>
                            </div>

                            <div v-show="activeCompanyTab === 'style'" class="mt-4">
                                <div class="space-y-3">
                                    <label class="text-sm font-bold text-gray-700">Warna Tema Aplikasi <span class="text-red-500">*</span></label>
                                    <p class="text-xs text-gray-500 mb-3">Pilih warna utama yang merepresentasikan brand perusahaan Anda. Warna ini akan diterapkan pada tombol dan elemen aplikasi setelah disimpan.</p>
                                    
                                    <div class="flex items-center gap-4">
                                        <input type="color" v-model="companyForm.theme" class="w-14 h-14 rounded cursor-pointer border-0 p-0 bg-transparent">
                                        
                                        <div class="flex-1">
                                            <input v-model="companyForm.theme" type="text" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm font-mono" placeholder="#8B5A2B" required>
                                        </div>
                                    </div>
                                    <InputError class="mt-1" :message="companyForm.errors.theme" />
                                </div>
                            </div>

                            <div class="pt-6 mt-6 border-t border-gray-100 flex justify-end">
                                <button type="submit" class="px-6 py-2.5 bg-primary text-white font-bold rounded-xl hover:bg-primary/90 hover:shadow-lg hover:shadow-primary/20 transition-all flex items-center gap-2" :disabled="companyForm.processing">
                                    <i class="ri-save-3-line"></i>
                                    {{ companyForm.processing ? 'Menyimpan...' : 'Simpan Perubahan' }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </template>

            <!-- TAB: USERS -->
            <template #tabUsers>
                <div class="max-w-5xl mx-auto space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <h2 class="text-2xl font-bold text-dark flex items-center gap-2">
                                <span>{{ isSuperAdmin ? 'Pengguna Sistem' : 'Staf & Supir Ekspedisi' }}</span>
                                <span class="text-xs px-2.5 py-0.5 rounded-full font-bold bg-primary/10 text-primary">
                                    {{ filteredUsers.length }} Pengguna
                                </span>
                            </h2>
                            <p class="text-gray-500 text-sm mt-0.5">
                                {{ isSuperAdmin ? 'Kelola akun Super Admin, Admin Ekspedisi, dan Staf di semua cabang.' : 'Kelola akun operasional, supir, dan staf gudang internal Anda.' }}
                            </p>
                        </div>
                        
                        <div class="flex items-center gap-2 shrink-0">
                            <!-- Filter Ekspedisi (Hanya Super Admin) -->
                            <div v-if="isSuperAdmin && expeditions.length > 0" class="relative">
                                <select 
                                    v-model="selectedExpeditionFilter" 
                                    class="text-xs font-semibold bg-white border border-gray-200 rounded-xl px-3 py-2 pr-8 focus:ring-2 focus:ring-primary/20 focus:border-primary shadow-sm"
                                >
                                    <option value="ALL">Semua Ekspedisi & Pusat</option>
                                    <option value="PLATFORM">Khusus Agregator Pusat</option>
                                    <option v-for="exp in expeditions" :key="exp.id" :value="exp.id">
                                        {{ exp.name }}
                                    </option>
                                </select>
                            </div>

                            <button @click="openUserModal()" class="bg-primary text-white px-4 py-2 rounded-xl font-bold hover:bg-primary/90 transition shadow-sm shadow-primary/20 flex items-center gap-2 text-sm">
                                <i class="ri-user-add-line"></i> Tambah Pengguna
                            </button>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse">
                                <thead>
                                    <tr class="bg-gray-50/80 border-b border-gray-100 text-xs font-bold text-gray-500 uppercase tracking-wider">
                                        <th class="p-4">Nama Pengguna</th>
                                        <th class="p-4">Kontak / Email</th>
                                        <th class="p-4" v-if="isSuperAdmin">Ekspedisi</th>
                                        <th class="p-4">Peran (Role)</th>
                                        <th class="p-4">Penempatan</th>
                                        <th class="p-4 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 text-sm">
                                    <tr v-for="user in filteredUsers" :key="user.id" class="hover:bg-gray-50/60 transition">
                                        <td class="p-4">
                                            <div class="flex items-center gap-3">
                                                <div class="w-9 h-9 rounded-xl bg-primary/10 text-primary flex items-center justify-center font-bold text-xs shrink-0 shadow-sm">
                                                    {{ user.name.substring(0, 2).toUpperCase() }}
                                                </div>
                                                <div>
                                                    <span class="font-bold text-dark block leading-snug">{{ user.name }}</span>
                                                    <span v-if="user.phone" class="text-xs text-gray-400 flex items-center gap-1 mt-0.5">
                                                        <i class="ri-whatsapp-line text-green-500"></i> {{ user.phone }}
                                                    </span>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="p-4 text-gray-600 font-mono text-xs">{{ user.email }}</td>
                                        
                                        <!-- Ekspedisi Badge (Hanya tampil untuk Super Admin) -->
                                        <td class="p-4" v-if="isSuperAdmin">
                                            <span v-if="!user.expedition_id" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-md text-xs font-bold bg-slate-900 text-white shadow-sm">
                                                <i class="ri-shield-user-line text-[11px]"></i> Pusat
                                            </span>
                                            <span v-else class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-md text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200">
                                                <i class="ri-building-line text-[11px]"></i> {{ user.expedition ? user.expedition.name : 'Ekspedisi #' + user.expedition_id }}
                                            </span>
                                        </td>

                                        <!-- Role Badge -->
                                        <td class="p-4">
                                            <span v-if="!user.expedition_id && user.role === 'ADMIN'" class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold bg-purple-100 text-purple-700">
                                                Super Admin
                                            </span>
                                            <span v-else-if="user.role === 'ADMIN'" class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold bg-blue-100 text-blue-700">
                                                Admin Ekspedisi
                                            </span>
                                            <span v-else-if="user.role === 'DRIVER_PICKUP'" class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold bg-emerald-100 text-emerald-700">
                                                Supir Pickup
                                            </span>
                                            <span v-else-if="user.role === 'DRIVER_LINTAS'" class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold bg-amber-100 text-amber-800">
                                                Supir Lintas
                                            </span>
                                            <span v-else-if="user.role === 'GUDANG'" class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold bg-indigo-100 text-indigo-700">
                                                Staff Gudang
                                            </span>
                                            <span v-else-if="user.role === 'KEUANGAN'" class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold bg-teal-100 text-teal-800">
                                                Staff Keuangan
                                            </span>
                                            <span v-else class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-bold bg-gray-100 text-gray-700">
                                                {{ user.role }}
                                            </span>
                                        </td>

                                        <td class="p-4 text-gray-600 text-xs">
                                            <span v-if="user.warehouse" class="inline-flex items-center gap-1.5 font-medium text-gray-700">
                                                <i class="ri-store-2-line text-gray-400"></i>
                                                <span>{{ user.warehouse.name }}</span>
                                                <span
                                                    class="px-1.5 py-0.5 rounded text-[10px] font-bold"
                                                    :class="user.warehouse.type === 'MAIN' ? 'bg-blue-100 text-blue-700' : 'bg-amber-100 text-amber-800'"
                                                >
                                                    {{ user.warehouse.type === 'MAIN' ? 'Utama' : 'Drop' }}
                                                </span>
                                            </span>
                                            <span v-else class="text-gray-400">-</span>
                                        </td>
                                        
                                        <td class="p-4 text-right space-x-1.5 whitespace-nowrap">
                                            <button @click="openUserModal(user)" class="w-8 h-8 rounded-lg bg-gray-100 text-gray-600 hover:bg-primary/10 hover:text-primary inline-flex items-center justify-center transition" title="Edit Pengguna">
                                                <i class="ri-edit-line"></i>
                                            </button>
                                            <button @click="deleteUser(user)" class="w-8 h-8 rounded-lg bg-gray-100 text-gray-600 hover:bg-red-50 hover:text-red-500 inline-flex items-center justify-center transition" title="Hapus Pengguna">
                                                <i class="ri-delete-bin-line"></i>
                                            </button>
                                        </td>
                                    </tr>
                                    <tr v-if="filteredUsers.length === 0">
                                        <td :colspan="isSuperAdmin ? 6 : 5" class="p-12 text-center text-gray-400">
                                            <i class="ri-user-search-line text-3xl block mb-2 opacity-50"></i>
                                            Belum ada pengguna yang sesuai dengan filter.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </template>

            <!-- TAB: WAREHOUSES (KHUSUS OPERASIONAL EKSPEDISI) -->
            <template v-if="!isSuperAdmin" #tabWarehouses>
                <div class="max-w-5xl mx-auto">
                    <div class="flex justify-between items-center mb-6">
                        <div>
                            <h2 class="text-2xl font-bold text-dark">Gudang Cabang</h2>
                            <p class="text-gray-500 text-sm mt-1">Kelola daftar gudang drop atau cabang operasional.</p>
                        </div>
                        <button @click="openWarehouseModal()" class="bg-primary text-white px-4 py-2 rounded-xl font-bold hover:bg-primary/90 transition shadow-sm flex items-center gap-2">
                            <i class="ri-store-2-line"></i> Tambah Gudang
                        </button>
                    </div>

                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse">
                                <thead>
                                    <tr class="bg-gray-50 border-b border-gray-100 text-sm text-gray-500">
                                        <th class="p-4 font-semibold">Nama Gudang</th>
                                        <th class="p-4 font-semibold">Kota / Wilayah</th>
                                        <th class="p-4 font-semibold">Kontak</th>
                                        <th class="p-4 font-semibold text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="w in warehouses" :key="w.id" class="hover:bg-gray-50/50 transition">
                                        <td class="p-4">
                                            <div class="flex items-center gap-3">
                                                <div class="w-8 h-8 rounded-full bg-primary/10 text-primary flex items-center justify-center font-bold text-lg shrink-0">
                                                    <i class="ri-store-2-fill"></i>
                                                </div>
                                                <div>
                                                    <div class="flex items-center gap-2">
                                                        <span class="font-bold text-dark">{{ w.name }}</span>
                                                        <span
                                                            class="px-2 py-0.5 rounded-md text-[10px] font-extrabold uppercase"
                                                            :class="w.type === 'MAIN' ? 'bg-blue-100 text-blue-700' : 'bg-amber-100 text-amber-800'"
                                                        >
                                                            {{ w.type === 'MAIN' ? 'Gudang Utama' : 'Gudang Drop' }}
                                                        </span>
                                                    </div>
                                                    <span class="text-xs text-gray-500">{{ w.address || 'Alamat tidak tersedia' }}</span>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="p-4 text-gray-600 font-medium">{{ w.city }}</td>
                                        <td class="p-4 text-gray-600">{{ w.phone || '-' }}</td>
                                        <td class="p-4 text-right space-x-2">
                                            <button @click="openWarehouseModal(w)" class="w-8 h-8 rounded-lg bg-gray-100 text-gray-600 hover:bg-primary/10 hover:text-primary inline-flex items-center justify-center transition">
                                                <i class="ri-edit-line"></i>
                                            </button>
                                            <button @click="deleteWarehouse(w)" class="w-8 h-8 rounded-lg bg-gray-100 text-gray-600 hover:bg-red-50 hover:text-red-500 inline-flex items-center justify-center transition">
                                                <i class="ri-delete-bin-line"></i>
                                            </button>
                                        </td>
                                    </tr>
                                    <tr v-if="warehouses.length === 0">
                                        <td colspan="4" class="p-8 text-center text-gray-500">
                                            Belum ada gudang terdaftar.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </template>

            <!-- TAB: INTEGRASI REAL-TIME (KHUSUS SUPER ADMIN) -->
            <template v-if="isSuperAdmin" #tabIntegrasi>
                <div class="max-w-4xl mx-auto space-y-6">

                    <!-- Banner Header Integrasi -->
                    <div class="bg-gradient-to-br from-slate-900 via-sky-950 to-slate-900 text-white rounded-2xl p-6 shadow-sm border border-slate-700/60 relative overflow-hidden">
                        <div class="absolute -right-8 -bottom-8 w-56 h-56 bg-sky-500/20 rounded-full blur-3xl pointer-events-none"></div>
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 relative z-10">
                            <div>
                                <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white/10 text-sky-300 text-xs font-mono font-bold mb-2">
                                    <i class="ri-broadcast-line animate-pulse"></i> Real-time WebSockets & Live Dispatcher
                                </div>
                                <h3 class="font-black text-xl text-white tracking-tight">Integrasi Real-time & WebSocket</h3>
                                <p class="text-xs sm:text-sm text-gray-300 mt-1 max-w-xl leading-relaxed">
                                    Aktifkan koneksi dua arah instan untuk sinkronisasi Handshake Supir, pemantauan Live GPS armada di peta, dan status resi tanpa perlu refresh halaman.
                                </p>
                            </div>
                            <div class="shrink-0 flex flex-col items-start sm:items-end gap-2">
                                <span class="px-3 py-1.5 rounded-xl bg-white/10 text-xs font-mono border border-white/10 flex items-center gap-2"
                                      :class="connectionState === 'connected' ? 'text-emerald-300 border-emerald-500/30' : (connectionState === 'connecting' ? 'text-amber-300 border-amber-500/30' : 'text-gray-300')">
                                    <span class="w-2 h-2 rounded-full"
                                          :class="connectionState === 'connected' ? 'bg-emerald-400 animate-ping' : (connectionState === 'connecting' ? 'bg-amber-400 animate-pulse' : 'bg-gray-400')"></span>
                                    <span>Status: <strong class="uppercase">{{ connectionState }}</strong></span>
                                </span>
                                <span class="text-[11px] text-gray-400 font-mono">
                                    Driver Aktif: <strong class="text-white uppercase">{{ integrationForm.driver }}</strong>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Notifikasi / Toast Integrasi -->
                    <div v-if="integrationToast" class="p-4 rounded-xl border flex items-center justify-between gap-3 text-xs font-medium shadow-sm transition-all"
                         :class="integrationToast.type === 'success' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-red-50 text-red-800 border-red-200'">
                        <div class="flex items-center gap-2">
                            <i class="ri-checkbox-circle-fill text-emerald-600 text-base"></i>
                            <span>{{ integrationToast.message }}</span>
                        </div>
                        <button @click="integrationToast = null" class="text-gray-400 hover:text-gray-600">
                            <i class="ri-close-line"></i>
                        </button>
                    </div>

                    <!-- Pemilihan Layanan Broadcaster (Driver Toggle) -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-4">
                        <div class="border-b border-gray-100 pb-3">
                            <h4 class="font-bold text-dark text-base">Pilih Layanan WebSocket</h4>
                            <p class="text-xs text-gray-500 mt-0.5">Pilih penyedia jaringan real-time yang sesuai dengan infrastruktur operasional Anda.</p>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 pt-2">
                            <!-- Option 1: Pusher Channels -->
                            <div 
                                @click="integrationForm.driver = 'pusher'"
                                class="p-4 rounded-2xl border-2 transition-all cursor-pointer relative flex flex-col justify-between"
                                :class="integrationForm.driver === 'pusher' ? 'border-primary bg-primary/5 shadow-md shadow-primary/10' : 'border-gray-200/70 hover:border-gray-300 bg-white'"
                            >
                                <div class="space-y-2">
                                    <div class="flex items-center justify-between">
                                        <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center text-xl">
                                            <i class="ri-cloud-line"></i>
                                        </div>
                                        <span v-if="integrationForm.driver === 'pusher'" class="w-5 h-5 rounded-full bg-primary text-white flex items-center justify-center text-xs">
                                            <i class="ri-check-line"></i>
                                        </span>
                                    </div>
                                    <h5 class="font-bold text-dark text-sm">Pusher Channels</h5>
                                    <p class="text-xs text-gray-500 leading-relaxed">
                                        Layanan Cloud SaaS resmi tanpa setup daemon. Siap pakai dengan latency rendah di server Singapura (ap1).
                                    </p>
                                </div>
                                <span class="inline-block mt-3 px-2 py-0.5 rounded text-[10px] font-bold bg-indigo-100 text-indigo-800 self-start">Rekomendasi Cepat</span>
                            </div>

                            <!-- Option 2: Laravel Reverb -->
                            <div 
                                @click="integrationForm.driver = 'reverb'"
                                class="p-4 rounded-2xl border-2 transition-all cursor-pointer relative flex flex-col justify-between"
                                :class="integrationForm.driver === 'reverb' ? 'border-primary bg-primary/5 shadow-md shadow-primary/10' : 'border-gray-200/70 hover:border-gray-300 bg-white'"
                            >
                                <div class="space-y-2">
                                    <div class="flex items-center justify-between">
                                        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-xl">
                                            <i class="ri-server-line"></i>
                                        </div>
                                        <span v-if="integrationForm.driver === 'reverb'" class="w-5 h-5 rounded-full bg-primary text-white flex items-center justify-center text-xs">
                                            <i class="ri-check-line"></i>
                                        </span>
                                    </div>
                                    <h5 class="font-bold text-dark text-sm">Laravel Reverb</h5>
                                    <p class="text-xs text-gray-500 leading-relaxed">
                                        WebSocket Mandiri (Self-Hosted) di server VPS Anda. Gratis tanpa batas koneksi serentak (high-traffic).
                                    </p>
                                </div>
                                <span class="inline-block mt-3 px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800 self-start">Skalabilitas Tinggi</span>
                            </div>

                            <!-- Option 3: Nonaktif / Log Mode -->
                            <div 
                                @click="integrationForm.driver = 'log'"
                                class="p-4 rounded-2xl border-2 transition-all cursor-pointer relative flex flex-col justify-between"
                                :class="integrationForm.driver === 'log' ? 'border-primary bg-primary/5 shadow-md shadow-primary/10' : 'border-gray-200/70 hover:border-gray-300 bg-white'"
                            >
                                <div class="space-y-2">
                                    <div class="flex items-center justify-between">
                                        <div class="w-10 h-10 rounded-xl bg-gray-100 text-gray-600 flex items-center justify-center text-xl">
                                            <i class="ri-file-text-line"></i>
                                        </div>
                                        <span v-if="integrationForm.driver === 'log'" class="w-5 h-5 rounded-full bg-primary text-white flex items-center justify-center text-xs">
                                            <i class="ri-check-line"></i>
                                        </span>
                                    </div>
                                    <h5 class="font-bold text-dark text-sm">Nonaktif (Log Saja)</h5>
                                    <p class="text-xs text-gray-500 leading-relaxed">
                                        Event real-time hanya ditulis ke file log lokal. Matikan socket jika sedang dalam pemeliharaan.
                                    </p>
                                </div>
                                <span class="inline-block mt-3 px-2 py-0.5 rounded text-[10px] font-bold bg-gray-100 text-gray-700 self-start">Mode Standar</span>
                            </div>
                        </div>
                    </div>

                    <!-- Form Kredensial Pusher Channels -->
                    <div v-if="integrationForm.driver === 'pusher'" class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-5">
                        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                            <div class="flex items-center gap-3">
                                <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center text-lg">
                                    <i class="ri-key-2-line"></i>
                                </div>
                                <div>
                                    <h4 class="font-bold text-dark text-base">Kredensial Pusher Channels</h4>
                                    <p class="text-xs text-gray-500">Dapatkan kredensial gratis di <a href="https://dashboard.pusher.com" target="_blank" class="text-primary underline font-medium">dashboard.pusher.com</a></p>
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">App ID <span class="text-red-500">*</span></label>
                                <input v-model="integrationForm.pusher_app_id" type="text" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="Contoh: 1948291">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">App Key <span class="text-red-500">*</span></label>
                                <input v-model="integrationForm.pusher_app_key" type="text" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="Contoh: 8a48b9c1d0e...">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">App Secret <span class="text-red-500">*</span></label>
                                <input v-model="integrationForm.pusher_app_secret" type="password" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="••••••••••••••••">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">Cluster</label>
                                <input v-model="integrationForm.pusher_app_cluster" type="text" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="ap1 (Singapore / Indonesia)">
                            </div>
                        </div>
                    </div>

                    <!-- Form Kredensial Laravel Reverb -->
                    <div v-if="integrationForm.driver === 'reverb'" class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-5">
                        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                            <div class="flex items-center gap-3">
                                <div class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-lg">
                                    <i class="ri-server-line"></i>
                                </div>
                                <div>
                                    <h4 class="font-bold text-dark text-base">Konfigurasi Laravel Reverb Server</h4>
                                    <p class="text-xs text-gray-500">Jalankan <code class="px-1.5 py-0.5 bg-gray-100 rounded text-gray-700 font-mono">php artisan reverb:start</code> di server host.</p>
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">App ID <span class="text-red-500">*</span></label>
                                <input v-model="integrationForm.reverb_app_id" type="text" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="100001">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">App Key <span class="text-red-500">*</span></label>
                                <input v-model="integrationForm.reverb_app_key" type="text" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="reverb-key-xyz">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">App Secret <span class="text-red-500">*</span></label>
                                <input v-model="integrationForm.reverb_app_secret" type="password" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="••••••••••••••••">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">Host Server</label>
                                <input v-model="integrationForm.reverb_host" type="text" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="localhost atau domain.com">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">Port WebSocket</label>
                                <input v-model="integrationForm.reverb_port" type="text" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" placeholder="8080">
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">Protokol Skema</label>
                                <select v-model="integrationForm.reverb_scheme" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-semibold focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <option value="https">HTTPS / WSS (Secure)</option>
                                    <option value="http">HTTP / WS (Development)</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Kotak Uji Coba Koneksi & Tombol Simpan -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-4">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-gray-100 pb-4">
                            <div>
                                <h4 class="font-bold text-dark text-base">Uji Coba & Verifikasi Koneksi</h4>
                                <p class="text-xs text-gray-500 mt-0.5">Kirimkan broadcast sinyal tes dari server ke browser untuk memvalidasi konfigurasi socket.</p>
                            </div>

                            <button 
                                type="button" 
                                @click="testBroadcastConnection" 
                                :disabled="isTestingBroadcast || integrationForm.driver === 'log'"
                                class="px-4 py-2.5 rounded-xl font-bold text-xs transition-all flex items-center justify-center gap-2 shadow-sm"
                                :class="integrationForm.driver === 'log' ? 'bg-gray-100 text-gray-400 cursor-not-allowed' : 'bg-sky-50 text-sky-700 hover:bg-sky-100 border border-sky-200'"
                            >
                                <i :class="isTestingBroadcast ? 'ri-loader-4-line animate-spin text-sky-600' : 'ri-radar-line text-sky-600'"></i>
                                <span>{{ isTestingBroadcast ? 'Menguji Sinyal...' : 'Tes Koneksi Real-time' }}</span>
                            </button>
                        </div>

                        <!-- Feedback Hasil Tes -->
                        <div v-if="broadcastTestResult" class="p-4 rounded-xl border text-xs font-medium space-y-1.5"
                             :class="{
                                'bg-sky-50 text-sky-800 border-sky-200': broadcastTestResult.status === 'testing',
                                'bg-emerald-50 text-emerald-800 border-emerald-200': broadcastTestResult.status === 'success',
                                'bg-amber-50 text-amber-800 border-amber-200': broadcastTestResult.status === 'warning',
                                'bg-red-50 text-red-800 border-red-200': broadcastTestResult.status === 'error',
                             }">
                            <div class="flex items-center gap-2 font-bold">
                                <i v-if="broadcastTestResult.status === 'testing'" class="ri-loader-4-line animate-spin text-sky-600 text-base"></i>
                                <i v-else-if="broadcastTestResult.status === 'success'" class="ri-checkbox-circle-fill text-emerald-600 text-base"></i>
                                <i v-else-if="broadcastTestResult.status === 'warning'" class="ri-alert-line text-amber-600 text-base"></i>
                                <i v-else class="ri-close-circle-fill text-red-600 text-base"></i>
                                <span>
                                    {{ broadcastTestResult.status === 'success' ? 'Verifikasi Berhasil!' : (broadcastTestResult.status === 'testing' ? 'Memproses Uji Coba...' : 'Perhatian') }}
                                </span>
                            </div>
                            <p class="leading-relaxed pl-6">{{ broadcastTestResult.message }}</p>
                            <p v-if="broadcastTestResult.receivedAt" class="text-[11px] text-emerald-700 pl-6 font-mono">
                                Waktu diterima browser: {{ broadcastTestResult.receivedAt }} WIB
                            </p>
                        </div>

                        <!-- Tombol Submit Simpan -->
                        <div class="pt-2 flex justify-end">
                            <button 
                                type="button" 
                                @click="submitIntegration" 
                                :disabled="integrationForm.processing"
                                class="px-6 py-2.5 bg-primary text-white font-bold rounded-xl hover:bg-primary/90 hover:shadow-lg hover:shadow-primary/20 transition-all flex items-center gap-2 text-sm"
                            >
                                <i :class="integrationForm.processing ? 'ri-loader-4-line animate-spin' : 'ri-save-3-line'"></i>
                                <span>{{ integrationForm.processing ? 'Menyimpan...' : 'Simpan Pengaturan Integrasi' }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- ==========================================
                         INTEGRASI AI (UNIVERSAL AUTOFILL PENERIMA)
                         ========================================== -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-5">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-xl bg-amber-100 text-[#8B5E34] flex items-center justify-center text-xl shrink-0">
                                    <i class="ri-sparkling-2-fill"></i>
                                </div>
                                <div>
                                    <h4 class="font-bold text-dark text-base flex items-center gap-2">
                                        Integrasi AI (Autofill Data Penerima)
                                        <span
                                            class="text-[10px] font-bold px-2 py-0.5 rounded-full"
                                            :class="hasSavedAiKey || aiForm.ai_preset === 'ollama' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-800'"
                                        >
                                            {{ hasSavedAiKey || aiForm.ai_preset === 'ollama' ? 'Siap Dipakai' : 'API Key Belum Diatur' }}
                                        </span>
                                    </h4>
                                    <p class="text-xs text-gray-500 mt-0.5">Mendukung semua provider AI (DeepSeek, Qwen, GLM, Kimi, Gemini, OpenRouter, Groq, OpenAI, Claude, Ollama).</p>
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">Preset Provider AI</label>
                                <select
                                    :value="aiForm.ai_preset"
                                    @change="applyAiPreset($event.target.value)"
                                    class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-semibold focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary"
                                >
                                    <option v-for="(preset, key) in AI_PRESETS" :key="key" :value="key">{{ preset.label }}</option>
                                </select>
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">Format API Adapter</label>
                                <select
                                    v-model="aiForm.ai_adapter"
                                    class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-semibold focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary"
                                >
                                    <option value="openai_compatible">OpenAI-Compatible (/chat/completions)</option>
                                    <option value="gemini">Google Gemini (Native generateContent)</option>
                                    <option value="anthropic">Anthropic Claude (/messages)</option>
                                </select>
                            </div>

                            <div class="space-y-1.5 sm:col-span-2">
                                <label class="text-xs font-bold text-gray-700">Base URL Endpoint</label>
                                <input
                                    v-model="aiForm.ai_base_url"
                                    type="text"
                                    placeholder="https://api.deepseek.com/v1"
                                    class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary"
                                >
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">
                                    Nama Model <span class="text-red-500">*</span>
                                </label>
                                <input
                                    v-model="aiForm.ai_model"
                                    type="text"
                                    placeholder="Contoh: deepseek-chat, qwen-plus, gemini-2.5-flash"
                                    class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary"
                                >
                            </div>

                            <div class="space-y-1.5">
                                <label class="text-xs font-bold text-gray-700">
                                    API Key
                                    <span v-if="hasSavedAiKey" class="text-[10px] font-semibold text-emerald-600 ml-1">(Sudah tersimpan — kosongkan jika tidak diubah)</span>
                                </label>
                                <input
                                    v-model="aiForm.ai_api_key"
                                    type="password"
                                    :placeholder="hasSavedAiKey ? '•••••••••••••••• (tersimpan)' : 'Tempel API Key dari provider...'"
                                    class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary"
                                >
                            </div>
                        </div>

                        <div v-if="aiTestResult" class="p-3.5 rounded-xl border text-xs font-medium"
                             :class="{
                                'bg-sky-50 text-sky-800 border-sky-200': aiTestResult.status === 'testing',
                                'bg-emerald-50 text-emerald-800 border-emerald-200': aiTestResult.status === 'success',
                                'bg-red-50 text-red-800 border-red-200': aiTestResult.status === 'error',
                             }">
                            <div class="flex items-center gap-2 font-bold">
                                <i v-if="aiTestResult.status === 'testing'" class="ri-loader-4-line animate-spin"></i>
                                <i v-else-if="aiTestResult.status === 'success'" class="ri-checkbox-circle-fill text-emerald-600"></i>
                                <i v-else class="ri-close-circle-fill text-red-600"></i>
                                <span>{{ aiTestResult.message }}</span>
                            </div>
                        </div>

                        <div class="pt-2 flex flex-col sm:flex-row justify-between items-center gap-3 border-t border-gray-100">
                            <button
                                type="button"
                                @click="testAiConnection"
                                :disabled="isTestingAi"
                                class="w-full sm:w-auto px-4 py-2.5 rounded-xl font-bold text-xs bg-amber-50 text-[#8B5E34] hover:bg-amber-100 border border-amber-200 transition-all flex items-center justify-center gap-2"
                            >
                                <i :class="isTestingAi ? 'ri-loader-4-line animate-spin' : 'ri-flashlight-line'"></i>
                                <span>{{ isTestingAi ? 'Menguji AI...' : 'Tes Koneksi AI' }}</span>
                            </button>

                            <button
                                type="button"
                                @click="submitAiIntegration"
                                :disabled="aiForm.processing"
                                class="w-full sm:w-auto px-6 py-2.5 bg-[#1F2937] text-white font-bold rounded-xl hover:bg-gray-800 transition-all flex items-center justify-center gap-2 text-sm shadow-sm"
                            >
                                <i :class="aiForm.processing ? 'ri-loader-4-line animate-spin' : 'ri-save-3-line'"></i>
                                <span>{{ aiForm.processing ? 'Menyimpan...' : 'Simpan Pengaturan AI' }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- ==========================================
                         INTEGRASI FIREBASE CLOUD MESSAGING (FCM)
                         ========================================== -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-5">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-xl bg-orange-100 text-orange-600 flex items-center justify-center text-xl shrink-0">
                                    <i class="ri-notification-badge-fill"></i>
                                </div>
                                <div>
                                    <h4 class="font-bold text-dark text-base flex items-center gap-2">
                                        Firebase Cloud Messaging (Push Notification APK &amp; Web)
                                        <span
                                            class="text-[10px] font-bold px-2 py-0.5 rounded-full"
                                            :class="hasSavedFcmSa ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-800'"
                                        >
                                            {{ hasSavedFcmSa ? 'Service Account Aktif' : 'Service Account Belum Diunggah' }}
                                        </span>
                                    </h4>
                                    <p class="text-xs text-gray-500 mt-0.5">Kirim push notifikasi ke HP Supir, Gudang &amp; Admin meski aplikasi sedang ditutup.</p>
                                </div>
                            </div>
                            <button
                                type="button"
                                @click="showFcmGuide = !showFcmGuide"
                                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-orange-200 bg-orange-50/80 hover:bg-orange-100 text-orange-700 text-xs font-bold transition-all shrink-0 self-start sm:self-auto"
                            >
                                <i class="ri-book-open-line"></i>
                                <span>{{ showFcmGuide ? 'Tutup Panduan' : 'Cara Ambil Kredensial' }}</span>
                                <i :class="showFcmGuide ? 'ri-arrow-up-s-line' : 'ri-arrow-down-s-line'"></i>
                            </button>
                        </div>

                        <!-- Panduan Pengambilan Kredensial Firebase -->
                        <div v-if="showFcmGuide" class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3.5 text-xs text-slate-700">
                            <div class="flex items-start justify-between gap-2">
                                <div class="font-bold text-slate-900 flex items-center gap-2">
                                    <i class="ri-firebase-fill text-orange-500 text-base"></i>
                                    <span>Panduan Mengambil Data dari Firebase Console</span>
                                </div>
                                <a
                                    href="https://console.firebase.google.com/"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1 text-[11px] font-bold text-orange-600 hover:text-orange-700 shrink-0"
                                >
                                    <span>Buka Firebase Console</span>
                                    <i class="ri-external-link-line"></i>
                                </a>
                            </div>

                            <ol class="space-y-2 text-[11px] leading-relaxed list-decimal list-inside text-slate-600">
                                <li>
                                    <strong class="text-slate-800">File Service Account JSON (Wajib Server → APK &amp; Web):</strong>
                                    Buka project di Firebase Console → ikon gerigi <strong class="text-slate-800">Project settings</strong> → tab <strong class="text-slate-800">Service accounts</strong> → pilih <strong class="text-slate-800">Firebase Admin SDK</strong> → klik <strong class="text-slate-800">Generate new private key</strong> untuk mengunduh file <code class="bg-white px-1 py-0.5 rounded border border-slate-200">*.json</code>, lalu unggah di langkah 1 di bawah.
                                </li>
                                <li>
                                    <strong class="text-slate-800">Web Config (6 Kolom SDK Web):</strong>
                                    Di <strong class="text-slate-800">Project settings → General</strong> → gulir ke <strong class="text-slate-800">Your apps</strong> → pilih Web App (atau klik <strong class="text-slate-800">Add app → Web (&lt;/&gt;)</strong> jika belum ada) → salin isi <code class="bg-white px-1 py-0.5 rounded border border-slate-200">const firebaseConfig = &#123; ... &#125;</code> lalu gunakan kotak tempel cepat di bawah.
                                </li>
                                <li>
                                    <strong class="text-slate-800">Web Push Certificate (VAPID Public Key):</strong>
                                    Di <strong class="text-slate-800">Project settings → Cloud Messaging</strong> → gulir ke <strong class="text-slate-800">Web configuration → Web Push certificates</strong> → klik <strong class="text-slate-800">Generate key pair</strong> → pakai ikon <strong class="text-slate-800">Copy</strong> pada kolom <em>Key pair</em> lalu tempel ke kolom VAPID Key (hindari ketik manual agar huruf <code class="bg-white px-1 rounded">O</code> dan angka <code class="bg-white px-1 rounded">0</code> tidak tertukar).
                                </li>
                                <li>
                                    <strong class="text-slate-800">Khusus APK Android:</strong>
                                    Pastikan file <code class="bg-white px-1 py-0.5 rounded border border-slate-200">google-services.json</code> (dari <strong class="text-slate-800">Project settings → General → Android app</strong>) sudah diletakkan di <code class="bg-white px-1 py-0.5 rounded border border-slate-200">android/app/google-services.json</code> sebelum build APK.
                                </li>
                            </ol>

                            <!-- Tempel Cepat Snippet firebaseConfig -->
                            <div class="pt-2 border-t border-slate-200/80 space-y-2">
                                <label class="text-[11px] font-bold text-slate-800 block">Tempel Cepat Snippet <code class="bg-white px-1 rounded border border-slate-200">firebaseConfig</code> (Opsional — isi 6 kolom otomatis)</label>
                                <div class="flex flex-col sm:flex-row gap-2">
                                    <textarea
                                        v-model="fcmConfigSnippet"
                                        rows="2"
                                        placeholder='Tempel blok const firebaseConfig = { apiKey: "...", authDomain: "...", projectId: "...", ... }; dari Firebase Console'
                                        class="flex-1 px-3 py-2 bg-white border border-slate-200 rounded-xl text-[11px] font-mono focus:ring-2 focus:ring-primary/20 focus:border-primary"
                                    ></textarea>
                                    <button
                                        type="button"
                                        @click="applyFirebaseConfigSnippet"
                                        class="px-3.5 py-2 rounded-xl bg-slate-800 hover:bg-slate-900 text-white text-xs font-bold transition-all shrink-0 self-start sm:self-stretch flex items-center justify-center gap-1.5"
                                    >
                                        <i class="ri-magic-line"></i>
                                        <span>Isi Otomatis</span>
                                    </button>
                                </div>
                                <p v-if="fcmSnippetNotice" class="text-[11px] font-semibold text-emerald-700">{{ fcmSnippetNotice }}</p>
                            </div>
                        </div>

                        <div class="space-y-4">
                            <!-- Upload Service Account JSON -->
                            <div
                                class="p-4 rounded-xl border space-y-2.5 transition-colors"
                                :class="{
                                    'bg-sky-50/70 border-sky-200': selectedFcmFileName,
                                    'bg-emerald-50/60 border-emerald-200': !selectedFcmFileName && hasSavedFcmSa,
                                    'bg-amber-50/70 border-amber-200': !selectedFcmFileName && !hasSavedFcmSa,
                                }"
                            >
                                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                                    <div class="space-y-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <label class="text-xs font-bold text-gray-800">1. File Service Account JSON (Server Key FCM v1)</label>
                                            <span
                                                v-if="selectedFcmFileName"
                                                class="inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-full bg-sky-100 text-sky-800"
                                            >
                                                <i class="ri-file-add-line"></i>
                                                File Baru Dipilih (Belum Disimpan)
                                            </span>
                                            <span
                                                v-else-if="hasSavedFcmSa"
                                                class="inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700"
                                            >
                                                <i class="ri-checkbox-circle-fill"></i>
                                                Sudah Ada File JSON Tersimpan
                                            </span>
                                            <span
                                                v-else
                                                class="inline-flex items-center gap-1 text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800"
                                            >
                                                <i class="ri-alert-fill"></i>
                                                Masih Kosong (Belum Ada File)
                                            </span>
                                        </div>

                                        <p v-if="selectedFcmFileName" class="text-[11px] text-sky-800">
                                            File dipilih: <code class="bg-white px-1.5 py-0.5 rounded border border-sky-200 font-semibold">{{ selectedFcmFileName }}</code>
                                            <span v-if="selectedFcmSaPreview"> · {{ selectedFcmSaPreview }}</span>
                                            — klik <strong>Simpan Pengaturan FCM</strong> di bawah.
                                        </p>
                                        <p v-else-if="hasSavedFcmSa" class="text-[11px] text-emerald-800">
                                            Service Account aktif di server<span v-if="savedFcmSaEmail">: <code class="bg-white px-1.5 py-0.5 rounded border border-emerald-200">{{ savedFcmSaEmail }}</code></span>
                                            <span v-if="savedFcmSaProjectId"> ({{ savedFcmSaProjectId }})</span>. Biarkan jika tidak ingin mengganti.
                                        </p>
                                        <p v-else class="text-[11px] text-amber-800">
                                            Belum ada file JSON di server. Pilih file <code class="bg-white px-1 rounded border border-amber-200">*-firebase-adminsdk-*.json</code> dari komputer Anda.
                                        </p>
                                    </div>
                                    <label class="cursor-pointer inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-white border border-orange-300 text-orange-700 hover:bg-orange-100 text-xs font-bold transition-all shadow-sm shrink-0 self-start sm:self-center">
                                        <i class="ri-upload-2-line"></i>
                                        <span>{{ selectedFcmFileName || (hasSavedFcmSa ? 'Ganti File JSON' : 'Pilih File JSON') }}</span>
                                        <input type="file" accept=".json,application/json" @change="handleFcmFileChange" class="hidden">
                                    </label>
                                </div>
                            </div>

                            <!-- Web Push & Firebase Config -->
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-gray-700">Project ID</label>
                                    <input v-model="fcmForm.fcm_project_id" type="text" placeholder="contoh: cargo-6400b" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <p class="text-[10px] text-gray-400">Dari <code class="text-gray-500">firebaseConfig.projectId</code> atau otomatis dari file JSON.</p>
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-gray-700">Messaging Sender ID</label>
                                    <input v-model="fcmForm.fcm_messaging_sender_id" type="text" placeholder="contoh: 263022844469" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <p class="text-[10px] text-gray-400">Dari <code class="text-gray-500">firebaseConfig.messagingSenderId</code> (Project settings → General).</p>
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-gray-700">Web API Key</label>
                                    <input v-model="fcmForm.fcm_api_key" type="text" placeholder="contoh: AIzaSy..." class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <p class="text-[10px] text-gray-400">Dari <code class="text-gray-500">firebaseConfig.apiKey</code> (Project settings → General → Your apps Web).</p>
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-gray-700">Web App ID</label>
                                    <input v-model="fcmForm.fcm_app_id" type="text" placeholder="contoh: 1:263022844469:web:..." class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <p class="text-[10px] text-gray-400">Dari <code class="text-gray-500">firebaseConfig.appId</code> (kode <code class="text-gray-500">:web:</code>, bukan <code class="text-gray-500">:android:</code>).</p>
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-gray-700">Auth Domain</label>
                                    <input v-model="fcmForm.fcm_auth_domain" type="text" placeholder="contoh: cargo-6400b.firebaseapp.com" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <p class="text-[10px] text-gray-400">Dari <code class="text-gray-500">firebaseConfig.authDomain</code>.</p>
                                </div>

                                <div class="space-y-1.5">
                                    <label class="text-xs font-bold text-gray-700">Storage Bucket</label>
                                    <input v-model="fcmForm.fcm_storage_bucket" type="text" placeholder="contoh: cargo-6400b.firebasestorage.app" class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <p class="text-[10px] text-gray-400">Dari <code class="text-gray-500">firebaseConfig.storageBucket</code>.</p>
                                </div>

                                <div class="space-y-1.5 sm:col-span-2">
                                    <label class="text-xs font-bold text-gray-700">Web Push Certificate (VAPID Public Key)</label>
                                    <input v-model="fcmForm.fcm_vapid_key" type="text" placeholder="contoh: BE2R2kb2PcOnXGET..." class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    <p class="text-[10px] text-gray-400">Dari <strong class="text-gray-500">Project settings → Cloud Messaging → Web Push certificates → Key pair</strong>.</p>
                                </div>
                            </div>
                        </div>

                        <div v-if="fcmTestResult" class="p-3.5 rounded-xl border text-xs font-medium"
                             :class="{
                                'bg-sky-50 text-sky-800 border-sky-200': fcmTestResult.status === 'testing',
                                'bg-emerald-50 text-emerald-800 border-emerald-200': fcmTestResult.status === 'success',
                                'bg-red-50 text-red-800 border-red-200': fcmTestResult.status === 'error',
                             }">
                            <div class="flex items-center gap-2 font-bold">
                                <i v-if="fcmTestResult.status === 'testing'" class="ri-loader-4-line animate-spin"></i>
                                <i v-else-if="fcmTestResult.status === 'success'" class="ri-checkbox-circle-fill text-emerald-600"></i>
                                <i v-else class="ri-close-circle-fill text-red-600"></i>
                                <span>{{ fcmTestResult.message }}</span>
                            </div>
                        </div>

                        <div class="pt-2 flex flex-col sm:flex-row justify-between items-center gap-3 border-t border-gray-100">
                            <button
                                type="button"
                                @click="testFcmConnection"
                                :disabled="isTestingFcm"
                                class="w-full sm:w-auto px-4 py-2.5 rounded-xl font-bold text-xs bg-orange-50 text-orange-700 hover:bg-orange-100 border border-orange-200 transition-all flex items-center justify-center gap-2"
                            >
                                <i :class="isTestingFcm ? 'ri-loader-4-line animate-spin' : 'ri-send-plane-fill'"></i>
                                <span>{{ isTestingFcm ? 'Menguji FCM...' : 'Tes Push Notification' }}</span>
                            </button>

                            <button
                                type="button"
                                @click="submitFcmIntegration"
                                :disabled="fcmForm.processing"
                                class="w-full sm:w-auto px-6 py-2.5 bg-orange-600 text-white font-bold rounded-xl hover:bg-orange-700 transition-all flex items-center justify-center gap-2 text-sm shadow-sm"
                            >
                                <i :class="fcmForm.processing ? 'ri-loader-4-line animate-spin' : 'ri-save-3-line'"></i>
                                <span>{{ fcmForm.processing ? 'Menyimpan...' : 'Simpan Pengaturan FCM' }}</span>
                            </button>
                        </div>
                    </div>

                </div>
            </template>

            <!-- TAB: CADANGAN & PEMULIHAN SISTEM (KHUSUS SUPER ADMIN) -->
            <template v-if="isSuperAdmin" #tabBackup>
                <div class="max-w-4xl mx-auto space-y-6">

                    <!-- Banner Header Cadangan -->
                    <div class="bg-gradient-to-br from-slate-900 via-indigo-950 to-slate-900 text-white rounded-2xl p-6 shadow-sm border border-slate-700/60 relative overflow-hidden">
                        <div class="absolute -right-8 -bottom-8 w-56 h-56 bg-primary/20 rounded-full blur-3xl pointer-events-none"></div>
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 relative z-10">
                            <div>
                                <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white/10 text-indigo-300 text-xs font-mono font-bold mb-2">
                                    <i class="ri-shield-check-line"></i> SQLite & Media Assets Disaster Recovery
                                </div>
                                <h3 class="font-black text-xl text-white tracking-tight">Cadangan & Pemulihan Sistem</h3>
                                <p class="text-xs sm:text-sm text-gray-300 mt-1 max-w-xl leading-relaxed">
                                    Amankan salinan database SQLite, konfigurasi sistem, dan berkas media upload. Anda dapat mengunduh berkas ke komputer, mengunggah arsip baru, atau memulihkan data kapan saja.
                                </p>
                            </div>
                            <div class="shrink-0 flex items-center gap-2">
                                <span class="px-3 py-1.5 rounded-xl bg-white/10 text-indigo-200 text-xs font-mono border border-white/10 flex items-center gap-1.5">
                                    <i class="ri-hard-drive-2-line"></i>
                                    <span>Penyimpanan Aman Lokal</span>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Ringkasan Statistik Cadangan -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 flex items-center gap-3.5">
                            <div class="w-11 h-11 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center text-xl shrink-0">
                                <i class="ri-database-2-line"></i>
                            </div>
                            <div>
                                <p class="text-xs font-semibold text-gray-400">Total Berkas Cadangan</p>
                                <p class="text-lg font-black text-dark">{{ backupList.length }} <span class="text-xs font-medium text-gray-500">Berkas</span></p>
                            </div>
                        </div>

                        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 flex items-center gap-3.5">
                            <div class="w-11 h-11 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-xl shrink-0">
                                <i class="ri-pie-chart-2-line"></i>
                            </div>
                            <div>
                                <p class="text-xs font-semibold text-gray-400">Total Kapasitas</p>
                                <p class="text-lg font-black text-dark">{{ totalStorageSizeFormatted }}</p>
                            </div>
                        </div>

                        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 flex items-center gap-3.5">
                            <div class="w-11 h-11 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-xl shrink-0">
                                <i class="ri-time-line"></i>
                            </div>
                            <div>
                                <p class="text-xs font-semibold text-gray-400">Cadangan Terakhir</p>
                                <p class="text-sm font-bold text-dark truncate max-w-[150px]">{{ latestBackupFormatted }}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Notifikasi / Toast Cadangan -->
                    <div v-if="backupToast" class="p-4 rounded-xl border flex items-center justify-between gap-3 text-xs font-medium shadow-sm transition-all"
                         :class="backupToast.type === 'success' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-red-50 text-red-800 border-red-200'">
                        <div class="flex items-center gap-2">
                            <i :class="backupToast.type === 'success' ? 'ri-checkbox-circle-fill text-emerald-600 text-base' : 'ri-error-warning-fill text-red-600 text-base'"></i>
                            <span>{{ backupToast.message }}</span>
                        </div>
                        <button @click="backupToast = null" class="text-gray-400 hover:text-gray-600">
                            <i class="ri-close-line"></i>
                        </button>
                    </div>

                    <!-- Toolbar Aksi: Buat Cadangan & Unggah Berkas -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 space-y-4">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                            <div>
                                <h4 class="font-bold text-dark text-base">Kelola Arsip Cadangan</h4>
                                <p class="text-xs text-gray-500 mt-0.5">
                                    Format berkas yang didukung adalah <strong>.zip</strong> (database + media) dan <strong>.sqlite</strong>.
                                </p>
                            </div>

                            <div class="flex items-center gap-2.5 shrink-0 flex-wrap">
                                <!-- Tombol Unggah -->
                                <button
                                    type="button"
                                    @click="triggerUploadPicker"
                                    :disabled="isUploadingBackup || isCreatingBackup"
                                    class="px-4 py-2.5 rounded-xl border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 font-bold text-xs transition shadow-sm flex items-center gap-2"
                                >
                                    <i :class="isUploadingBackup ? 'ri-loader-4-line animate-spin text-primary' : 'ri-upload-cloud-2-line text-primary'" class="text-base"></i>
                                    <span>{{ isUploadingBackup ? `Mengunggah (${uploadProgress}%)...` : 'Unggah Backup (.zip)' }}</span>
                                </button>

                                <!-- Tombol Buat Backup Sekarang -->
                                <button
                                    type="button"
                                    @click="createManualBackup"
                                    :disabled="isCreatingBackup || isUploadingBackup"
                                    class="px-4 py-2.5 rounded-xl bg-primary text-white font-bold text-xs hover:bg-primary/90 transition shadow-md shadow-primary/20 flex items-center gap-2"
                                >
                                    <i :class="isCreatingBackup ? 'ri-loader-4-line animate-spin' : 'ri-save-3-line'" class="text-base"></i>
                                    <span>{{ isCreatingBackup ? 'Mencadangkan Data...' : 'Buat Backup Sekarang' }}</span>
                                </button>
                            </div>
                        </div>

                        <!-- Progress Bar Unggah -->
                        <div v-if="isUploadingBackup" class="pt-2 border-t border-gray-100 space-y-1.5">
                            <div class="flex items-center justify-between text-xs text-gray-600 font-medium">
                                <span>Mengunggah berkas cadangan ke server...</span>
                                <span class="font-bold text-primary">{{ uploadProgress }}%</span>
                            </div>
                            <div class="w-full h-2 bg-gray-100 rounded-full overflow-hidden">
                                <div class="h-full bg-primary rounded-full transition-all duration-150" :style="{ width: `${uploadProgress}%` }"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Tabel Daftar Berkas Cadangan -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div class="p-4 border-b border-gray-100 flex items-center justify-between">
                            <h4 class="font-bold text-dark text-sm flex items-center gap-2">
                                <i class="ri-folder-zip-line text-primary text-base"></i>
                                Riwayat Berkas Cadangan di Server
                            </h4>
                            <span class="text-xs text-gray-400 font-medium font-mono">storage/app/backups/</span>
                        </div>

                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse">
                                <thead>
                                    <tr class="bg-gray-50/80 border-b border-gray-100 text-[11px] font-bold text-gray-500 uppercase tracking-wider">
                                        <th class="p-4">Nama Berkas</th>
                                        <th class="p-4">Tipe Cadangan</th>
                                        <th class="p-4">Tanggal Dibuat</th>
                                        <th class="p-4">Ukuran</th>
                                        <th class="p-4 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 text-sm">
                                    <tr v-for="b in backupList" :key="b.name" class="hover:bg-gray-50/60 transition">
                                        <td class="p-4">
                                            <div class="flex items-center gap-3">
                                                <div class="w-9 h-9 rounded-xl flex items-center justify-center text-lg shrink-0 shadow-sm"
                                                     :class="b.is_zip ? 'bg-indigo-50 text-indigo-600' : 'bg-amber-50 text-amber-600'">
                                                    <i :class="b.is_zip ? 'ri-file-zip-line' : 'ri-database-2-line'"></i>
                                                </div>
                                                <div class="min-w-0">
                                                    <span class="font-bold text-dark text-xs block font-mono truncate max-w-[240px] sm:max-w-xs" :title="b.name">
                                                        {{ b.name }}
                                                    </span>
                                                    <span class="text-[11px] text-gray-400 block mt-0.5">
                                                        {{ b.human_date }}
                                                    </span>
                                                </div>
                                            </div>
                                        </td>

                                        <td class="p-4">
                                            <span v-if="b.type === 'Safety Snapshot'" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800">
                                                <i class="ri-shield-flash-line text-[10px]"></i> Safety Snapshot
                                            </span>
                                            <span v-else-if="b.type === 'Sistem / Otomatis'" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-blue-100 text-blue-800">
                                                <i class="ri-refresh-line text-[10px]"></i> Auto Update
                                            </span>
                                            <span v-else-if="b.type === 'Unggahan'" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-purple-100 text-purple-800">
                                                <i class="ri-upload-2-line text-[10px]"></i> Unggahan
                                            </span>
                                            <span v-else class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800">
                                                <i class="ri-checkbox-circle-line text-[10px]"></i> Manual
                                            </span>
                                        </td>

                                        <td class="p-4 text-xs text-gray-600 font-mono">
                                            {{ b.date }}
                                        </td>

                                        <td class="p-4 text-xs font-bold text-gray-700 font-mono">
                                            {{ b.size }}
                                        </td>

                                        <td class="p-4 text-right">
                                            <div class="flex items-center justify-end gap-1.5">
                                                <!-- Download -->
                                                <button
                                                    type="button"
                                                    @click="downloadBackup(b)"
                                                    class="w-8 h-8 rounded-lg bg-gray-100 text-gray-600 hover:bg-indigo-50 hover:text-indigo-600 inline-flex items-center justify-center transition shadow-sm"
                                                    title="Unduh berkas ke komputer"
                                                >
                                                    <i class="ri-download-2-line"></i>
                                                </button>

                                                <!-- Restore -->
                                                <button
                                                    type="button"
                                                    @click="openRestoreModal(b)"
                                                    class="px-2.5 py-1.5 rounded-lg bg-amber-50 text-amber-700 hover:bg-amber-100 border border-amber-200 text-xs font-bold inline-flex items-center gap-1 transition shadow-sm"
                                                    title="Pulihkan database & aset dari cadangan ini"
                                                >
                                                    <i class="ri-history-line"></i>
                                                    <span>Restore</span>
                                                </button>

                                                <!-- Delete -->
                                                <button
                                                    type="button"
                                                    @click="openDeleteModal(b)"
                                                    class="w-8 h-8 rounded-lg bg-gray-100 text-gray-400 hover:bg-red-50 hover:text-red-600 inline-flex items-center justify-center transition shadow-sm"
                                                    title="Hapus berkas cadangan"
                                                >
                                                    <i class="ri-delete-bin-line"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>

                                    <tr v-if="backupList.length === 0">
                                        <td colspan="5" class="p-8 text-center text-gray-500">
                                            <div class="flex flex-col items-center justify-center space-y-2">
                                                <i class="ri-database-2-line text-4xl text-gray-300"></i>
                                                <p class="font-bold text-dark text-sm">Belum Ada Berkas Cadangan</p>
                                                <p class="text-xs text-gray-400 max-w-sm">
                                                    Klik tombol "Buat Backup Sekarang" untuk membuat salinan pertama atau unggah berkas arsip yang sudah ada.
                                                </p>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                </div>
            </template>

            <!-- TAB: PEMBARUAN SISTEM (KHUSUS SUPER ADMIN) -->
            <template v-if="isSuperAdmin" #tabUpdate>
                <div class="max-w-4xl mx-auto space-y-6">
                    
                    <!-- Banner Pengantar -->
                    <div class="bg-gradient-to-br from-slate-900 via-slate-800 to-indigo-950 text-white rounded-2xl p-6 shadow-sm border border-slate-700/60 relative overflow-hidden">
                        <div class="absolute -right-6 -bottom-6 w-48 h-48 bg-primary/20 rounded-full blur-2xl pointer-events-none"></div>
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 relative z-10">
                            <div>
                                <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white/10 text-emerald-400 text-xs font-mono font-bold mb-2">
                                    <i class="ri-git-branch-line"></i> GitHub Auto-Sync & Hosting Deployer
                                </div>
                                <h3 class="font-black text-xl text-white tracking-tight">Pembaruan Sistem Terpusat</h3>
                                <p class="text-xs sm:text-sm text-gray-300 mt-1 max-w-xl leading-relaxed">
                                    Tarik pembaruan kode terbaru langsung dari GitHub ke server hosting dengan satu klik. Database operasional dan file upload dijamin aman.
                                </p>
                            </div>
                            <div class="shrink-0 self-start sm:self-center">
                                <span class="px-3 py-1.5 rounded-xl bg-white/10 text-gray-200 text-xs font-mono border border-white/10">
                                    SHA Aktif: <strong>{{ props.github?.current_sha ? props.github.current_sha.substring(0, 7) : 'Lokal / Dev' }}</strong>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Kartu Manajemen Cache & Mode Offline (PWA) -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-4">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-xl flex items-center justify-center text-xl transition-colors shrink-0"
                                     :class="isOfflineCacheEnabled ? 'bg-emerald-50 text-emerald-600' : 'bg-amber-50 text-amber-600'">
                                    <i :class="isOfflineCacheEnabled ? 'ri-wifi-off-line' : 'ri-wifi-line'"></i>
                                </div>
                                <div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h4 class="font-bold text-dark text-base">Mode Offline &amp; Penyimpanan HP</h4>
                                        <span class="text-[11px] font-bold px-2 py-0.5 rounded-full"
                                              :class="isOfflineCacheEnabled ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'">
                                            {{ isOfflineCacheEnabled ? 'Mode Offline Aktif' : 'Selalu Online (Tanpa Simpan Data)' }}
                                        </span>
                                    </div>
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        {{ isOfflineCacheEnabled 
                                            ? 'Aplikasi disimpan di memori perangkat agar supir & checker tetap bisa bekerja saat sinyal hilang.' 
                                            : 'Semua halaman & aset selalu diambil langsung dari server terbaru (cocok untuk admin kantor & saat develop).' }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Pesan Notifikasi jika ada aksi -->
                        <div v-if="cacheToastMessage" class="p-3 bg-blue-50 text-blue-700 rounded-xl text-xs flex items-center gap-2 font-medium">
                            <i class="ri-information-line text-base shrink-0"></i>
                            <span>{{ cacheToastMessage }}</span>
                        </div>

                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pt-1">
                            <!-- Switch Toggle -->
                            <div class="flex items-center gap-3">
                                <button 
                                    type="button" 
                                    @click="toggleOfflineCache" 
                                    class="relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none"
                                    :class="isOfflineCacheEnabled ? 'bg-emerald-600' : 'bg-gray-300'"
                                    role="switch" 
                                    :aria-checked="isOfflineCacheEnabled"
                                >
                                    <span 
                                        aria-hidden="true" 
                                        class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out"
                                        :class="isOfflineCacheEnabled ? 'translate-x-5' : 'translate-x-0'"
                                    ></span>
                                </button>
                                <span class="text-xs font-bold text-gray-700 cursor-pointer" @click="toggleOfflineCache">
                                    {{ isOfflineCacheEnabled ? 'Matikan Mode Offline (Selalu Online)' : 'Aktifkan Mode Offline (Untuk Supir/Gudang)' }}
                                </span>
                            </div>

                            <!-- Tombol Bersihkan Cache -->
                            <button
                                type="button"
                                @click="purgeAllCache"
                                :disabled="isPurgingCache"
                                class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 bg-gray-100 hover:bg-red-50 hover:text-red-700 transition flex items-center justify-center gap-1.5 border border-gray-200/60 shadow-sm"
                            >
                                <i :class="isPurgingCache ? 'ri-loader-4-line animate-spin text-red-600' : 'ri-delete-bin-line text-gray-500'"></i>
                                {{ isPurgingCache ? 'Menghapus...' : 'Hapus Data Tersimpan Sekarang' }}
                            </button>
                        </div>
                    </div>

                    <!-- 1. Konfigurasi Repository -->
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-xl bg-gray-100 text-dark flex items-center justify-center text-xl">
                                    <i class="ri-github-fill"></i>
                                </div>
                                <div>
                                    <h4 class="font-bold text-dark text-base">Konfigurasi Sumber Kode GitHub</h4>
                                    <p class="text-xs text-gray-500">Tentukan repository dan branch target untuk sinkronisasi pembaruan.</p>
                                </div>
                            </div>
                            <div class="flex items-center gap-2">
                                <span v-if="saveConfigSuccess" class="text-xs font-bold text-emerald-600 bg-emerald-50 px-2.5 py-1 rounded-lg flex items-center gap-1">
                                    <i class="ri-check-line"></i> Tersimpan!
                                </span>
                                <span v-else-if="isRepoSaved" class="text-[11px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-1 rounded-lg flex items-center gap-1">
                                    <i class="ri-database-2-line"></i> Tersimpan di Database
                                </span>
                                <span v-else-if="githubConfig.repo" class="text-[11px] font-bold text-amber-700 bg-amber-50 border border-amber-200 px-2.5 py-1 rounded-lg flex items-center gap-1">
                                    <i class="ri-magic-line"></i> Terdeteksi Otomatis (Belum Disimpan)
                                </span>
                            </div>
                        </div>

                        <form @submit.prevent="saveGithubConfig" class="space-y-4">
                            <div class="grid grid-cols-1 sm:grid-cols-12 gap-4">
                                <div class="sm:col-span-4">
                                    <label class="block text-xs font-bold text-gray-700 mb-1">Repository GitHub <span class="text-red-500">*</span></label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-git-repository-line"></i>
                                        </span>
                                        <input v-model="githubConfig.repo" type="text" placeholder="username/nama-repo atau URL GitHub" class="w-full pl-9 pr-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" required>
                                    </div>
                                    <p class="text-[10px] text-gray-400 mt-1">Contoh: <code class="font-mono">Agung-laksono/centra-cargo-jepara</code></p>
                                </div>

                                <div class="sm:col-span-3">
                                    <label class="block text-xs font-bold text-gray-700 mb-1">Branch Target <span class="text-red-500">*</span></label>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-git-branch-line"></i>
                                        </span>
                                        <input v-model="githubConfig.branch" type="text" placeholder="main" class="w-full pl-9 pr-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" required>
                                    </div>
                                </div>

                                <div class="sm:col-span-5">
                                    <div class="flex items-center justify-between mb-1">
                                        <label class="block text-xs font-bold text-gray-700">
                                            Personal Access Token (PAT)
                                            <span class="text-gray-400 font-normal text-[11px]">(Wajib jika Repo Private)</span>
                                        </label>
                                        <span v-if="hasSavedToken" class="text-[10px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-1.5 py-0.5 rounded">
                                            Token Tersimpan
                                        </span>
                                    </div>
                                    <div class="relative">
                                        <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                                            <i class="ri-key-2-line"></i>
                                        </span>
                                        <input v-model="githubConfig.token" type="password" :placeholder="hasSavedToken ? 'Kosongkan untuk tetap pakai token tersimpan' : 'ghp_xxxxxxxxxxxx (kosongkan jika publik)'" class="w-full pl-9 pr-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs font-mono focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    </div>
                                </div>
                            </div>

                            <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                                <button type="submit" :disabled="isSavingConfig" class="px-4 py-2 bg-gray-900 text-white font-bold rounded-xl text-xs hover:bg-black transition flex items-center justify-center gap-1.5 shadow-sm">
                                    <i class="ri-save-line"></i>
                                    {{ isSavingConfig ? 'Menyimpan...' : 'Simpan Sumber' }}
                                </button>
                                <button type="button" @click="checkUpdate" :disabled="isCheckingUpdate || isUpdating" class="px-4 py-2 bg-primary text-white font-bold rounded-xl text-xs hover:bg-primary/90 transition flex items-center justify-center gap-1.5 shadow-sm shadow-primary/20">
                                    <i :class="isCheckingUpdate ? 'ri-loader-4-line animate-spin' : 'ri-refresh-line'"></i>
                                    {{ isCheckingUpdate ? 'Mengecek...' : 'Cek Update' }}
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- 2. Pesan Error Pengecekan -->
                    <div v-if="checkError" class="bg-red-50 border border-red-200 text-red-700 p-4 rounded-2xl flex items-start gap-3 text-xs">
                        <i class="ri-error-warning-fill text-lg shrink-0 mt-0.5"></i>
                        <div>
                            <strong class="font-bold">Gagal Terhubung ke GitHub:</strong>
                            <p class="mt-0.5">{{ checkError }}</p>
                        </div>
                    </div>

                    <!-- 3. Hasil Pengecekan Update & Daftar 5 Commit Terakhir -->
                    <div v-if="updateCheckResult && updateCheckResult.status === 'success'" class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 md:p-6 space-y-5">
                        
                        <!-- JIKA SUDAH TERBARU -->
                        <div v-if="updateCheckResult.is_up_to_date" class="p-5 bg-emerald-50 rounded-2xl border border-emerald-100 flex items-start sm:items-center justify-between gap-4">
                            <div class="flex items-center gap-3.5">
                                <div class="w-10 h-10 rounded-xl bg-emerald-500 text-white flex items-center justify-center text-xl shrink-0 shadow-sm">
                                    <i class="ri-checkbox-circle-fill"></i>
                                </div>
                                <div>
                                    <h4 class="font-bold text-emerald-950 text-sm sm:text-base">Sistem Sudah Versi Terbaru!</h4>
                                    <p class="text-xs text-emerald-700 mt-0.5">
                                        Aplikasi di hosting sudah seirama dengan commit terakhir di branch <strong>{{ githubConfig.branch }}</strong> (<code class="font-mono">{{ updateCheckResult.short_sha }}</code>).
                                    </p>
                                </div>
                            </div>
                            <button type="button" @click="checkUpdate" class="text-xs font-bold text-emerald-800 bg-emerald-200/60 hover:bg-emerald-200 px-3 py-1.5 rounded-lg transition shrink-0">
                                Cek Ulang
                            </button>
                        </div>

                        <!-- JIKA TERDAPAT PEMBARUAN BARU -->
                        <div v-else class="p-5 bg-amber-50 rounded-2xl border border-amber-200/80 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                            <div class="flex items-start gap-3.5">
                                <div class="w-10 h-10 rounded-xl bg-amber-500 text-white flex items-center justify-center text-xl shrink-0 shadow-sm">
                                    <i class="ri-download-cloud-2-fill"></i>
                                </div>
                                <div>
                                    <div class="flex items-center gap-2">
                                        <h4 class="font-bold text-amber-950 text-base">Pembaruan Kode Ditemukan!</h4>
                                        <span v-if="updateCheckResult.short_sha" class="px-2 py-0.5 rounded-md bg-amber-200 text-amber-900 font-mono text-[11px] font-bold">
                                            {{ updateCheckResult.short_sha }}
                                        </span>
                                    </div>
                                    <p class="text-xs text-amber-800 mt-1 leading-relaxed">
                                        <strong>Pesan Commit:</strong> "{{ updateCheckResult.commit_message || '-' }}"
                                    </p>
                                    <div class="flex items-center gap-3 text-[11px] text-amber-700 mt-1.5">
                                        <span><i class="ri-user-line"></i> {{ updateCheckResult.author || '-' }}</span>
                                        <span>&bull;</span>
                                        <span><i class="ri-time-line"></i> {{ formatCommitDate(updateCheckResult.date) }}</span>
                                    </div>
                                </div>
                            </div>
                            
                            <button
                                type="button"
                                @click="runManualUpdate()"
                                :disabled="isUpdating"
                                class="px-5 py-3 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 text-white font-black text-xs hover:from-emerald-700 hover:to-teal-700 transition shadow-md shadow-emerald-600/30 flex items-center justify-center gap-2 shrink-0"
                            >
                                <i :class="isUpdating ? 'ri-loader-4-line animate-spin' : 'ri-rocket-line'" class="text-base"></i>
                                {{ isUpdating ? 'Sedang Memperbarui...' : 'Perbarui Sekarang' }}
                            </button>
                        </div>

                        <!-- Riwayat 5 Commit Terakhir (Update / Rollback) -->
                        <div v-if="updateCheckResult.recent_commits && updateCheckResult.recent_commits.length > 0" class="space-y-3">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <i class="ri-git-commit-line text-primary text-base"></i>
                                    <h5 class="font-bold text-sm text-dark">Riwayat 5 Commit Terakhir</h5>
                                    <span class="text-[11px] font-mono text-gray-500 bg-gray-100 px-2 py-0.5 rounded-md">
                                        {{ updateCheckResult.branch || githubConfig.branch }}
                                    </span>
                                </div>
                                <span class="text-[11px] text-gray-400">Pilih versi untuk update atau rollback</span>
                            </div>

                            <div class="divide-y divide-gray-100 border border-gray-200/80 rounded-2xl overflow-hidden bg-gray-50/40">
                                <div
                                    v-for="commit in updateCheckResult.recent_commits"
                                    :key="commit.sha"
                                    class="p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 transition"
                                    :class="commit.is_current ? 'bg-emerald-50/50' : 'bg-white hover:bg-gray-50/80'"
                                >
                                    <div class="min-w-0 space-y-1">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="px-2 py-0.5 rounded-md bg-slate-900 text-white font-mono text-[11px] font-bold">
                                                {{ commit.short_sha }}
                                            </span>
                                            <span v-if="commit.is_current" class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-bold">
                                                Versi Aktif
                                            </span>
                                            <span v-if="commit.is_latest" class="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-800 text-[10px] font-bold">
                                                Terbaru
                                            </span>
                                            <a
                                                v-if="commit.url"
                                                :href="commit.url"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="text-[11px] text-gray-400 hover:text-primary inline-flex items-center gap-0.5 ml-1"
                                                title="Lihat commit di GitHub"
                                            >
                                                <i class="ri-external-link-line"></i>
                                            </a>
                                        </div>
                                        <p class="text-xs sm:text-sm font-semibold text-dark truncate" :title="commit.message">
                                            {{ commit.title }}
                                        </p>
                                        <div class="flex flex-wrap items-center gap-2 text-[11px] text-gray-500">
                                            <span><i class="ri-user-line"></i> {{ commit.author }}</span>
                                            <span>&bull;</span>
                                            <span><i class="ri-time-line"></i> {{ formatCommitDate(commit.date) }}</span>
                                        </div>
                                    </div>

                                    <div class="shrink-0 flex items-center justify-end">
                                        <span
                                            v-if="commit.is_current"
                                            class="px-3 py-1.5 rounded-xl bg-emerald-100/80 text-emerald-800 text-xs font-bold inline-flex items-center gap-1"
                                        >
                                            <i class="ri-check-double-line"></i> Terpasang
                                        </span>
                                        <button
                                            v-else-if="commit.is_latest"
                                            type="button"
                                            @click="runManualUpdate(commit)"
                                            :disabled="isUpdating"
                                            class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition shadow-sm inline-flex items-center gap-1.5 disabled:opacity-50"
                                        >
                                            <i class="ri-download-2-line"></i> Update ke Ini
                                        </button>
                                        <button
                                            v-else
                                            type="button"
                                            @click="runManualUpdate(commit)"
                                            :disabled="isUpdating"
                                            class="px-3.5 py-2 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200 text-xs font-bold transition inline-flex items-center gap-1.5 disabled:opacity-50"
                                        >
                                            <i class="ri-history-line"></i> Rollback
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Proteksi Info -->
                        <div class="p-4 bg-slate-50 rounded-xl border border-slate-200/60 text-xs text-gray-600 flex items-start gap-3">
                            <i class="ri-shield-check-line text-emerald-600 text-base shrink-0 mt-0.5"></i>
                            <div class="space-y-1">
                                <span class="font-bold text-dark block">Proteksi Keamanan Sistem:</span>
                                <p>
                                    Proses pembaruan maupun rollback akan otomatis mencadangkan database, media upload, dan konfigurasi ke folder <code class="bg-gray-200 px-1 py-0.5 rounded font-mono">storage/app/backups/</code>. Berkas <code class="bg-gray-200 px-1 py-0.5 rounded font-mono">.env</code> dan file upload foto tidak akan tertimpa.
                                </p>
                            </div>
                        </div>

                    </div>
                </div>
            </template>
        </SwipeableTabs>

        <!-- Modal Form Pengguna -->
        <div v-if="isUserModalOpen" class="fixed inset-0 z-[100] flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-gray-900/40 backdrop-blur-sm" @click="closeUserModal"></div>
            
            <div class="bg-white rounded-2xl w-full max-w-lg shadow-xl relative flex flex-col max-h-[90vh]">
                <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between shrink-0 bg-gray-50/50">
                    <div>
                        <h3 class="font-bold text-lg text-dark">{{ editingUser ? 'Edit Pengguna' : 'Tambah Pengguna Baru' }}</h3>
                        <p class="text-xs text-gray-500 mt-0.5">Kelola data login, hak akses, dan unit ekspedisi.</p>
                    </div>
                    <button @click="closeUserModal" class="text-gray-400 hover:text-gray-600 w-8 h-8 rounded-lg flex items-center justify-center hover:bg-gray-100">
                        <i class="ri-close-line text-2xl"></i>
                    </button>
                </div>
                
                <form @submit.prevent="saveUser" class="overflow-y-auto p-6 space-y-4">
                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Nama Lengkap <span class="text-red-500">*</span></label>
                        <input v-model="userForm.name" type="text" placeholder="Misal: Ahmad Fauzi" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm font-semibold" required>
                        <InputError class="mt-1" :message="userForm.errors.name" />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-bold text-gray-700 mb-1">Email <span class="text-red-500">*</span></label>
                            <input v-model="userForm.email" type="email" placeholder="nama@ekspedisi.com" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm" required>
                            <InputError class="mt-1" :message="userForm.errors.email" />
                        </div>

                        <div>
                            <label class="block text-sm font-bold text-gray-700 mb-1">No. WhatsApp / HP</label>
                            <input v-model="userForm.phone" type="text" placeholder="08xxxxxxxxxx" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm">
                            <InputError class="mt-1" :message="userForm.errors.phone" />
                        </div>
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">
                            Password
                            <span v-if="editingUser" class="text-gray-400 font-normal text-xs">(Kosongkan jika tidak diubah)</span>
                            <span v-else class="text-red-500">*</span>
                        </label>
                        <input v-model="userForm.password" type="password" placeholder="Minimal 8 karakter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm" :required="!editingUser">
                        <InputError class="mt-1" :message="userForm.errors.password" />
                    </div>

                    <!-- Role -->
                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Peran / Hak Akses <span class="text-red-500">*</span></label>
                        <select v-model="userForm.role" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm font-medium" required>
                            <option v-for="r in availableRoles" :key="r.id" :value="r.id">
                                {{ r.name }}
                            </option>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">
                            {{ availableRoles.find(r => r.id === userForm.role)?.desc }}
                        </p>
                        <InputError class="mt-1" :message="userForm.errors.role" />
                    </div>

                    <!-- Ekspedisi Selection (Hanya untuk Super Admin jika role bukan SUPER_ADMIN) -->
                    <div v-if="isSuperAdmin && userForm.role !== 'SUPER_ADMIN'">
                        <label class="block text-sm font-bold text-gray-700 mb-1">Pilih Ekspedisi <span class="text-red-500">*</span></label>
                        <select v-model="userForm.expedition_id" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm font-medium" required>
                            <option value="" disabled>Pilih Ekspedisi</option>
                            <option v-for="exp in expeditions" :key="exp.id" :value="exp.id">
                                {{ exp.name }}
                            </option>
                        </select>
                        <InputError class="mt-1" :message="userForm.errors.expedition_id" />
                    </div>

                    <!-- Penempatan Gudang (Khusus role Staff Gudang) -->
                    <div v-if="userForm.role === 'GUDANG'">
                        <label class="block text-sm font-bold text-gray-700 mb-1">Penempatan Gudang <span class="text-red-500">*</span></label>
                        <select v-model="userForm.warehouse_id" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm font-medium" required>
                            <option value="" disabled>Pilih Gudang Cabang</option>
                            <option v-for="w in warehouses" :key="w.id" :value="w.id">
                                {{ w.name }} ({{ w.city }}) · {{ w.type === 'MAIN' ? 'Utama' : 'Drop' }}
                            </option>
                        </select>
                        <p v-if="warehouses.length === 0" class="text-xs text-orange-500 mt-1">
                            Belum ada gudang terdaftar. Tambahkan gudang terlebih dahulu.
                        </p>
                        <InputError class="mt-1" :message="userForm.errors.warehouse_id" />
                    </div>

                    <div class="pt-4 flex gap-3 border-t border-gray-100 mt-6">
                        <button type="button" @click="closeUserModal" class="flex-1 px-4 py-2.5 rounded-xl font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 transition text-sm">Batal</button>
                        <button type="submit" class="flex-1 px-4 py-2.5 rounded-xl font-bold text-white bg-primary hover:bg-primary/90 transition text-sm shadow-md shadow-primary/20" :disabled="userForm.processing">
                            {{ userForm.processing ? 'Menyimpan...' : (editingUser ? 'Perbarui Pengguna' : 'Simpan Pengguna') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Form Gudang -->
        <div v-if="isWarehouseModalOpen" class="fixed inset-0 z-[100] flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-gray-900/40 backdrop-blur-sm" @click="closeWarehouseModal"></div>
            
            <div class="bg-white rounded-2xl w-full max-w-lg shadow-xl relative flex flex-col max-h-[90vh]">
                <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between shrink-0">
                    <h3 class="font-bold text-lg text-dark">{{ editingWarehouse ? 'Edit Gudang' : 'Tambah Gudang Baru' }}</h3>
                    <button @click="closeWarehouseModal" class="text-gray-400 hover:text-gray-600">
                        <i class="ri-close-line text-2xl"></i>
                    </button>
                </div>
                
                <form @submit.prevent="saveWarehouse" class="overflow-y-auto p-6 space-y-4">
                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Nama Gudang <span class="text-red-500">*</span></label>
                        <input v-model="warehouseForm.name" type="text" placeholder="Misal: Gudang Transit Jakarta" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" required>
                        <InputError class="mt-1" :message="warehouseForm.errors.name" />
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Tipe Gudang <span class="text-red-500">*</span></label>
                        <select v-model="warehouseForm.type" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary text-sm font-medium" required>
                            <option value="MAIN">Gudang Utama (Terima Pickup &amp; Drop-off Pengirim)</option>
                            <option value="DROP">Gudang Drop / Cabang (Terima Truk Antar-Gudang &amp; Ambil di Tempat)</option>
                        </select>
                        <InputError class="mt-1" :message="warehouseForm.errors.type" />
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Kota <span class="text-red-500">*</span></label>
                        <input v-model="warehouseForm.city" type="text" placeholder="Misal: Jakarta Pusat" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary" required>
                        <InputError class="mt-1" :message="warehouseForm.errors.city" />
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Alamat Lengkap</label>
                        <textarea v-model="warehouseForm.address" rows="3" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary"></textarea>
                        <InputError class="mt-1" :message="warehouseForm.errors.address" />
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">No. Telepon / PIC</label>
                        <input v-model="warehouseForm.phone" type="text" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                        <InputError class="mt-1" :message="warehouseForm.errors.phone" />
                    </div>

                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Link Google Maps <span class="text-xs text-gray-400 font-normal">(Opsional)</span></label>
                        <input v-model="warehouseForm.maps_url" type="url" placeholder="https://maps.google.com/..." class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                        <InputError class="mt-1" :message="warehouseForm.errors.maps_url" />
                    </div>

                    <div class="pt-4 flex gap-3 border-t border-gray-100 mt-6">
                        <button type="button" @click="closeWarehouseModal" class="flex-1 px-4 py-2.5 rounded-xl font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 transition">Batal</button>
                        <button type="submit" class="flex-1 px-4 py-2.5 rounded-xl font-bold text-white bg-primary hover:bg-primary/90 transition" :disabled="warehouseForm.processing">
                            {{ warehouseForm.processing ? 'Menyimpan...' : 'Simpan' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Hidden File Input for Backup Upload -->
        <input
            type="file"
            ref="backupFileInput"
            @change="handleFileUpload"
            accept=".zip,.sqlite"
            class="hidden"
        />

        <!-- MODAL KONFIRMASI RESTORE CADANGAN -->
        <div v-if="isRestoreModalOpen" class="fixed inset-0 z-[120] flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-gray-900/60 backdrop-blur-sm" @click="closeRestoreModal"></div>

            <div class="bg-white rounded-2xl w-full max-w-lg shadow-2xl relative flex flex-col overflow-hidden animate-in fade-in zoom-in-95 duration-150">
                <!-- Modal Header -->
                <div class="px-6 py-4 bg-amber-500 text-white flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <i class="ri-alert-fill text-2xl"></i>
                        <h3 class="font-black text-lg">Konfirmasi Pemulihan Sistem (Restore)</h3>
                    </div>
                    <button v-if="!isRestoring" @click="closeRestoreModal" class="text-white/80 hover:text-white">
                        <i class="ri-close-line text-2xl"></i>
                    </button>
                </div>

                <!-- Modal Body -->
                <div class="p-6 space-y-4 text-sm text-gray-600">
                    <div class="p-4 bg-amber-50 border border-amber-200 rounded-xl space-y-2 text-amber-900 text-xs">
                        <p class="font-bold flex items-center gap-1.5 text-sm text-amber-950">
                            <i class="ri-error-warning-line text-base text-amber-600"></i>
                            Peringatan Kritis: Penimpaan Database & Media
                        </p>
                        <p class="leading-relaxed">
                            Memulihkan cadangan akan <strong>menggantikan seluruh database operasional</strong> dan <strong>berkas foto/media</strong> aktif saat ini dengan data dari cadangan terpilih.
                        </p>
                    </div>

                    <div class="bg-gray-50 p-4 rounded-xl space-y-2 border border-gray-100 font-mono text-xs">
                        <div class="flex items-center justify-between">
                            <span class="text-gray-400">Berkas Cadangan:</span>
                            <span class="font-bold text-dark">{{ selectedBackupForRestore?.name }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="text-gray-400">Tanggal Dibuat:</span>
                            <span class="text-gray-700">{{ selectedBackupForRestore?.date }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="text-gray-400">Ukuran:</span>
                            <span class="text-gray-700">{{ selectedBackupForRestore?.size }}</span>
                        </div>
                    </div>

                    <div class="p-3 bg-blue-50 border border-blue-200 rounded-xl text-blue-900 text-xs flex items-start gap-2">
                        <i class="ri-shield-check-line text-blue-600 text-base shrink-0 mt-0.5"></i>
                        <p class="leading-relaxed">
                            <strong>Pengaman Otomatis:</strong> Sistem akan otomatis mengaktifkan <strong>Mode Pemeliharaan (Maintenance Mode)</strong> dan membuat <strong>Safety Snapshot</strong> dari database saat ini sebelum penimpaan dilakukan.
                        </p>
                    </div>

                    <!-- Status Loading Saat Restore Berlangsung -->
                    <div v-if="isRestoring" class="p-4 bg-indigo-50 border border-indigo-200 rounded-xl text-center space-y-2">
                        <i class="ri-loader-4-line animate-spin text-3xl text-indigo-600"></i>
                        <p class="font-bold text-indigo-950 text-xs">{{ restoreStatusMessage }}</p>
                        <p class="text-[11px] text-indigo-700">Mohon tidak menutup jendela atau merefresh browser...</p>
                    </div>

                    <!-- Checkbox Konfirmasi -->
                    <div v-else class="pt-2">
                        <label class="flex items-start gap-3 cursor-pointer select-none">
                            <input
                                type="checkbox"
                                v-model="restoreAgreed"
                                class="mt-1 w-4 h-4 text-amber-600 rounded border-gray-300 focus:ring-amber-500"
                            />
                            <span class="text-xs text-gray-700 font-medium leading-relaxed">
                                Saya mengerti risiko ini dan menyetujui pemulihan data sistem ke versi cadangan ini.
                            </span>
                        </label>
                    </div>

                    <!-- Modal Actions -->
                    <div class="pt-4 flex gap-3 border-t border-gray-100">
                        <button
                            type="button"
                            @click="closeRestoreModal"
                            :disabled="isRestoring"
                            class="flex-1 px-4 py-2.5 rounded-xl font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 transition text-sm disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            @click="confirmRestore"
                            :disabled="!restoreAgreed || isRestoring"
                            class="flex-1 px-4 py-2.5 rounded-xl font-bold text-white bg-amber-600 hover:bg-amber-700 transition text-sm shadow-md shadow-amber-600/30 disabled:opacity-40 disabled:cursor-not-allowed flex items-center justify-center gap-2"
                        >
                            <i :class="isRestoring ? 'ri-loader-4-line animate-spin' : 'ri-history-line'"></i>
                            <span>{{ isRestoring ? 'Memulihkan Data...' : 'Mulai Pemulihan' }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL KONFIRMASI HAPUS CADANGAN -->
        <div v-if="isDeleteModalOpen" class="fixed inset-0 z-[120] flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-gray-900/50 backdrop-blur-sm" @click="closeDeleteModal"></div>

            <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl relative flex flex-col overflow-hidden animate-in fade-in zoom-in-95 duration-150">
                <div class="p-6 space-y-4">
                    <div class="w-12 h-12 rounded-2xl bg-red-50 text-red-600 flex items-center justify-center text-2xl mx-auto shadow-sm">
                        <i class="ri-delete-bin-line"></i>
                    </div>

                    <div class="text-center space-y-1">
                        <h3 class="font-black text-lg text-dark">Hapus Berkas Cadangan?</h3>
                        <p class="text-xs text-gray-500">Tindakan ini tidak dapat dibatalkan. Berkas akan dihapus permanen dari server.</p>
                    </div>

                    <div class="bg-gray-50 p-3 rounded-xl border border-gray-100 font-mono text-xs text-center font-bold text-gray-700 truncate">
                        {{ selectedBackupForDelete?.name }}
                    </div>

                    <div class="pt-2 flex gap-3">
                        <button
                            type="button"
                            @click="closeDeleteModal"
                            :disabled="isDeleting"
                            class="flex-1 px-4 py-2.5 rounded-xl font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 transition text-sm disabled:opacity-50"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            @click="confirmDelete"
                            :disabled="isDeleting"
                            class="flex-1 px-4 py-2.5 rounded-xl font-bold text-white bg-red-600 hover:bg-red-700 transition text-sm shadow-md shadow-red-600/30 disabled:opacity-50 flex items-center justify-center gap-1.5"
                        >
                            <i :class="isDeleting ? 'ri-loader-4-line animate-spin' : 'ri-delete-bin-line'"></i>
                            <span>{{ isDeleting ? 'Menghapus...' : 'Hapus Sekarang' }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL POP-UP PEMBARUAN SISTEM (FULL-SCREEN LOCK OVERLAY) -->
        <div v-if="isUpdateModalOpen" class="fixed inset-0 z-[9999] flex items-center justify-center p-4 bg-slate-950/85 backdrop-blur-md select-none">
            <div class="bg-white rounded-3xl w-full max-w-xl shadow-2xl relative flex flex-col overflow-hidden border border-slate-700/30 animate-in fade-in zoom-in-95 duration-200">
                <!-- Modal Header -->
                <div class="px-6 py-5 bg-gradient-to-r from-slate-950 via-indigo-950 to-slate-900 text-white flex items-center justify-between border-b border-white/10">
                    <div class="flex items-center gap-3">
                        <div class="w-11 h-11 rounded-2xl flex items-center justify-center text-xl shrink-0"
                             :class="updateError ? 'bg-red-500/20 text-red-400 border border-red-500/30' : (updateProgress === 100 ? 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30' : 'bg-primary/20 text-emerald-400 border border-emerald-500/30')">
                            <i :class="updateError ? 'ri-error-warning-fill' : (updateProgress === 100 ? 'ri-checkbox-circle-fill' : 'ri-loader-4-line animate-spin')"></i>
                        </div>
                        <div>
                            <h3 class="font-black text-lg text-white leading-tight">
                                {{ updateError ? 'Pembaruan Terhenti' : (updateProgress === 100 ? 'Pembaruan Berhasil 100%!' : 'Pembaruan Sistem Sedang Berjalan') }}
                            </h3>
                            <p class="text-xs text-gray-300 mt-0.5">
                                {{ updateError ? 'Terjadi kendala teknis saat proses berlangsung' : `Tahap ${currentStep} dari 4 • Jangan tutup atau navigasi halaman` }}
                            </p>
                        </div>
                    </div>
                    <span class="font-mono text-xs font-black px-2.5 py-1 rounded-lg bg-white/10 border border-white/10"
                          :class="updateError ? 'text-red-400' : 'text-emerald-400'">
                        {{ updateProgress }}%
                    </span>
                </div>

                <!-- Modal Body -->
                <div class="p-6 space-y-5">
                    <!-- Progress Bar -->
                    <div class="space-y-2">
                        <div class="w-full h-3 bg-gray-100 rounded-full overflow-hidden p-0.5 border border-gray-200/50">
                            <div 
                                class="h-full rounded-full transition-all duration-500"
                                :class="updateError ? 'bg-red-500' : 'bg-gradient-to-r from-emerald-500 via-teal-500 to-primary'"
                                :style="{ width: `${updateProgress}%` }"
                            ></div>
                        </div>
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-bold text-dark flex items-center gap-1.5">
                                <i :class="isUpdating ? 'ri-loader-4-line animate-spin text-primary' : 'ri-information-line text-gray-400'"></i>
                                {{ updateStatusText }}
                            </span>
                            <span class="text-gray-400 font-mono text-[11px]">Langkah {{ currentStep }}/4</span>
                        </div>
                    </div>

                    <!-- Lock Banner Warning -->
                    <div class="p-3 bg-amber-50 border border-amber-200/80 rounded-xl flex items-center gap-2.5 text-xs text-amber-900 font-medium">
                        <i class="ri-lock-line text-base text-amber-600 shrink-0"></i>
                        <span>Aplikasi dan tombol navigasi dikunci sementara demi mencegah inkonsistensi database.</span>
                    </div>

                    <!-- Error Alert Box -->
                    <div v-if="updateError" class="p-4 bg-red-50 text-red-800 rounded-2xl border border-red-200 text-xs space-y-1">
                        <div class="font-bold flex items-center gap-1.5 text-red-900">
                            <i class="ri-close-circle-fill text-base text-red-600"></i>
                            Gagal Memperbarui Sistem
                        </div>
                        <p class="font-mono leading-relaxed pl-5">{{ updateError }}</p>
                    </div>

                    <!-- Terminal Console Log Box -->
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between text-[11px] font-bold text-gray-400 uppercase tracking-wider">
                            <span>Log Terminal Proses</span>
                            <span class="font-mono text-[10px] text-gray-400">{{ updateLogs.length }} Baris</span>
                        </div>
                        <div class="bg-slate-950 rounded-2xl p-4 font-mono text-[11px] text-emerald-400 space-y-1.5 max-h-48 overflow-y-auto border border-slate-800 shadow-inner">
                            <div v-for="(log, idx) in updateLogs" :key="idx" class="leading-relaxed">
                                <span class="text-slate-500 select-none">&gt;</span> {{ log }}
                            </div>
                        </div>
                    </div>

                    <!-- Modal Footer Actions (Hanya muncul jika Error atau selesai) -->
                    <div v-if="updateError" class="pt-2 flex justify-end">
                        <button
                            type="button"
                            @click="closeUpdateModal"
                            class="px-5 py-2.5 rounded-xl font-bold text-gray-700 bg-gray-100 hover:bg-gray-200 transition text-xs shadow-sm flex items-center gap-1.5"
                        >
                            <i class="ri-close-line"></i> Tutup & Kembali
                        </button>
                    </div>

                    <div v-else-if="updateProgress === 100" class="pt-2 text-center text-xs font-bold text-emerald-600 flex items-center justify-center gap-2 animate-pulse">
                        <i class="ri-refresh-line animate-spin"></i>
                        <span>Memuat ulang halaman dalam beberapa detik...</span>
                    </div>

                    <div v-else class="pt-1 text-center text-[11px] text-gray-400 font-medium">
                        Harap tidak mematikan daya perangkat atau memutuskan jaringan internet.
                    </div>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
