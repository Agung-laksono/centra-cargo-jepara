<script setup>
import { ref, onMounted, onUnmounted, watch, computed, nextTick } from 'vue';
import axios from 'axios';
import localforage from 'localforage';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { useForm, Head, Link, router } from '@inertiajs/vue3';
import SwipeableTabs from '@/Components/SwipeableTabs.vue';
import { useTabCache } from '@/Composables/useTabCache';
import { useFilterCache } from '@/Composables/useFilterCache';
import AppDrawer from '@/Components/AppDrawer.vue';
import LoadMoreButton from '@/Components/LoadMoreButton.vue';
import { Browser } from '@capacitor/browser';
import { Capacitor } from '@capacitor/core';

const isSearchExpanded = ref(false);

const filteredItems = (query) => {
    if (!query) return props.suggestedItems;
    const q = query.toLowerCase();
    return props.suggestedItems.filter(item => item.toLowerCase().includes(q));
};

// ---------------------------------------------------------
// PROPS (Data dari Controller)
// ---------------------------------------------------------
const props = defineProps({
    senders: {
        type: Array,
        default: () => []
    },
    recipients: {
        type: Array,
        default: () => []
    },
    suggestedItems: {
        type: Array,
        default: () => []
    },
    units: {
        type: Array,
        default: () => []
    },
    recentShipments: {
        type: Array,
        default: () => []
    }
});

// ---------------------------------------------------------
// DATA API WILAYAH (OFFLINE READY)
// ---------------------------------------------------------
const DB_WILAYAH = 'jepara_wilayah_master';
const isWilayahDownloading = ref(false);

const precacheWilayah = async () => {
    try {
        let cached = await localforage.getItem(DB_WILAYAH);
        if (!cached || !Array.isArray(cached) || cached.length === 0) {
            isWilayahDownloading.value = true;
            console.log("Mengunduh Master Data Wilayah (5 MB) untuk Offline Mode...");
            const res = await fetch('/wilayah.json');
            if (res.ok) {
                const data = await res.json();
                if (Array.isArray(data)) {
                    await localforage.setItem(DB_WILAYAH, data);
                }
            }
            isWilayahDownloading.value = false;
            console.log("Selesai mengunduh!");
        }
    } catch(e) {
        console.error("Gagal precache wilayah", e);
        isWilayahDownloading.value = false;
    }
};

const getWilayahOffline = async (type, parentId = null) => {
    const data = await localforage.getItem(DB_WILAYAH) || [];
    let filtered = [];
    if (type === 'provinces') {
        filtered = data.filter(d => d.type === 'province');
    } else {
        filtered = data.filter(d => d.type === type && d.parent_id == parentId);
    }
    return filtered.sort((a,b) => a.name.localeCompare(b.name));
};

// Helper fetch wilayah aman (online API dengan fallback otomatis ke localforage jika offline atau server 500)
const fetchWilayahData = async (url, offlineType, parentId = null) => {
    if (navigator.onLine) {
        try {
            const res = await fetch(url);
            if (res.ok) {
                const data = await res.json();
                if (Array.isArray(data)) return data;
            }
        } catch (e) {
            console.warn(`Fallback offline untuk ${url}:`, e);
        }
    }
    return await getWilayahOffline(offlineType, parentId);
};

const provinces = ref([]);
const cities = ref([]);
const districts = ref([]);
const villages = ref([]);

const selectedProvinceId = ref('');
const selectedCityId = ref('');
const selectedDistrictId = ref('');
let isProgrammaticWilayahUpdate = false;

const availableUnits = ref([...(props.units || [])]);
watch(() => props.units, (newUnits) => {
    if (Array.isArray(newUnits)) {
        const merged = new Set([...newUnits, ...availableUnits.value]);
        availableUnits.value = Array.from(merged);
    }
});

// Fetch list Provinsi saat komponen dimuat
onMounted(async () => {
    precacheWilayah();
    provinces.value = await fetchWilayahData('/api/wilayah/provinces', 'provinces');
});

// Watcher untuk Provinsi -> Fetch Kota
watch(selectedProvinceId, async (newId) => {
    if (isProgrammaticWilayahUpdate) return;
    cities.value = []; districts.value = []; villages.value = [];
    selectedCityId.value = ''; selectedDistrictId.value = '';
    form.destination_province = ''; form.destination_city = ''; form.destination_district = ''; form.destination_village = '';
    
    if (newId) {
        const prov = provinces.value.find(p => String(p.id) === String(newId));
        if(prov) form.destination_province = { id: prov.id, name: prov.name };
        cities.value = await fetchWilayahData(`/api/wilayah/regencies/${newId}`, 'regency', newId);
    }
});

// Watcher untuk Kota -> Fetch Kecamatan
watch(selectedCityId, async (newId) => {
    if (isProgrammaticWilayahUpdate) return;
    districts.value = []; villages.value = [];
    selectedDistrictId.value = '';
    form.destination_city = ''; form.destination_district = ''; form.destination_village = '';
    
    if (newId) {
        const city = cities.value.find(c => String(c.id) === String(newId));
        if(city) form.destination_city = { id: city.id, name: city.name };
        districts.value = await fetchWilayahData(`/api/wilayah/districts/${newId}`, 'district', newId);
    }
});

// Watcher untuk Kecamatan -> Fetch Kelurahan
watch(selectedDistrictId, async (newId) => {
    if (isProgrammaticWilayahUpdate) return;
    villages.value = [];
    form.destination_district = ''; form.destination_village = '';
    
    if (newId) {
        const dist = districts.value.find(d => String(d.id) === String(newId));
        if(dist) form.destination_district = { id: dist.id, name: dist.name };
        villages.value = await fetchWilayahData(`/api/wilayah/villages/${newId}`, 'village', newId);
    }
});

const populateWilayahHierarchy = async ({ province, city, district, village }) => {
    isProgrammaticWilayahUpdate = true;
    try {
        if (provinces.value.length === 0) {
            provinces.value = await fetchWilayahData('/api/wilayah/provinces', 'provinces');
        }

        const provName = (typeof province === 'object' ? province?.name : province) || '';
        const cityName = (typeof city === 'object' ? city?.name : city) || '';
        const distName = (typeof district === 'object' ? district?.name : district) || '';
        const vilName = (typeof village === 'object' ? village?.name : village) || '';

        const targetProv = provinces.value.find(p =>
            (province?.id && String(p.id) === String(province.id)) ||
            (p.name && provName && p.name.toLowerCase() === provName.toLowerCase())
        );

        selectedProvinceId.value = '';
        selectedCityId.value = '';
        selectedDistrictId.value = '';
        cities.value = [];
        districts.value = [];
        villages.value = [];
        form.destination_province = '';
        form.destination_city = '';
        form.destination_district = '';
        form.destination_village = '';

        if (!targetProv) return;

        selectedProvinceId.value = targetProv.id;
        form.destination_province = { id: targetProv.id, name: targetProv.name };
        const regList = await fetchWilayahData(`/api/wilayah/regencies/${targetProv.id}`, 'regency', targetProv.id);
        cities.value = regList;

        const targetCity = regList.find(c =>
            (city?.id && String(c.id) === String(city.id)) ||
            (c.name && cityName && c.name.toLowerCase() === cityName.toLowerCase())
        );
        if (!targetCity) return;

        selectedCityId.value = targetCity.id;
        form.destination_city = { id: targetCity.id, name: targetCity.name };
        const distList = await fetchWilayahData(`/api/wilayah/districts/${targetCity.id}`, 'district', targetCity.id);
        districts.value = distList;

        const targetDist = distList.find(d =>
            (district?.id && String(d.id) === String(district.id)) ||
            (d.name && distName && d.name.toLowerCase() === distName.toLowerCase())
        );
        if (!targetDist) return;

        selectedDistrictId.value = targetDist.id;
        form.destination_district = { id: targetDist.id, name: targetDist.name };
        const vilList = await fetchWilayahData(`/api/wilayah/villages/${targetDist.id}`, 'village', targetDist.id);
        villages.value = vilList;

        if (vilName) {
            const matchedVil = vilList.find(v => v.name && v.name.toLowerCase() === vilName.toLowerCase());
            form.destination_village = matchedVil ? matchedVil.name : vilName;
        }
    } finally {
        await nextTick();
        isProgrammaticWilayahUpdate = false;
    }
};

// ---------------------------------------------------------
// STATE & DATA
// ---------------------------------------------------------
const DB_RESI_QUEUE = 'resi_sync_queue';

const queueResiSync = async (data) => {
    let queue = await localforage.getItem(DB_RESI_QUEUE) || [];
    queue.push({ ...data, temp_id: 'TEMP-' + new Date().getTime() });
    await localforage.setItem(DB_RESI_QUEUE, queue);
    syncResiToServer();
};

const syncResiToServer = async () => {
    if (!navigator.onLine) return;
    
    let queue = await localforage.getItem(DB_RESI_QUEUE) || [];
    if (queue.length === 0) return;
    
    let failedQueue = [];
    for (let data of queue) {
        try {
            await axios.post('/shipments', data);
        } catch (error) {
            failedQueue.push(data);
        }
    }
    await localforage.setItem(DB_RESI_QUEUE, failedQueue);
    // Reload halaman jika berhasil supaya data tampil di tabel
    if(failedQueue.length < queue.length) {
        window.location.reload();
    }
};

onMounted(async () => {
    window.addEventListener('online', syncResiToServer);
    syncResiToServer();
});

onUnmounted(() => {
    window.removeEventListener('online', syncResiToServer);
});

// Menggunakan useForm Inertia agar lebih mudah mengirim data ke backend nanti
const form = useForm({
    sender_id: '',
    recipient_id: '',
    metode_pickup: 'PICKUP', // Default ke Minta Dijemput Armada
    recipient_name: '',
    recipient_phone: '',
    destination_province: '',
    destination_city: '',
    destination_district: '',
    destination_village: '',
    recipient_address: '',
    recipient_maps_url: '',
    payment_type: 'COD',
    freight_payer: 'SENDER',
    goods_value: '',
    freight_fee: '',
    
    // Items Barang
    items: [{ name: '', unit: '', qty: '', koli_per_item: '', showSuggest: false }]
});

// Total Koli Keseluruhan Resi
const totalKoliKeseluruhan = computed(() => {
    return form.items.reduce((sum, item) => sum + (Number(item.koli_per_item) || 0), 0);
});

// Pantau perubahan tipe pembayaran: Jika Lunas (PREPAID), tagihan otomatis 0
watch(() => form.payment_type, (newType) => {
    if (newType === 'PREPAID') {
        form.goods_value = '0';
        form.freight_payer = 'SENDER';
    } else {
        if (form.goods_value === '0') {
            form.goods_value = '';
        }
    }
});

const searchSenderQuery = ref('');
const showSenderDropdown = ref(false);

const handleSenderBlur = () => {
    setTimeout(() => { showSenderDropdown.value = false; }, 300);
};

const filteredSenders = computed(() => {
    if (!searchSenderQuery.value) return props.senders;
    const query = searchSenderQuery.value.toLowerCase();
    return props.senders.filter(s => 
        s.business_name.toLowerCase().includes(query) ||
        s.phone.includes(query)
    );
});

const resetSender = () => {
    form.sender_id = '';
    searchSenderQuery.value = '';
};

const selectSender = (sender) => {
    form.sender_id = sender.id;
    searchSenderQuery.value = `${sender.business_name} (${sender.phone})`;
    showSenderDropdown.value = false;
};

const selectFirstSender = () => {
    if (filteredSenders.value.length > 0) {
        selectSender(filteredSenders.value[0]);
    }
};

const searchRecipientQuery = ref('');
const showRecipientDropdown = ref(false);
const showPhoneDropdown = ref(false);
const showAddressDropdown = ref(false);

const localRecipients = ref([...(props.recipients || [])]);
watch(() => props.recipients, (val) => {
    if (Array.isArray(val)) {
        localRecipients.value = [...val];
    }
});

const remoteNameRecipients = ref([]);
const remotePhoneRecipients = ref([]);
const remoteAddressRecipients = ref([]);

let nameSearchTimer = null;
let phoneSearchTimer = null;
let addressSearchTimer = null;

const normalizePhoneForMatch = (phone) => {
    let digits = String(phone || '').replace(/\D/g, '');
    if (digits.startsWith('62')) {
        digits = '0' + digits.slice(2);
    }
    return digits;
};

const formatRecipientRegion = (recipient) => {
    const dist = typeof recipient.destination_district === 'object' ? recipient.destination_district?.name : recipient.destination_district;
    const city = typeof recipient.destination_city === 'object' ? recipient.destination_city?.name : recipient.destination_city;
    if (dist && city) return `${dist}, ${city}`;
    return city || dist || 'Riwayat';
};

const dedupeRecipients = (list, limit = 8) => {
    const seen = new Set();
    const result = [];
    for (const r of list) {
        if (!r || !r.recipient_name) continue;
        const key = `${String(r.recipient_name).trim().toLowerCase()}|${normalizePhoneForMatch(r.recipient_phone)}|${String(r.recipient_address || '').trim().toLowerCase()}`;
        if (seen.has(key)) continue;
        seen.add(key);
        result.push(r);
        if (result.length >= limit) break;
    }
    return result;
};

const fetchRemoteRecipients = async (type, q, targetRef) => {
    if (!navigator.onLine || String(q || '').trim().length < 3) {
        targetRef.value = [];
        return;
    }
    try {
        const res = await axios.get(route('api.recipients.search'), { params: { type, q } });
        if (Array.isArray(res.data?.recipients)) {
            targetRef.value = res.data.recipients;
        }
    } catch (e) {
        // Abaikan jika offline / gagal, tetap gunakan cache props.recipients
    }
};

const handleRecipientBlur = () => {
    setTimeout(() => { showRecipientDropdown.value = false; }, 250);
};

const handlePhoneBlur = () => {
    setTimeout(() => { showPhoneDropdown.value = false; }, 250);
};

const handleAddressBlur = () => {
    setTimeout(() => { showAddressDropdown.value = false; }, 250);
};

const onRecipientNameInput = (val) => {
    form.recipient_name = val;
    showRecipientDropdown.value = true;
    clearTimeout(nameSearchTimer);
    if (String(val || '').trim().length >= 3) {
        nameSearchTimer = setTimeout(() => fetchRemoteRecipients('name', val, remoteNameRecipients), 250);
    } else {
        remoteNameRecipients.value = [];
    }
};

const onRecipientPhoneInput = () => {
    if (isRecipientSelected.value) return;
    const norm = normalizePhoneForMatch(form.recipient_phone);
    clearTimeout(phoneSearchTimer);
    if (norm.length >= 5) {
        showPhoneDropdown.value = true;
        phoneSearchTimer = setTimeout(() => fetchRemoteRecipients('phone', form.recipient_phone, remotePhoneRecipients), 250);
    } else {
        showPhoneDropdown.value = false;
        remotePhoneRecipients.value = [];
    }
};

const onRecipientAddressInput = () => {
    if (isRecipientSelected.value) return;
    const val = String(form.recipient_address || '').trim();
    clearTimeout(addressSearchTimer);
    if (val.length >= 4) {
        showAddressDropdown.value = true;
        addressSearchTimer = setTimeout(() => fetchRemoteRecipients('address', val, remoteAddressRecipients), 250);
    } else {
        showAddressDropdown.value = false;
        remoteAddressRecipients.value = [];
    }
};

const filteredRecipients = computed(() => {
    const combined = [...remoteNameRecipients.value, ...localRecipients.value];
    if (!searchRecipientQuery.value) return dedupeRecipients(combined, 12);
    const query = searchRecipientQuery.value.toLowerCase();
    const normQuery = normalizePhoneForMatch(searchRecipientQuery.value);
    const matched = combined.filter(r =>
        r.recipient_name?.toLowerCase().includes(query) ||
        r.recipient_phone?.includes(query) ||
        (normQuery.length >= 4 && normalizePhoneForMatch(r.recipient_phone).includes(normQuery))
    );
    return dedupeRecipients(matched, 10);
});

