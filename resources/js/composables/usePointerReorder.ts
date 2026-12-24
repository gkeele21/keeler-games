import { onUnmounted, ref } from 'vue';

/**
 * Drag-to-reorder a vertical list with pointer events, so it works with touch
 * (phones/tablets) as well as a mouse. HTML5 drag-and-drop doesn't fire for
 * touch on mobile browsers, which is why this exists.
 *
 * Usage:
 *  - put `data-reorder-index="<i>"` on every row (rows must share one list)
 *  - put `@pointerdown="startDrag(i, $event)"` and the `touch-none` class on
 *    the row's drag handle, so the browser doesn't scroll the page instead
 *  - `onReorder(from, to)` fires once on release if the row moved
 */
export function usePointerReorder(onReorder: (from: number, to: number) => void) {
    const dragIndex = ref<number | null>(null);
    const overIndex = ref<number | null>(null);

    let rows: HTMLElement[] = [];
    let pointerId: number | null = null;
    let lastY = 0;
    let scrollFrame: number | null = null;

    const EDGE = 64; // px from the viewport edge where auto-scroll kicks in
    const MAX_SPEED = 14; // px per frame

    const collectRows = (handle: HTMLElement) => {
        const row = handle.closest<HTMLElement>('[data-reorder-index]');
        const list = row?.parentElement;
        rows = list
            ? Array.from(list.querySelectorAll<HTMLElement>(':scope > [data-reorder-index]'))
            : [];
    };

    // The row whose vertical band holds y; above the first / below the last
    // row clamps to the ends, and gaps between rows go to the nearer one.
    const indexAt = (y: number): number | null => {
        if (!rows.length) return null;
        let best = 0;
        let bestDist = Infinity;
        rows.forEach((el, i) => {
            const r = el.getBoundingClientRect();
            const dist = y < r.top ? r.top - y : y > r.bottom ? y - r.bottom : 0;
            if (dist < bestDist) {
                bestDist = dist;
                best = i;
            }
        });
        return Number(rows[best].dataset.reorderIndex ?? best);
    };

    const autoScroll = () => {
        scrollFrame = null;
        if (dragIndex.value === null) return;
        const h = window.innerHeight;
        let dy = 0;
        if (lastY < EDGE) dy = -MAX_SPEED * ((EDGE - lastY) / EDGE);
        else if (lastY > h - EDGE) dy = MAX_SPEED * ((lastY - (h - EDGE)) / EDGE);
        if (dy !== 0) {
            window.scrollBy(0, dy);
            overIndex.value = indexAt(lastY);
            scrollFrame = requestAnimationFrame(autoScroll);
        }
    };

    const onMove = (e: PointerEvent) => {
        if (e.pointerId !== pointerId) return;
        e.preventDefault();
        lastY = e.clientY;
        overIndex.value = indexAt(lastY);
        if (scrollFrame === null) scrollFrame = requestAnimationFrame(autoScroll);
    };

    const stop = () => {
        window.removeEventListener('pointermove', onMove);
        window.removeEventListener('pointerup', onUp);
        window.removeEventListener('pointercancel', onCancel);
        if (scrollFrame !== null) cancelAnimationFrame(scrollFrame);
        scrollFrame = null;
        pointerId = null;
        rows = [];
        dragIndex.value = null;
        overIndex.value = null;
    };

    const onUp = (e: PointerEvent) => {
        if (e.pointerId !== pointerId) return;
        const from = dragIndex.value;
        const to = overIndex.value;
        stop();
        if (from !== null && to !== null && from !== to) onReorder(from, to);
    };

    const onCancel = (e: PointerEvent) => {
        if (e.pointerId === pointerId) stop();
    };

    const startDrag = (index: number, e: PointerEvent) => {
        if (pointerId !== null) return; // already dragging (second finger)
        if (e.pointerType === 'mouse' && e.button !== 0) return;
        e.preventDefault();
        const handle = e.currentTarget as HTMLElement;
        collectRows(handle);
        pointerId = e.pointerId;
        lastY = e.clientY;
        dragIndex.value = index;
        overIndex.value = index;
        window.addEventListener('pointermove', onMove, { passive: false });
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onCancel);
    };

    const isDragging = (index: number) => dragIndex.value === index;
    const isDropTarget = (index: number) =>
        dragIndex.value !== null &&
        overIndex.value === index &&
        dragIndex.value !== index;

    onUnmounted(stop);

    return { dragIndex, overIndex, startDrag, isDragging, isDropTarget };
}
