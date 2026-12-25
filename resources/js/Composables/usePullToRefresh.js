import { ref, computed, onMounted, onUnmounted } from 'vue';

export function usePullToRefresh({ isDisabled = () => false, onRefresh } = {}) {
    const THRESHOLD = 68;
    const MAX_PULL = 112;

    const pullDistance = ref(0);
    const isPulling = ref(false);
    const isRefreshing = ref(false);
    const hasReachedThreshold = ref(false);

    let startY = 0;
    let startX = 0;
    let tracking = false;
    let directionLocked = false;

    const canStartFromTarget = (target) => {
        if (!target || typeof target.closest !== 'function') return true;
        if (target.closest('input, textarea, select, [data-no-ptr], [aria-modal="true"]')) return false;

        // Jangan picu PTR jika menyentuh area yang sedang punya scroll internal (mis. container horizontal/vertical)
        let el = target;
        while (el && el !== document.body && el !== document.documentElement) {
            const style = window.getComputedStyle(el);
            const overflowY = style.overflowY;
            if ((overflowY === 'auto' || overflowY === 'scroll') && el.scrollHeight > el.clientHeight && el.scrollTop > 0) {
                return false;
            }
            el = el.parentElement;
        }
        return true;
    };

    const onTouchStart = (e) => {
        if (isRefreshing.value || isDisabled()) return;
        if (!e.touches || e.touches.length !== 1) return;
        if ((window.scrollY || document.documentElement.scrollTop || 0) > 1) return;
        if (!canStartFromTarget(e.target)) return;

        startY = e.touches[0].clientY;
        startX = e.touches[0].clientX;
        tracking = true;
        directionLocked = false;
    };

    const onTouchMove = (e) => {
        if (!tracking || isRefreshing.value) return;
        if (isDisabled()) {
            tracking = false;
            isPulling.value = false;
            pullDistance.value = 0;
            hasReachedThreshold.value = false;
            return;
        }

        const touch = e.touches?.[0];
        if (!touch) return;

        const dy = touch.clientY - startY;
        const dx = touch.clientX - startX;

        if (!directionLocked) {
            if (Math.abs(dx) > 10 && Math.abs(dx) > Math.abs(dy)) {
                tracking = false;
                return;
            }
            if (dy < -4) {
                tracking = false;
                return;
            }
            if (dy > 8) {
                if ((window.scrollY || document.documentElement.scrollTop || 0) > 1) {
                    tracking = false;
                    return;
                }
                directionLocked = true;
                isPulling.value = true;
            } else {
                return;
            }
        }

        if ((window.scrollY || document.documentElement.scrollTop || 0) > 1) {
            tracking = false;
            isPulling.value = false;
            pullDistance.value = 0;
            hasReachedThreshold.value = false;
            return;
        }

        const damped = Math.min(MAX_PULL, Math.max(0, (dy - 8) * 0.48));
        pullDistance.value = damped;

        if (damped >= THRESHOLD && !hasReachedThreshold.value) {
            hasReachedThreshold.value = true;
            if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
                navigator.vibrate(15);
            }
        } else if (damped < THRESHOLD && hasReachedThreshold.value) {
            hasReachedThreshold.value = false;
        }

        if (damped > 4 && e.cancelable) {
            e.preventDefault();
        }
    };

    const finishPull = async () => {
        if (!tracking) return;
        tracking = false;
        isPulling.value = false;
        directionLocked = false;

        if (pullDistance.value >= THRESHOLD && !isRefreshing.value) {
            isRefreshing.value = true;
            pullDistance.value = 76;
            try {
                if (typeof onRefresh === 'function') {
                    await onRefresh();
                }
            } finally {
                isRefreshing.value = false;
                pullDistance.value = 0;
                hasReachedThreshold.value = false;
            }
        } else {
            pullDistance.value = 0;
            hasReachedThreshold.value = false;
        }
    };

    const indicatorStyle = computed(() => {
        const y = Math.round(-52 + pullDistance.value * 1.25);
        const opacity = isRefreshing.value ? 1 : Math.min(1, pullDistance.value / 34);
        return {
            transform: `translate3d(-50%, ${y}px, 0)`,
            opacity,
            transition: isPulling.value
                ? 'none'
                : 'transform 220ms cubic-bezier(0.22, 1, 0.36, 1), opacity 180ms ease',
        };
    });

    const iconRotation = computed(() => {
        if (isRefreshing.value) return 0;
        return Math.round((pullDistance.value / THRESHOLD) * 270);
    });

    onMounted(() => {
        if (typeof window === 'undefined') return;
        window.addEventListener('touchstart', onTouchStart, { passive: true });
        window.addEventListener('touchmove', onTouchMove, { passive: false });
        window.addEventListener('touchend', finishPull, { passive: true });
        window.addEventListener('touchcancel', finishPull, { passive: true });
    });

    onUnmounted(() => {
        if (typeof window === 'undefined') return;
        window.removeEventListener('touchstart', onTouchStart);
        window.removeEventListener('touchmove', onTouchMove);
        window.removeEventListener('touchend', finishPull);
        window.removeEventListener('touchcancel', finishPull);
    });

    return {
        pullDistance,
        isPulling,
        isRefreshing,
        hasReachedThreshold,
        indicatorStyle,
        iconRotation,
    };
}