const matchedPhoneRecipients = computed(() => {
    if (isRecipientSelected.value) return [];
    const normQuery = normalizePhoneForMatch(form.recipient_phone);
    if (normQuery.length < 5) return [];

    const combined = [...remotePhoneRecipients.value, ...localRecipients.value];
    const matched = combined.filter(r => {
        const normPhone = normalizePhoneForMatch(r.recipient_phone);
        return normPhone && (normPhone.includes(normQuery) || normQuery.includes(normPhone));
    });
    return dedupeRecipients(matched, 6);
});

const matchedAddressRecipients = computed(() => {
    if (isRecipientSelected.value) return [];
    const raw = String(form.recipient_address || '').trim().toLowerCase();
    if (raw.length < 4) return [];

    const tokens = raw.split(/\s+/).filter(t => t.length >= 2);
    if (tokens.length === 0) return [];

    const combined = [...remoteAddressRecipients.value, ...localRecipients.value];
    const matched = combined.filter(r => {
        const addr = String(r.recipient_address || '').toLowerCase();
        return addr.length > 0 && tokens.every(t => addr.includes(t));
    });
    return dedupeRecipients(matched, 6);
});

const isRecipientSelected = ref(false);

const resetRecipient = () => {
    isRecipientSelected.value = false;
    form.recipient_id = '';
    searchRecipientQuery.value = '';
    searchWilayahQuery.value = '';
    aiFillNotice.value = null;
    showRecipientDropdown.value = false;
    showPhoneDropdown.value = false;
    showAddressDropdown.value = false;
    remoteNameRecipients.value = [];
    remotePhoneRecipients.value = [];
    remoteAddressRecipients.value = [];
    form.recipient_name = '';
    form.recipient_phone = '';
    form.recipient_address = '';
    form.recipient_maps_url = '';
    selectedProvinceId.value = ''; // ini akan memicu watcher membersihkan data kota dst
};

const selectRecipient = async (recipient) => {
    form.recipient_id = recipient.id || recipient.recipient_id || '';
    form.recipient_name = recipient.recipient_name;
    form.recipient_phone = recipient.recipient_phone;
    form.recipient_address = recipient.recipient_address || '';
    form.recipient_maps_url = recipient.recipient_maps_url || '';
    searchRecipientQuery.value = recipient.recipient_name;
    showRecipientDropdown.value = false;
    showPhoneDropdown.value = false;
    showAddressDropdown.value = false;
    isRecipientSelected.value = true;

    await populateWilayahHierarchy({
        province: recipient.destination_province,
        city: recipient.destination_city,
        district: recipient.destination_district,
        village: recipient.destination_village,
    });
};

// ---------------------------------------------------------
// EDIT MASTER PENERIMA (UPDATE SEKALI UNTUK SEMUA RESI BERIKUTNYA)
// ---------------------------------------------------------
const isEditRecipientModalOpen = ref(false);
const isSavingRecipient = ref(false);
const editRecipientError = ref('');
const editRecipientData = ref({
    id: '',
    recipient_name: '',
    recipient_phone: '',
    recipient_address: '',
    recipient_maps_url: '',
    destination_village: '',
});
const editProvinceId = ref('');
const editCityId = ref('');
const editDistrictId = ref('');
const editCities = ref([]);
const editDistricts = ref([]);
const editVillages = ref([]);
let isProgrammaticEditWilayah = false;

watch(editProvinceId, async (newId) => {
    if (isProgrammaticEditWilayah) return;
    editCities.value = [];
    editDistricts.value = [];
    editVillages.value = [];
    editCityId.value = '';
    editDistrictId.value = '';
    editRecipientData.value.destination_village = '';
    if (newId) {
        editCities.value = await fetchWilayahData(`/api/wilayah/regencies/${newId}`, 'regency', newId);
    }
});

watch(editCityId, async (newId) => {
    if (isProgrammaticEditWilayah) return;
    editDistricts.value = [];
    editVillages.value = [];
    editDistrictId.value = '';
    editRecipientData.value.destination_village = '';
    if (newId) {
        editDistricts.value = await fetchWilayahData(`/api/wilayah/districts/${newId}`, 'district', newId);
    }
});

watch(editDistrictId, async (newId) => {
    if (isProgrammaticEditWilayah) return;
    editVillages.value = [];
    editRecipientData.value.destination_village = '';
    if (newId) {
        editVillages.value = await fetchWilayahData(`/api/wilayah/villages/${newId}`, 'village', newId);
    }
});

const openEditRecipientModal = async () => {
    if (!form.recipient_id) return;
    editRecipientError.value = '';
    editRecipientData.value = {
        id: form.recipient_id,
        recipient_name: form.recipient_name,
        recipient_phone: form.recipient_phone,
        recipient_address: form.recipient_address || '',
        recipient_maps_url: form.recipient_maps_url || '',
        destination_village: form.destination_village || '',
    };
    isEditRecipientModalOpen.value = true;

    isProgrammaticEditWilayah = true;
    try {
        if (provinces.value.length === 0) {
            provinces.value = await fetchWilayahData('/api/wilayah/provinces', 'provinces');
        }
        editProvinceId.value = selectedProvinceId.value || '';
        editCities.value = editProvinceId.value
            ? await fetchWilayahData(`/api/wilayah/regencies/${editProvinceId.value}`, 'regency', editProvinceId.value)
            : [];
        editCityId.value = selectedCityId.value || '';
        editDistricts.value = editCityId.value
            ? await fetchWilayahData(`/api/wilayah/districts/${editCityId.value}`, 'district', editCityId.value)
            : [];
        editDistrictId.value = selectedDistrictId.value || '';
        editVillages.value = editDistrictId.value
            ? await fetchWilayahData(`/api/wilayah/villages/${editDistrictId.value}`, 'village', editDistrictId.value)
            : [];
    } finally {
        await nextTick();
        isProgrammaticEditWilayah = false;
    }
};

const saveEditedRecipient = async () => {
    if (!editRecipientData.value.id) return;
    const prov = provinces.value.find(p => String(p.id) === String(editProvinceId.value));
    const city = editCities.value.find(c => String(c.id) === String(editCityId.value));
    const dist = editDistricts.value.find(d => String(d.id) === String(editDistrictId.value));

    if (!editRecipientData.value.recipient_name.trim() || !editRecipientData.value.recipient_phone.trim() || !prov || !city || !dist) {
        editRecipientError.value = 'Nama, No. WhatsApp, Provinsi, Kota/Kab, dan Kecamatan wajib diisi.';
        return;
    }

    isSavingRecipient.value = true;
    editRecipientError.value = '';
    try {
        const res = await axios.put(route('recipients.update', editRecipientData.value.id), {
            recipient_name: editRecipientData.value.recipient_name,
            recipient_phone: editRecipientData.value.recipient_phone,
            recipient_address: editRecipientData.value.recipient_address,
            recipient_maps_url: editRecipientData.value.recipient_maps_url,
            destination_province: { id: prov.id, name: prov.name },
            destination_city: { id: city.id, name: city.name },
            destination_district: { id: dist.id, name: dist.name },
            destination_village: editRecipientData.value.destination_village || null,
        });

        const updated = res.data?.recipient;
        if (updated) {
            const idx = localRecipients.value.findIndex(r => String(r.id || r.recipient_id) === String(updated.id));
            if (idx >= 0) {
                localRecipients.value.splice(idx, 1, updated);
            } else {
                localRecipients.value.unshift(updated);
            }
            await selectRecipient(updated);
        }
        isEditRecipientModalOpen.value = false;
    } catch (err) {
        editRecipientError.value = err.response?.data?.message || 'Gagal memperbarui Master Penerima.';
    } finally {
        isSavingRecipient.value = false;
    }
};

const selectFirstRecipient = () => {
    if (filteredRecipients.value.length > 0) {
        selectRecipient(filteredRecipients.value[0]);
    }
};

// Global Wilayah Search
const searchWilayahQuery = ref('');
const wilayahResults = ref([]);
const showWilayahDropdown = ref(false);

const handleWilayahBlur = () => {
    setTimeout(() => { showWilayahDropdown.value = false; }, 300);
};

const searchWilayah = async (event) => {
    const query = event.target.value;
    searchWilayahQuery.value = query;
    if (query.length < 3) {
        wilayahResults.value = [];
        showWilayahDropdown.value = false;
        return;
    }
    
    let loaded = false;
    if (navigator.onLine) {
        try {
            const res = await axios.get(route('api.wilayah.search'), { params: { q: query } });
            if (Array.isArray(res.data)) {
                wilayahResults.value = res.data;
                loaded = true;
            }
        } catch(e) {
            console.warn("Online search gagal, beralih ke offline search", e);
        }
    }
    
    if (!loaded) {
        try {
            // Pencarian Offline manual (Mencari di dalam 72.000 baris)
            const allData = await localforage.getItem(DB_WILAYAH) || [];
            const terms = query.toLowerCase().split(' ');
            
            // Cari kecocokan di village atau district
            let matches = allData.filter(d => 
                (d.type === 'village' || d.type === 'district') && 
                terms.every(t => d.name.toLowerCase().includes(t))
            ).slice(0, 15);
            
            // Format ulang agar strukturnya mirip API online
            wilayahResults.value = matches.map(m => {
                let district = m.type === 'district' ? m : allData.find(d => d.id == m.parent_id);
                let city = district ? allData.find(c => c.id == district.parent_id) : null;
                let prov = city ? allData.find(p => p.id == city.parent_id) : null;
                
                return {
                    village_id: m.type === 'village' ? m.id : null,
                    village_name: m.type === 'village' ? m.name : '',
                    district_id: district ? district.id : null,
                    district_name: district ? district.name : '',
                    city_id: city ? city.id : null,
                    city_name: city ? city.name : '',
                    province_id: prov ? prov.id : null,
                    province_name: prov ? prov.name : ''
                };
            });
        } catch(e) {
            console.error("Error offline wilayah search:", e);
        }
    }
    showWilayahDropdown.value = true;
};

const selectWilayah = async (wil) => {
    searchWilayahQuery.value = `${wil.village_name}, ${wil.district_name}, ${wil.city_name}, ${wil.province_name}`;
    showWilayahDropdown.value = false;

    await populateWilayahHierarchy({
        province: { id: wil.province_id, name: wil.province_name },
        city: { id: wil.city_id, name: wil.city_name },
        district: { id: wil.district_id, name: wil.district_name },
        village: wil.village_name,
    });
};

const selectFirstWilayah = () => {
    if (wilayahResults.value.length > 0) {
        selectWilayah(wilayahResults.value[0]);
    }
};

// Modal state untuk Pengirim Baru
const isModalOpen = ref(false);
const newSenderForm = useForm({
    business_name: '',
    owner_name: '',
    phone: '',
    address: '',
    province: '',
    city: '',
    district: '',
    village: '',
    maps_url: '',
    bank_name: '',
    bank_account_number: '',
    bank_account_name: ''
});

// ID Jawa Tengah = '33', ID Jepara = '3320'
const JATENG_ID = '33';
const JEPARA_ID = '3320';

const senderProvinceId = ref('');
const senderCityId = ref('');
const senderDistrictId = ref('');

const senderCities = ref([]);
const senderDistricts = ref([]);
const senderVillages = ref([]);

const isLuarJepara = ref(false);

const toggleLuarJepara = async () => {
    senderProvinceId.value = '';
    senderCityId.value = '';
    senderDistrictId.value = '';
    newSenderForm.province = '';
    newSenderForm.city = '';
    newSenderForm.district = '';
    newSenderForm.village = '';
    senderCities.value = [];
    senderDistricts.value = [];
    senderVillages.value = [];
    
    if (!isLuarJepara.value) {
        // Mode Jepara-First
        newSenderForm.province = 'JAWA TENGAH';
        newSenderForm.city = 'KABUPATEN JEPARA';
        senderDistricts.value = await fetchWilayahData(`/api/wilayah/districts/${JEPARA_ID}`, 'district', JEPARA_ID);
    } else {
        // Mode Luar Jepara (Tunggu provinces termuat)
        if (provinces.value.length === 0) {
            provinces.value = await fetchWilayahData('/api/wilayah/provinces', 'provinces');
        }
    }
};

// Buka modal dan auto-set Mode Jepara
const openSenderModal = async () => {
    // Reset state wilayah setiap kali modal dibuka agar tidak nyangkut data sebelumnya
    isLuarJepara.value = false;
    senderProvinceId.value = '';
    senderCityId.value = '';
    senderDistrictId.value = '';
    senderCities.value = [];
    senderDistricts.value = [];
    senderVillages.value = [];
    newSenderForm.reset();

    isModalOpen.value = true;
    
    // Default Mode: Jepara-First
    newSenderForm.province = 'JAWA TENGAH';
    newSenderForm.city = 'KABUPATEN JEPARA';
    senderDistricts.value = await fetchWilayahData(`/api/wilayah/districts/${JEPARA_ID}`, 'district', JEPARA_ID);
};

watch(senderProvinceId, async (newId) => {
    if (!isLuarJepara.value) return; // Abaikan jika bukan mode luar jepara
    
    senderCities.value = []; senderDistricts.value = []; senderVillages.value = [];
    senderCityId.value = ''; senderDistrictId.value = '';
    newSenderForm.city = ''; newSenderForm.district = ''; newSenderForm.village = '';
    
    if (newId) {
        const prov = provinces.value.find(p => p.id === newId);
        if(prov) newSenderForm.province = prov.name;
        senderCities.value = await fetchWilayahData(`/api/wilayah/regencies/${newId}`, 'regency', newId);
    }
});

watch(senderCityId, async (newId) => {
    if (!isLuarJepara.value) return; // Abaikan jika bukan mode luar jepara
    
    senderDistricts.value = []; senderVillages.value = [];
    senderDistrictId.value = '';
    newSenderForm.district = ''; newSenderForm.village = '';
    
    if (newId) {
        const city = senderCities.value.find(c => c.id === newId);
        if(city) newSenderForm.city = city.name;
        senderDistricts.value = await fetchWilayahData(`/api/wilayah/districts/${newId}`, 'district', newId);
    }
});

watch(senderDistrictId, async (newId) => {
    senderVillages.value = [];
    newSenderForm.village = '';
    
    if (newId) {
        const dist = senderDistricts.value.find(d => d.id === newId);
        if(dist) newSenderForm.district = dist.name;
        senderVillages.value = await fetchWilayahData(`/api/wilayah/villages/${newId}`, 'village', newId);
    }
});

// Custom Alert State
const showSuccessAlert = ref(false);
const successMessage = ref('');
const successPrintUrl = ref('');
const successWhatsappUrl = ref('');
const successTrackingNumber = ref('');
const copiedResi = ref(false);

const copyResi = async () => {
    if (!successTrackingNumber.value) return;
    try {
        await navigator.clipboard.writeText(successTrackingNumber.value);
        copiedResi.value = true;
        setTimeout(() => {
            copiedResi.value = false;
        }, 2000);
    } catch (e) {
        console.error('Gagal menyalin nomor resi:', e);
    }
};

const closeSuccessAlert = () => {
    showSuccessAlert.value = false;
    successPrintUrl.value = '';
    successWhatsappUrl.value = '';
    successTrackingNumber.value = '';
    copiedResi.value = false;
};

const lihatDaftarResi = () => {
    closeSuccessAlert();
    activeFilter.value = 'Semua';
    searchQuery.value = '';
    activeTab.value = 'list';
    window.scrollTo({ top: 0, behavior: 'smooth' });
};

// ---------------------------------------------------------
// METHODS
// ---------------------------------------------------------
const tambahItem = () => {
    form.items.push({ name: '', unit: '', qty: '', koli_per_item: '', showSuggest: false });
};

const activeUnitItemIndex = ref(null);
const isUnitModalOpen = ref(false);
const newUnitName = ref('');

const handleUnitChange = (item, index) => {
    if (item.unit === 'ADD_NEW') {
        activeUnitItemIndex.value = index;
        isUnitModalOpen.value = true;
    }
};

const closeUnitModal = () => {
    isUnitModalOpen.value = false;
    newUnitName.value = '';
    if (activeUnitItemIndex.value !== null) {
        if (form.items[activeUnitItemIndex.value].unit === 'ADD_NEW') {
            form.items[activeUnitItemIndex.value].unit = 'Pcs';
        }
        activeUnitItemIndex.value = null;
    }
};

