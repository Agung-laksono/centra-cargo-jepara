import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';

const hasBlockedSwipeAncestor = (target, boundary) => {
    if (!target || typeof target.closest !== 'function' || typeof window === 'undefined') {
        return false;
    }
    if (target.closest('[data-no-swipe]')) {
        return true;
    }
    let el = target;
    while (el && el !== boundary) {
        const overflowX = window.getComputedStyle(el).overflowX;
        if ((overflowX === 'auto' || overflowX === 'scroll') && el.scrollWidth > el.clientWidth + 1) {
            return true;
        }
        el = el.parentElement;
    }
    return false;
};

/**
 * Menambahkan gestur geser (slide) horizontal antar halaman submenu berbasis route.
 */
export function usePageSwipe({ getPrevUrl = null, getNextUrl = null, isEnabled = () => true } = {}) {
    const touchStartX = ref(0);
    const touchStartY = ref(0);
    const swipeOffset = ref(0);
    const isDragging = ref(false);
    const isScrolling = ref(false);
    const isAnimatingExit = ref(false);

    const onTouchStart = (e) => {
        if (!isEnabled()) return;
        if (e.touches && e.touches.length > 1) return;
        if (hasBlockedSwipeAncestor(e.target, e.currentTarget)) return;

        const startX = e.touches[0].clientX;
        const viewportWidth = typeof window !== 'undefined' ? window.innerWidth : 400;
        const edgeThreshold = 50;

        // Sisakan pinggir layar untuk navigasi edge-swipe AdminLayout
        if (startX <= edgeThreshold || startX >= viewportWidth - edgeThreshold) {
            return;
        }

        touchStartX.value = startX;
        touchStartY.value = e.touches[0].clientY;
        isDragging.value = false;
        isScrolling.value = false;
    };

    const onTouchMove = (e) => {
        if (!isEnabled() || isScrolling.value || touchStartX.value === 0) return;

        const currentX = e.touches[0].clientX;
        const currentY = e.touches[0].clientY;
        const diffX = currentX - touchStartX.value;
        const diffY = currentY - touchStartY.value;

        if (!isDragging.value) {
            if (Math.abs(diffX) > 8 || Math.abs(diffY) > 8) {
                if (Math.abs(diffX) > Math.abs(diffY)) {
                    isDragging.value = true;
                } else {
                    isScrolling.value = true;
                    return;
                }
            } else {
                return;
            }
        }

        if (isDragging.value) {
            const prevUrl = typeof getPrevUrl === 'function' ? getPrevUrl() : null;
            const nextUrl = typeof getNextUrl === 'function' ? getNextUrl() : null;

            if ((diffX > 0 && !prevUrl) || (diffX < 0 && !nextUrl)) {
                swipeOffset.value = diffX * 0.2;
            } else {
                swipeOffset.value = diffX;
            }
        }
    };

    const onTouchEnd = () => {
        if (isScrolling.value) {
            isScrolling.value = false;
            touchStartX.value = 0;
            return;
        }
        if (!isDragging.value) {
            touchStartX.value = 0;
            return;
        }

        isDragging.value = false;
        touchStartX.value = 0;

        const prevUrl = typeof getPrevUrl === 'function' ? getPrevUrl() : null;
        const nextUrl = typeof getNextUrl === 'function' ? getNextUrl() : null;
        const minDistance = 60;

        if (swipeOffset.value > minDistance && prevUrl) {
            isAnimatingExit.value = true;
            swipeOffset.value = typeof window !== 'undefined' ? window.innerWidth * 0.45 : 180;
            if (typeof sessionStorage !== 'undefined') {
                sessionStorage.setItem('page_slide_dir', 'prev');
            }
            setTimeout(() => {
                router.visit(prevUrl);
            }, 140);
            return;
        }

        if (swipeOffset.value < -minDistance && nextUrl) {
            isAnimatingExit.value = true;
            swipeOffset.value = typeof window !== 'undefined' ? -window.innerWidth * 0.45 : -180;
            if (typeof sessionStorage !== 'undefined') {
                sessionStorage.setItem('page_slide_dir', 'next');
            }
            setTimeout(() => {
                router.visit(nextUrl);
            }, 140);
            return;
        }

        swipeOffset.value = 0;
    };

    const pageSwipeStyle = computed(() => {
        if (swipeOffset.value === 0 && !isAnimatingExit.value) {
            return {};
        }
        return {
            transform: `translateX(${swipeOffset.value}px)`,
            opacity: isAnimatingExit.value ? 0.35 : 1,
            transition: isDragging.value ? 'none' : 'transform 0.22s cubic-bezier(0.4, 0, 0.2, 1), opacity 0.22s ease-out',
        };
    });

    return {
        onTouchStart,
        onTouchMove,
        onTouchEnd,
        pageSwipeStyle,
    };
}
