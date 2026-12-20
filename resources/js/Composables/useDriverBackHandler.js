import { watch, onUnmounted } from 'vue';
import { App as CapacitorApp } from '@capacitor/app';
import { Capacitor } from '@capacitor/core';

const modalBackStack = [];
let backButtonHandle = null;
let listenerMountCount = 0;
let seq = 0;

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

/**
 * Pasang listener tombol Back hardware Android di halaman utama supir.
 */
export function useDriverHardwareBack() {
    const mountHardwareBack = async () => {
        listenerMountCount += 1;
        if (!Capacitor.isNativePlatform() || backButtonHandle) return;

        try {
            backButtonHandle = await CapacitorApp.addListener('backButton', ({ canGoBack }) => {
                if (modalBackStack.length > 0) {
                    const top = modalBackStack[modalBackStack.length - 1];
                    try {
                        top.close?.();
                    } catch (e) {}
                    return;
                }

                if (canGoBack && window.history.length > 1) {
                    window.history.back();
                } else {
                    CapacitorApp.minimizeApp().catch(() => {});
                }
            });
        } catch (e) {}
    };

    const unmountHardwareBack = () => {
        if (listenerMountCount > 0) {
            listenerMountCount -= 1;
        }
        if (listenerMountCount > 0) return;

        if (backButtonHandle && typeof backButtonHandle.remove === 'function') {
            try {
                backButtonHandle.remove();
            } catch (e) {}
            backButtonHandle = null;
        }
    };

    return {
        mountHardwareBack,
        unmountHardwareBack,
    };
}