const submitNewUnit = async () => {
    if (!newUnitName.value || newUnitName.value.trim() === '') return;
    try {
        const response = await axios.post('/api/units', { name: newUnitName.value.trim() });
        const addedUnit = response.data.unit;
        if (!availableUnits.value.includes(addedUnit)) {
            availableUnits.value.push(addedUnit);
        }
        if (activeUnitItemIndex.value !== null) {
            form.items[activeUnitItemIndex.value].unit = addedUnit;
        }
        closeUnitModal();
    } catch (error) {
        alert('Gagal: ' + (error.response?.data?.message || error.message));
    }
};

const pilihDariModal = (u) => {
    if (activeUnitItemIndex.value !== null) {
        form.items[activeUnitItemIndex.value].unit = u;
    }
    closeUnitModal();
};

const hapusItem = (index) => {
    if (form.items.length > 1) {
        form.items.splice(index, 1);
    }
};

const resetResiFormState = () => {
    form.reset();
    selectedProvinceId.value = '';
    selectedCityId.value = '';
    selectedDistrictId.value = '';
    searchSenderQuery.value = '';
    searchRecipientQuery.value = '';
    searchWilayahQuery.value = '';
    isRecipientSelected.value = false;
    aiFillNotice.value = null;
    currentStep.value = 1;
    maxStepReached.value = 1;
};

const simpanResi = () => {
    const dataToSave = {
        ...form.data(),
        freight_fee: String(form.freight_fee).replace(/[^0-9]/g, ''),
        goods_value: String(form.goods_value).replace(/[^0-9]/g, ''),
    };

    if (!navigator.onLine) {
        queueResiSync(dataToSave);
        alert("OFFLINE MODE: Resi sementara disimpan di HP Anda. Resi akan dikirim ke server dan diterbitkan secara resmi ketika internet kembali.");
        resetResiFormState();
        return;
    }

    // Bersihkan format Rupiah sebelum dikirim dan kirim request
    form.transform((data) => ({
        ...data,
        freight_fee: String(data.freight_fee).replace(/[^0-9]/g, ''),
        goods_value: data.payment_type === 'PREPAID' ? 0 : String(data.goods_value || 0).replace(/[^0-9]/g, ''),
        items: data.items.map(item => ({
            name: item.name,
            unit: item.unit,
            qty: Number(item.qty) || 1,
            koli_per_item: Number(item.koli_per_item) || 1
        }))
    })).post(route('shipments.store'), {
        onSuccess: (page) => {
            const flash = page.props?.flash || {};
            
            // Dapatkan tracking number dari flash atau fallback regex print_url
            let trNumber = flash.tracking_number;
            if (!trNumber && flash.print_url) {
                const match = flash.print_url.match(/shipments\/([^/]+)/);
                if (match) trNumber = match[1];
            }
            if (trNumber) {
                successTrackingNumber.value = trNumber;
            }

            if (flash.print_url) {
                successPrintUrl.value = flash.print_url;
            }

            if (successTrackingNumber.value) {
                // Generate WhatsApp URL
                const senderId = form.sender_id;
                const sender = props.senders.find(s => s.id === senderId);
                if (sender && sender.phone) {
                    let phone = sender.phone;
                    if (phone.startsWith('0')) phone = '62' + phone.substring(1);
                    
                    const waMsg = `Halo,\n\nResi pengiriman Anda telah berhasil dibuat!\nNomor Resi: *${successTrackingNumber.value}*\n\nSilakan klik link berikut untuk mengunduh / mencetak resi Anda:\n${flash.print_url}\n\nTerima kasih telah menggunakan layanan Jepara Cargo.`;
                    successWhatsappUrl.value = `https://wa.me/${phone}?text=${encodeURIComponent(waMsg)}`;
                }
            }
            
            if (flash.success) {
                successMessage.value = flash.success;
            } else if (successTrackingNumber.value) {
                successMessage.value = `Resi ${successTrackingNumber.value} telah berhasil dibuat dan disimpan!`;
            } else {
                successMessage.value = 'Resi berhasil dibuat dan disimpan ke dalam sistem.';
            }

            // Segera sinkronkan daftar resi terbaru
            if (page.props?.recentShipments && Array.isArray(page.props.recentShipments)) {
                localRecentShipments.value = [...page.props.recentShipments];
            } else {
                refreshRecentShipments();
            }
            
            // Reset form langsung setelah resi dibuat
            resetResiFormState();

            showSuccessAlert.value = true;
        },
        onError: (errors) => {
            alert("Mohon periksa kembali form Anda:\n" + Object.values(errors).join("\n"));
        }
    });
};

const cetakResi = async (url) => {
    // Normalisasi URL: Jika URL mengarah ke http://localhost:8000 padahal diakses via ngrok/LAN,
    // ganti domainnya ke domain yang sedang aktif (window.location.origin) agar tidak 404!
    let targetUrl = url;
    try {
        const parsed = new URL(url, window.location.origin);
        targetUrl = window.location.origin + parsed.pathname + parsed.search;
    } catch (e) {}

    const isMobile = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);

    if (isMobile) {
        // Jika Capacitor ada, gunakan plugin Browser agar tidak me-restart aplikasi (membuka Custom Tab)
        if (Capacitor.isNativePlatform()) {
            await Browser.open({ url: targetUrl });
        } else {
            // Fallback PWA / Web Mobile
            window.open(targetUrl, '_blank');
        }
    } else {
        // PC / Laptop: Cetak di tab yang sama menggunakan Hidden Iframe
        const iframe = document.createElement('iframe');
        iframe.style.display = 'none';
        iframe.src = targetUrl;
        document.body.appendChild(iframe);
        
        iframe.onload = () => {
            iframe.contentWindow.focus();
            iframe.contentWindow.print();
            
            // Bersihkan iframe setelah beberapa detik secara aman
            setTimeout(() => {
                try {
                    if (iframe && iframe.parentNode) {
                        iframe.parentNode.removeChild(iframe);
                    }
                } catch (e) {}
            }, 5000);
        };
    }
};

const openUrl = async (url) => {
    const isMobile = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
    if (isMobile && Capacitor.isNativePlatform()) {
        await Browser.open({ url: url });
    } else {
        window.open(url, '_blank');
    }
};

const simpanPengirim = () => {
    const submittedBusinessName = newSenderForm.business_name;
    const submittedPhone = newSenderForm.phone;

    newSenderForm.post(route('senders.store'), {
        onSuccess: (page) => {
            const flashSender = page.props?.flash?.created_sender;
            const refreshedSenders = page.props?.senders || props.senders;
            const matched = refreshedSenders.find(s =>
                (flashSender?.id && s.id === flashSender.id) ||
                (s.business_name === submittedBusinessName && s.phone === submittedPhone)
            );
            if (matched) {
                selectSender(matched);
            }

            successMessage.value = 'Pengirim berhasil ditambahkan dan langsung dipilih!';
            showSuccessAlert.value = true;
            isModalOpen.value = false;
            newSenderForm.reset();
        },
        onError: (errors) => {
            alert("Gagal menambahkan pengirim. Pastikan kolom yang bertanda bintang terisi:\n" + Object.values(errors).join("\n"));
        },
        preserveScroll: true
    });
};

const formatRupiahInput = (field) => {
    let rawValue = String(form[field]).replace(/[^0-9]/g, '');
    if (!rawValue) {
        form[field] = '';
        return;
    }
    form[field] = new Intl.NumberFormat('id-ID').format(rawValue);
};

// Stepper Logic
// Tabs state
const { activeTab, scrollPositions: tabScrollPositions } = useTabCache('jepara_buatresi_active_tab', 'form');

const currentStep = ref(1);
const maxStepReached = ref(1);

const steps = [
    { num: 1, title: 'Pengirim', icon: 'ri-store-2-fill' },
    { num: 2, title: 'Penerima', icon: 'ri-user-location-fill' },
    { num: 3, title: 'Barang', icon: 'ri-box-3-fill' },
    { num: 4, title: 'Keuangan', icon: 'ri-wallet-3-fill' },
];

const searchQuery = ref('');
const activeFilter = useFilterCache('jepara_buatresi_active_filter', 'Semua');
const showFiltersCache = useFilterCache('jepara_buatresi_show_filters', false);
const showFilters = computed({
    get: () => activeTab.value === 'list' && showFiltersCache.value,
    set: (val) => { showFiltersCache.value = val; }
});
const hasActiveFilters = computed(() => activeFilter.value !== 'Semua');

const localRecentShipments = ref([...(props.recentShipments || [])]);
const loadingMore = ref(false);
const hasMoreShipments = ref(props.recentShipments?.length === 20);
const isRefreshingShipments = ref(false);

watch(() => props.recentShipments, (newVal) => {
    if (newVal && Array.isArray(newVal)) {
        localRecentShipments.value = [...newVal];
    }
}, { deep: true });

const refreshRecentShipments = async () => {
    isRefreshingShipments.value = true;
    try {
        const res = await axios.get(route('api.recent-shipments'), {
            params: {
                offset: 0,
                limit: 20
            }
        });
        const shipments = res.data?.shipments || [];
        localRecentShipments.value = [...shipments];
        hasMoreShipments.value = shipments.length === 20;
    } catch (error) {
        console.error("Gagal refresh resi terbaru:", error);
    } finally {
        isRefreshingShipments.value = false;
    }
};

const loadMore = async () => {
    if (loadingMore.value || !hasMoreShipments.value) return;
    loadingMore.value = true;
    try {
        const res = await axios.get(route('api.recent-shipments'), {
            params: {
                offset: localRecentShipments.value.length,
                limit: 20
            }
        });
        const newShipments = res.data.shipments || [];
        if (newShipments.length < 20) {
            hasMoreShipments.value = false;
        }
        localRecentShipments.value.push(...newShipments);
    } catch (error) {
        console.error("Gagal memuat resi tambahan:", error);
    } finally {
        loadingMore.value = false;
    }
};

const statusFilterOptions = [
    { value: 'Semua', label: 'Semua' },
    { value: 'MENUNGGU_BARANG', label: 'Menunggu Barang' },
    { value: 'Di Gudang', label: 'Di Gudang' },
    { value: 'Dalam Perjalanan', label: 'Dalam Perjalanan' },
    { value: 'Selesai', label: 'Selesai' },
    { value: 'Kendala', label: 'Kendala' },
];

const formatStatusLabel = (status) => {
    const map = {
        MENUNGGU_BARANG: 'Menunggu Barang',
        Diterima: 'Menunggu Barang',
        DI_GUDANG: 'Di Gudang',
        DALAM_PENGIRIMAN: 'Dalam Perjalanan',
        SELESAI: 'Selesai',
    };
    return map[status] || status || 'Menunggu Barang';
};

const getStatusBadgeClass = (status) => {
    if (status === 'Selesai' || status === 'SELESAI') return 'bg-emerald-100 text-emerald-700';
    if (status === 'Di Gudang' || status === 'DI_GUDANG') return 'bg-blue-100 text-blue-700';
    if (status === 'Dalam Perjalanan' || status === 'DALAM_PENGIRIMAN') return 'bg-indigo-100 text-indigo-700';
    if (status === 'Kendala') return 'bg-red-100 text-red-700';
    return 'bg-amber-100 text-amber-800';
};

const filteredRecentShipments = computed(() => {
    let data = localRecentShipments.value;
    
    // Filter
    if (activeFilter.value !== 'Semua') {
        if (activeFilter.value === 'MENUNGGU_BARANG') {
            data = data.filter(s => s.current_status === 'MENUNGGU_BARANG' || s.current_status === 'Diterima' || !s.current_status);
        } else {
            data = data.filter(s => s.current_status === activeFilter.value);
        }
    }
    
    // Search
    if (searchQuery.value) {
        const q = searchQuery.value.toLowerCase();
        data = data.filter(s => 
            s.tracking_number.toLowerCase().includes(q) ||
            s.sender_name.toLowerCase().includes(q) ||
            s.recipient_name.toLowerCase().includes(q) ||
            s.destination.toLowerCase().includes(q)
        );
    }
    
    return data;
});

const areAllItemsValid = computed(() => {
    return form.items.length > 0 && form.items.every(item =>
        item.name && item.name.trim() !== '' && Number(item.qty) >= 1 && Number(item.koli_per_item) >= 1
    );
});

const isFinanceValid = computed(() => {
    const hasFreight = String(form.freight_fee ?? '').replace(/[^0-9]/g, '') !== '';
    const hasGoods = form.payment_type === 'PREPAID' || String(form.goods_value ?? '').replace(/[^0-9]/g, '') !== '';
    return hasFreight && hasGoods;
});

const isStepComplete = (stepNum) => {
    if (stepNum === 1) return !!form.sender_id;
    if (stepNum === 2) return !!form.recipient_name && !!form.recipient_phone && !!selectedProvinceId.value && !!selectedCityId.value && !!selectedDistrictId.value;
    if (stepNum === 3) return areAllItemsValid.value;
    if (stepNum === 4) return isFinanceValid.value;
    return false;
};

const nextStep = () => {
    if (currentStep.value < 4) {
        currentStep.value++;
        if (currentStep.value > maxStepReached.value) {
            maxStepReached.value = currentStep.value;
        }
    }
};

const goToStep = (step) => {
    if (step <= maxStepReached.value) {
        currentStep.value = step;
    }
};

// Summary singkat untuk collapsed card
const senderSummary = computed(() => {
    if (!form.sender_id) return null;
    const sender = props.senders.find(s => s.id === form.sender_id);
    if (!sender) return null;
    return {
        name: sender.business_name,
        phone: sender.phone,
        metode: form.metode_pickup === 'PICKUP' ? 'Dijemput Armada' : 'Diantar Pengirim',
        icon: form.metode_pickup === 'PICKUP' ? 'ri-car-line' : 'ri-walk-line',
    };
});

const recipientSummary = computed(() => {
    if (!form.recipient_name || !selectedProvinceId.value || !selectedCityId.value) return null;
    const cityName = cities.value.find(c => c.id === selectedCityId.value)?.name || '';
    const distName = districts.value.find(d => d.id === selectedDistrictId.value)?.name || '';
    return {
        name: form.recipient_name,
        phone: form.recipient_phone,
        city: cityName,
        district: distName,
        village: form.destination_village,
        address: form.recipient_address,
    };
});

const itemsSummary = computed(() => {
    return form.items.filter(i => i.name).map(i => `${i.name} (${i.koli_per_item || 0} Koli)`).join(', ');
});

const financeSummary = computed(() => {
    if (!form.freight_fee) return null;
    const freightNum = Number(String(form.freight_fee).replace(/[^0-9]/g, '')) || 0;
    const goodsNum = form.payment_type === 'PREPAID' ? 0 : (Number(String(form.goods_value || 0).replace(/[^0-9]/g, '')) || 0);
    const totalCodNum = form.payment_type === 'COD'
        ? (form.freight_payer === 'RECIPIENT' ? (goodsNum + freightNum) : goodsNum)
        : 0;
    const totalCodFormatted = new Intl.NumberFormat('id-ID').format(totalCodNum);
    return {
        type: form.payment_type === 'PREPAID' ? 'Non-COD (Tanpa Tagihan Penerima)' : `COD Tagih Penerima Rp ${totalCodFormatted}`,
        ongkir: `Ongkir Rp ${form.freight_fee} (${form.freight_payer === 'RECIPIENT' ? 'Ditanggung Penerima' : 'Urusan Pengirim'})`
    };
});

// ---------------------------------------------------------
// AUTOFILL DATA PENERIMA DENGAN AI (OPSIONAL DI LANGKAH 2)
// ---------------------------------------------------------
const isAutofillModalOpen = ref(false);
const autofillRawMessage = ref('');
const isParsingMessage = ref(false);
const autofillError = ref('');
const aiFillNotice = ref(null);

const openAutofillModal = () => {
    autofillError.value = '';
    isAutofillModalOpen.value = true;
};

const pasteFromClipboard = async () => {
    autofillError.value = '';
    try {
        if (navigator.clipboard?.readText) {
            const clip = await navigator.clipboard.readText();
            if (clip && clip.trim() !== '') {
                autofillRawMessage.value = clip;
                return;
            }
        }
        autofillError.value = 'Clipboard kosong atau izin clipboard belum diaktifkan. Silakan tempel manual (Ctrl/Cmd+V).';
    } catch (e) {
        autofillError.value = 'Tidak dapat membaca clipboard otomatis — silakan tempel teks langsung di kotak pesan.';
    }
};

