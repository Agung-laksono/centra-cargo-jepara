import { ref, computed } from 'vue';
import { Capacitor } from '@capacitor/core';
import { StatusBar, Style } from '@capacitor/status-bar';

const STORAGE_KEY = 'driver_theme_mode';
const savedMode = typeof window !== 'undefined' ? (localStorage.getItem(STORAGE_KEY) || 'auto') : 'auto';
const themeMode = ref(['auto', 'light', 'dark'].includes(savedMode) ? savedMode : 'auto');
const systemPrefersDark = ref(
    typeof window !== 'undefined' && window.matchMedia
        ? window.matchMedia('(prefers-color-scheme: dark)').matches
        : true
);

let mediaQueryList = null;
let mediaListenerBound = false;
let activeDriverMountCount = 0;

const resolvedDark = computed(() => {
    if (themeMode.value === 'dark') return true;
    if (themeMode.value === 'light') return false;
    return systemPrefersDark.value;
});

function syncDocumentClass() {
    if (typeof document === 'undefined') return;
    const shouldApply = activeDriverMountCount > 0 && resolvedDark.value;
    document.documentElement.classList.toggle('dark', shouldApply);
    document.documentElement.style.colorScheme = activeDriverMountCount > 0
        ? (resolvedDark.value ? 'dark' : 'light')
        : '';

    if (activeDriverMountCount > 0 && Capacitor.isNativePlatform()) {
        StatusBar.setStyle({ style: resolvedDark.value ? Style.Dark : Style.Light }).catch(() => {});
    }
}

export function useDriverTheme() {
    const setThemeMode = (mode) => {
        if (!['auto', 'light', 'dark'].includes(mode)) return;
        themeMode.value = mode;
        if (typeof window !== 'undefined') {
            localStorage.setItem(STORAGE_KEY, mode);
        }
        syncDocumentClass();
    };

    const mountDriverTheme = () => {
        activeDriverMountCount += 1;

        if (typeof window !== 'undefined' && window.matchMedia && !mediaListenerBound) {
            mediaListenerBound = true;
            mediaQueryList = window.matchMedia('(prefers-color-scheme: dark)');
            systemPrefersDark.value = mediaQueryList.matches;

            const onChange = (e) => {
                systemPrefersDark.value = e.matches;
                syncDocumentClass();
            };
            if (typeof mediaQueryList.addEventListener === 'function') {
                mediaQueryList.addEventListener('change', onChange);
            } else if (typeof mediaQueryList.addListener === 'function') {
                mediaQueryList.addListener(onChange);
            }
        }

        syncDocumentClass();
    };

    const unmountDriverTheme = () => {
        if (activeDriverMountCount > 0) {
            activeDriverMountCount -= 1;
        }
        syncDocumentClass();
    };

    return {
        themeMode,
        isDark: resolvedDark,
        setThemeMode,
        mountDriverTheme,
        unmountDriverTheme,
    };
}
