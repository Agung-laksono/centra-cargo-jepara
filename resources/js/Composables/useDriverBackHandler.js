import { watch, onUnmounted } from 'vue';

const modalBackStack = [];
let seq = 0;

/**
 * Tutup modal teratas bila ada. Mengembalikan true jika ada modal yang ditutup.
 */
export function handleModalBackStack() {
    if (modalBackStack.length > 0) {
        const top = modalBackStack[modalBackStack.length - 1];
        try {
            top.close?.();
        } catch (e) {}
        return true;
    }
    return false;
}

/**
 * Daftarkan modal/sheet agar tombol Back fisik Android menutup modal teratas terlebih dahulu.
 *
 * @param {import('vue').Ref<boolean>|(() => boolean)} isOpenSource
 * @param {() => void} onClose
 */
export function useBackHandler(isOpenSource, onClose) {
    const entryId = ++seq;

    const pushEntry = () => {
        if (!modalBackStack.some((item) => item.id === entryId)) {
            modalBackStack.push({ id: entryId, close: onClose });
        }
    };

    const removeEntry = () => {
        const idx = modalBackStack.findIndex((item) => item.id === entryId);
        if (idx !== -1) {
            modalBackStack.splice(idx, 1);
        }
    };

    const stopWatch = watch(
        isOpenSource,
        (open) => {
            if (open) pushEntry();
            else removeEntry();
        },
        { immediate: true }
    );

    onUnmounted(() => {
        stopWatch();
        removeEntry();
    });
}

export function useDriverHardwareBack() {
    return {
        mountHardwareBack: () => {},
        unmountHardwareBack: () => {},
    };
}