const resetAutofillModal = () => {
    autofillRawMessage.value = '';
    autofillError.value = '';
};

const processRecipientWithAi = async () => {
    if (!autofillRawMessage.value || autofillRawMessage.value.trim().length < 5) {
        autofillError.value = 'Masukkan pesan konsumen terlebih dahulu (minimal 5 karakter).';
        return;
    }

    if (!navigator.onLine) {
        autofillError.value = 'Koneksi internet dibutuhkan untuk mengolah pesan dengan AI. Anda tetap dapat mengisi manual di Langkah 2.';
        return;
    }

    autofillError.value = '';
    isParsingMessage.value = true;

    try {
        const res = await axios.post(route('api.resi.parse-message'), {
            message: autofillRawMessage.value,
        });

        const data = res.data?.data;
        if (!data) {
            autofillError.value = 'Respons AI tidak valid. Silakan coba lagi.';
            return;
        }

        // Langsung terapkan ke field & dropdown Langkah 2
        isRecipientSelected.value = false;
        aiFillNotice.value = null;

        form.recipient_name = data.recipient?.name || '';
        form.recipient_phone = data.recipient?.phone || '';
        form.recipient_address = data.recipient?.address || '';
        const mapsMatch = String(autofillRawMessage.value || '').match(/https?:\/\/(?:maps\.app\.goo\.gl|goo\.gl\/maps|maps\.google\.com|www\.google\.com\/maps)[^\s]+/i);
        form.recipient_maps_url = mapsMatch ? mapsMatch[0] : '';
        searchRecipientQuery.value = data.recipient?.name || '';
        searchWilayahQuery.value = data.wilayah?.matched_label || '';

        if (data.wilayah?.province) {
            await populateWilayahHierarchy({
                province: data.wilayah.province,
                city: data.wilayah.city,
                district: data.wilayah.district,
                village: data.wilayah.village,
            });
        } else {
            await populateWilayahHierarchy({});
        }

        const warnings = data.warnings || [];
        const confidence = data.wilayah?.confidence || 'none';
        aiFillNotice.value = {
            type: confidence === 'exact' && warnings.length === 0 ? 'success' : 'warning',
            title: confidence === 'exact'
                ? 'Data penerima & wilayah berhasil dipilih otomatis oleh AI.'
                : 'Data penerima diisi AI — silakan cek/lengkapi dropdown wilayah yang belum terpilih.',
            detail: data.wilayah?.matched_label || '',
            warnings,
        };

        isAutofillModalOpen.value = false;
    } catch (error) {
        autofillError.value = error.response?.data?.message || error.message || 'Gagal mengolah pesan dengan AI.';
    } finally {
        isParsingMessage.value = false;
    }
};

// ---------------------------------------------------------
// KONFIRMASI SAAT KELUAR HALAMAN DENGAN DATA BELUM SELESAI
// ---------------------------------------------------------
const isLeaveConfirmModalOpen = ref(false);
const pendingNavigationVisit = ref(null);
let allowLeavePageOnce = false;
let removeInertiaBeforeListener = null;

const hasUnsavedResiInput = computed(() => {
    if (form.processing) return false;

    const hasSender = Boolean(form.sender_id) || Boolean(searchSenderQuery.value?.trim());
    const hasPickupChanged = form.metode_pickup !== 'PICKUP';
    const hasRecipient = Boolean(
        form.recipient_name?.trim() ||
        form.recipient_phone?.trim() ||
        searchRecipientQuery.value?.trim() ||
        searchWilayahQuery.value?.trim() ||
        selectedProvinceId.value ||
        selectedCityId.value ||
        selectedDistrictId.value ||
        form.destination_village ||
        form.recipient_address?.trim() ||
        form.recipient_maps_url?.trim()
    );
    const hasItems = form.items.length > 1 || form.items.some(item =>
        Boolean(item.name?.trim() || item.unit || item.qty || item.koli_per_item)
    );
    const hasFinance = Boolean(
        form.payment_type !== 'COD' ||
        form.freight_payer !== 'SENDER' ||
        (form.goods_value && String(form.goods_value).trim() !== '' && String(form.goods_value) !== '0') ||
        (form.freight_fee && String(form.freight_fee).trim() !== '')
    );

    return hasSender || hasPickupChanged || hasRecipient || hasItems || hasFinance;
});

const cancelLeavePage = () => {
    isLeaveConfirmModalOpen.value = false;
    pendingNavigationVisit.value = null;
};

const confirmLeavePage = () => {
    const target = pendingNavigationVisit.value;
    isLeaveConfirmModalOpen.value = false;
    pendingNavigationVisit.value = null;

    if (!target) return;

    allowLeavePageOnce = true;
    router.visit(target.url, {
        method: target.method,
        data: target.data,
        replace: target.replace,
        preserveScroll: target.preserveScroll,
        preserveState: target.preserveState,
        onFinish: () => {
            allowLeavePageOnce = false;
        },
    });
};

const handleBeforeUnload = (e) => {
    if (hasUnsavedResiInput.value && !allowLeavePageOnce) {
        e.preventDefault();
        e.returnValue = '';
    }
};

onMounted(() => {
    window.addEventListener('beforeunload', handleBeforeUnload);
    removeInertiaBeforeListener = router.on('before', (event) => {
        if (allowLeavePageOnce || !hasUnsavedResiInput.value) return;

        const visit = event.detail?.visit;
        if (!visit) return;

        const method = String(visit.method || 'get').toLowerCase();
        const targetPath = new URL(String(visit.url), window.location.origin).pathname;
        const isLeavingRoute = targetPath !== window.location.pathname;
        const isPageNavigation = method === 'get' || targetPath.endsWith('/logout');

        if (!isLeavingRoute || !isPageNavigation) return;

        event.preventDefault();
        pendingNavigationVisit.value = {
            url: visit.url,
            method: visit.method,
            data: visit.data,
            replace: visit.replace,
            preserveScroll: visit.preserveScroll,
            preserveState: visit.preserveState,
        };
        isLeaveConfirmModalOpen.value = true;
    });
});

onUnmounted(() => {
    window.removeEventListener('beforeunload', handleBeforeUnload);
    if (typeof removeInertiaBeforeListener === 'function') {
        removeInertiaBeforeListener();
    }
});
</script>

<template>
    <AdminLayout title="Buat Resi">
        <!-- TABS NAV IN HEADER (DESKTOP) -->

        <!-- SEARCH & FILTER IN HEADER -->
        <template #header_actions>
            <div class="flex items-center gap-1 md:gap-2 shrink-0" v-if="activeTab === 'list'">
                <!-- Search Button (Mobile) -->
                <button @click="isSearchExpanded = true" class="md:hidden relative flex items-center justify-center w-7 h-7 bg-white border border-gray-200 rounded-full text-gray-600 hover:bg-gray-50 hover:text-primary transition-all shadow-sm">
                    <i class="ri-search-line text-xs"></i>
                </button>
                
                <!-- Expanded Search Overlay (Mobile) -->
                <div v-if="isSearchExpanded" class="md:hidden absolute inset-y-0 left-0 right-0 bg-white z-50 flex items-center px-3 gap-2 shadow-sm animate-fade-in">
                    <i class="ri-search-line text-gray-400"></i>
                    <input type="text" autocomplete="off" v-model="searchQuery" placeholder="Cari resi/pengirim..." class="flex-1 border-none bg-transparent outline-none text-sm px-2 focus:ring-0" autofocus>
                    <button @click="isSearchExpanded = false" class="p-1 text-gray-400 hover:text-gray-600">
                        <i class="ri-close-line text-lg"></i>
                    </button>
                </div>

                <!-- Input Search Dinamis (Desktop) -->
                <div class="hidden md:block relative animate-fade-in transition-all">
                    <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs xl:text-sm"></i>
                    <input type="text" autocomplete="off" v-model="searchQuery" placeholder="Cari resi / pengirim..." 
                           class="pl-8 xl:pl-9 pr-3 xl:pr-4 py-1 xl:py-1.5 text-xs xl:text-sm border border-gray-200 rounded-full focus:ring-primary focus:border-primary w-44 xl:w-48 transition-all bg-gray-50 hover:bg-white outline-none shadow-sm" />
                </div>
                
                <button @click="showFilters = true" class="relative flex items-center justify-center w-7 h-7 xl:w-8 xl:h-8 bg-white border border-gray-200 rounded-full text-gray-600 hover:bg-gray-50 hover:text-primary transition-all shadow-sm cursor-pointer" title="Filter">
                    <i class="ri-filter-3-line text-xs xl:text-base"></i>
                    <span v-if="hasActiveFilters" class="absolute -top-0.5 -right-0.5 w-2 h-2 xl:w-2.5 xl:h-2.5 bg-red-500 rounded-full border-2 border-white shadow-sm"></span>
                </button>
            </div>
        </template>

        <template #header_tabs>
            <nav class="flex bg-gray-100/80 p-0.5 xl:p-1 rounded-lg xl:rounded-xl border border-gray-200/50 items-center shrink-0" aria-label="Tabs">
                <button 
                    type="button"
                    @click="activeTab = 'form'" 
                    class="px-2 sm:px-2.5 md:px-3 xl:px-4 py-1 xl:py-1.5 rounded-md xl:rounded-lg font-bold text-[10px] sm:text-[11px] md:text-xs transition-all flex items-center gap-1 whitespace-nowrap focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                    :class="activeTab === 'form' ? 'bg-primary text-white shadow-md shadow-primary/30' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'"
                >
                    <i class="ri-add-box-line text-xs xl:text-sm"></i>
                    <span>Input Resi</span>
                </button>
                <button 
                    type="button"
                    @click="activeTab = 'list'" 
                    class="px-2 sm:px-2.5 md:px-3 xl:px-4 py-1 xl:py-1.5 rounded-md xl:rounded-lg font-bold text-[10px] sm:text-[11px] md:text-xs transition-all flex items-center gap-1 whitespace-nowrap focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                    :class="activeTab === 'list' ? 'bg-primary text-white shadow-md shadow-primary/30' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'"
                >
                    <i class="ri-history-line text-xs xl:text-sm"></i>
                    <span class="hidden sm:inline">Riwayat Resi</span><span class="sm:hidden">Riwayat</span>
                </button>
            </nav>
        </template>



        <div class="flex flex-col lg:flex-row items-start gap-6 lg:gap-8 relative pb-6 md:pb-8 lg:pb-4 pt-0.5 md:pt-1 xl:pt-2 w-full transition-all duration-300">
        <SwipeableTabs v-model="activeTab" :tabs="[{ id: 'form' }, { id: 'list' }]">
            <template #form>
        <!-- ==========================================
             FORMULIR PENGISIAN
             ========================================== -->
        <div class="max-w-5xl mx-auto h-full">

            <form autocomplete='off' @submit.prevent="simpanResi" class="space-y-2.5 md:space-y-3">
                
                <!-- ==========================================
                     BREADCRUMB STEPPER 1 BARIS + STRIP RINGKASAN
                     ========================================== -->
                <div class="space-y-1 mb-2 md:mb-2.5">
                    <nav
                        aria-label="Langkah Pembuatan Resi"
                        class="bg-white rounded-xl border border-gray-200/80 px-2 py-1.5 sm:px-3.5 sm:py-2 shadow-sm flex items-center justify-between gap-0.5 sm:gap-2 overflow-x-auto no-scrollbar"
                    >
                        <template v-for="(step, idx) in steps" :key="step.num">
                            <button
                                type="button"
                                @click="step.num <= maxStepReached && goToStep(step.num)"
                                :disabled="step.num > maxStepReached"
                                class="inline-flex items-center gap-1 sm:gap-1.5 px-1.5 sm:px-2.5 py-1 rounded-lg text-[11px] sm:text-xs font-bold whitespace-nowrap transition shrink-0"
                                :class="[
                                    currentStep === step.num
                                        ? 'bg-primary/10 text-primary'
                                        : (step.num <= maxStepReached && isStepComplete(step.num))
                                            ? 'text-gray-800 hover:bg-gray-100 cursor-pointer'
                                            : 'text-gray-400 opacity-60 cursor-not-allowed'
                                ]"
                            >
                                <span
                                    class="w-4 h-4 sm:w-5 sm:h-5 rounded-full flex items-center justify-center text-[10px] font-black shrink-0 transition-colors"
                                    :class="[
                                        currentStep === step.num
                                            ? 'bg-primary text-white shadow-sm'
                                            : (step.num <= maxStepReached && isStepComplete(step.num))
                                                ? 'bg-emerald-600 text-white'
                                                : 'bg-gray-200 text-gray-500'
                                    ]"
                                >
                                    <i v-if="(step.num <= maxStepReached && isStepComplete(step.num)) && currentStep !== step.num" class="ri-check-line text-[11px]"></i>
                                    <span v-else>{{ step.num }}</span>
                                </span>
                                <span>{{ step.title }}</span>
                            </button>
                            <i
                                v-if="idx < steps.length - 1"
                                class="ri-arrow-right-s-line text-gray-300 text-sm shrink-0"
                            ></i>
                        </template>
                    </nav>

                    <!-- Strip Ringkasan 1 Baris (Muncul saat sudah melewati Langkah 1) -->
                    <div
                        v-if="currentStep > 1 && (senderSummary || recipientSummary || totalKoliKeseluruhan > 0)"
                        class="px-2.5 py-1 rounded-lg bg-gray-100/80 border border-gray-200/60 text-[11px] text-gray-600 flex items-center gap-1.5 overflow-x-auto no-scrollbar whitespace-nowrap"
                    >
                        <span v-if="senderSummary" class="font-semibold text-gray-800 inline-flex items-center gap-1">
                            <i class="ri-store-2-line text-primary/70"></i>{{ senderSummary.name }}
                        </span>
                        <span v-if="senderSummary && recipientSummary" class="text-gray-400">›</span>
                        <span v-if="recipientSummary" class="inline-flex items-center gap-1">
                            <i class="ri-user-location-line text-blue-500"></i>{{ recipientSummary.name }}<span v-if="recipientSummary.district || recipientSummary.city" class="text-gray-400"> ({{ recipientSummary.district || recipientSummary.city }})</span>
                        </span>
                        <span v-if="totalKoliKeseluruhan > 0 && currentStep >= 3" class="text-gray-400">·</span>
                        <span v-if="totalKoliKeseluruhan > 0 && currentStep >= 3" class="font-semibold text-gray-700 inline-flex items-center gap-1">
                            <i class="ri-box-3-line text-orange-500"></i>{{ totalKoliKeseluruhan }} Koli
                        </span>
                        <span v-if="financeSummary && currentStep === 4" class="text-gray-400">·</span>
                        <span v-if="financeSummary && currentStep === 4" class="font-semibold text-emerald-700 inline-flex items-center gap-1">
                            <i class="ri-wallet-3-line"></i>{{ financeSummary.type }}
                        </span>
                    </div>
                </div>

                <!-- ==========================================
                     FORMULIR PENGISIAN (HANYA LANGKAH AKTIF)
                     ========================================== -->
                <div class="space-y-4 md:space-y-6">
                    
                    <!-- Row 1: Pengirim -->
                    <div v-show="currentStep === 1" class="space-y-4 relative z-20">
                        <div class="bg-white rounded-2xl border border-gray-200/80 shadow-md hover:shadow-lg transition-shadow duration-300 relative">
                            <!-- Aksen Pita Kuning/Orange seperti Titik 1 di screenshot -->
                            <div class="bg-primary/10 px-4 py-3 border-b border-primary/10 flex justify-between items-center rounded-t-2xl">
                                <div class="flex items-center gap-2">
                                    <span class="bg-yellow-200 text-yellow-800 text-[10px] font-bold px-2 py-0.5 rounded shadow-sm">LANGKAH 1</span>
                                    <h3 class="font-bold text-dark text-sm md:text-base flex items-center gap-1.5"><i class="ri-store-2-fill text-[#8B5E34]"></i> Data Pengirim</h3>
                                </div>
                            </div>
                            
                            <div class="p-5 md:p-6 space-y-4">
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 md:gap-6">
                            <div class="relative">
                                <label class="block text-sm font-medium text-gray-700 mb-1">Cari Nama Toko / Pengirim</label>
                                <div class="flex gap-2 relative">
                                    <div class="relative flex-1">
                                        <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                                            <i class="ri-search-line text-gray-400"></i>
                                        </div>
                                        <input autocomplete='off' 
                                            type="text" 
                                            v-model="searchSenderQuery" 
                                            :disabled="!!form.sender_id"
                                            @focus="!form.sender_id && (showSenderDropdown = true)"
                                            @blur="handleSenderBlur"
                                            @keydown.enter.prevent="selectFirstSender"
                                            placeholder="Ketik nama atau nomor HP..." 
                                            class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl pl-10 pr-10 py-3 focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all disabled:opacity-80 disabled:bg-gray-100 disabled:cursor-not-allowed"
                                        >
                                        <!-- Tombol X jika terpilih -->
                                        <button v-if="form.sender_id" @click="resetSender" type="button" class="absolute inset-y-0 right-0 pr-4 flex items-center text-red-500 hover:text-red-700">
                                            <i class="ri-close-circle-fill text-xl"></i>
                                        </button>
                                    </div>
                                    <button 
                                        v-if="!form.sender_id"
                                        type="button" 
                                        @click="openSenderModal()" 
                                        class="bg-primary/10 text-[#8B5E34] border border-primary/20 w-12 rounded-xl flex items-center justify-center hover:bg-primary/10 hover:border-primary/30 transition-all shadow-sm group"
                                        title="Tambah Pengirim Baru"
                                    >
                                        <i class="ri-add-line text-xl font-bold group-hover:scale-110 transition-transform"></i>
                                    </button>
                                </div>
                                
                                <!-- Dropdown Suggestion -->
                                <div v-if="showSenderDropdown && filteredSenders.length > 0" 
                                     @mousedown.prevent
                                     class="absolute z-50 w-full mt-1 bg-white border border-gray-100 rounded-xl shadow-lg max-h-60 overflow-y-auto">
                                    <ul class="py-1">
                                        <li 
                                            v-for="sender in filteredSenders" 
                                            :key="sender.id"
                                            @mousedown.prevent="selectSender(sender)"
                                            @click="selectSender(sender)"
                                            class="px-4 py-2 hover:bg-primary/5 cursor-pointer flex justify-between items-center border-b border-gray-50 last:border-0"
                                        >
                                            <div>
                                                <div class="font-bold text-sm text-dark">{{ sender.business_name }}</div>
                                                <div class="text-xs text-gray-500">{{ sender.phone }}</div>
                                            </div>
                                            <i v-if="form.sender_id === sender.id" class="ri-check-line text-primary"></i>
                                        </li>
                                    </ul>
                                </div>
                                <div v-else-if="showSenderDropdown && searchSenderQuery !== ''" 
                                     @mousedown.prevent
                                     class="absolute z-50 w-full mt-1 bg-white border border-gray-100 rounded-xl shadow-lg p-4 text-center">
                                    <p class="text-sm text-gray-500 mb-2">Pengirim tidak ditemukan.</p>
                                    <button type="button" @mousedown.prevent="openSenderModal()" @click="openSenderModal()" class="text-sm text-primary font-bold hover:underline">+ Tambah Pengirim Baru</button>
                                </div>
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Penyerahan Barang ke Gudang</label>
                                <div class="flex flex-col sm:flex-row gap-3 sm:gap-6 mt-1">
                                    <label class="flex items-center gap-2 cursor-pointer bg-gray-50 px-4 py-2 rounded-lg border border-gray-200 shadow-sm hover:border-primary/50 transition-all">
                                        <input autocomplete='off' type="radio" v-model="form.metode_pickup" value="DROP_OFF" class="w-4 h-4 text-primary focus:ring-primary border-gray-300">
                                        <span class="text-sm text-gray-700 font-medium">Diantar Pengirim</span>
                                    </label>
                                    <label class="flex items-center gap-2 cursor-pointer bg-primary/5 px-4 py-2 rounded-lg border border-primary border-dashed shadow-sm hover:border-primary transition-all">
                                        <input autocomplete='off' type="radio" v-model="form.metode_pickup" value="PICKUP" class="w-4 h-4 text-primary focus:ring-primary border-gray-300">
                                        <span class="text-sm text-gray-700 font-bold text-primary">Minta Dijemput Armada</span>
                                    </label>
                                </div>
                                <p class="text-[10px] text-gray-500 mt-2">*Catatan: Resi penjemputan akan otomatis masuk ke tugas Supir Pick-up.</p>
                            </div>
                        </div>
                        </div>
                        </div>

                        <!-- Tombol Lanjut Pengirim -->
                        <div class="flex justify-end pt-2">
                            <button @click="nextStep" type="button" :disabled="!form.sender_id" class="w-full sm:w-auto px-8 py-3.5 bg-[#8B5E34] text-white rounded-xl font-bold hover:bg-[#724C2A] transition-all disabled:opacity-50 flex items-center justify-center gap-2 shadow-lg hover:shadow-xl transform hover:-translate-y-1">Lanjut ke Penerima <i class="ri-arrow-right-line"></i></button>
                        </div>
                    </div>
                    
                    <!-- Row 2: Penerima -->
                    <div v-show="currentStep === 2" class="space-y-2.5 md:space-y-3 transition-all duration-500">
                        <div class="bg-white rounded-2xl border border-gray-200/80 shadow-md hover:shadow-lg transition-shadow duration-300 relative">
                            <!-- Header Langkah 2 + Tombol Opsional Isi dari Pesan (AI) -->
                            <div class="bg-gray-50/80 px-4 py-2 md:py-2.5 border-b border-gray-100 flex flex-wrap justify-between items-center gap-2 rounded-t-2xl">
                                <div class="flex items-center gap-2">
                                    <span class="bg-gray-200 text-gray-700 text-[10px] font-bold px-2 py-0.5 rounded shadow-sm">LANGKAH 2</span>
                                    <h3 class="font-bold text-dark text-sm md:text-base flex items-center gap-1.5"><i class="ri-user-location-fill text-gray-600"></i> Data Penerima</h3>
                                </div>
                                <button
                                    type="button"
                                    @click="openAutofillModal"
                                    class="inline-flex items-center gap-1.5 px-3 py-1 md:py-1.5 rounded-xl bg-[#8B5E34]/10 hover:bg-[#8B5E34] text-[#8B5E34] hover:text-white border border-[#8B5E34]/25 text-xs font-bold transition-all shadow-sm"
                                    title="Tempel pesan chat konsumen tanpa template untuk mengisi kolom & pilihan wilayah otomatis dengan AI"
                                >
                                    <i class="ri-sparkling-line text-sm"></i>
                                    <span>Isi dari Pesan (AI)</span>
                                </button>
                            </div>

                            <!-- Banner Hasil Pengisian AI -->
                            <div v-if="aiFillNotice" class="mx-4 mt-2.5 p-2.5 rounded-xl border text-xs flex items-start justify-between gap-2"
                                 :class="aiFillNotice.type === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-amber-50 border-amber-200 text-amber-900'">
                                <div class="space-y-0.5">
                                    <div class="font-bold flex items-center gap-1.5">
                                        <i :class="aiFillNotice.type === 'success' ? 'ri-checkbox-circle-fill text-emerald-600' : 'ri-alert-line text-amber-600'"></i>
                                        <span>{{ aiFillNotice.title }}</span>
                                    </div>
                                    <p v-if="aiFillNotice.detail" class="text-[11px] font-medium pl-5">Wilayah terpilih: {{ aiFillNotice.detail }}</p>
                                    <ul v-if="aiFillNotice.warnings?.length" class="list-disc list-inside pl-5 text-[11px] opacity-90">
                                        <li v-for="(w, idx) in aiFillNotice.warnings" :key="idx">{{ w }}</li>
                                    </ul>
                                </div>
                                <button type="button" @click="aiFillNotice = null" class="text-gray-400 hover:text-gray-700 p-0.5 shrink-0">
                                    <i class="ri-close-line text-base"></i>
                                </button>
                            </div>
                        
                            <div class="p-3.5 md:p-4">
                                <div class="grid grid-cols-1 md:grid-cols-12 gap-2.5 md:gap-3">
                                    <!-- Autocomplete Nama Lengkap Penerima -->
                                    <div class="relative z-[50] col-span-1 md:col-span-7">
                                        <label class="block text-xs font-semibold text-gray-700 mb-1">Nama Lengkap <span class="text-red-500">*</span></label>
                                        <div class="relative">
                                            <input 
                                                type="text" 
                                                autocomplete="off"
                                                v-model="searchRecipientQuery" 
                                                :disabled="isRecipientSelected"
                                                @focus="!isRecipientSelected && (showRecipientDropdown = true)"
                                                @blur="handleRecipientBlur"
                                                @keydown.enter.prevent="selectFirstRecipient"
                                                @input="onRecipientNameInput($event.target.value)"
                                                placeholder="Ketik Bpk. Andi atau pilih dari riwayat..." 
                                                class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-3.5 py-2 pl-9 text-sm focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all disabled:opacity-80 disabled:bg-gray-100 disabled:cursor-not-allowed"
                                                :class="isRecipientSelected && form.recipient_id ? 'pr-16' : 'pr-9'"
                                            >
                                            <i class="ri-user-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-base"></i>
                                            <!-- Tombol Edit Master & Reset jika terpilih -->
                                            <div v-if="isRecipientSelected" class="absolute inset-y-0 right-0 pr-2.5 flex items-center gap-1">
                                                <button v-if="form.recipient_id" @click="openEditRecipientModal" type="button" class="p-1 text-primary hover:bg-primary/10 rounded-md transition-colors" title="Edit Master Penerima">
                                                    <i class="ri-edit-box-line text-base"></i>
                                                </button>
                                                <button @click="resetRecipient" type="button" class="text-red-500 hover:text-red-700 flex items-center" title="Ubah / reset penerima">
                                                    <i class="ri-close-circle-fill text-lg"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <!-- Dropdown Suggestion Nama -->
                                        <div v-if="showRecipientDropdown && filteredRecipients.length > 0" 
                                             @mousedown.prevent
                                             class="absolute z-30 w-full mt-1 bg-white border border-gray-200 rounded-xl shadow-xl overflow-hidden max-h-56 overflow-y-auto">
                                            <ul>
                                                <li v-for="recipient in filteredRecipients" :key="`${recipient.recipient_name}-${recipient.recipient_phone}-${recipient.recipient_address}`"
                                                    @mousedown.prevent="selectRecipient(recipient)"
                                                    @click="selectRecipient(recipient)"
                                                    class="px-3.5 py-2 hover:bg-primary/5 cursor-pointer border-b border-gray-50 last:border-0 transition-colors flex items-center justify-between gap-2 group">
                                                    <div class="min-w-0 flex-1">
                                                        <div class="font-bold text-sm text-gray-800 group-hover:text-primary transition-colors truncate">{{ recipient.recipient_name }}</div>
                                                        <div class="text-[11px] text-gray-500 truncate">
                                                            <i class="ri-map-pin-line mr-0.5"></i>{{ formatRecipientRegion(recipient) }}<span v-if="recipient.recipient_address"> &bull; {{ recipient.recipient_address }}</span>
                                                        </div>
                                                    </div>
                                                    <div class="text-[11px] font-medium text-gray-500 bg-gray-100 px-2 py-0.5 rounded-md shrink-0">{{ recipient.recipient_phone }}</div>
                                                </li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="relative z-[49] col-span-1 md:col-span-5">
                                        <label class="block text-xs font-semibold text-gray-700 mb-1">No. WhatsApp Penerima <span class="text-red-500">*</span></label>
                                        <input
                                            autocomplete="off"
                                            type="tel"
                                            v-model="form.recipient_phone"
                                            :disabled="isRecipientSelected"
                                            @focus="!isRecipientSelected && normalizePhoneForMatch(form.recipient_phone).length >= 5 && (showPhoneDropdown = true)"
                                            @blur="handlePhoneBlur"
                                            @input="onRecipientPhoneInput"
                                            placeholder="0812xxxxxx"
                                            class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-3.5 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all disabled:opacity-80 disabled:bg-gray-100 disabled:cursor-not-allowed"
                                        >
                                        <!-- Deteksi Duplikat / Data Lama Berdasarkan No. WhatsApp -->
                                        <div v-if="showPhoneDropdown && matchedPhoneRecipients.length > 0"
                                             @mousedown.prevent
                                             class="absolute z-30 w-full mt-1 bg-white border border-amber-200 rounded-xl shadow-xl overflow-hidden max-h-52 overflow-y-auto">
                                            <div class="px-3 py-1.5 bg-amber-50 border-b border-amber-100 text-[10px] font-bold text-amber-800 flex items-center gap-1">
                                                <i class="ri-sparkling-line"></i> Nomor sudah ada — klik untuk isi otomatis
                                            </div>
                                            <ul>
                                                <li v-for="recipient in matchedPhoneRecipients" :key="`ph-${recipient.recipient_name}-${recipient.recipient_phone}-${recipient.recipient_address}`"
                                                    @mousedown.prevent="selectRecipient(recipient)"
                                                    @click="selectRecipient(recipient)"
                                                    class="px-3 py-2 hover:bg-primary/5 cursor-pointer border-b border-gray-50 last:border-0 transition-colors group">
                                                    <div class="flex items-center justify-between gap-2">
                                                        <span class="font-bold text-xs text-gray-800 group-hover:text-primary truncate">{{ recipient.recipient_name }}</span>
                                                        <span class="text-[11px] font-bold text-[#8B5E34] bg-[#8B5E34]/10 px-1.5 py-0.5 rounded shrink-0">{{ recipient.recipient_phone }}</span>
                                                    </div>
                                                    <div class="text-[11px] text-gray-500 truncate mt-0.5">
                                                        <i class="ri-map-pin-line mr-0.5"></i>{{ formatRecipientRegion(recipient) }}<span v-if="recipient.recipient_address"> &bull; {{ recipient.recipient_address }}</span>
                                                    </div>
                                                </li>
                                            </ul>
                                        </div>
                                    </div>
                                    
                                    <!-- Area Wilayah Dinamis (EMSIFA API) -->
                                    <div class="col-span-1 md:col-span-12 bg-gray-50/70 border border-gray-200/80 rounded-xl p-2.5 md:p-3 space-y-2">
                                        <div class="flex flex-col md:flex-row md:items-center gap-1.5 md:gap-3">
                                            <label class="text-xs font-semibold text-gray-700 shrink-0 flex items-center gap-1.5 whitespace-nowrap">
                                                <i class="ri-map-pin-2-line text-primary"></i>
                                                <span>Cari Wilayah</span>
                                                <span class="text-[11px] font-normal text-gray-400">(Kec. / Kel.)</span>
                                            </label>
                                            <div class="relative flex-1 z-[45]">
                                                <input 
                                                    type="text" 
                                                    autocomplete="off"
                                                    v-model="searchWilayahQuery" 
                                                    :disabled="isRecipientSelected"
                                                    @input="searchWilayah"
                                                    @focus="!isRecipientSelected && searchWilayahQuery.length >= 3 && (showWilayahDropdown = true)"
                                                    @blur="handleWilayahBlur"
                                                    @keydown.enter.prevent="selectFirstWilayah"
                                                    placeholder="Ketik nama kecamatan atau desa untuk isi cepat..." 
                                                    class="w-full bg-white border border-gray-300 text-gray-800 rounded-lg px-3.5 py-1.5 md:py-2 pl-9 text-sm focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none shadow-sm transition-all disabled:opacity-80 disabled:bg-gray-100 disabled:cursor-not-allowed"
                                                >
                                                <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-base"></i>
                                                <!-- Dropdown Wilayah -->
                                                <div v-if="showWilayahDropdown && wilayahResults.length > 0" 
                                                     @mousedown.prevent
                                                     class="absolute z-50 w-full mt-1 bg-white border border-gray-100 rounded-xl shadow-xl overflow-hidden max-h-52 overflow-y-auto">
                                                    <ul>
                                                        <li v-for="wil in wilayahResults" :key="wil.village_id"
                                                            @mousedown.prevent="selectWilayah(wil)"
                                                            @click="selectWilayah(wil)"
                                                            class="px-3.5 py-2 hover:bg-primary/5 cursor-pointer border-b border-gray-50 last:border-0 transition-colors">
                                                            <div class="font-bold text-sm text-gray-800">{{ wil.village_name }}, {{ wil.district_name }}</div>
                                                            <div class="text-xs text-gray-500">{{ wil.city_name }}, {{ wil.province_name }}</div>
                                                        </li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-2 md:grid-cols-4 gap-2 md:gap-2.5">
                                            <div>
                                                <label class="block text-[11px] md:text-xs font-medium text-gray-600 mb-0.5 md:mb-1">Provinsi Tujuan <span class="text-red-500">*</span></label>
                                                <select v-model="selectedProvinceId" :disabled="isRecipientSelected" class="w-full bg-white border border-gray-200 text-gray-800 rounded-lg px-2.5 md:px-3 py-1.5 md:py-2 text-xs md:text-sm focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all disabled:opacity-80 disabled:bg-gray-100 disabled:cursor-not-allowed">
                                                    <option value="">Pilih Provinsi...</option>
                                                    <option v-for="prov in provinces" :key="prov.id" :value="prov.id">{{ prov.name }}</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-[11px] md:text-xs font-medium text-gray-600 mb-0.5 md:mb-1">Kota/Kab <span class="text-red-500">*</span></label>
                                                <select v-model="selectedCityId" :disabled="!selectedProvinceId || cities.length === 0 || isRecipientSelected" class="w-full bg-white border border-gray-200 text-gray-800 rounded-lg px-2.5 md:px-3 py-1.5 md:py-2 text-xs md:text-sm focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all disabled:opacity-50 disabled:cursor-not-allowed">
                                                    <option value="">Pilih Kota...</option>
                                                    <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-[11px] md:text-xs font-medium text-gray-600 mb-0.5 md:mb-1">Kecamatan <span class="text-red-500">*</span></label>
                                                <select v-model="selectedDistrictId" :disabled="!selectedCityId || districts.length === 0 || isRecipientSelected" class="w-full bg-white border border-gray-200 text-gray-800 rounded-lg px-2.5 md:px-3 py-1.5 md:py-2 text-xs md:text-sm focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all disabled:opacity-50 disabled:cursor-not-allowed">
                                                    <option value="">Pilih Kecamatan...</option>
                                                    <option v-for="dist in districts" :key="dist.id" :value="dist.id">{{ dist.name }}</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-[11px] md:text-xs font-medium text-gray-600 mb-0.5 md:mb-1">Kelurahan / Desa</label>
                                                <select v-model="form.destination_village" :disabled="!selectedDistrictId || villages.length === 0 || isRecipientSelected" class="w-full bg-white border border-gray-200 text-gray-800 rounded-lg px-2.5 md:px-3 py-1.5 md:py-2 text-xs md:text-sm focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all disabled:opacity-50 disabled:cursor-not-allowed">
                                                    <option value="">Pilih Kelurahan...</option>
                                                    <option v-for="vil in villages" :key="vil.id" :value="vil.name">{{ vil.name }}</option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="relative z-[40] col-span-1 md:col-span-7">
                                        <label class="block text-xs font-semibold text-gray-700 mb-1">Alamat Lengkap</label>
                                        <textarea
                                            v-model="form.recipient_address"
                                            :disabled="isRecipientSelected"
                                            @focus="!isRecipientSelected && String(form.recipient_address || '').trim().length >= 4 && (showAddressDropdown = true)"
                                            @blur="handleAddressBlur"
                                            @input="onRecipientAddressInput"
                                            rows="2"
                                            placeholder="Jalan, RT/RW, Patokan Rumah..."
                                            class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-3.5 py-1.5 text-sm leading-snug focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all resize-none disabled:opacity-80 disabled:bg-gray-100 disabled:cursor-not-allowed"
                                        ></textarea>
                                        <!-- Deteksi Duplikat / Data Lama Berdasarkan Alamat -->
                                        <div v-if="showAddressDropdown && matchedAddressRecipients.length > 0"
                                             @mousedown.prevent
                                             class="absolute z-30 w-full mt-1 bg-white border border-amber-200 rounded-xl shadow-xl overflow-hidden max-h-48 overflow-y-auto">
                                            <div class="px-3 py-1.5 bg-amber-50 border-b border-amber-100 text-[10px] font-bold text-amber-800 flex items-center gap-1">
                                                <i class="ri-sparkling-line"></i> Alamat serupa ditemukan — klik untuk isi otomatis
                                            </div>
                                            <ul>
                                                <li v-for="recipient in matchedAddressRecipients" :key="`addr-${recipient.recipient_name}-${recipient.recipient_phone}-${recipient.recipient_address}`"
                                                    @mousedown.prevent="selectRecipient(recipient)"
                                                    @click="selectRecipient(recipient)"
                                                    class="px-3.5 py-2 hover:bg-primary/5 cursor-pointer border-b border-gray-50 last:border-0 transition-colors flex items-center justify-between gap-2 group">
                                                    <div class="min-w-0 flex-1">
                                                        <div class="font-bold text-xs text-gray-800 group-hover:text-primary truncate">{{ recipient.recipient_address }}</div>
                                                        <div class="text-[11px] text-gray-500 truncate mt-0.5">
                                                            {{ recipient.recipient_name }} &bull; {{ formatRecipientRegion(recipient) }}
                                                        </div>
                                                    </div>
                                                    <div class="text-[11px] font-medium text-gray-500 bg-gray-100 px-2 py-0.5 rounded-md shrink-0">{{ recipient.recipient_phone }}</div>
                                                </li>
                                            </ul>
                                        </div>
                                    </div>

                                    <div class="col-span-1 md:col-span-5 flex flex-col justify-between">
                                        <div>
                                            <label class="block text-xs font-semibold text-gray-700 mb-1 truncate">
                                                Link Google Maps / Sharelok
                                                <span class="text-[11px] font-normal text-gray-400">(Opsional)</span>
                                            </label>
                                            <div class="relative">
                                                <i class="ri-map-pin-add-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-base"></i>
                                                <input
                                                    v-model="form.recipient_maps_url"
                                                    type="url"
                                                    placeholder="https://maps.app.goo.gl/..."
                                                    class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl pl-9 pr-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all"
                                                />
                                            </div>
                                        </div>
                                        <p class="text-[10px] text-gray-400 mt-1 leading-tight">Akurasi pin peta rute supir</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Tombol Navigasi Penerima -->
                        <div class="flex justify-between items-center gap-3 pt-0.5">
                            <button @click="goToStep(1)" type="button" class="px-4 py-2.5 border border-gray-200 text-gray-700 rounded-xl font-bold hover:bg-gray-100 flex items-center gap-1.5 transition-all text-sm">
                                <i class="ri-arrow-left-line"></i> Kembali
                            </button>
                            <button @click="nextStep" type="button" :disabled="!form.recipient_name || !form.recipient_phone || !selectedProvinceId || !selectedCityId || !selectedDistrictId" class="px-6 py-2.5 bg-[#8B5E34] text-white rounded-xl font-bold hover:bg-[#724C2A] transition-all disabled:opacity-50 flex items-center justify-center gap-2 shadow-lg hover:shadow-xl text-sm md:text-base">
                                Lanjut ke Barang <i class="ri-arrow-right-line"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Row 3: Detail Barang -->
                    <div v-show="currentStep === 3" class="space-y-4 transition-all duration-500">
                        <div class="bg-white rounded-2xl border border-gray-200/80 shadow-md hover:shadow-lg transition-shadow duration-300 relative">
                            <!-- Aksen Pita Biru/Abu seperti di screenshot -->
                            <div class="bg-gray-50/80 px-4 py-3 border-b border-gray-100 flex justify-between items-center">
                                <div class="flex items-center gap-2">
                                    <span class="bg-gray-200 text-gray-700 text-[10px] font-bold px-2 py-0.5 rounded shadow-sm">LANGKAH 3</span>
                                    <h3 class="font-bold text-dark text-sm md:text-base flex items-center gap-1.5"><i class="ri-box-3-fill text-gray-600"></i> Detail Barang (Items)</h3>
                                </div>
                            </div>
                    
                            <div class="p-5 md:p-6 space-y-3">
                                <!-- Looping Vue (v-for) untuk Items -->
                                <div v-for="(item, index) in form.items" :key="index" class="bg-gray-50 p-3 md:p-4 rounded-lg border border-gray-200 relative group transition-all">
                                    <div class="flex flex-wrap sm:flex-nowrap gap-2 md:gap-4 items-end">
                                        <div class="w-full sm:w-16 hidden sm:block">
                                            <label class="block text-xs font-medium text-gray-700 mb-1">Item</label>
                                            <input autocomplete='off' type="text" :value="index + 1" disabled class="w-full bg-gray-100 border border-gray-300 rounded-lg px-3 py-2 text-center font-bold text-gray-600">
                                        </div>
                                        
                                        <div class="relative w-full sm:flex-1 mt-2 sm:mt-0">
                                            <label class="block text-xs font-medium text-gray-700 mb-1">Nama Barang <span class="text-red-500">*</span></label>
                                            <input 
                                                autocomplete='off' 
                                                type="text" 
                                                v-model="item.name" 
                                                @focus="item.showSuggest = true"
                                                @input="item.showSuggest = true"
                                                placeholder="Contoh: Lemari 4 Pintu" 
                                                class="w-full border border-gray-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all"
                                            >
                                            <!-- Dropdown Suggestion Kustom -->
                                            <div v-if="item.showSuggest && filteredItems(item.name).length > 0" 
                                                 @mousedown.prevent
                                                 class="absolute z-[60] w-full mt-1 bg-white border border-gray-100 rounded-xl shadow-xl overflow-hidden max-h-48 overflow-y-auto left-0">
                                                <ul>
                                                    <li v-for="suggest in filteredItems(item.name)" :key="suggest"
                                                        @mousedown.prevent="item.name = suggest; item.showSuggest = false"
                                                        @click="item.name = suggest; item.showSuggest = false"
                                                        class="px-4 py-2.5 hover:bg-primary/5 cursor-pointer border-b border-gray-50 last:border-0 transition-colors">
                                                        <div class="font-medium text-sm text-gray-800">{{ suggest }}</div>
                                                    </li>
                                                </ul>
                                            </div>
                                        </div>

                                        <div class="w-full sm:w-24 mt-2 sm:mt-0 flex flex-col">
                                            <div class="flex justify-between items-center mb-1">
                                                <label class="block text-xs font-medium text-gray-700" title="Satuan barang (opsional)">Satuan</label>
                                            </div>
                                            <select v-model="item.unit" @change="handleUnitChange(item, index)" class="w-full h-[42px] border border-gray-300 rounded-lg px-2 focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all text-center bg-white cursor-pointer">
                                                <option value="">Pilih...</option>
                                                <option v-for="u in availableUnits" :key="u" :value="u">{{ u }}</option>
                                                <option value="ADD_NEW" class="text-primary font-bold bg-primary/5">+ Baru...</option>
                                            </select>
                                        </div>

                                        <div class="w-full sm:w-20 mt-2 sm:mt-0">
                                            <label class="block text-xs font-medium text-gray-700 mb-1" title="Berapa banyak barang ini?">Jml <span class="text-red-500">*</span></label>
                                            <input autocomplete='off' type="number" min="0" v-model="item.qty" placeholder="0" class="w-full border border-gray-300 rounded-lg px-2 py-2 focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all text-center">
                                        </div>

                                        <div class="w-full sm:w-28 mt-2 sm:mt-0">
                                            <label class="block text-xs font-medium text-gray-700 mb-1" title="Total fisik koli (kardus/bungkus) untuk barang ini">Total Koli <span class="text-red-500">*</span></label>
                                            <div class="flex gap-2">
                                                <input autocomplete='off' type="number" min="0" v-model="item.koli_per_item" placeholder="0" class="w-full border border-gray-300 rounded-lg px-2 py-2 focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all text-center">
                                                
                                                <!-- Tombol Hapus Item (Muncul jika Items > 1) -->
                                                <button 
                                                    v-if="form.items.length > 1" 
                                                    @click="hapusItem(index)" 
                                                    type="button" 
                                                    class="px-3 py-2 bg-red-50 text-red-500 hover:bg-red-500 hover:text-white rounded-lg transition-colors border border-red-100 flex items-center justify-center"
                                                    title="Hapus Barang"
                                                >
                                                    <i class="ri-delete-bin-line"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <!-- Label Total Koli Barang Ini -->
                                    <div class="mt-3 flex justify-end">
                                        <span class="text-xs font-medium text-gray-600 bg-white px-3 py-1 rounded-full border border-gray-200 shadow-sm flex items-center gap-1.5">
                                            <i class="ri-box-3-line text-primary"></i> Koli Barang Ini: <strong class="text-primary font-bold">{{ Number(item.koli_per_item) || 0 }}</strong> Koli
                                        </span>
                                    </div>
                                </div>

                                <!-- Ringkasan Total Koli Keseluruhan Resi -->
                                <div class="mt-4 p-3.5 bg-primary/5 border border-primary/20 rounded-xl flex items-center justify-between shadow-sm">
                                    <div class="flex items-center gap-2.5">
                                        <div class="w-8 h-8 rounded-lg bg-primary/10 flex items-center justify-center text-primary">
                                            <i class="ri-stack-line text-lg"></i>
                                        </div>
                                        <div>
                                            <p class="text-xs font-bold text-gray-800">Total Koli Fisik Resi Ini</p>
                                            <p class="text-[11px] text-gray-500">Jumlah seluruh koli/paket yang akan dicetak labelnya</p>
                                        </div>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-lg font-black text-primary font-mono">{{ totalKoliKeseluruhan }}</span>
                                        <span class="text-xs text-gray-600 font-semibold ml-1">Koli</span>
                                    </div>
                                </div>

                                <div class="flex justify-center mt-4 mb-2">
                                    <button type="button" @click="tambahItem" class="text-sm text-primary font-bold hover:bg-primary/10 bg-primary/5 border border-primary/20 px-6 py-2 rounded-xl transition-all shadow-sm flex items-center gap-2">
                                        <i class="ri-add-line"></i> Tambah Barang Lagi
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Tombol Navigasi Barang -->
                        <div class="flex justify-between items-center gap-3 pt-2">
                            <button @click="goToStep(2)" type="button" class="px-5 py-3 border border-gray-200 text-gray-700 rounded-xl font-bold hover:bg-gray-100 flex items-center gap-1.5 transition-all text-sm">
                                <i class="ri-arrow-left-line"></i> Kembali
                            </button>
                            <button @click="nextStep" type="button" :disabled="!areAllItemsValid" class="px-8 py-3.5 bg-[#8B5E34] text-white rounded-xl font-bold hover:bg-[#724C2A] transition-all disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2 shadow-lg hover:shadow-xl transform hover:-translate-y-1 text-sm md:text-base">
                                Lanjut ke Keuangan <i class="ri-arrow-right-line"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Row 4: Keuangan -->
                    <div v-show="currentStep === 4" class="space-y-4 transition-all duration-500">
                        <div class="bg-white rounded-2xl border border-gray-200/80 shadow-md hover:shadow-lg transition-shadow duration-300 relative">
                            <div class="bg-gray-50/80 px-4 py-3 border-b border-gray-100 flex justify-between items-center">
                                <div class="flex items-center gap-2">
                                    <span class="bg-gray-200 text-gray-700 text-[10px] font-bold px-2 py-0.5 rounded shadow-sm">LANGKAH 4</span>
                                    <h3 class="font-bold text-dark text-sm md:text-base flex items-center gap-1.5"><i class="ri-wallet-3-fill text-gray-600"></i> Keuangan (Borongan)</h3>
                                </div>
                            </div>
                            <div class="p-5 md:p-6 grid gap-4 md:gap-6" :class="form.payment_type === 'PREPAID' ? 'grid-cols-1 sm:grid-cols-2' : 'grid-cols-1 sm:grid-cols-3'">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Tipe Pembayaran</label>
                                    <select v-model="form.payment_type" class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-4 py-3 focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all">
                                        <option value="COD">COD (Tagihan dari Pengirim)</option>
                                        <option value="PREPAID">Non-COD (Tanpa Tagihan Barang)</option>
                                    </select>
                                </div>
                                <div v-if="form.payment_type !== 'PREPAID'">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Tagihan Pengirim (Rp) <span class="text-red-500">*</span></label>
                                    <input autocomplete='off' type="text" v-model="form.goods_value" @input="formatRupiahInput('goods_value')" placeholder="2.000.000" class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-4 py-3 focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Ongkos Kirim (Rp) <span class="text-red-500">*</span></label>
                                    <input autocomplete='off' type="text" v-model="form.freight_fee" @input="formatRupiahInput('freight_fee')" placeholder="500.000" class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-4 py-3 font-bold text-dark focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all">
                                </div>
                            </div>
                            <div v-if="form.payment_type === 'COD'" class="px-5 md:px-6 pb-5 pt-0">
                                <label class="block text-xs font-bold uppercase tracking-wider text-gray-500 mb-2">Penanggung Ongkos Kirim</label>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <button
                                        type="button"
                                        @click="form.freight_payer = 'SENDER'"
                                        class="text-left p-3 rounded-xl border-2 transition-all"
                                        :class="form.freight_payer === 'SENDER' ? 'border-primary bg-primary/5' : 'border-gray-200 bg-gray-50/50 hover:border-gray-300'"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span class="font-bold text-sm text-gray-800">Ditanggung Pengirim (Default)</span>
                                            <i v-if="form.freight_payer === 'SENDER'" class="ri-checkbox-circle-fill text-primary text-lg"></i>
                                        </div>
                                        <p class="text-[11px] text-gray-500 mt-0.5">Kurir hanya menagih nominal Tagihan ke penerima. Ongkir urusan ekspedisi & pengirim (bisa dipotong saat pencairan).</p>
                                    </button>
                                    <button
                                        type="button"
                                        @click="form.freight_payer = 'RECIPIENT'"
                                        class="text-left p-3 rounded-xl border-2 transition-all"
                                        :class="form.freight_payer === 'RECIPIENT' ? 'border-primary bg-primary/5' : 'border-gray-200 bg-gray-50/50 hover:border-gray-300'"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span class="font-bold text-sm text-gray-800">Ditanggung Penerima (Ikut COD)</span>
                                            <i v-if="form.freight_payer === 'RECIPIENT'" class="ri-checkbox-circle-fill text-primary text-lg"></i>
                                        </div>
                                        <p class="text-[11px] text-gray-500 mt-0.5">Kurir menagih Tagihan Pengirim + Ongkos Kirim sekaligus ke penerima.</p>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Ringkasan Total Tagihan COD -->
                        <div v-if="form.payment_type === 'COD' && form.freight_fee" class="p-4 bg-emerald-50 border border-emerald-200 rounded-2xl flex items-center justify-between gap-4">
                            <div>
                                <p class="text-xs font-bold text-emerald-900">Nominal Ditagih Kurir ke Penerima</p>
                                <p class="text-[11px] text-emerald-700">
                                    {{ form.freight_payer === 'RECIPIENT' ? 'Tagihan Pengirim + Ongkos Kirim' : 'Hanya Tagihan Pengirim (Ongkir ditagih/dipotong ke Pengirim)' }}
                                </p>
                            </div>
                            <div class="text-right font-mono font-black text-lg text-emerald-800">
                                {{ financeSummary?.type }}
                            </div>
                        </div>

                        <!-- Tombol Navigasi Keuangan & Submit -->
                        <div class="flex flex-col sm:flex-row justify-between items-center gap-3 pt-4">
                            <button @click="goToStep(3)" type="button" class="w-full sm:w-auto px-6 py-3.5 border border-gray-200 text-gray-700 rounded-xl font-bold hover:bg-gray-100 flex items-center justify-center gap-2 transition-all text-sm">
                                <i class="ri-arrow-left-line"></i> Kembali ke Barang
                            </button>
                            <button :disabled="!isFinanceValid || form.processing" type="submit" class="w-full sm:w-auto px-8 py-4 bg-[#1F2937] text-white rounded-xl font-bold hover:bg-gray-800 disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2 shadow-xl hover:shadow-2xl transition-all transform hover:-translate-y-1 text-base md:text-lg">
                                <i class="ri-check-double-line"></i> {{ form.processing ? 'Menyimpan...' : 'Simpan Resi & Cetak Label' }}
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </template>
            <template #list>
                <!-- ==========================================
                     DAFTAR RESI TERBARU
                     ========================================== -->
                <div class="max-w-5xl mx-auto md:mt-4 h-full">
                    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                        <div class="px-5 py-4 border-b border-gray-100 bg-gray-50/50 flex justify-between items-center">
                            <h3 class="font-bold text-dark flex items-center gap-2">
                                <i class="ri-history-line text-primary"></i> Resi Terbaru
                            </h3>
                            <button 
                                type="button" 
                                @click="refreshRecentShipments" 
                                class="text-xs text-gray-500 hover:text-primary flex items-center gap-1 font-semibold px-2.5 py-1 rounded-lg hover:bg-white border border-transparent hover:border-gray-200 transition-all active:scale-95"
                                :class="{ 'opacity-50 pointer-events-none': isRefreshingShipments }"
                                title="Segarkan Data"
                            >
                                <i class="ri-refresh-line" :class="{ 'animate-spin': isRefreshingShipments }"></i>
                                <span>Segarkan</span>
                            </button>
                        </div>
                        
                        <div v-if="filteredRecentShipments.length === 0" class="p-8 text-center text-gray-500">
                            <i class="ri-file-list-3-line text-4xl text-gray-300 mb-3 block"></i>
                            <p>Belum ada resi yang dibuat.</p>
                        </div>

                        <div v-else class="divide-y divide-gray-100">
                            <div v-for="shipment in filteredRecentShipments" :key="shipment.id" class="p-4 sm:p-5 hover:bg-primary/5 transition-colors">
                                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                    <div class="flex items-start gap-4">
                                        <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex flex-col items-center justify-center shrink-0">
                                            <i class="ri-barcode-box-line text-lg"></i>
                                        </div>
                                        <div>
                                            <div class="flex items-center gap-2 mb-1">
                                                <h4 class="font-bold text-dark tracking-wide font-mono text-sm sm:text-base">{{ shipment.tracking_number }}</h4>
                                                <span class="px-2 py-0.5 rounded text-[10px] font-bold"
                                                    :class="getStatusBadgeClass(shipment.current_status)">
                                                    {{ formatStatusLabel(shipment.current_status) }}
                                                </span>
                                            </div>
                                            <p class="text-xs text-gray-500 mb-1"><i class="ri-store-2-fill text-gray-400"></i> {{ shipment.sender_name }} &bull; <i class="ri-user-location-fill text-gray-400"></i> {{ shipment.recipient_name }} ({{ shipment.destination }})</p>
                                            <p class="text-xs text-gray-400">{{ shipment.total_koli }} Koli &bull; Dibuat: {{ shipment.created_at_label }}</p>
                                        </div>
                                    </div>
                                    <div class="shrink-0">
                                        <button @click.prevent="cetakResi(route('shipments.print', shipment.tracking_number))" class="inline-flex items-center justify-center gap-2 px-4 py-2 bg-white border border-gray-200 text-gray-700 rounded-lg hover:border-primary hover:text-primary transition-all text-sm font-medium shadow-sm">
                                            <i class="ri-printer-line"></i> Cetak
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <LoadMoreButton 
                            :has-more="filteredRecentShipments.length > 0 && hasMoreShipments"
                            :loading="loadingMore"
                            @load-more="loadMore"
                        />
                    </div>
                </div>
            </template>
        </SwipeableTabs>

        <!-- ==========================================
             MODAL TAMBAH PENGIRIM
             ========================================== -->
        <Teleport to="body">
            <div v-if="isModalOpen" class="fixed inset-0 bg-black/60 z-[9999] flex items-center justify-center p-4 transition-opacity">
                <div class="bg-white rounded-xl shadow-xl max-w-md w-full overflow-hidden transform scale-100 transition-transform">
                    <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-50">
                        <h3 class="font-bold text-dark text-lg">Tambah Pengirim Baru</h3>
                        <button type="button" @click="isModalOpen = false" class="text-gray-400 hover:text-red-500 transition-colors">
                            <i class="ri-close-line text-2xl"></i>
                        </button>
                    </div>
                    <div class="p-6 space-y-4 max-h-[70vh] overflow-y-auto">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Nama Toko / Bisnis <span class="text-red-500">*</span></label>
                            <input autocomplete='off' type="text" v-model="newSenderForm.business_name" placeholder="Misal: Jati Berkah" class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-4 py-3 focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all">
                        </div>
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Nama Pemilik</label>
                                <input autocomplete='off' type="text" v-model="newSenderForm.owner_name" placeholder="Opsional" class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-4 py-3 focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">No. WhatsApp <span class="text-red-500">*</span></label>
                                <input autocomplete='off' type="tel" v-model="newSenderForm.phone" placeholder="0812xxxxxx" class="w-full bg-gray-50 border border-gray-200 text-gray-800 rounded-xl px-4 py-3 focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all">
                            </div>
                        </div>

                        <div class="pt-4 border-t border-gray-100">
                            <div class="flex items-center justify-between mb-3">
                                <h4 class="font-bold text-gray-800 text-sm">Alamat Lengkap</h4>
                                <label class="flex items-center space-x-2 text-xs text-gray-600 cursor-pointer hover:text-primary transition-colors">
                                    <input type="checkbox" v-model="isLuarJepara" @change="toggleLuarJepara" class="rounded text-primary focus:ring-primary/30">
                                    <span>Pengirim Luar Jepara?</span>
                                </label>
                            </div>
                            
                            <div v-if="isLuarJepara" class="grid grid-cols-2 gap-4 mb-3 p-3 bg-orange-50/50 rounded-lg border border-orange-100">
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 mb-1">Provinsi <span class="text-red-500">*</span></label>
                                    <select v-model="senderProvinceId" class="w-full border border-gray-200 bg-white rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-primary/30 text-sm">
                                        <option value="">Pilih Provinsi...</option>
                                        <option v-for="prov in provinces" :key="prov.id" :value="prov.id">{{ prov.name }}</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 mb-1">Kab/Kota <span class="text-red-500">*</span></label>
                                    <select v-model="senderCityId" :disabled="!senderProvinceId" class="w-full border border-gray-200 bg-white rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-primary/30 text-sm disabled:opacity-50">
                                        <option value="">Pilih Kota...</option>
                                        <option v-for="city in senderCities" :key="city.id" :value="city.id">{{ city.name }}</option>
                                    </select>
                                </div>
                            </div>

                            <div class="grid grid-cols-2 gap-4 mb-3">
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 mb-1">Kecamatan <span class="text-red-500">*</span></label>
                                    <select v-model="senderDistrictId" :disabled="isLuarJepara && !senderCityId" class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-2 focus:ring-primary/30 text-sm disabled:opacity-50">
                                        <option value="">Pilih Kec...</option>
                                        <option v-for="dist in senderDistricts" :key="dist.id" :value="dist.id">{{ dist.name }}</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 mb-1">Kalurahan / Desa</label>
                                    <select v-model="newSenderForm.village" :disabled="!senderDistrictId" class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-2 focus:ring-primary/30 text-sm disabled:opacity-50">
                                        <option value="">Pilih Kalurahan...</option>
                                        <option v-for="vil in senderVillages" :key="vil.id" :value="vil.name">{{ vil.name }}</option>
                                    </select>
                                </div>
                            </div>
                            
                            <div class="mb-3">
                                <label class="block text-xs font-medium text-gray-500 mb-1">Detail Alamat (Jalan, RT/RW) <span class="text-red-500">*</span></label>
                                <textarea v-model="newSenderForm.address" placeholder="Detail alamat..." class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-2 focus:ring-primary/30 text-sm h-16 resize-none"></textarea>
                            </div>
                            
                            <div>
                                <label class="block text-xs font-medium text-gray-500 mb-1">Link Google Maps (Opsional)</label>
                                <input type="url" v-model="newSenderForm.maps_url" placeholder="https://maps.app.goo.gl/..." class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-2 focus:ring-primary/30 text-sm">
                            </div>

                            <div class="mt-3 pt-3 border-t border-gray-100">
                                <p class="text-xs font-bold text-gray-600 mb-2">Rekening Pencairan Tagihan (Opsional)</p>
                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                    <input type="text" v-model="newSenderForm.bank_name" placeholder="Nama Bank (BCA/BRI)" class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-2 focus:ring-primary/30 text-sm">
                                    <input type="text" v-model="newSenderForm.bank_account_number" placeholder="No. Rekening" class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-2 focus:ring-primary/30 text-sm">
                                    <input type="text" v-model="newSenderForm.bank_account_name" placeholder="Atas Nama" class="w-full border border-gray-200 bg-gray-50 rounded-lg px-3 py-2 outline-none focus:bg-white focus:ring-2 focus:ring-primary/30 text-sm">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="px-6 py-4 border-t border-gray-100 flex justify-end gap-3 bg-gray-50">
                        <button type="button" @click="isModalOpen = false" class="px-4 py-2 border border-gray-300 rounded-lg text-gray-700 font-medium hover:bg-white transition-colors">Batal</button>
                        <button type="button" @click="simpanPengirim" class="px-4 py-2 bg-primary text-white rounded-lg font-bold hover:bg-primaryLight transition-colors" :class="{ 'opacity-50': newSenderForm.processing }" :disabled="newSenderForm.processing">Simpan Data</button>
                    </div>
                </div>
            </div>
        </Teleport>


        <!-- CUSTOM SUCCESS ALERT MODAL -->
        <div v-if="showSuccessAlert" class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-black/50 backdrop-blur-sm transition-opacity">
            <div class="bg-white rounded-[2rem] shadow-2xl p-6 sm:p-8 max-w-sm w-full text-center transform transition-all scale-100 border border-gray-100">
                <div class="w-16 h-16 sm:w-20 sm:h-20 bg-emerald-100/80 rounded-full flex items-center justify-center mx-auto mb-4 shadow-inner">
                    <i class="ri-checkbox-circle-fill text-4xl sm:text-5xl text-emerald-600"></i>
                </div>
                <h3 class="text-xl sm:text-2xl font-black text-gray-800 mb-1">
                    {{ successTrackingNumber ? `Resi ${successTrackingNumber} Telah Dibuat!` : 'Berhasil!' }}
                </h3>
                <p class="text-xs text-gray-500 mb-4 font-medium">{{ successMessage }}</p>

                <!-- KOTAK NOMOR RESI BARU (DITAMPILKAN JELAS & BISA DISALIN) -->
                <div v-if="successTrackingNumber" class="mb-5 bg-amber-50/90 border-2 border-dashed border-amber-300 rounded-2xl p-3.5 relative">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="text-[10px] font-extrabold uppercase tracking-wider text-amber-800">Nomor Resi Baru</span>
                        <span class="text-[10px] bg-amber-200/80 text-amber-900 font-bold px-2 py-0.5 rounded-full">Tersimpan</span>
                    </div>
                    <div class="flex items-center justify-between gap-2 bg-white px-3 py-2 rounded-xl border border-amber-200 shadow-inner">
                        <span class="text-base sm:text-lg font-black font-mono text-dark tracking-wider select-all">{{ successTrackingNumber }}</span>
                        <button 
                            type="button" 
                            @click="copyResi" 
                            class="p-1.5 rounded-lg text-amber-800 hover:bg-amber-100 active:scale-90 transition-all flex items-center gap-1 font-bold text-xs"
                            :title="copiedResi ? 'Sudah disalin' : 'Salin resi'"
                        >
                            <i :class="copiedResi ? 'ri-check-line text-emerald-600' : 'ri-file-copy-line'"></i>
                            <span>{{ copiedResi ? 'Tersalin' : 'Salin' }}</span>
                        </button>
                    </div>
                </div>

                <div class="space-y-2.5 mb-4">
                    <button v-if="successPrintUrl" @click.prevent="cetakResi(successPrintUrl)" type="button" class="w-full flex items-center justify-center gap-2 bg-primary hover:bg-primary-hover text-white font-bold py-3 px-4 rounded-xl transition-all shadow-md shadow-primary/20 active:scale-98">
                        <i class="ri-printer-line text-lg"></i> Cetak / Unduh Resi
                    </button>
                    
                    <button v-if="successWhatsappUrl" @click.prevent="openUrl(successWhatsappUrl)" type="button" class="w-full flex items-center justify-center gap-2 bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 text-emerald-700 font-bold py-2.5 px-4 rounded-xl transition-all shadow-sm active:scale-98">
                        <i class="ri-whatsapp-line text-lg text-emerald-600"></i> Kirim Resi via WA
                    </button>
                    
                    <button v-if="successTrackingNumber" type="button" @click="lihatDaftarResi" class="w-full flex items-center justify-center gap-2 bg-gray-50 hover:bg-gray-100 border border-gray-200 text-gray-700 font-bold py-2.5 px-4 rounded-xl transition-all shadow-sm active:scale-98">
                        <i class="ri-file-list-3-line text-lg text-primary"></i> Lihat di Daftar Resi
                    </button>
                </div>

                <button @click="closeSuccessAlert" class="w-full text-gray-400 hover:text-gray-600 font-medium py-2 px-4 rounded-xl transition-all text-xs">
                    {{ successTrackingNumber ? 'Buat Resi Lainnya' : 'Tutup' }}
                </button>
            </div>
        </div>
        
        <!-- ==========================================
             MODAL KELOLA SATUAN (UNIT)
             ========================================== -->
        <div v-if="isUnitModalOpen" class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
            <div class="bg-white rounded-2xl shadow-xl w-full max-w-sm overflow-hidden transform transition-all">
                <div class="bg-primary px-5 py-4 flex justify-between items-center text-white">
                    <h3 class="font-bold text-lg flex items-center gap-2"><i class="ri-ruler-line"></i> Kelola Satuan</h3>
                    <button @click="closeUnitModal" class="hover:bg-white/20 p-1 rounded-lg transition-colors"><i class="ri-close-line text-xl"></i></button>
                </div>
                <div class="p-5">
                    <label class="block text-sm font-medium text-gray-700 mb-2">Tambah Satuan Baru</label>
                    <div class="flex gap-2 mb-5">
                        <input autocomplete="off" type="text" v-model="newUnitName" @keyup.enter="submitNewUnit" placeholder="Misal: Karung..." class="flex-1 border border-gray-300 rounded-xl px-4 py-2 focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none transition-all text-sm">
                        <button @click="submitNewUnit" type="button" class="bg-primary/10 text-primary px-4 py-2 rounded-xl font-bold hover:bg-primary/20 transition-colors shadow-sm text-sm"><i class="ri-add-line"></i> Simpan</button>
                    </div>
                    
                    <label class="block text-sm font-medium text-gray-700 mb-2">Pilih dari Daftar</label>
                    <div class="bg-gray-50 border border-gray-200 rounded-xl max-h-48 overflow-y-auto">
                        <ul>
                            <li v-for="u in availableUnits" :key="u" class="px-4 py-2.5 border-b border-gray-100 last:border-0 text-sm text-gray-700 flex justify-between items-center hover:bg-white transition-colors">
                                <span class="font-medium">{{ u }}</span>
                                <button type="button" @click="pilihDariModal(u)" class="text-xs font-bold bg-white border border-gray-200 hover:border-primary hover:text-primary px-3 py-1 rounded-lg shadow-sm transition-all">Pilih</button>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>


        <!-- ==========================================
             DRAWER FILTER DAFTAR RESI
             ========================================== -->
        <AppDrawer
            v-model="showFilters"
            title="Filter Daftar Resi"
        >
            <div class="space-y-6">
                <!-- Filter Status -->
                <div>
                    <h4 class="text-sm font-bold text-gray-800 mb-3 flex items-center gap-2">
                        <i class="ri-price-tag-3-line text-primary"></i> Status Pengiriman
                    </h4>
                    <div class="flex flex-wrap gap-2">
                        <button 
                            v-for="st in statusFilterOptions" :key="st.value"
                            @click="activeFilter = st.value"
                            class="px-4 py-2 rounded-xl text-sm font-medium transition-all"
                            :class="activeFilter === st.value ? 'bg-primary text-white shadow-md shadow-primary/20' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'"
                        >
                            {{ st.label }}
                        </button>
                    </div>
                </div>

                <!-- Tombol Terapkan (Mobile) -->
                <div class="pt-4 mt-6 border-t border-gray-100 md:hidden">
                    <button @click="showFilters = false" class="w-full bg-primary text-white font-bold py-3.5 rounded-xl shadow-lg shadow-primary/20 hover:bg-primaryLight transition-all active:scale-95">
                        Terapkan Filter
                    </button>
                </div>
            </div>
        </AppDrawer>

        <!-- ==========================================
             MODAL AUTOFILL AI DATA PENERIMA (LANGKAH 2)
             ========================================== -->
        <Teleport to="body">
            <div v-if="isAutofillModalOpen" class="fixed inset-0 bg-black/60 backdrop-blur-sm z-[9999] flex items-center justify-center p-3 sm:p-4">
                <div class="bg-white rounded-2xl shadow-2xl max-w-lg w-full overflow-hidden flex flex-col border border-gray-100">
                    <!-- Header -->
                    <div class="px-5 py-4 border-b border-gray-100 flex justify-between items-center bg-gradient-to-r from-amber-50 to-white">
                        <div class="flex items-center gap-2.5">
                            <div class="w-9 h-9 rounded-xl bg-[#8B5E34] text-white flex items-center justify-center shadow-sm">
                                <i class="ri-sparkling-2-fill text-lg"></i>
                            </div>
                            <div>
                                <h3 class="font-bold text-gray-900 text-base">Isi Otomatis Data Penerima (AI)</h3>
                                <p class="text-[11px] text-gray-500">Tempel pesan bebas dari konsumen untuk memilih Nama, HP, Alamat &amp; Wilayah otomatis</p>
                            </div>
                        </div>
                        <button type="button" @click="isAutofillModalOpen = false" class="text-gray-400 hover:text-red-500 p-1.5 rounded-lg hover:bg-gray-100 transition-colors">
                            <i class="ri-close-line text-2xl"></i>
                        </button>
                    </div>

                    <!-- Body -->
                    <div class="p-5 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <label class="text-xs font-bold uppercase tracking-wider text-gray-600">Pesan Konsumen (Tanpa Template)</label>
                            <div class="flex items-center gap-1.5">
                                <button type="button" @click="pasteFromClipboard" class="text-xs font-bold px-2.5 py-1 rounded-lg bg-primary/10 text-[#8B5E34] hover:bg-primary/20 transition-colors flex items-center gap-1">
                                    <i class="ri-clipboard-line"></i> Tempel Clipboard
                                </button>
                                <button v-if="autofillRawMessage" type="button" @click="resetAutofillModal" class="text-xs font-semibold px-2.5 py-1 rounded-lg text-red-600 hover:bg-red-50 transition-colors">
                                    Reset
                                </button>
                            </div>
                        </div>

                        <textarea
                            v-model="autofillRawMessage"
                            rows="6"
                            placeholder="Tempel chat WA konsumen di sini, misalnya:&#10;Mas nanti kirim ke Bu Rina 0852-9988-7766 ya, rumahnya di perum griya indah blok c4 dekat pasar gubeng surabaya"
                            class="w-full bg-gray-50 border border-gray-200 rounded-xl px-4 py-3 text-sm text-gray-800 focus:bg-white focus:ring-2 focus:ring-[#8B5E34]/30 focus:border-[#8B5E34] outline-none transition-all font-sans"
                        ></textarea>

                        <div v-if="autofillError" class="p-3 rounded-xl bg-red-50 border border-red-200 text-xs font-semibold text-red-700 flex items-start gap-2">
                            <i class="ri-error-warning-fill text-base shrink-0 mt-0.5"></i>
                            <span>{{ autofillError }}</span>
                        </div>

                        <p v-else class="text-[11px] text-gray-400">
                            Setelah diproses, AI akan langsung mengisi Nama, No. WA, Alamat, serta memilih Provinsi, Kota/Kab, Kecamatan, dan Kelurahan di Langkah 2.
                        </p>
                    </div>

                    <!-- Footer -->
                    <div class="px-5 py-3.5 border-t border-gray-100 bg-gray-50 flex flex-col sm:flex-row justify-end gap-2.5">
                        <button type="button" @click="isAutofillModalOpen = false" class="px-4 py-2.5 border border-gray-300 rounded-xl text-xs sm:text-sm font-semibold text-gray-700 hover:bg-white transition-colors">
                            Batal
                        </button>
                        <button
                            type="button"
                            @click="processRecipientWithAi"
                            :disabled="isParsingMessage || !autofillRawMessage.trim()"
                            class="px-5 py-2.5 bg-[#8B5E34] hover:bg-[#724C2A] disabled:opacity-50 text-white rounded-xl text-xs sm:text-sm font-bold transition-all shadow-md flex items-center justify-center gap-2"
                        >
                            <i :class="isParsingMessage ? 'ri-loader-4-line animate-spin' : 'ri-sparkling-line'"></i>
                            <span>{{ isParsingMessage ? 'Mengolah dengan AI...' : 'Proses & Isi Otomatis' }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ==========================================
             MODAL EDIT MASTER PENERIMA
             ========================================== -->
        <Teleport to="body">
            <div v-if="isEditRecipientModalOpen" @click.self="isEditRecipientModalOpen = false" class="fixed inset-0 bg-black/60 backdrop-blur-sm z-[10000] flex items-center justify-center p-4">
                <div class="bg-white rounded-2xl shadow-2xl max-w-xl w-full overflow-hidden border border-gray-100 flex flex-col max-h-[90vh]">
                    <div class="px-5 py-3.5 border-b border-gray-100 bg-gray-50 flex justify-between items-center">
                        <div>
                            <h3 class="font-bold text-gray-900 text-base flex items-center gap-2">
                                <i class="ri-user-settings-line text-primary"></i> Edit Master Penerima
                            </h3>
                            <p class="text-[11px] text-gray-500">Perubahan tersimpan untuk pemakaian ulang di resi-resi berikutnya</p>
                        </div>
                        <button type="button" @click="isEditRecipientModalOpen = false" class="text-gray-400 hover:text-red-500 p-1 rounded-lg">
                            <i class="ri-close-line text-xl"></i>
                        </button>
                    </div>
                    <div class="p-5 space-y-3 overflow-y-auto">
                        <div v-if="editRecipientError" class="p-2.5 rounded-xl bg-red-50 border border-red-200 text-xs font-semibold text-red-700">
                            {{ editRecipientError }}
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 mb-1">Nama Lengkap <span class="text-red-500">*</span></label>
                                <input type="text" v-model="editRecipientData.recipient_name" class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3.5 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none">
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 mb-1">No. WhatsApp <span class="text-red-500">*</span></label>
                                <input type="tel" v-model="editRecipientData.recipient_phone" class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3.5 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none">
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-2.5">
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1">Provinsi <span class="text-red-500">*</span></label>
                                <select v-model="editProvinceId" class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3 py-2 text-xs sm:text-sm outline-none focus:border-primary">
                                    <option value="">Pilih Provinsi...</option>
                                    <option v-for="prov in provinces" :key="prov.id" :value="prov.id">{{ prov.name }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1">Kota/Kab <span class="text-red-500">*</span></label>
                                <select v-model="editCityId" :disabled="!editProvinceId || editCities.length === 0" class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3 py-2 text-xs sm:text-sm outline-none focus:border-primary disabled:opacity-50">
                                    <option value="">Pilih Kota...</option>
                                    <option v-for="city in editCities" :key="city.id" :value="city.id">{{ city.name }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1">Kecamatan <span class="text-red-500">*</span></label>
                                <select v-model="editDistrictId" :disabled="!editCityId || editDistricts.length === 0" class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3 py-2 text-xs sm:text-sm outline-none focus:border-primary disabled:opacity-50">
                                    <option value="">Pilih Kecamatan...</option>
                                    <option v-for="dist in editDistricts" :key="dist.id" :value="dist.id">{{ dist.name }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1">Kelurahan / Desa</label>
                                <select v-model="editRecipientData.destination_village" :disabled="!editDistrictId || editVillages.length === 0" class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3 py-2 text-xs sm:text-sm outline-none focus:border-primary disabled:opacity-50">
                                    <option value="">Pilih Kelurahan...</option>
                                    <option v-for="vil in editVillages" :key="vil.id" :value="vil.name">{{ vil.name }}</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 mb-1">Alamat Lengkap</label>
                            <textarea v-model="editRecipientData.recipient_address" rows="2" class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3.5 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none resize-none"></textarea>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 mb-1">Link Google Maps / Sharelok</label>
                            <input type="url" v-model="editRecipientData.recipient_maps_url" placeholder="https://maps.app.goo.gl/..." class="w-full bg-gray-50 border border-gray-200 rounded-xl px-3.5 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-primary/30 focus:border-primary outline-none">
                        </div>
                    </div>
                    <div class="px-5 py-3.5 bg-gray-50 border-t border-gray-100 flex justify-end gap-2.5">
                        <button type="button" @click="isEditRecipientModalOpen = false" class="px-4 py-2 border border-gray-300 rounded-xl text-xs sm:text-sm font-semibold text-gray-700 hover:bg-white">
                            Batal
                        </button>
                        <button type="button" @click="saveEditedRecipient" :disabled="isSavingRecipient" class="px-5 py-2 bg-[#8B5E34] hover:bg-[#724C2A] disabled:opacity-50 text-white rounded-xl text-xs sm:text-sm font-bold shadow-md flex items-center gap-1.5">
                            <i v-if="isSavingRecipient" class="ri-loader-4-line animate-spin"></i>
                            <span>{{ isSavingRecipient ? 'Menyimpan...' : 'Simpan Perubahan' }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ==========================================
             MODAL KONFIRMASI KELUAR HALAMAN
             ========================================== -->
        <Teleport to="body">
            <div v-if="isLeaveConfirmModalOpen" @click.self="cancelLeavePage" class="fixed inset-0 bg-black/60 backdrop-blur-sm z-[10000] flex items-center justify-center p-4">
                <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full overflow-hidden border border-gray-100">
                    <div class="p-5 sm:p-6">
                        <div class="flex items-start gap-3.5">
                            <div class="w-11 h-11 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center shrink-0">
                                <i class="ri-error-warning-line text-2xl"></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <h3 class="font-bold text-gray-900 text-base sm:text-lg leading-snug">Data Resi Belum Selesai</h3>
                                <p class="text-xs sm:text-sm text-gray-600 mt-1.5 leading-relaxed">
                                    Anda sudah menginput data resi yang belum disimpan. Jika berpindah ke halaman lain, data yang sudah diisi akan hilang.
                                </p>
                                <div class="mt-3 px-3 py-2 rounded-xl bg-amber-50/80 border border-amber-200/70 text-[11px] text-amber-900 flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <span class="font-bold">Langkah {{ currentStep }} dari 4</span>
                                    <span v-if="senderSummary" class="text-amber-700">&bull; Pengirim: {{ senderSummary.name }}</span>
                                    <span v-else-if="form.recipient_name" class="text-amber-700">&bull; Penerima: {{ form.recipient_name }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="px-5 py-3.5 bg-gray-50 border-t border-gray-100 flex flex-col-reverse sm:flex-row justify-end gap-2.5">
                        <button
                            type="button"
                            @click="confirmLeavePage"
                            class="px-4 py-2.5 border border-red-200 bg-red-50 text-red-700 hover:bg-red-100 rounded-xl text-xs sm:text-sm font-bold transition-colors"
                        >
                            Ya, Tinggalkan Halaman
                        </button>
                        <button
                            type="button"
                            @click="cancelLeavePage"
                            class="px-5 py-2.5 bg-[#8B5E34] hover:bg-[#724C2A] text-white rounded-xl text-xs sm:text-sm font-bold transition-all shadow-md"
                        >
                            Lanjutkan Input
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>
        </div>

    </AdminLayout>
</template>

<style scoped>
.step-card-enter-active,
.step-card-leave-active {
    transition: all 0.35s cubic-bezier(0.4, 0, 0.2, 1);
}
.step-card-enter-from,
.step-card-leave-to {
    opacity: 0;
    transform: translateY(-8px) scale(0.98);
}

.step-form-enter-active,
.step-form-leave-active {
    transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
}
.step-form-enter-from,
.step-form-leave-to {
    opacity: 0;
    transform: translateY(12px);
}

.no-scrollbar::-webkit-scrollbar {
    display: none;
}
.no-scrollbar {
    -ms-overflow-style: none;
    scrollbar-width: none;
}
</style>
